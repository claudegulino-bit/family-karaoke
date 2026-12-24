<?php
// karaoke_api.php — the STANDALONE endpoint.
//
// In server mode the page posts every action to /app.php, where 24 handlers turn it
// into a queue row that scripts/karaoke_watch.py picks up over SSH. None of that
// exists here: the page, the database and the player are on ONE Mac, so a ▶ Play is
// just a call to mpv. Same request shapes, same JSON answers — the page cannot tell
// the difference, which is the whole point of keeping one copy of it.
//
// ⚠ This file REFUSES to run unless the standalone marker is present. The live server
// never has that file, so app.php stays the only thing answering there.

require_once __DIR__ . '/karaoke_backend.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (!kar_is_local()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'not a standalone karaoke install']);
    exit;
}

// A singer's photo, for the preview in the singer window. GET so an <img> can load it.
if (isset($_GET['singer_photo'])) {
    $f = kar_singer_photo((string)$_GET['singer_photo']);
    if ($f === '') { http_response_code(404); exit; }
    header('Content-Type: image/jpeg');
    readfile($f);
    exit;
}

$ft = (string)($_POST['form_type'] ?? '');
$db = kar_db();

function kj($a) { echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }

/** The pitch a request should actually play at: one-time value → this singer's own saved
 *  pitch (if $person is given) → the shared stored pitch → 0 (2026-09-28: "can the pitch be
 *  associated with a singer only and not all of them"). The filename's own number is
 *  deliberately never consulted (the owner, same day: "the pitch in the file name was only
 *  something to remind me personally... do not use the file name pitch for anything" - it was
 *  his own pre-Cantoria memory aid, not app logic). */
function kar_effective_pitch(PDO $db, string $song, string $person = ''): int {
    if ($person !== '') {
        $st = $db->prepare('SELECT pitch FROM karaoke_pitches_singer WHERE person = ? AND filename = ?');
        $st->execute([$person, $song]);
        $p = $st->fetchColumn();
        if ($p !== false) return (int)$p;
    }
    $st = $db->prepare('SELECT pitch FROM karaoke_pitches WHERE filename = ?');
    $st->execute([$song]);
    $p = $st->fetchColumn();
    if ($p !== false) return (int)$p;
    return 0;
}

try {
    switch ($ft) {

    // ---------------------------------------------------------------- playing
    case 'karaoke_play': {
        $song = trim((string)($_POST['song'] ?? ''));
        if (!kar_ok_name($song) || ($song = (kar_real_name($song) ?? '')) === '') kj(['ok'=>false,'error'=>'unknown song']);
        $pitch = kar_effective_pitch($db, $song);
        $once = trim((string)($_POST['pitch_once'] ?? ''));
        if ($once !== '' && preg_match('/^[+-]?\d{1,2}$/', $once) && (int)$once >= -12 && (int)$once <= 12) {
            $pitch = (int)$once;
        }
        // 'qmidi' only ever arrives if the hidden blue column has been switched back on.
        [$ok, $note] = ((string)($_POST['player'] ?? 'mpv') === 'qmidi')
            ? kar_play_qmidi($song, $pitch)
            : kar_play($song, $pitch);
        kj(['ok'=>$ok, 'error'=>$ok ? '' : $note, 'note'=>$note]);
    }

    // ---------------------------------------------------------------- singers
    // The singer window: short name (the menu), full name (the announcer), Man/Woman (which
    // intro video — the person singing, never who recorded the song), and a photo.
    case 'karaoke_singer_get': {
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') kj(['ok'=>false,'error'=>'no name']);
        $s = kar_singer($name);
        [$state] = kar_intro_state($name);
        // Photo intros (2026-09-26): a photo IS the intro — made per song when it is queued.
        if (kar_photo_intros_on()) $state = kar_singer_photo($name) !== '' ? 'ready' : 'none';
        $err = '';
        if ($state === 'failed' && $s) {
            $e = $db->prepare('SELECT error FROM karaoke_intros WHERE name=? ORDER BY rendered_at DESC LIMIT 1');
            $e->execute([$s['name']]); $err = (string)$e->fetchColumn();
        }
        kj(['ok'=>true, 'name'=>$s['name'] ?? $name, 'full_name'=>(string)($s['full_name'] ?? ''),
            'variant'=>(string)($s['variant'] ?? ''), 'has_photo'=>kar_singer_photo($name) !== '',
            'intro'=>$state, 'intro_error'=>$err, 'engine'=>kar_fx_on(),
            'photo_v'=>(string)($s['photo_hash'] ?? '')]);
    }

    case 'karaoke_singers_state': {
        $out = [];
        foreach ($db->query('SELECT name FROM karaoke_singers') as $r) {
            [$state] = kar_intro_state($r['name']);
            if (kar_photo_intros_on()) $state = kar_singer_photo($r['name']) !== '' ? 'ready' : 'none';
            $out[$r['name']] = ['photo'=>kar_singer_photo($r['name']) !== '', 'intro'=>$state];
        }
        kj(['ok'=>true, 'singers'=>(object)$out, 'engine'=>kar_fx_on()]);
    }

    case 'karaoke_singer_save': {
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 40) kj(['ok'=>false,'error'=>'A name is needed (40 characters at most).']);
        $full = trim((string)($_POST['full_name'] ?? ''));
        if (mb_strlen($full) > 80) kj(['ok'=>false,'error'=>'The full name is too long.']);
        $var = (string)($_POST['variant'] ?? '');
        if (!in_array($var, ['', 'male', 'female'], true)) $var = '';
        // The photo first: if it is refused, nothing else is changed either.
        if (!empty($_FILES['photo']['tmp_name']) && is_uploaded_file($_FILES['photo']['tmp_name'])) {
            [$okp, $msg] = kar_singer_set_photo($name, $_FILES['photo']['tmp_name']);
            if (!$okp) kj(['ok'=>false, 'error'=>$msg]);
        } elseif (!empty($_POST['remove_photo'])) {
            kar_singer_remove_photo($name);
        }
        $db->prepare("INSERT INTO karaoke_singers (name, full_name, variant) VALUES (?,?,?)
                      ON CONFLICT(name) DO UPDATE SET full_name=excluded.full_name, variant=excluded.variant")
           ->execute([$name, $full !== '' ? $full : null, $var]);
        kar_log('singer', "saved $name" . ($full !== '' ? " ($full)" : '') . ($var !== '' ? ", $var" : ''));
        kar_intro_spawn($name);
        [$state] = kar_intro_state($name);
        if (kar_photo_intros_on()) $state = kar_singer_photo($name) !== '' ? 'ready' : 'none';
        kj(['ok'=>true, 'intro'=>$state, 'has_photo'=>kar_singer_photo($name) !== '']);
    }

    // Plays this singer's intro now, on its own, to check how it looks — no song, no queue.
    case 'karaoke_intro_test': {
        $name = trim((string)($_POST['name'] ?? ''));
        [$state, $path] = kar_intro_state($name);
        if ($state !== 'ready') kj(['ok'=>false, 'error'=>'This singer\'s intro is not ready yet.']);
        if (kar_mpv_alive()) {
            kar_mpv_send(['set_property', 'loop-file', 'no']);
            kar_mpv_send(['set_property', 'vid', 'auto']);
            kar_mpv_send(['set_property', 'pause', false]);
            kar_mpv_send(['loadfile', $path, 'replace']);
        } else {
            @exec(escapeshellarg(kar_tool('mpv')) . ' --input-ipc-server=' . escapeshellarg(KAR_MPV_SOCK)
                . ' --geometry=55%x70%-0+60 --idle=yes --keep-open=always' . (kar_words_on_top() ? ' --ontop' : '')
                . ' ' . escapeshellarg($path) . ' >/dev/null 2>&1 &');
        }
        kj(['ok'=>true]);
    }

    case 'karaoke_stop':
        kj(['ok'=>true, 'note'=>kar_stop_all()]);

    case 'karaoke_lyrics': {
        // 🎬 Lyrics: hide the lyrics window or bring it back (toggle window-minimized).
        if (!kar_mpv_alive()) kj(['ok'=>true, 'note'=>'the player is not running — press ▶ Play first']);
        $r = (string)kar_mpv_send(['get_property', 'window-minimized']);
        $mini = strpos($r, '"data":true') !== false;
        kar_mpv_send(['set_property', 'window-minimized', !$mini]);
        if ($mini) kar_mpv_send(['set_property', 'ontop', true]);
        kj(['ok'=>true, 'note'=>'lyrics window ' . ($mini ? 'shown' : 'hidden')]);
    }

    case 'karaoke_live_pitch': {
        $p = trim((string)($_POST['pitch'] ?? ''));
        if (!preg_match('/^[+-]?\d{1,2}$/', $p) || (int)$p < -12 || (int)$p > 12) kj(['ok'=>false,'error'=>'invalid pitch']);
        if (!kar_mpv_alive()) kj(['ok'=>false,'error'=>'nothing is playing']);
        // Through the lua script so the on-screen UP/DOWN counter stays in step with the page.
        kar_mpv_send(['script-message', 'casai-set-pitch', (string)((int)$p)]);
        kj(['ok'=>true, 'error'=>'']);
    }

    case 'karaoke_pause': {
        // ⏹ Stop = pause where it is; again = resume. Never quits the player.
        if (!kar_mpv_alive()) kj(['ok'=>true, 'note'=>'the player is not running']);
        $r = (string)kar_mpv_send(['get_property', 'pause']);
        $paused = strpos($r, '"data":true') !== false;
        kar_mpv_send(['set_property', 'pause', !$paused]);
        kar_mpv_send(['show-text', $paused ? 'RESUMED' : 'STOPPED — press Stop again to resume', 2500]);
        kj(['ok'=>true, 'note'=>$paused ? 'resumed' : 'paused']);
    }
    case 'karaoke_seek': {
        $sec = trim((string)($_POST['seconds'] ?? ''));
        if (!preg_match('/^\d{1,5}$/', $sec) || (int)$sec > 30000) kj(['ok'=>false,'error'=>'invalid position']);
        if (!kar_mpv_alive()) kj(['ok'=>false,'error'=>'nothing is playing']);
        kar_mpv_send(['seek', (int)$sec, 'absolute']);
        kj(['ok'=>true, 'error'=>'']);
    }
    case 'karaoke_now_state': {
        // The progress line: read the player directly — page and player share this Mac.
        if (!kar_mpv_alive()) kj(['ok'=>true, 'state'=>['playing'=>false]]);
        $gp = function ($prop) { $r = (string)kar_mpv_send(['get_property', $prop]); $j = json_decode($r, true); return is_array($j) ? ($j['data'] ?? null) : null; };
        $path = $gp('path');
        if (!$path) kj(['ok'=>true, 'state'=>['playing'=>false]]);
        try { kar_window_remember(); } catch (Throwable $e) { }
        // 'speed' is reported so the bar can show what the player is ACTUALLY doing rather
        // than assuming 100%. the owner, 2026-09-20: guests said songs were playing slow and
        // there was nothing on screen that could have told anyone otherwise.
        kj(['ok'=>true, 'state'=>['playing'=>true, 'file'=>basename((string)$path), 'pos'=>round((float)($gp('time-pos') ?? 0), 1),
                                  'dur'=>round((float)($gp('duration') ?? 0), 1), 'paused'=>(bool)$gp('pause'),
                                  'speed'=>round((float)($gp('speed') ?? 1), 3)]]);
    }
    case 'karaoke_reset_window': {
        // Back to the standard spot (right side, 55% x 70%) — takes effect from the next time the player opens.
        kar_cfg_save(['lyrics_window' => null]);
        kj(['ok'=>true, 'error'=>'']);
    }
    case 'karaoke_live_tempo': {
        $t = trim((string)($_POST['tempo'] ?? ''));
        if (!preg_match('/^\d{2,3}$/', $t) || (int)$t < 50 || (int)$t > 150) kj(['ok'=>false,'error'=>'invalid tempo']);
        if (!kar_mpv_alive()) kj(['ok'=>false,'error'=>'nothing is playing']);
        kar_mpv_send(['set_property', 'speed', ((int)$t) / 100]);
        kar_mpv_send(['show-text', 'TEMPO ' . (int)$t . '%', 1500]);
        kj(['ok'=>true, 'error'=>'']);
    }

    // ---------------------------------------------------------------- pitches
    case 'karaoke_set_pitch': {
        $song   = trim((string)($_POST['song'] ?? ''));
        $raw    = trim((string)($_POST['pitch'] ?? ''));
        // A singer, if given, saves to THEIR OWN pitch instead of the shared one (the owner,
        // 2026-09-28: "can the pitch be associated with a singer only and not all of them").
        // Only the singer's own list ever sends this; Song Database/Song Trials never do, so
        // they keep touching the shared table exactly as before.
        $person = trim((string)($_POST['person'] ?? ''));
        if ($person !== '' && (mb_strlen($person) > 40 || strpbrk($person, '/\\') !== false)) {
            kj(['ok'=>false,'error'=>'bad person name']);
        }
        if (!kar_ok_name($song) || ($song = (kar_real_name($song) ?? '')) === '') kj(['ok'=>false,'error'=>'unknown song']);
        // The baseline this value is being compared against: this singer's personal save is
        // only "an override" if it differs from what they'd see anyway — the shared pitch if
        // one is set, else 0. The filename's own number is never consulted (the owner,
        // 2026-09-28: "do not use the file name pitch for anything").
        $default = $person !== '' ? kar_effective_pitch($db, $song) : 0;
        $table = $person !== '' ? 'karaoke_pitches_singer' : 'karaoke_pitches';
        $where = $person !== '' ? 'person = ? AND filename = ?' : 'filename = ?';
        $args  = $person !== '' ? [$person, $song] : [$song];
        if ($raw === '') {
            $db->prepare("DELETE FROM $table WHERE $where")->execute($args);
            kar_sync_record_removal($db, $person !== '' ? 'pitch_singer' : 'pitch', $person !== '' ? $person : $song, $person !== '' ? $song : '');
            try { kar_sync($db, true); } catch (Throwable $e) { }
            kj(['ok'=>true, 'error'=>'', 'stored'=>false]);
        }
        if (!preg_match('/^[+-]?\d{1,2}$/', $raw) || (int)$raw < -12 || (int)$raw > 12) {
            kj(['ok'=>false, 'error'=>'pitch must be a whole number from -12 to +12']);
        }
        // A value equal to what this singer would see anyway is not an override — store
        // nothing, so the gold border never appears on a number that changes nothing.
        if ((int)$raw === $default) {
            $db->prepare("DELETE FROM $table WHERE $where")->execute($args);
            kar_sync_record_removal($db, $person !== '' ? 'pitch_singer' : 'pitch', $person !== '' ? $person : $song, $person !== '' ? $song : '');
            try { kar_sync($db, true); } catch (Throwable $e) { }
            kj(['ok'=>true, 'error'=>'', 'stored'=>false]);
        }
        if ($person !== '') {
            $db->prepare("INSERT INTO karaoke_pitches_singer (person, filename, pitch, updated_at) VALUES (?,?,?,datetime('now','localtime'))
                          ON CONFLICT(person, filename) DO UPDATE SET pitch = excluded.pitch, updated_at = excluded.updated_at")->execute([$person, $song, (int)$raw]);
        } else {
            $db->prepare("INSERT INTO karaoke_pitches (filename, pitch, updated_at) VALUES (?,?,datetime('now','localtime'))
                          ON CONFLICT(filename) DO UPDATE SET pitch = excluded.pitch, updated_at = excluded.updated_at")->execute([$song, (int)$raw]);
        }
        $db->prepare('DELETE FROM karaoke_removals WHERE kind=? AND k1=? AND k2=?')->execute([$person !== '' ? 'pitch_singer' : 'pitch', $person !== '' ? $person : $song, $person !== '' ? $song : '']);
        try { kar_sync($db, true); } catch (Throwable $e) { }
        kj(['ok'=>true, 'error'=>'', 'stored'=>true]);
    }

    // ------------------------------------------------------------- best lists
    case 'karaoke_best_toggle': {
        $song   = trim((string)($_POST['song'] ?? ''));
        $person = trim((string)($_POST['person'] ?? ''));
        // 0 = off the list; 1/2/3 = the tier (the owner, 2026-09-27 - a 415-song search on his
        // own singer code was "not reasonable" to pick from, so the star became three tiers:
        // ① favorites, widening through ② ③). 'want' kept as a fallback for a stale cached
        // page mid-update, so it still does something sane rather than erroring outright.
        $tier = isset($_POST['tier']) ? max(0, min(3, (int)$_POST['tier'])) : ((string)($_POST['want'] ?? '') === '1' ? 1 : 0);
        if ($person === '' || mb_strlen($person) > 40 || strpbrk($person, '/\\') !== false) kj(['ok'=>false,'error'=>'bad person name']);
        if (!kar_ok_name($song) || ($song = (kar_real_name($song) ?? '')) === '') kj(['ok'=>false,'error'=>'unknown song']);
        if ($tier > 0) {
            // A song newly put on a list (or moved to ANOTHER list) goes to the TOP of it (the owner, 2026-12-17); staying on the same list keeps its place.
            $top = $db->prepare('SELECT COALESCE(MIN(pos), 1) - 1 FROM karaoke_best WHERE person = ? AND tier = ? AND pos < 999999');
            $top->execute([$person, $tier]);
            $topPos = (int)$top->fetchColumn();
            $db->prepare('INSERT INTO karaoke_best (person, filename, tier, pos) VALUES (?,?,?,?)
                          ON CONFLICT(person, filename) DO UPDATE SET pos = CASE WHEN tier <> excluded.tier THEN excluded.pos ELSE pos END, tier = excluded.tier')->execute([$person, $song, $tier, $topPos]);
            // An add cancels an older removal, or the other Mac would keep taking it away.
            $db->prepare('DELETE FROM karaoke_removals WHERE kind=? AND k1=? AND k2=?')->execute(['best', $person, $song]);
        } else {
            $db->prepare('DELETE FROM karaoke_best WHERE person = ? AND filename = ?')->execute([$person, $song]);
            kar_sync_record_removal($db, 'best', $person, $song);
        }
        try { kar_sync($db, true); } catch (Throwable $e) { }
        kj(['ok'=>true, 'error'=>'', 'tier'=>$tier]);
    }

    // The singer's order within one list (A, B or C): the page sends the names in the order he wants them.
    case 'karaoke_best_order': {
        $person = trim((string)($_POST['person'] ?? ''));
        $tier   = max(1, min(3, (int)($_POST['tier'] ?? 1)));
        $order  = json_decode((string)($_POST['order'] ?? '[]'), true);
        if ($person === '' || mb_strlen($person) > 40 || strpbrk($person, '/\\') !== false) kj(['ok'=>false,'error'=>'bad person name']);
        if (!is_array($order) || count($order) > 5000) kj(['ok'=>false,'error'=>'bad order']);
        try { $final = kar_best_reorder($db, $person, $tier, $order); } catch (Throwable $e) { kj(['ok'=>false,'error'=>'not saved']); }
        try { kar_sync($db, true); } catch (Throwable $e) { }
        kj(['ok'=>true, 'error'=>'', 'count'=>count($final)]);
    }

    case 'karaoke_best_clear_tier': {
        // Bulk-empty one tier of one singer's list (the owner, 2026-09-27: "270 songs in this
        // C, that's unmanageable... remove them from my list... I don't mean delete the
        // songs" - takes them off the Best list only; the song files themselves are untouched.
        // Same recoverability + sync-removal pattern as karaoke_best_remove_person below, just
        // scoped to one tier instead of the whole person.
        $person = trim((string)($_POST['person'] ?? ''));
        $tier   = max(1, min(3, (int)($_POST['tier'] ?? 0)));
        if ($person === '' || mb_strlen($person) > 40 || strpbrk($person, '/\\') !== false) kj(['ok'=>false,'error'=>'bad person name']);
        $st = $db->prepare('SELECT filename FROM karaoke_best WHERE person = ? AND tier = ? ORDER BY filename');
        $st->execute([$person, $tier]);
        $songs = $st->fetchAll(PDO::FETCH_COLUMN);
        if ($songs) {
            kar_log('delete', 'Best list tier ' . $tier . ' cleared: ' . $person . ' (' . count($songs) . ') ' . json_encode($songs, JSON_UNESCAPED_UNICODE));
            $db->prepare('DELETE FROM karaoke_best WHERE person = ? AND tier = ?')->execute([$person, $tier]);
            foreach ($songs as $s) { kar_sync_record_removal($db, 'best', $person, $s); }
            try { kar_sync($db, true); } catch (Throwable $e) { }
        }
        kj(['ok'=>true, 'error'=>'', 'removed'=>count($songs)]);
    }

    case 'karaoke_best_remove_person': {
        $person = trim((string)($_POST['person'] ?? ''));
        if ($person === '' || mb_strlen($person) > 40 || strpbrk($person, '/\\') !== false) kj(['ok'=>false,'error'=>'bad person name']);
        $st = $db->prepare('SELECT filename FROM karaoke_best WHERE person = ? ORDER BY filename');
        $st->execute([$person]);
        $songs = $st->fetchAll(PDO::FETCH_COLUMN);
        if ($songs) {
            // Never delete without capturing the values somewhere recoverable first.
            kar_log('delete', 'Best list removed: ' . $person . ' (' . count($songs) . ') ' . json_encode($songs, JSON_UNESCAPED_UNICODE));
            $db->prepare('DELETE FROM karaoke_best WHERE person = ?')->execute([$person]);
            kar_sync_record_removal($db, 'person', $person);
            try { kar_sync($db, true); } catch (Throwable $e) { }
        }
        kj(['ok'=>true, 'error'=>'', 'removed'=>count($songs)]);
    }

    // The list-sharing brake held back a big removal: the owner decides on the bar at the top.
    // 'allow' = take those songs off this Mac's lists too; 'keep' = keep them here and put
    // them back on the other Macs. See kar_sync() in karaoke_backend.php.
    case 'karaoke_sync_decide': {
        $d = (string)($_POST['decision'] ?? '');
        if ($d !== 'allow' && $d !== 'keep') kj(['ok'=>false,'error'=>'bad decision']);
        if (!kar_sync_warning()) kj(['ok'=>true, 'error'=>'', 'applied'=>false]);
        try { $ap = kar_sync($db, true, $d); } catch (Throwable $e) { kj(['ok'=>false,'error'=>'not saved']); }
        kj(['ok'=>true, 'error'=>'', 'applied'=>$ap]);
    }

    // ------------------------------------------------------------- guest link
    // Keep the words window above everything, or let it sit behind. A setting since the
    // beginning, but only in the config file — which is no use to someone standing at the Mac
    // at a party, where the window opening behind the browser is exactly when it matters.
    case 'karaoke_set_ontop': {
        $on = (string)($_POST['on'] ?? '') === '1';
        kar_cfg_save(['words_on_top' => $on]);
        // Apply to the player that is open RIGHT NOW, so the answer is immediate rather than
        // "it will be like that next time".
        if (kar_mpv_alive()) kar_mpv_send(['set_property', 'ontop', $on]);
        kj(['ok' => true, 'on' => $on]);
    }

    case 'karaoke_qr': {
        // The Wi-Fi name is typed by the host, not detected: macOS redacts the network name
        // unless the process holds Location permission. Here it is REQUIRED on the sheet —
        // this page is served over the house network, so a guest on mobile data cannot reach
        // it at all (the owner, 2026-09-14).
        $act = (string)($_POST['action'] ?? 'get');
        if ($act === 'wifi') kar_set_setting('wifi_name', mb_substr(trim((string)($_POST['wifi'] ?? '')), 0, 60));
        kj(['ok'=>true, 'error'=>'', 'wifi'=>kar_get_setting('wifi_name'), 'lan'=>true,
            'url'=>kar_guest_url(kar_guest_token($act === 'rotate'))]);
    }

    // -------------------------------------------------------- the singing line
    case 'karaoke_q_state':
    case 'karaoke_q_add':
    case 'karaoke_q_remove':
    case 'karaoke_q_move':
    case 'karaoke_q_play':
    case 'karaoke_q_arrange':
    case 'karaoke_q_fair':
    case 'karaoke_q_short':
    case 'karaoke_q_live':
    case 'karaoke_q_rename':
    case 'karaoke_q_lock':
    case 'karaoke_q_newparty':
    case 'karaoke_q_clear': {
        $qState = function () use ($db) {
            $rows = [];
            $q = $db->query("SELECT id, singer, filename, pitch, status FROM karaoke_sing_queue
                             WHERE status IN ('Singing','Waiting')
                             ORDER BY (status='Singing') DESC, position ASC, id ASC");
            foreach ($q as $r) {
                $rows[] = ['id'=>(int)$r['id'], 'singer'=>$r['singer'], 'song'=>$r['filename'],
                           'pitch'=>(int)$r['pitch'], 'status'=>$r['status']];
            }
            return $rows;
        };
        // Songs each person has sung tonight — feeds Fair turns (full rotation).
        $qSung = function () use ($db) { return kar_q_sung_counts($db); };
        // WHEN THE SONG ENDS, THE SINGER IS DONE (the owner, 2026-09-13: "the song was finished,
        // sang already... I don't understand why that needs to stay there"). An entry used to
        // sit at "Singing" until the NEXT singer was started, so after the last song of the
        // night the panel kept naming someone who had already finished. Here the player is on
        // this same Mac, so the question is simply whether it is still running - with 25
        // seconds of grace for it to open and the announcement to run. It never starts the
        // next singer; someone still has to walk to the microphone.
        $qAutoFinish = function () use ($db) { kar_q_auto_finish($db); };
        try {
            $qAutoFinish();
            if ($ft === 'karaoke_q_state') { try { kar_sync($db); } catch (Throwable $e) { } }
            $bk = kar_q_book_target($db, $_POST['book'] ?? 0);
            if ($ft === 'karaoke_q_add') {
                $singer = trim((string)($_POST['singer'] ?? ''));
                $song   = trim((string)($_POST['song'] ?? ''));
                $pitch  = (int)($_POST['pitch'] ?? 0);
                if ($singer === '' || mb_strlen($singer) > 40 || strpbrk($singer, '/\\') !== false) throw new Exception('bad singer name');
                if ($pitch < -12 || $pitch > 12) $pitch = 0;
                if (!kar_ok_name($song) || ($song = (kar_real_name($song) ?? '')) === '') throw new Exception('unknown song');
                if (empty($_POST['pitch_set'])) $pitch = kar_q_saved_pitch($db, $singer, $song);
                if ($bk) kar_q_book_edit($db, $bk, 'add', ['singer'=>$singer, 'song'=>$song, 'pitch'=>$pitch]);
                else {
                    kar_q_before_add($db);   // a quiet gap of 3 h (or the first request ever) starts a new party
                    $pos = (int)$db->query('SELECT COALESCE(MAX(position),0) FROM karaoke_sing_queue')->fetchColumn() + 1;
                    $db->prepare("INSERT INTO karaoke_sing_queue (singer, filename, pitch, status, position)
                                  VALUES (?,?,?, 'Waiting', ?)")->execute([$singer, $song, $pitch, $pos]);
                    kar_q_after_add($db);   // Scheduling fairness on (a server-side switch): the queue is re-sequenced, so what you SEE is the order
                }
            } elseif ($bk && in_array($ft, ['karaoke_q_remove','karaoke_q_move','karaoke_q_clear'], true)) {
                kar_q_book_edit($db, $bk, substr($ft, 10), ['id'=>(int)($_POST['id'] ?? 0), 'dir'=>($_POST['dir'] ?? '') === 'up' ? 'up' : 'down']);
            } elseif ($bk && ($ft === 'karaoke_q_play' || $ft === 'karaoke_q_newparty')) {
                throw new Exception('That queue is not the live one.');
            } elseif ($ft === 'karaoke_q_lock') {
                kar_q_setting_set($db, 'q_lock', (string)($_POST['on'] ?? '') === '1' ? '1' : '0');
            } elseif ($ft === 'karaoke_q_live') {
                if (kar_q_setting_get($db, 'q_lock') === '1') throw new Exception('Party in progress - the queue is locked.');
                kar_q_book_live($db, $_POST['to'] ?? 0);
            } elseif ($ft === 'karaoke_q_rename') {
                kar_q_book_rename($db, $_POST['n'] ?? 0, (string)($_POST['name'] ?? ''));
            } elseif ($ft === 'karaoke_q_remove') {
                $db->prepare("DELETE FROM karaoke_sing_queue WHERE id = ? AND status = 'Waiting'")->execute([(int)($_POST['id'] ?? 0)]);
            } elseif ($ft === 'karaoke_q_move') {
                $id  = (int)($_POST['id'] ?? 0);
                $dir = (string)($_POST['dir'] ?? '') === 'up' ? 'up' : 'down';
                $cur = $db->prepare("SELECT id, position FROM karaoke_sing_queue WHERE id = ? AND status = 'Waiting'");
                $cur->execute([$id]);
                if ($row = $cur->fetch()) {
                    $op  = $dir === 'up' ? '<' : '>';
                    $ord = $dir === 'up' ? 'DESC' : 'ASC';
                    $nb = $db->prepare("SELECT id, position FROM karaoke_sing_queue WHERE status='Waiting' AND position $op ? ORDER BY position $ord LIMIT 1");
                    $nb->execute([$row['position']]);
                    if ($n = $nb->fetch()) {
                        $u = $db->prepare('UPDATE karaoke_sing_queue SET position = ? WHERE id = ?');
                        $u->execute([$n['position'], $row['id']]);
                        $u->execute([$row['position'], $n['id']]);
                    }
                }
            } elseif ($ft === 'karaoke_q_play') {
                $id = (int)($_POST['id'] ?? 0);
                $cur = $db->prepare("SELECT id, filename, pitch, singer FROM karaoke_sing_queue WHERE id = ? AND status = 'Waiting'");
                $cur->execute([$id]);
                if (!($row = $cur->fetch())) throw new Exception('entry not found (already played?)');
                $db->exec("UPDATE karaoke_sing_queue SET status='Done' WHERE status='Singing'");
                $db->prepare("UPDATE karaoke_sing_queue SET status='Singing' WHERE id = ?")->execute([$id]);
                // When this singer started - the auto-finish below judges "the song ended"
                // against it, so it can never be ended by something that happened before.
                $db->prepare("INSERT INTO karaoke_settings (k,v) VALUES ('singing_since',?)
                              ON CONFLICT(k) DO UPDATE SET v=excluded.v")->execute([(string)time()]);
                if ((string)($_POST['player'] ?? 'mpv') === 'qmidi') kar_play_qmidi($row['filename'], (int)$row['pitch']);
                // The singer's name goes with the play, and that is what turns it into an
                // introduction. A plain ▶ Play from the song list passes no name and is unchanged.
                else                                                    kar_play($row['filename'], (int)$row['pitch'], (string)$row['singer']);
            } elseif ($ft === 'karaoke_q_arrange') {
                kar_q_arrange($db);
            } elseif ($ft === 'karaoke_q_newparty') {
                kar_q_party_new($db);
                kar_q_setting_set($db, 'q_lock', '1');   // starting a party locks the queue
                if (kar_q_fair_on($db)) kar_q_arrange($db);
            } elseif ($ft === 'karaoke_q_fair') {
                kar_q_fair_set($db, (string)($_POST['on'] ?? '') === '1');
                if (kar_q_fair_on($db)) kar_q_arrange($db);
            } elseif ($ft === 'karaoke_q_short') {
                $mode = (string)($_POST['mode'] ?? 'full');   // full / short / off
                kar_cfg_save(['intro_short' => $mode === 'short', 'announce' => $mode !== 'off']);
            } elseif ($ft === 'karaoke_q_clear') {
                $db->exec('DELETE FROM karaoke_sing_queue');
            }
            // A singer joining the queue with a photo but no intro yet: start it now, so it is
            // most likely ready by their turn. Cheap no-op when it is ready or already running.
            if ($ft === 'karaoke_q_add' && !empty($singer)) { try { kar_intro_spawn($singer); } catch (Throwable $e) { } try { kar_cb_kick(); } catch (Throwable $e) { } }
            kj(['ok'=>true, 'error'=>'', 'queue'=>$qState(), 'sung'=>(object)$qSung(), 'fair'=>kar_q_fair_on($db), 'intro'=>!kar_mc_on() ? 'off' : (!empty(kar_cfg()['intro_short']) ? 'short' : 'full'), 'party'=>kar_q_party_info($db), 'books'=>kar_q_books_info($db)]);
        } catch (Throwable $qe) {
            kj(['ok'=>false, 'error'=>$qe->getMessage(), 'queue'=>$qState(), 'sung'=>(object)$qSung(), 'fair'=>kar_q_fair_on($db), 'intro'=>!kar_mc_on() ? 'off' : (!empty(kar_cfg()['intro_short']) ? 'short' : 'full'), 'party'=>kar_q_party_info($db), 'books'=>kar_q_books_info($db)]);
        }
    }

    // -------------------------------------------------- renaming and removing
    case 'karaoke_rename': {
        $song = trim((string)($_POST['song'] ?? ''));
        $stem = trim((string)($_POST['new_stem'] ?? ''));
        if (!kar_ok_name($song) || ($song = (kar_real_name($song) ?? '')) === '') kj(['ok'=>false,'error'=>'unknown song']);
        $ext = strtolower(pathinfo($song, PATHINFO_EXTENSION));
        if ($stem === '' || strlen($stem) > 230 || preg_match('#[/\\\\:]#', $stem) || $stem[0] === '.'
            || preg_match('/[\x00-\x1F]/', $stem)) {
            kj(['ok'=>false,'error'=>'that name is not allowed (no / \\ : characters, cannot start with a dot)']);
        }
        $newName = $stem . '.' . $ext;
        if ($newName === $song) kj(['ok'=>false,'error'=>'the name is unchanged']);
        $dir = kar_songs_dir();
        if (file_exists($dir . '/' . $newName)) kj(['ok'=>false,'error'=>'a song with that name already exists']);
        if (!@rename($dir . '/' . $song, $dir . '/' . $newName)) {
            kj(['ok'=>false,'error'=>'the file could not be renamed — is the folder available?']);
        }
        // Everything that points at the old name follows it, or the song loses its pitch,
        // its place on someone's Best list, and its row under 🆕 New.
        foreach ([
            'UPDATE karaoke_pitches   SET filename = ? WHERE filename = ?',
            'UPDATE karaoke_pitches_singer SET filename = ? WHERE filename = ?',
            'UPDATE karaoke_best      SET filename = ? WHERE filename = ?',
            'UPDATE karaoke_downloads SET filename = ? WHERE filename = ?',
            'UPDATE karaoke_sing_queue SET filename = ? WHERE filename = ?',
        ] as $sql) {
            try { $db->prepare($sql)->execute([$newName, $song]); } catch (Throwable $e) { /* keep going */ }
        }
        // The live-playlist symlinks (QMidi) point by path — repoint any that match.
        $live = kar_live_lists_dir();
        if (is_dir($live)) {
            foreach (glob($live . '/*/*') ?: [] as $lnk) {
                if (is_link($lnk) && basename((string)readlink($lnk)) === $song) {
                    @unlink($lnk);
                    @symlink($dir . '/' . $newName, dirname($lnk) . '/' . $newName);
                }
            }
        }
        $db->prepare('INSERT INTO karaoke_renames (old_filename, new_filename, status, done_at)
                      VALUES (?,?, "Done", datetime("now","localtime"))')->execute([$song, $newName]);
        kj(['ok'=>true, 'error'=>'', 'new_name'=>$newName]);
    }

    case 'karaoke_delete': {
        $song = trim((string)($_POST['song'] ?? ''));
        if (!kar_ok_name($song) || ($song = (kar_real_name($song) ?? '')) === '') kj(['ok'=>false,'error'=>'unknown song']);
        $dir  = kar_songs_dir();
        $dest = kar_deleted_dir();
        if (!is_dir($dest)) @mkdir($dest, 0755, true);
        // MOVED, never destroyed — a wrong click is always recoverable from that folder.
        $target = $dest . '/' . $song;
        $n = 2;
        while (file_exists($target)) {
            $target = $dest . '/' . pathinfo($song, PATHINFO_FILENAME) . " ($n)." . pathinfo($song, PATHINFO_EXTENSION);
            $n++;
        }
        if (!@rename($dir . '/' . $song, $target)) kj(['ok'=>false,'error'=>'the file could not be moved']);
        foreach (['DELETE FROM karaoke_pitches WHERE filename = ?',
                  'DELETE FROM karaoke_pitches_singer WHERE filename = ?',
                  'DELETE FROM karaoke_best WHERE filename = ?'] as $sql) {
            try { $db->prepare($sql)->execute([$song]); } catch (Throwable $e) { }
        }
        $live = kar_live_lists_dir();
        if (is_dir($live)) {
            foreach (glob($live . '/*/*') ?: [] as $lnk) {
                if (is_link($lnk) && basename((string)readlink($lnk)) === $song) @unlink($lnk);
            }
        }
        $db->prepare('INSERT INTO karaoke_deletes (filename, status, note, done_at)
                      VALUES (?, "Done", ?, datetime("now","localtime"))')
           ->execute([$song, 'moved to ' . basename($dest)]);
        kj(['ok'=>true, 'error'=>'']);
    }

    // ------------------------------------------------------------- downloads
    case 'karaoke_dl_add': {
        $url = trim((string)($_POST['url'] ?? ''));
        if (strlen($url) > 500 || !preg_match('#^https://(www\.|m\.|music\.)?(youtube\.com/(watch\?|shorts/)|youtu\.be/)[^\s]+$#', $url)) {
            kj(['ok'=>false,'error'=>'that does not look like a YouTube link']);
        }
        $dup = $db->prepare("SELECT COUNT(*) FROM karaoke_downloads WHERE url = ? AND status IN ('Queued','Pending','Downloading')");
        $dup->execute([$url]);
        if ((int)$dup->fetchColumn() > 0) kj(['ok'=>false,'error'=>'that link is already in the list']);
        $db->prepare('INSERT INTO karaoke_downloads (url) VALUES (?)')->execute([$url]);
        kar_worker_spawn();   // looks up the title + duplicate warning; downloads nothing yet
        kj(['ok'=>true, 'error'=>'']);
    }

    case 'karaoke_dl_start': {
        // A failed row is retried by the same button — otherwise the only way back after a
        // failure was to paste the link again, which is what the Kitchen Mac showed on
        // 2026-09-11 ("Nothing to download" with two failed songs sitting right there).
        $n = $db->exec("UPDATE karaoke_downloads SET status='Pending', note=NULL, done_at=NULL WHERE status IN ('Queued','Error')");
        kar_worker_spawn();
        kj(['ok'=>true, 'started'=>(int)$n]);
    }

    case 'karaoke_dl_remove': {
        // A Done row is 🆕 New's record of that song, not a list entry to tidy away.
        $st = $db->prepare("DELETE FROM karaoke_downloads WHERE id = ? AND status IN ('Queued','Error')");
        $st->execute([(int)($_POST['id'] ?? 0)]);
        kj(['ok'=>$st->rowCount() > 0]);
    }

    case 'karaoke_dl_reviewed': {
        // "I have checked this one" — it leaves the 🆕 New review bench and stays exactly
        // where it is in the song database. Nothing is deleted, nothing is renamed; only a
        // timestamp is written, so undoing it is one UPDATE if he ever asks.
        if (($_POST['all'] ?? '') === '1') {
            $n = $db->exec("UPDATE karaoke_downloads SET reviewed_at = " . kar_now_sql()
                         . " WHERE status='Done' AND filename IS NOT NULL AND reviewed_at IS NULL");
            kj(['ok'=>true, 'marked'=>(int)$n]);
        }
        $song = trim((string)($_POST['song'] ?? ''));
        if ($song === '') kj(['ok'=>false, 'error'=>'which song?']);
        $st = $db->prepare("UPDATE karaoke_downloads SET reviewed_at = " . kar_now_sql()
                         . " WHERE filename = ? AND reviewed_at IS NULL");
        $st->execute([$song]);
        kj(['ok'=>true, 'marked'=>$st->rowCount()]);
    }

    case 'karaoke_dl_clear': {
        // Clearing the LIST must never erase the HISTORY — Done rows are deliberately spared.
        $n = $db->exec("DELETE FROM karaoke_downloads WHERE status IN ('Queued','Error')");
        kj(['ok'=>true, 'removed'=>(int)$n]);
    }

    // --------------------------------------------------------- YouTube search
    // The host page cannot run yt-dlp any more than the guest page can, so a search
    // is a request the Mac answers — same shape as a play or a download. This is the
    // same machinery the guest page has used since 2026-09-08, brought to the host
    // so the ▶ YouTube round-trip stops being the only way to find a song.
    case 'karaoke_yt_search': {
        $q = trim((string)($_POST['q'] ?? ''));
        if ($q === '' || mb_strlen($q) > 120) kj(['ok'=>false,'error'=>'type the singer or the name of the song']);
        $recent = $db->prepare("SELECT COUNT(*) FROM karaoke_searches
                                WHERE requested_by = 'host' AND requested_at > " . kar_ago(1, 'minutes'));
        $recent->execute();
        if ((int)$recent->fetchColumn() >= 12) kj(['ok'=>false,'error'=>'give it a moment — too many searches at once']);
        // 'only' is the host's "Karaoke & lyrics only" checkbox. It is stored rather than
        // applied here: the Mac is what actually runs the search, and it decides both
        // whether to steer the query at karaoke and whether the page filters the results.
        $only = (string)($_POST['only'] ?? '1') === '0' ? 0 : 1;
        $db->prepare("INSERT INTO karaoke_searches (query, requested_by, want_karaoke) VALUES (?, 'host', ?)")
           ->execute([$q, $only]);
        $sid = (int)$db->lastInsertId();
        kar_worker_spawn();   // nothing polls a queue here — start it now
        kj(['ok'=>true, 'error'=>'', 'sid'=>$sid]);
    }

    case 'karaoke_yt_poll': {
        $st = $db->prepare('SELECT status, results, note FROM karaoke_searches WHERE id = ?');
        $st->execute([(int)($_POST['sid'] ?? 0)]);
        $r = $st->fetch();
        if (!$r) kj(['ok'=>false,'error'=>'that search expired — try again']);
        kj(['ok'=>true, 'error'=>'', 'status'=>$r['status'],
            'results'=>$r['results'] ? json_decode($r['results'], true) : [],
            'note'=>(string)$r['note']]);
    }

    case 'karaoke_qr_window': {
        // 📺 Put the guest QR in the corner of the lyrics screen. Same feature as casAI's,
        // but here the page and the player share one Mac, so it acts directly instead of
        // going through a queue.
        $show = (string)($_POST['show'] ?? '1') !== '0';
        try {
            if ($show) {
                $png = (string)($_POST['png'] ?? '');
                if (strlen($png) > 60000) kj(['ok'=>false, 'error'=>'that picture is too big']);
                kar_qr_show($png);
            } else {
                kar_qr_hide();
            }
        } catch (Throwable $e) {
            kj(['ok'=>false, 'error'=>$e->getMessage()]);
        }
        kj(['ok'=>true, 'error'=>'']);
    }

    case 'karaoke_dl_state': {
        // How long a finished row stays: until the BATCH is done, then two minutes. A fixed
        // timer is wrong here — add three songs and they fetch one at a time, so by the time
        // the third lands a short timer would already have cleared the first two and you
        // could never see that all three arrived. While anything is still in flight the whole
        // batch stays on screen; once nothing is left fetching, the completed rows have done
        // their job and go. Failures stay 7 days regardless: a song that failed has NO file,
        // so it can never appear under 🆕 New, and this is the only place anyone ever learns
        // it did not arrive.
        // "The batch" means precisely this: everything asked for since the oldest song still
        // in flight was asked for. A blanket window would drag last night's downloads back
        // onto the screen the moment a new one starts.
        $batch = $db->query("SELECT MIN(requested_at) FROM karaoke_downloads
                             WHERE status IN ('Queued','Pending','Downloading')")->fetchColumn();
        $doneWindow = (is_string($batch) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $batch))
            ? "datetime('" . $batch . "','-1 minute')"
            : "datetime('now','localtime','-2 minutes')";
        $rows = $db->query("SELECT id, url, title, status, COALESCE(note,'') AS note, filename, requested_by FROM karaoke_downloads
            WHERE status IN ('Queued','Pending','Downloading')
               OR (status='Done'  AND COALESCE(done_at, requested_at) > $doneWindow)
               OR (status='Error' AND COALESCE(done_at, requested_at) > datetime('now','localtime','-7 days')
                   -- a failure that a LATER attempt at the same song got right is not a
                   -- failure any more — leaving it in red beside a green success was read as
                   -- still broken (Kitchen Mac, 2026-09-11)
                   AND NOT EXISTS (SELECT 1 FROM karaoke_downloads d2 WHERE d2.status='Done'
                                   AND d2.id > karaoke_downloads.id
                                   AND (d2.url = karaoke_downloads.url OR d2.title = karaoke_downloads.title)))
            ORDER BY id DESC LIMIT 20")->fetchAll();
        kar_worker_spawn();   // keeps a queue moving even if a worker died mid-fetch
        // The page polls this every few seconds whether or not a panel is open, which
        // makes it the natural heartbeat for keeping the Macs in step. Without it a
        // screen left open all evening never notices a song starred in the other room.
        try { kar_sync($db); } catch (Throwable $e) { }   // throttled inside, once a minute
        kj(['ok'=>true, 'rows'=>$rows]);
    }

    // ------------------------------------------- is there a newer Cantoria? (2026-09-26)
    // Powers the one-click "⬆︎ Update" button that appears on the gold bar only when there is
    // something new. Reads the published VERSION straight from the public repository, and
    // remembers the answer for 10 minutes so a page left open all evening asks GitHub rarely
    // (its unauthenticated limit is 60 an hour per house). Never throws: "can't tell" = no button.
    case 'karaoke_update_check': {
        $local = trim((string)@file_get_contents(__DIR__ . '/VERSION'));
        $cache = kar_data_dir() . '/update_check.json';
        $c = @json_decode((string)@file_get_contents($cache), true);
        if (!is_array($c) || empty($c['at']) || time() - (int)$c['at'] > 600 || !empty($_POST['fresh'])) {
            // "&_=" defeats GitHub's own short cache, which otherwise answers "no update" for up to a
            // minute after a release - the same trap update.sh already guards against (2026-09-30).
            $url = 'https://api.github.com/repos/claudegulino-bit/family-karaoke/contents/app/VERSION?ref=main&_=' . time();
            $raw = (string)@shell_exec('curl -fsS -m 6 -H ' . escapeshellarg('Accept: application/vnd.github.raw') . ' ' . escapeshellarg($url) . ' 2>/dev/null');
            $latest = preg_match('/^\d{4}-\d{2}-\d{2}\.[0-9a-f]{7}$/', trim($raw)) ? trim($raw) : '';
            $c = ['at' => time(), 'latest' => $latest];
            @file_put_contents($cache, json_encode($c));
        }
        $latest = (string)($c['latest'] ?? '');
        // Newer = a different build whose date is not older than ours (the date leads the string).
        $avail = $latest !== '' && $local !== '' && $latest !== $local && strcmp(substr($latest, 0, 10), substr($local, 0, 10)) >= 0;
        kj(['ok' => true, 'local' => $local, 'latest' => $latest, 'available' => $avail]);
    }

    // Kicks the backlog forward a little at a time (the owner, 2026-09-27: "each computer
    // needs to render the songs in advance, otherwise this feature is useless"). Polled
    // periodically from the open page - there is no persistent background process on the
    // standalone edition, unlike casAI's own watcher, so nothing else keeps this moving.
    // kar_cb_kick() already guards against piling up (one worker at a time via its own
    // lock file), so calling this often is harmless.
    case 'karaoke_cb_kick': {
        try { kar_cb_kick(); } catch (Throwable $e) { }
        kj(['ok' => true]);
    }

    // The same progress panel casAI already has (the owner, 2026-09-27: "can I get that on
    // every computer?"). No separate snapshot to keep in step: computed live from the exact
    // same readiness check the backlog job itself uses, every time this is asked - so it can
    // never disagree with what is actually rendered, only report it a little late if a render
    // finished in the last instant.
    case 'karaoke_voice_progress': {
        $crowdv = kar_mc_applause();
        $rows = $db->query('SELECT person, filename FROM karaoke_best')->fetchAll(PDO::FETCH_NUM);
        $by = [];
        foreach ($rows as [$person, $filename]) {
            if ($person === '' || $filename === '') continue;
            if (!isset($by[$person])) $by[$person] = [0, 0];
            $by[$person][1]++;
            if (kar_cb_song_ready($person, $filename, $crowdv)) $by[$person][0]++;
        }
        kj(['ok' => true, 'at' => time(), 'by' => (object)$by]);
    }

    case 'karaoke_voice_progress_detail': {
        $person = trim((string)($_POST['person'] ?? ''));
        if ($person === '') kj(['ok' => false, 'error' => 'no singer given']);
        $crowdv = kar_mc_applause();
        $st = $db->prepare('SELECT filename FROM karaoke_best WHERE person = ? ORDER BY filename');
        $st->execute([$person]);
        $songs = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $f) {
            $songs[] = ['f' => $f, 'ok' => kar_cb_song_ready($person, $f, $crowdv)];
        }
        kj(['ok' => true, 'person' => $person, 'songs' => $songs]);
    }

    // ▶ next to a ready song in the progress panel: play it for real, the same way Next
    // singer would - photo, name, song, applause - WITHOUT touching who's actually up next
    // (karaoke_sing_queue is untouched, matching casAI's own version of this button).
    case 'karaoke_voice_test_play': {
        $person = trim((string)($_POST['person'] ?? ''));
        $file   = trim((string)($_POST['filename'] ?? ''));
        if ($person === '' || $file === '') kj(['ok' => false, 'error' => 'missing singer or song']);
        $st = $db->prepare('SELECT 1 FROM karaoke_best WHERE person = ? AND filename = ? LIMIT 1');
        $st->execute([$person, $file]);
        if (!$st->fetchColumn()) kj(['ok' => false, 'error' => "that song is not on this singer's list"]);
        $pitch = kar_effective_pitch($db, $file, $person);
        [$ok, $note] = kar_play($file, $pitch, $person);
        kj(['ok' => $ok, 'error' => $ok ? '' : $note]);
    }

    // --------------------------------------------------- setup helpers (Guide)
    case 'karaoke_pick_folder': {
        // Two-phase, exactly as the server version: start queues the job, check polls it.
        // A folder chooser waits for a person to walk to the Mac, so it CANNOT run inside
        // the request — it goes to a detached worker and the answer lands on the row.
        $tasks = ['folder' => '__PICKFOLDER__', 'tools' => '__CHECKTOOLS__', 'update' => '__UPDATE__',
                  'photo' => '__PICKPHOTO__'];
        $task = (string)($_POST['task'] ?? 'folder');
        // A task this version does not know is refused, not quietly treated as "open the
        // folder chooser" — which is how an older copy answered a newer button by putting
        // a dialog on the screen that nobody had asked for.
        if (!isset($tasks[$task])) kj(['ok'=>false, 'error'=>'this version does not know how to do that — update it first']);
        $mode = ((string)($_POST['mode'] ?? 'start') === 'check') ? 'check' : 'start';
        $sentinel = $tasks[$task];

        if ($mode === 'start') {
            $who = trim((string)($_POST['name'] ?? ''));
            if ($task === 'photo' && ($who === '' || mb_strlen($who) > 40 || strpbrk($who, '/\\') !== false)) {
                kj(['ok'=>false, 'error'=>'Pick or add a singer first.']);
            }
            $db->prepare("INSERT INTO karaoke_play_queue (filename, player, status) VALUES (?, 'all', 'Pending')")
               ->execute([$sentinel]);
            $id = (int)$db->lastInsertId();
            if ($task === 'photo') {
                // The Mac's own Finder chooser, opened by the worker - it waits for a person.
                $php = PHP_BINARY ?: 'php';
                @exec(escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/karaoke_worker.php') . ' '
                    . escapeshellarg((string)kar_marker_path()) . ' pickphoto ' . (int)$id . ' '
                    . escapeshellarg($who) . ' >/dev/null 2>&1 &');
                kj(['ok'=>true, 'id'=>$id]);
            }
            if ($task === 'tools') {
                // Fast enough to answer inline — no chooser, nothing to wait for.
                // A GREEN/RED LIST, one line per app (the owner, 2026-09-13). The page splits on "|".
                $labels = ['mpv' => 'App 1 — the player', 'yt-dlp' => 'App 2 — the downloader',
                           'ffmpeg' => 'App 3 — the media toolkit'];
                $lines = []; $allOk = true;
                foreach ($labels as $t => $label) {
                    $bin = kar_tool($t);
                    $has = is_file($bin) && trim((string)@shell_exec(escapeshellarg($bin) . ' --version 2>/dev/null | head -1')) !== '';
                    if (!$has) $allOk = false;
                    $lines[] = ($has ? "\u{2705} " : "\u{274c} ") . $label;
                }
                // App 4 is Cantoria itself: this page answered, so it is here.
                $lines[] = "\u{2705} App 4 — Cantoria on this Mac";
                if (!$allOk) $lines[] = "Run the Terminal command in step 2 again, then press \u{2705} Verify installation once more.";
                $note = implode('|', $lines);
                $db->prepare("UPDATE karaoke_play_queue SET status='Played', note=? WHERE id=?")->execute([$note, $id]);
            } else {
                // 'folder' waits for a person at the Mac; 'update' talks to the internet.
                // Neither can happen inside a web request, so both go to the worker.
                $php = PHP_BINARY ?: 'php';
                @exec(escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/karaoke_worker.php') . ' '
                    . escapeshellarg((string)kar_marker_path()) . ' ' . ($task === 'update' ? 'update' : 'pick')
                    . ' ' . (int)$id . ' >/dev/null 2>&1 &');
            }
            kj(['ok'=>true, 'id'=>$id]);
        }

        $st = $db->prepare('SELECT status, note FROM karaoke_play_queue WHERE id = ? AND filename = ?');
        $st->execute([(int)($_POST['id'] ?? 0), $sentinel]);
        $r = $st->fetch();
        kj($r ? ['ok'=>true, 'status'=>$r['status'], 'note'=>(string)$r['note']]
              : ['ok'=>false, 'error'=>'not found']);
    }

    // The Mac picker does not exist in standalone — one Mac, nothing to address. The page
    // hides it, so these are never called; answered honestly rather than left to 404.
    case 'karaoke_mac_add':
    case 'karaoke_mac_remove':
        kj(['ok'=>false, 'error'=>'this karaoke runs on one Mac — there is nothing to choose between']);

    default:
        http_response_code(400);
        kj(['ok'=>false, 'error'=>'unknown action']);
    }
} catch (Throwable $e) {
    kar_log('error', $ft . ': ' . $e->getMessage());
    http_response_code(500);
    kj(['ok'=>false, 'error'=>'something went wrong on this Mac: ' . $e->getMessage()]);
}
