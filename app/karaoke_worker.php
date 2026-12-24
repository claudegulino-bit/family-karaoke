<?php
// karaoke_worker.php — the background half of the standalone edition.
//
// Two jobs, both of which must NOT happen inside a web request:
//   downloads — a YouTube fetch takes minutes, and ▶ Play must stay instant
//   pick      — the folder chooser waits for a person to walk to the Mac
//   announce  — the MC introduction runs for ~25 seconds before the song comes up
//
// Started detached by karaoke_api.php; never reachable over HTTP (it refuses a
// web SAPI outright). One at a time, guarded by a lock file.
//
//   php karaoke_worker.php <marker-path> [pick <queue-id> | announce <base64-json>]

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('cli only'); }

// The marker path is handed in so the worker resolves the SAME install the page did —
// it has no DOCUMENT_ROOT of its own to fall back on.
$marker = $argv[1] ?? '';
if ($marker !== '' && is_file($marker)) $_SERVER['DOCUMENT_ROOT'] = dirname($marker);

require_once __DIR__ . '/karaoke_backend.php';
if (!kar_is_local()) exit("not a standalone install\n");

$db   = kar_db();
$job  = $argv[2] ?? 'downloads';
$lock = kar_data_dir() . '/worker.lock';

// ---------------------------------------------------------------------------
// The folder chooser
// ---------------------------------------------------------------------------
// ---------------------------------------------------------------------------
// The MC — the introduction, run out here so the web request never waits for it
// ---------------------------------------------------------------------------
if ($job === 'announce') {
    // Deliberately outside the worker lock: a YouTube download in progress is no reason
    // for the party to lose its announcements.
    // A short log, because the MC runs unattended in the background: when it goes wrong
    // there is otherwise nothing at all to look at. Timings included — the failure this
    // exists for was a sequencing one, and only the timings showed it.
    $mclog = function (string $m) {
        $d = kar_data_dir();
        @file_put_contents($d . '/mc.log', date('Y-m-d H:i:s') . '  ' . $m . "\n", FILE_APPEND);
    };
    $spec   = json_decode((string)base64_decode((string)($argv[3] ?? '')), true) ?: [];
    $song   = (string)($spec['song'] ?? '');
    $singer = (string)($spec['singer'] ?? '');
    if ($song === '' || $singer === '') exit;
    // Announced and shown as the person, not the list: "Maria — practice" says "Maria" —
    // and by their FULL name when one is set ("Maria Rossi", 2026-09-26).
    if (function_exists('kar_singer_spoken')) $singer = kar_singer_spoken($singer);
    elseif (function_exists('kar_mc_name'))  $singer = kar_mc_name($singer);

    // Nothing below may stop the music. If any step fails, put the volume back and let
    // the song play — a party does not care that the announcer failed.
    try {
        // TWO SHAPES, depending on what applause this Mac has.
        //
        //   a crowd VIDEO — the player is already showing it, cheering, and the song is
        //                   loaded only when the presentation ends
        //   sound, or none — the song is loaded but held PAUSED, first frame on screen
        //
        // Either way the song itself is not heard until the introduction is over. An early
        // version played it quietly underneath as walk-on music, and on a Mac announcing a song
        // for the first time — where building the voice takes seconds — the announcement landed
        // on top of the music. Do not go back to that.
        for ($i = 0; $i < 40; $i++) {
            if (kar_mpv_alive()) break;
            usleep(250000);
        }
        if (!kar_mpv_alive()) throw new RuntimeException('the player never answered');

        // The video kar_play put on screen (a personal intro, a plain intro, or the crowd).
        // Only guess from the applause when an older kar_play did not say.
        if (array_key_exists('crowd', $spec)) {
            $ap    = (string)$spec['crowd'];
            $crowd = ($ap !== '');
            if (!$crowd) $ap = kar_mc_applause();
        } else {
            $ap    = kar_mc_applause();
            $crowd = ($ap !== '' && kar_mc_applause_has_video($ap));
        }
        // A singer's PHOTO on screen is a still picture with no soundtrack, so the applause that
        // rides in the crowd video's audio is gone with it - it must be played on its own,
        // underneath (the owner, 2026-09-29, on a family Mac: "everything is working except that there
        // is no applause" - every singer with a photo walked up in silence).
        $still = $crowd && preg_match('/\.(jpe?g|png|gif|heic|webp)$/i', $ap);

        if (!empty($spec['baked'])) {
            // The PHOTO INTRO already holds the photo, the words, the applause and the voice.
            // Nothing to build or speak: let it play once, then start the song.
            $mclog("$singer / $song — photo intro ON SCREEN: " . basename($ap));
            usleep(1500000);
            for ($i = 0; $i < 240; $i++) {                            // at most ~60 s
                $dur = kar_mpv_get('duration'); $pos = kar_mpv_get('time-pos'); $eof = kar_mpv_get('eof-reached');
                if ($eof === true || (is_numeric($dur) && is_numeric($pos) && (float)$pos >= (float)$dur - 0.15)) break;
                usleep(250000);
            }
            $mclog('photo intro finished — starting the song');
            kar_mpv_send(['set_property', 'loop-file', 'no']);
            kar_mpv_send(['loadfile', kar_songs_dir() . '/' . $song, 'replace']);
            kar_mpv_send(['set_property', 'volume', 100]);
            kar_mpv_send(['set_property', 'pause', false]);
            exit;
        }
        if (!$crowd) kar_mpv_send(['set_property', 'pause', true]);   // certain, not assumed
        [$artist, $title] = kar_title_artist($song);                  // pure text, costs nothing
        $screen = $singer . ' will sing' . "\n" . $title . ($artist !== '' ? "\nfrom " . $artist : '');
        kar_mpv_send(['show-text', $screen, 60000]);

        // The crowd sits under the voice so the words win; it comes up for the walk.
        if ($crowd) kar_mpv_send(['set_property', 'volume', 38]);

        $t0    = microtime(true);
        $wav   = kar_mc_build($singer, $title, $artist);
        $spent = microtime(true) - $t0;
        // '' is a deliberate silence now (the owner, 2026-09-26: only ever the one voice), not
        // necessarily a failure - say so accurately depending on whether this Mac even has the
        // engine at all.
        $voiceNote = $wav !== '' ? 'ready' : (function_exists('kar_cb_dir') && kar_cb_dir() !== ''
            ? 'not ready in time — no announcement this turn' : 'no voice engine on this Mac — no announcement');
        $mclog(sprintf('%s / %s%s — voice %s (%.1fs), applause %s',
            $singer, $title, ($artist !== '' ? ' / ' . $artist : ''),
            $voiceNote, $spent,
            ($ap === '' ? 'NONE FOUND — silent walk-up'
                : ($still ? 'photo on screen, applause as sound: ' . kar_mc_applause()
                : ($crowd ? 'ON SCREEN: ' : 'sound only: ') . $ap))));

        // Time already spent building counts towards the reading pause, so a cached
        // announcement still gets its full beat and a slow one does not wait twice.
        // Intro: Short (2026-12-23) halves the pause before the voice and drops the applause after it; the spoken words stay the same.
        $half = !empty(kar_cfg()['intro_short']) ? 0.5 : 1.0;
        $left = KAR_MC_LEAD_IN * $half - $spent;
        if ($left > 0) usleep((int)($left * 1000000));

        // Sound-only applause needs a separate player, and needs looping — a raw recording is
        // far shorter than the presentation and stops a third of the way through otherwise.
        $play = function (string $file, float $vol): int {
            if ($file === '') return 0;
            $out = [];
            @exec('afplay -v ' . escapeshellarg((string)$vol) . ' ' . escapeshellarg($file)
                . ' >/dev/null 2>&1 & echo $!', $out);
            return (int)($out[0] ?? 0);
        };
        $kill = function (int $pid) { if ($pid > 0) @exec('kill ' . $pid . ' >/dev/null 2>&1'); };
        $sound = !$crowd || $still;                  // applause comes from a separate player
        $loop = ($sound && ($still || $ap !== '')) ? kar_mc_applause_loop() : '';

        $soft = $sound ? $play($loop, 0.30) : 0;
        if ($wav !== '') {
            @exec('afplay ' . escapeshellarg($wav) . ' >/dev/null 2>&1');   // blocks until spoken
        }
        $kill($soft);

        // And now the room lets go, while they stand, cross the floor and take the microphone.
        if ($crowd && $half >= 1) kar_mpv_send(['set_property', 'volume', 100]);
        $loud = ($sound && $half >= 1) ? $play($loop, 1.0) : 0;
        // An intro plays ONCE: the walk-up lasts as long as the intro has left, so the song
        // starts as it ends (never less than 3 s, never more than the usual walk-up).
        $walk = KAR_MC_WALK_UP * $half;
        if (!empty($spec['intro'])) {
            $dur = kar_mpv_get('duration'); $pos = kar_mpv_get('time-pos');
            if (is_numeric($dur) && is_numeric($pos)) $walk = max(3.0, min(KAR_MC_WALK_UP * $half, (float)$dur - (float)$pos));
        }
        if ($half < 1) $walk = 0.3;
        usleep((int)($walk * 1000000));
        $kill($loud);

        $mclog('presentation finished — starting the song');
        kar_mpv_send(['show-text', '', 1]);
        if ($crowd) {
            // Off the crowd and onto the song, which starts at its very first note.
            kar_mpv_send(['set_property', 'loop-file', 'no']);
            kar_mpv_send(['loadfile', kar_songs_dir() . '/' . $song, 'replace']);
            kar_mpv_send(['set_property', 'volume', 100]);
        } else {
            // The picture was off for the whole introduction; it comes back with the song.
            kar_mpv_send(['set_property', 'vid', 'auto']);
            kar_mpv_send(['seek', 0, 'absolute']);
        }
        kar_mpv_send(['set_property', 'pause', false]);
    } catch (Throwable $e) {
        // Whatever went wrong, the song must still play — it is being held paused, so the
        // one thing that must never be skipped is releasing it.
        $mclog('FAILED: ' . $e->getMessage() . ' — starting the song anyway');
        @kar_mpv_send(['show-text', '', 1]);
        // Whatever went wrong, the song must still play. If the crowd is on screen it has to
        // be replaced; if the song is held it has to be released. Do both, blindly.
        @kar_mpv_send(['set_property', 'loop-file', 'no']);
        @kar_mpv_send(['set_property', 'vid', 'auto']);   // never leave a song with no picture
        @kar_mpv_send(['set_property', 'volume', 100]);
        @kar_mpv_send(['loadfile', kar_songs_dir() . '/' . $song, 'replace']);
        @kar_mpv_send(['set_property', 'pause', false]);
    }
    exit;
}

// ---------------------------------------------------------------------------
// A personalized intro — the singer's face on the intro video. Minutes of CPU, so it runs
// here in the background, never in a web request. Not behind the worker lock: a download
// in progress is no reason to hold it up.
// ---------------------------------------------------------------------------
// ---------------------------------------------------------------------------
// The Chatterbox announcer — made in advance for every queued song (2026-09-26)
// ---------------------------------------------------------------------------
if ($job === 'mcvoice') {
    $dir = kar_cb_dir();
    if ($dir === '') exit;
    $lk = @fopen(kar_data_dir() . '/mcvoice.lock', 'c');
    if (!$lk || !flock($lk, LOCK_EX | LOCK_NB)) exit;           // one at a time
    // The voice to clone: the owner's chosen sample B unless the config names another.
    // Every Mac ships klankbeeld (CC BY 4.0, cleared for public/commercial use) as the default
    // voice. A Mac can be pointed at a different reference recording with "announce_voice_ref"
    // in karaoke_standalone.json - this laptop's own dev copy uses its private sample-B this way.
    $ref = trim((string)(kar_cfg()['announce_voice_ref'] ?? ''));
    if ($ref === '' || !is_file($ref)) $ref = $dir . '/assets/ref_klankbeeld_dry.wav';
    // The applause and cheering under a photo intro: the crowd video's own soundtrack.
    $crowdv = kar_mc_applause();
    $tmp   = kar_data_dir() . '/mc/cb/tmp';
    @mkdir($tmp, 0775, true);
    for ($round = 0; $round < 5; $round++) {
        $jobs = []; $seen = [];
        $rows = kar_db()->query("SELECT singer, filename FROM karaoke_sing_queue WHERE status IN ('Singing','Waiting')
                                 ORDER BY (status='Singing') DESC, position ASC, id ASC")->fetchAll();
        // FIRST the singers' short greetings (seconds each), so voice B is ready for everyone
        // almost at once; the full intros follow.
        foreach ($rows as $r) {
            $spoken = function_exists('kar_singer_spoken') ? kar_singer_spoken((string)$r['singer']) : kar_mc_name((string)$r['singer']);
            [$artist, $title] = kar_title_artist((string)$r['filename']);
            $lang = kar_mc_lang($title, $artist);
            $g = kar_cb_greeting_file($spoken, $lang);
            if (isset($seen[$g]) || (is_file($g) && filesize($g) > 0)) continue;
            $seen[$g] = 1;
            $jobs[] = ['mode' => 'voice', 'lang' => $lang, 'template' => KAR_CB_GREETING[$lang] ?? KAR_CB_GREETING['en'],
                       'name' => $spoken, 'name_say' => kar_cb_say_as($spoken, $lang), 'song' => '', 'artist' => '', 'voice' => $ref, 'out' => $g,
                       'who' => "$spoken (greeting, $lang)"];
        }
        foreach ($rows as $r) {
            $who    = (string)$r['singer'];
            $spoken = function_exists('kar_singer_spoken') ? kar_singer_spoken($who) : kar_mc_name($who);
            [$artist, $title] = kar_title_artist((string)$r['filename']);
            // Always the plain voice now (2026-09-27, retiring the baked photo+words+applause+
            // voice video): a photo, if there is one, shows live at play time via kar_play() -
            // it needs no render of its own, so there is nothing to prepare for it here.
            $out = kar_cb_file($spoken, $title, $artist);
            if (isset($seen[$out]) || (is_file($out) && filesize($out) > 0)) continue;
            $seen[$out] = 1;
            $lang = kar_mc_lang($title, $artist);
            $jobs[] = ['mode' => 'voice', 'lang' => $lang,
                     'template' => kar_cb_short() ? KAR_CB_SHORT : kar_mc_phrasing($lang, KAR_CB_PHRASINGS, 'cb_'),
                     'name' => $spoken, 'name_say' => kar_cb_say_as($spoken, $lang), 'song' => $title, 'artist' => $artist, 'voice' => $ref,
                     'out' => $out, 'who' => "$spoken / $title"];
        }
        if (!$jobs) {
            // Nothing live left to prepare. Same priority casAI's own backlog already uses
            // (the owner, 2026-09-27: "each computer needs to render the songs in advance,
            // otherwise this feature is useless") - everyone's own greeting first, a few at
            // a time, then work through each singer's own song list. NEVER while a real
            // song is playing: the rendering is heavy enough on a Mac mini's processor to
            // make the player itself stumble.
            $singing = (int)kar_db()->query("SELECT COUNT(*) FROM karaoke_sing_queue WHERE status='Singing'")->fetchColumn();
            if ($singing > 0) break;
            // THE BACKLOG ONLY RUNS WHEN THE MAC HAS BEEN QUIET (the owner, 2026-10-16, a third Mac, 8 GB: "gets stuck,
            // delays, doesn't respond, then comes back"). Rendering with the voice model fills memory and swaps, and
            // the "not while a song is playing" test above is true for only the moments BETWEEN songs - so a party
            // stalled in every gap. Now: nothing waiting in the queue, and no song started in the last 20 minutes.
            $waitingN = (int)kar_db()->query("SELECT COUNT(*) FROM karaoke_sing_queue WHERE status='Waiting'")->fetchColumn();
            if ($waitingN > 0) break;
            $lastStart = (int)kar_get_setting('singing_since');
            if ($lastStart > 0 && time() - $lastStart < 20 * 60) break;
            // A plain ▶ Play from the song list never touches the queue, so also ask the player itself: a file loaded = someone is listening.
            if (function_exists('kar_mpv_alive') && kar_mpv_alive()) {
                $ia = json_decode((string)kar_mpv_send(['get_property', 'idle-active']), true);
                if (!is_array($ia) || ($ia['data'] ?? false) !== true) break;
            }
            $jobs = kar_cb_everyone_jobs($ref);
            if (!$jobs) $jobs = kar_cb_backlog_jobs($ref, $crowdv);
            if (!$jobs) break;
        }
        $jf = $tmp . '/jobs.json';
        file_put_contents($jf, json_encode($jobs));
        $t0 = microtime(true);
        $log = [];
        // The finished announcement per song: presenter wording, stretched first name, stadium FX.
        $ff = kar_tool('ffmpeg');
        // The renderer's own error output is KEPT now (2026-10-01): it used to go to /dev/null, so a
        // failure could only ever say "FAILED" with no reason - one family Mac failed ~1 in 6 for days
        // and nothing could say why. It goes to a file beside the jobs; when anything fails, its
        // last lines are written into the log with the failure.
        $ef = $tmp . '/stderr.txt';
        @exec('FFMPEG=' . escapeshellarg($ff !== '' ? $ff : 'ffmpeg') . ' ' . escapeshellarg($dir . '/.venv/bin/python') . ' '
            . escapeshellarg($dir . '/cantoria_mc_intro.py') . ' ' . escapeshellarg($jf) . ' 2>' . escapeshellarg($ef), $log, $rc);
        foreach ($log as $line) if (strpos($line, 'heard') === 0 || strpos($line, 'WARNING: the name') === 0) kar_log('mcvoice', $line);
        $failed = 0;
        foreach ($jobs as $j) {
            $ok = is_file($j['out']) && filesize($j['out']) > 0;
            if (!$ok) $failed++;
            kar_log('mcvoice', ($ok ? 'ready: ' : 'FAILED: ') . $j['who']);
        }
        if ($failed) {
            $err = array_values(array_filter(array_map('trim', @file($ef) ?: []), function ($l) {
                return $l !== '' && stripos($l, 'warning') === false && stripos($l, 'it/s]') === false;
            }));
            kar_log('mcvoice', 'why (exit ' . (int)$rc . '): ' . ($err ? implode(' | ', array_slice($err, -4)) : 'the renderer printed no error'));
            @copy($ef, kar_data_dir() . '/mc/cb/last_failure.txt');   // the full text, for a closer look
        }
        kar_log('mcvoice', sprintf('%d announcement(s) in %.0fs', count($jobs), microtime(true) - $t0));
    }
    flock($lk, LOCK_UN);
    exit;
}

if ($job === 'intro') {
    // ONE at a time, oldest first. The lock makes a second worker exit immediately; the one
    // holding it works the queue until it is empty. See kar_intro_kick().
    $lock = fopen(kar_data_dir() . '/intros.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit;
    $upd = $db->prepare("UPDATE karaoke_intros SET status=?, video_path=?, error=?, secs=?, rendered_at=datetime('now','localtime')
                         WHERE name=? AND intro_id=? AND photo_hash=?");
    while (true) {
        $r = $db->query("SELECT i.name, i.intro_id, i.photo_hash FROM karaoke_intros i
                         JOIN karaoke_singers s ON s.name = i.name AND s.photo_hash = i.photo_hash
                         WHERE i.status = 'pending' ORDER BY i.rowid LIMIT 1")->fetch();
        if (!$r) break;
        [$name, $id, $hash] = [$r['name'], $r['intro_id'], $r['photo_hash']];
        $photo = kar_singer_photo($name);
        if ($photo === '') { $upd->execute(['failed', null, 'no photo', null, $name, $id, $hash]); continue; }
        $outDir = kar_data_dir() . '/intros';
        if (!is_dir($outDir)) @mkdir($outDir, 0755, true);
        $out = $outDir . '/' . preg_replace('/[^A-Za-z0-9_-]+/', '_', $name) . '-' . $id . '-' . $hash . '.mp4';
        $t0 = microtime(true);
        [$rc, $msg] = kar_fx_run(['render', $id, $photo, $out], 3600);
        $secs = round(microtime(true) - $t0, 1);
        if ($rc === 0 && is_file($out) && filesize($out) > 0) {
            $upd->execute(['ready', $out, null, $secs, $name, $id, $hash]);
            kar_log('intro', "ready for $name ($id) in {$secs}s");
        } else {
            @unlink($out);
            $upd->execute(['failed', null, mb_substr($msg ?: 'render failed', 0, 300), $secs, $name, $id, $hash]);
            kar_log('intro', "FAILED for $name ($id): " . $msg);
        }
    }
    // Stale rows (a photo that has since been replaced) are dropped, not rendered.
    $db->exec("DELETE FROM karaoke_intros WHERE status='pending' AND NOT EXISTS
               (SELECT 1 FROM karaoke_singers s WHERE s.name = karaoke_intros.name AND s.photo_hash = karaoke_intros.photo_hash)");
    flock($lock, LOCK_UN);
    // Something queued in the instant between the last check and the unlock would otherwise
    // wait for the next save; look once more and hand over.
    if ((int)$db->query("SELECT COUNT(*) FROM karaoke_intros WHERE status='pending'")->fetchColumn() > 0) kar_intro_kick();
    exit;
}

// A singer's photo, chosen in the Mac's OWN Finder window (the owner, 2026-09-28: "I don't see
// any reason why I shouldn't be able to just pull a photo from a file like I do for
// everything else"). The Mac mini NJ's browser would not open a file window at all, so this
// never goes through the browser: osascript shows the real macOS chooser, and the file is
// stored here directly. `activate` first, or the chooser can open behind the browser.
if ($job === 'pickphoto') {
    $id   = (int)($argv[3] ?? 0);
    $name = (string)($argv[4] ?? '');
    $say  = str_replace(['\\', '"'], ['', ''], $name);
    $script = 'try' . "\n"
        . 'activate' . "\n"
        . 'set f to choose file of type {"public.image"} with prompt "Choose a photo for ' . $say . '"' . "\n"
        . 'POSIX path of f' . "\n"
        . 'on error number -128' . "\n"
        . '"__CANCELLED__"' . "\n"
        . 'end try';
    $out = trim((string)@shell_exec('osascript -e ' . escapeshellarg($script) . ' 2>/dev/null'));
    if ($out === '' || $out === '__CANCELLED__') {
        $db->prepare("UPDATE karaoke_play_queue SET status='Skipped', note=? WHERE id=?")
           ->execute(['cancelled — no photo was changed', $id]);
        exit;
    }
    [$okp, $msg] = kar_singer_set_photo($name, $out);
    $db->prepare("UPDATE karaoke_play_queue SET status=?, note=? WHERE id=?")
       ->execute([$okp ? 'Played' : 'Error', $msg, $id]);
    exit;
}

if ($job === 'pick') {
    $id = (int)($argv[3] ?? 0);
    $script = 'try' . "\n"
        . 'set f to choose folder with prompt "Where are your karaoke songs?"' . "\n"
        . 'POSIX path of f' . "\n"
        . 'on error number -128' . "\n"
        . '"__CANCELLED__"' . "\n"
        . 'end try';
    // No timeout: it is waiting for a human, and a person can take minutes.
    $out = trim((string)@shell_exec('osascript -e ' . escapeshellarg($script) . ' 2>/dev/null'));

    if ($out === '' || $out === '__CANCELLED__') {
        // Cancel is a NO, not an error — nothing is changed.
        $db->prepare("UPDATE karaoke_play_queue SET status='Skipped', note=? WHERE id=?")
           ->execute(['cancelled — the songs folder was not changed', $id]);
        exit;
    }
    $picked = rtrim($out, '/');
    if (!is_dir($picked)) {
        $db->prepare("UPDATE karaoke_play_queue SET status='Error', note=? WHERE id=?")
           ->execute(['that folder could not be opened', $id]);
        exit;
    }
    // The sibling folders follow the songs folder — but ONLY if they were the default
    // beside the OLD one. A folder somebody set by hand is theirs, and moving it because
    // the songs moved would quietly relocate their deleted songs behind their back.
    $cfg = kar_cfg();
    $oldParent = dirname(kar_songs_dir());
    $newParent = dirname($picked);
    $patch = ['songs_folder' => $picked];
    foreach (['deleted_folder' => '09-Deleted by casAI', 'live_lists_folder' => '08-Live Playlists'] as $k => $d) {
        $was = (string)($cfg[$k] ?? '');
        if ($was === '' || $was === $oldParent . '/' . $d) $patch[$k] = $newParent . '/' . $d;
    }
    kar_cfg_save($patch);
    $n = count(kar_songs_fresh_in($picked));
    $db->prepare("UPDATE karaoke_play_queue SET status='Played', note=? WHERE id=?")
       ->execute([$n . ' songs found; saved — reload the page to see them', $id]);
    exit;
}

// ---------------------------------------------------------------------------
// Fetching a newer karaoke
// ---------------------------------------------------------------------------
if ($job === 'update') {
    $id  = (int)($argv[3] ?? 0);
    $dir = dirname((string)kar_marker_path());
    $sh  = $dir . '/update.sh';
    if (!is_file($sh)) {
        $db->prepare("UPDATE karaoke_play_queue SET status='Error', note=? WHERE id=?")
           ->execute(['this copy was not installed from the internet, so there is nothing to update from', $id]);
        exit;
    }
    // update.sh replaces the program files — including, possibly, this one. That is safe:
    // PHP has already read what it is running, and the page reloads afterwards.
    $out = (string)@shell_exec('cd ' . escapeshellarg($dir) . ' && /bin/bash ' . escapeshellarg($sh) . ' 2>&1');
    $lines = array_values(array_filter(array_map('trim', explode("\n", $out)), 'strlen'));
    $last  = $lines ? end($lines) : '';
    $ok = $last !== '' && (str_starts_with($last, 'Updated to') || str_starts_with($last, 'Already up to date'));
    $db->prepare("UPDATE karaoke_play_queue SET status=?, note=? WHERE id=?")
       ->execute([$ok ? 'Played' : 'Error',
                  mb_substr($last !== '' ? $last : 'the update did not finish', 0, 400), $id]);
    exit;
}

// ---------------------------------------------------------------------------
// Downloads
// ---------------------------------------------------------------------------
@touch($lock);
register_shutdown_function(static function () use ($lock) { @unlink($lock); });

$ytdlp   = kar_tool('yt-dlp');
$ffprobe = kar_tool('ffprobe');
$cfg     = kar_cfg();
// Some videos need the browser's cookies; it can also raise a keychain prompt, so it
// is off unless the config asks for it.
$cookies = !empty($cfg['browser_cookies']) ? ' --cookies-from-browser ' . escapeshellarg((string)$cfg['browser_cookies']) : '';

const KAR_GUEST_MAX_SECONDS = 720;   // 12 minutes — songs, not concerts

function kar_set(PDO $db, int $id, array $fields): void {
    $sets = []; $vals = [];
    foreach ($fields as $k => $v) { $sets[] = "$k = ?"; $vals[] = $v; }
    $vals[] = $id;
    $db->prepare('UPDATE karaoke_downloads SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
}

// --- 0 · answer searches -----------------------------------------------------
// A guest is standing there with a phone open, so these go before anything else.
$srch = $db->query("SELECT id, query, want_karaoke FROM karaoke_searches WHERE status='Pending' ORDER BY id LIMIT 5")->fetchAll();
foreach ($srch as $q) {
    try {
        $rows = kar_yt_search((string)$q['query'], 30, (int)($q['want_karaoke'] ?? 1) === 1);
        $db->prepare("UPDATE karaoke_searches SET status=?, results=?, done_at=? WHERE id=?")
           ->execute([$rows ? 'Done' : 'Empty', json_encode($rows, JSON_UNESCAPED_UNICODE),
                      date('Y-m-d H:i:s'), (int)$q['id']]);
    } catch (Throwable $e) {
        $db->prepare("UPDATE karaoke_searches SET status='Error', note=?, done_at=? WHERE id=?")
           ->execute([$e->getMessage(), date('Y-m-d H:i:s'), (int)$q['id']]);
    }
}
// Yesterday's searches are of no interest to anybody.
$db->exec("DELETE FROM karaoke_searches WHERE requested_at < datetime('now','localtime','-12 hours')");

// --- 1 · look up titles (and run the duplicate check) ----------------------
// Guest rows land as Pending, so their title has to be read before the download —
// that is where the duration gate happens.
$rows = $db->query("SELECT id, url, requested_by FROM karaoke_downloads
                    WHERE title IS NULL AND status IN ('Queued','Pending') ORDER BY id")->fetchAll();
foreach ($rows as $r) {
    $cmd = escapeshellarg($ytdlp) . ' --no-playlist --skip-download --no-warnings'
         . ' --print "%(title)s" --print "%(duration)s"' . $cookies . ' '
         . escapeshellarg($r['url']) . ' 2>/dev/null';
    $out = array_values(array_filter(array_map('trim', explode("\n", (string)@shell_exec($cmd))), 'strlen'));
    if (!$out) {
        kar_set($db, (int)$r['id'], ['status'=>'Error', 'note'=>'could not read that link', 'done_at'=>date('Y-m-d H:i:s')]);
        continue;
    }
    $title = $out[0];
    $secs  = isset($out[1]) ? (int)$out[1] : 0;
    if ($r['requested_by'] !== null && $secs > KAR_GUEST_MAX_SECONDS) {
        kar_set($db, (int)$r['id'], ['title'=>$title, 'status'=>'Error',
            'note'=>'that video is longer than 12 minutes — songs only, please', 'done_at'=>date('Y-m-d H:i:s')]);
        continue;
    }
    $matches = kar_dedup_matches($title);
    // dup_note is written ONCE and never overwritten — it is what the 🆕 New list shows
    // in its Duplicate column days later, long after the transient note is gone.
    $dup = $matches ? '⚠ you may already have this — compare with: ' . implode(' · ', $matches) : null;
    kar_set($db, (int)$r['id'], ['title'=>$title, 'note'=>$dup, 'dup_note'=>$dup]);
}

// --- 2 · download what has been started ------------------------------------
while ($row = $db->query("SELECT id, url, title, requested_by, auto_sing FROM karaoke_downloads
                          WHERE status='Pending' AND title IS NOT NULL ORDER BY id LIMIT 1")->fetch()) {
    $id = (int)$row['id'];
    kar_set($db, $id, ['status'=>'Downloading', 'note'=>'downloading…']);

    $dir = kar_songs_dir();
    // ⚠ THE CODEC RULE: force H.264. YouTube's "best" is often AV1, which plays as
    // sound with NO PICTURE — the one failure that looks like a broken song file.
    $fmt = 'bv*[vcodec^=avc1][ext=mp4]+ba[ext=m4a]/b[ext=mp4]/b';
    // The person who asked for it goes into the file name, in the house convention
    // (the owner, 2026-09-08) — "(-0)" because a guest's song always starts at the original
    // key. It lands as "Title (0) Josie.mp4", so the end-of-night tidy-up is a tidy-up
    // rather than a rename from scratch.
    $nameTag = '';
    if (!empty($row['requested_by'])) {
        $who = preg_replace('#[/\\\\:*?"<>|%]#u', '', (string)$row['requested_by']);
        $who = trim(preg_replace('/\s+/u', ' ', $who));
        if ($who !== '') $nameTag = ' (-0) ' . mb_substr($who, 0, 24);
    }

    // ffmpeg is what joins the picture to the sound. Without it the merge produces
    // nothing at all — and with --no-warnings it does so almost silently, leaving only
    // two "Title.f299.mp4" part-files behind. Say it plainly before trying, rather than
    // report "the download did not finish" for a thing that was never going to.
    $ffmpeg = kar_tool('ffmpeg');
    if (!is_file($ffmpeg)) {
        kar_set($db, $id, ['status'=>'Error', 'done_at'=>date('Y-m-d H:i:s'),
            'note'=>'ffmpeg is missing on this Mac, so the picture and the sound cannot be joined'
                  . ' into one file. In Terminal:  brew install ffmpeg']);
        kar_log('download', 'row ' . $id . ': ffmpeg missing');
        continue;
    }

    // NOT --no-warnings: a warning is often the only thing that says why nothing arrived,
    // and since 2026-09-11 this output is what the person is shown.
    // --ffmpeg-location: yt-dlp otherwise looks for ffmpeg on PATH, and the worker is
    // started by the web server with a bare one — so on a Mac where ffmpeg is installed
    // in /opt/homebrew/bin, yt-dlp still said "ffmpeg is not installed". Found the hard
    // way on the Kitchen Mac, 2026-09-11.
    $cmd = escapeshellarg($ytdlp) . ' --no-playlist --newline'
         . ' --ffmpeg-location ' . escapeshellarg(dirname($ffmpeg))
         . ' -f ' . escapeshellarg($fmt)
         . ' --merge-output-format mp4'
         . ' -o ' . escapeshellarg($dir . '/%(title)s' . $nameTag . '.%(ext)s')
         . ' --print after_move:filepath --no-simulate'
         . '%COOKIES%' . ' ' . escapeshellarg($row['url']) . ' 2>&1';
    $out = (string)@shell_exec(str_replace('%COOKIES%', $cookies, $cmd));

    // yt-dlp prints the name it MEANT to produce even when the merge fails, so a printed
    // path is not proof of anything — the file has to actually be there.
    $path = $intended = '';
    foreach (array_reverse(array_map('trim', explode("\n", $out))) as $line) {
        if ($line === '' || strpos($line, $dir . '/') !== 0) continue;
        if ($intended === '') $intended = $line;
        if (is_file($line)) { $path = $line; break; }
    }
    /* ⚠ COOKIES ARE OPTIONAL, AND MUST BE. A browser rotates its YouTube cookies as a
     * security measure, and yt-dlp then sends credentials YouTube rejects — so EVERY
     * download dies with "HTTP Error 403: Forbidden" while search and titles, which
     * need no cookies, keep working perfectly. That is what makes it so hard to read:
     * everything looks healthy until a song is actually fetched. It took casAI's whole
     * download path down on 2026-09-20; this edition escaped only because cookies stay
     * off unless "browser_cookies" is set. Retry without them rather than give up —
     * cookies go first because they are what gets an age-restricted video, but they
     * must never be the reason an ordinary song cannot be fetched. */
    if ($path === '' && $cookies !== '') {
        kar_log('download', 'row ' . $id . ': retrying without browser cookies');
        $out = (string)@shell_exec(str_replace('%COOKIES%', '', $cmd));
        foreach (array_reverse(array_map('trim', explode("\n", $out))) as $line) {
            if ($line === '' || strpos($line, $dir . '/') !== 0) continue;
            if ($intended === '') $intended = $line;
            if (is_file($line)) { $path = $line; break; }
        }
        if ($path !== '') kar_log('download', 'row ' . $id
            . ': succeeded without cookies (the browser\'s YouTube cookies look stale)');
    }

    if ($path === '') {
        // Clear the half-finished parts, or they sit in the songs folder for ever.
        if ($intended !== '') {
            foreach (glob(preg_replace('/\.[^.\/]+$/', '', $intended) . '.f*') ?: [] as $frag) @unlink($frag);
        }
        kar_set($db, $id, ['status'=>'Error', 'note'=>kar_dl_reason($out),
                           'done_at'=>date('Y-m-d H:i:s')]);
        kar_log('download', 'row ' . $id . ' failed: ' . kar_dl_reason($out));
        continue;
    }
    $file = basename($path);
    // Says WHERE it went, not just that it worked — the panel sends you to the one place
    // songs are tidied, rather than quietly competing with it (the owner, 2026-09-14).
    $note = 'the song is now in 🆕 Song Trials — rename it, set its key or remove it there';
    // Verify rather than assume — a wrong codec warns instead of quietly delivering a
    // file that will play with no picture.
    if (is_file($ffprobe)) {
        $codec = trim((string)@shell_exec(escapeshellarg($ffprobe)
            . ' -v error -select_streams v:0 -show_entries stream=codec_name -of default=nw=1:nk=1 '
            . escapeshellarg($path) . ' 2>/dev/null'));
        if ($codec !== '' && stripos($codec, 'h264') === false) {
            $note .= ' — ⚠ it came down as ' . $codec . ', which may play with sound but no picture';
        }
    }
    // Name it to the house convention NOW. This is the one genuinely safe moment: the
    // file is on disk and NOTHING points at it yet — no Best-list entry, no pitch
    // override, no queue row — so there is nothing to migrate. Renaming a song the
    // library already points at is the hard job that cost a whole session on 2026-09-18.
    // A guest's " (-0) Josie" tag is lifted out of the name and re-placed by the rule.
    $file = kar_apply_convention($path, '');

    kar_set($db, $id, ['status'=>'Done', 'filename'=>$file, 'note'=>$note, 'done_at'=>date('Y-m-d H:i:s')]);

    // A guest who brought a song becomes a real singer: it joins THEIR list and they
    // join the line — one request, and they are ready to sing it.
    if (!empty($row['requested_by']) && (int)$row['auto_sing'] === 1) {
        $who = (string)$row['requested_by'];
        try {
            $db->prepare('INSERT OR IGNORE INTO karaoke_best (person, filename) VALUES (?,?)')->execute([$who, $file]);
            $pos = (int)$db->query('SELECT COALESCE(MAX(position),0) FROM karaoke_sing_queue')->fetchColumn() + 1;
            $db->prepare("INSERT INTO karaoke_sing_queue (singer, filename, pitch, status, position)
                          VALUES (?,?,0,'Waiting',?)")->execute([$who, $file, $pos]);
            kar_set($db, $id, ['note'=>'brought by ' . $who . ' — on their list and in the line to sing']);
        } catch (Throwable $e) {
            kar_log('error', 'guest after-download: ' . $e->getMessage());
        }
    }
}
