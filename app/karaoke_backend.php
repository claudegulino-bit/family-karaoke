<?php
require_once __DIR__ . '/karaoke_fair.php';   // scheduling fairness, shared with app.php and the guest page

// karaoke_backend.php — the one place that knows WHICH karaoke this is.
//
// Built 2026-09-08 for the standalone edition (the owner, 2026-09-06: "If I give this
// to my brother... they're gonna be seeing my financials. How do I give them this
// without casAI?" — and his own better answer: "can they run that locally on their
// Mac so they don't need databases and clouds?").
//
// The page (karaoke.php) and the guest page are ONE copy each, serving both worlds:
//
//   SERVER MODE  — the owner's setup. MySQL on the VPS, the song list scp'd up as
//                  karaoke_songs.json, and every Mac-directed action queued for
//                  scripts/karaoke_watch.py to pick up over SSH. Handlers live in
//                  app.php and are NOT touched by this file.
//
//   STANDALONE   — one Mac, one house, no server and no casAI. SQLite in a file,
//                  the songs folder scanned live, and mpv driven straight from PHP.
//                  Nothing financial, medical or personal is anywhere near it.
//
// Mode is decided by ONE marker file (karaoke_standalone.json) sitting beside the
// page. The VPS never has that file, so the live system cannot be flipped by
// accident — the check is a file test, not a guess about the environment.
//
// ⚠ app.php keeps its own copy of the server-mode handlers. Two implementations of
// the same rules can drift; converging app.php onto this file is a deliberate,
// separately-verified follow-up, NOT something to slip into the same pass that
// builds standalone.

// ---------------------------------------------------------------------------
// Mode + configuration
// ---------------------------------------------------------------------------

$_kar_cfg = null;      // parsed karaoke_standalone.json, reset by kar_cfg_save()
$_kar_songs = null;    // the last folder scan, reset whenever the folder changes

function kar_marker_path(): ?string {
    // Checked in both places so the same bundle works whether the files are real
    // copies in one folder (a shipped standalone) or symlinks into public/ (how it
    // is developed and tested here — PHP resolves __DIR__ through a symlink to the
    // REAL directory, which would otherwise miss the marker entirely).
    $candidates = [];
    if (!empty($_SERVER['DOCUMENT_ROOT'])) {
        $candidates[] = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/karaoke_standalone.json';
    }
    $candidates[] = __DIR__ . '/karaoke_standalone.json';
    foreach ($candidates as $p) {
        if (is_file($p)) return $p;
    }
    return null;
}

function kar_is_local(): bool {
    static $v = null;
    if ($v === null) $v = kar_marker_path() !== null;
    return $v;
}

// ── PHP AND SQLITE MUST AGREE ON WHAT TIME IT IS ──────────────────────────────────────
// SQLite stamps every row with datetime('now','localtime') — the Mac's own clock — while
// PHP writes done_at with date(), on PHP's timezone. A bare Homebrew PHP has no timezone
// of its own and answers UTC, so the two land HOURS apart and every comparison between
// them is silently wrong: a finished download sat in the panel for four hours instead of
// two minutes (Kitchen Mac, 2026-09-14 — and this laptop's own rows were 4h out too).
//
// ⚠ Do NOT guard this on `!ini_get('date.timezone')`. PHP reports 'UTC' from ini_get even
// when the setting is COMMENTED OUT in php.ini, so such a guard never fires on precisely
// the machines that need it — measured on two Macs, 14 Sep 2026.
//
// Standalone only. The server names its timezone deliberately and its database shares
// that same clock, so there is nothing to reconcile there and nothing to disturb.
if (kar_is_local()) {
    $_kar_tz = @readlink('/etc/localtime');
    if ($_kar_tz && preg_match('#zoneinfo/(.+)$#', $_kar_tz, $_kar_m)
        && in_array($_kar_m[1], timezone_identifiers_list(), true)
        && $_kar_m[1] !== date_default_timezone_get()) {
        date_default_timezone_set($_kar_m[1]);
    }
    unset($_kar_tz, $_kar_m);
}

/**
 * "N units ago", in whichever dialect this install speaks. The standalone edition is
 * SQLite and casAI is MariaDB, and a cutoff written in one is a fatal error in the
 * other — this is the one place that difference is allowed to live.
 * $unit is a bare word: minutes / hours / days.
 */
function kar_ago(int $n, string $unit): string {
    $n = max(0, $n);
    $unit = strtolower(preg_replace('/[^a-z]/i', '', $unit));
    if (!in_array($unit, ['minutes', 'hours', 'days'], true)) $unit = 'hours';
    if (kar_is_local()) return "datetime('now','localtime','-$n $unit')";
    return 'NOW() - INTERVAL ' . $n . ' ' . strtoupper(rtrim($unit, 's'));
}

/**
 * "now", in whichever dialect this edition is talking. Lives here beside kar_ago() so the
 * SQLite/MariaDB difference has exactly ONE home.
 */
function kar_now_sql(): string {
    return kar_is_local() ? "datetime('now','localtime')" : 'NOW()';
}

function kar_cfg(): array {
    global $_kar_cfg;
    if ($_kar_cfg !== null) return $_kar_cfg;
    $cfg = [];
    $m = kar_marker_path();
    if ($m) {
        $j = json_decode((string)file_get_contents($m), true);
        if (is_array($j)) $cfg = $j;
    }
    // The songs folder may also be set the way the watcher already reads it, so a
    // machine that already ran the casAI karaoke keeps working without re-choosing.
    if (empty($cfg['songs_folder'])) {
        $home = getenv('HOME') ?: '';
        $alt = $home . '/casai/karaoke_config.json';
        if ($home && is_file($alt)) {
            $j = json_decode((string)file_get_contents($alt), true);
            if (is_array($j) && !empty($j['songs_folder'])) {
                $cfg['songs_folder'] = $j['songs_folder'];
                foreach (['deleted_folder', 'temp_folder', 'live_lists_folder'] as $k) {
                    if (empty($cfg[$k]) && !empty($j[$k])) $cfg[$k] = $j[$k];
                }
            }
        }
    }
    $_kar_cfg = $cfg;
    return $cfg;
}

function kar_cfg_save(array $patch): bool {
    global $_kar_cfg;
    $m = kar_marker_path();
    if (!$m) return false;
    $cfg = kar_cfg();
    foreach ($patch as $k => $v) $cfg[$k] = $v;
    $ok = @file_put_contents($m, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false;
    // Keep the rest of THIS request honest — a stale cache would report the old folder.
    if ($ok) { $_kar_cfg = $cfg; kar_songs_cache_clear(); }
    return $ok;
}

function kar_songs_dir(): string {
    $c = kar_cfg();
    if (!empty($c['songs_folder'])) return rtrim($c['songs_folder'], '/');
    return (getenv('HOME') ?: '') . '/Music';
}

function kar_sibling_dir(string $key, string $default): string {
    $c = kar_cfg();
    if (!empty($c[$key])) return rtrim($c[$key], '/');
    return dirname(kar_songs_dir()) . '/' . $default;
}

function kar_deleted_dir(): string   { return kar_sibling_dir('deleted_folder', '09-Deleted by casAI'); }
function kar_live_lists_dir(): string { return kar_sibling_dir('live_lists_folder', '08-Live Playlists'); }

function kar_data_dir(): string {
    $c = kar_cfg();
    if (!empty($c['data_folder'])) $d = rtrim($c['data_folder'], '/');
    else {
        $m = kar_marker_path();
        $d = ($m ? dirname($m) : sys_get_temp_dir()) . '/data';
    }
    if (!is_dir($d)) @mkdir($d, 0755, true);
    return $d;
}

// ---------------------------------------------------------------------------
// Database — SQLite locally, the caller's MySQL PDO on the server
// ---------------------------------------------------------------------------

// Same nine tables as the server, same column names and meanings, so every query
// in the page and every handler reads the same shape in both worlds.
const KAR_SCHEMA = [
    "CREATE TABLE IF NOT EXISTS karaoke_pitches (
        filename TEXT PRIMARY KEY,
        pitch    INTEGER NOT NULL,
        updated_at TEXT DEFAULT (datetime('now','localtime')))",
    // Per-singer pitch overrides (the owner, 2026-09-28: "can the pitch be associated with a
    // singer only and not all of them" - different voices, different keys, on the same song).
    // karaoke_pitches above stays the shared default shown on Song Database/Song Trials, where
    // there is no singer to personalize for; this table only matters on a singer's own list.
    "CREATE TABLE IF NOT EXISTS karaoke_pitches_singer (
        person   TEXT NOT NULL,
        filename TEXT NOT NULL,
        pitch    INTEGER NOT NULL,
        updated_at TEXT DEFAULT (datetime('now','localtime')),
        PRIMARY KEY (person, filename))",
    "CREATE TABLE IF NOT EXISTS karaoke_best (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        person   TEXT NOT NULL,
        filename TEXT NOT NULL,
        created_at TEXT DEFAULT (datetime('now','localtime')),
        UNIQUE (person, filename))",
    "CREATE TABLE IF NOT EXISTS karaoke_sing_queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        singer   TEXT NOT NULL,
        filename TEXT NOT NULL,
        pitch    INTEGER NOT NULL DEFAULT 0,
        status   TEXT NOT NULL DEFAULT 'Waiting',
        position INTEGER NOT NULL DEFAULT 0,
        created_at TEXT DEFAULT (datetime('now','localtime')))",
    "CREATE TABLE IF NOT EXISTS karaoke_downloads (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        url          TEXT NOT NULL,
        requested_by TEXT DEFAULT NULL,
        auto_sing    INTEGER NOT NULL DEFAULT 0,
        title        TEXT DEFAULT NULL,
        status       TEXT NOT NULL DEFAULT 'Queued',
        note         TEXT DEFAULT NULL,
        dup_note     TEXT DEFAULT NULL,
        filename     TEXT DEFAULT NULL,
        requested_at TEXT DEFAULT (datetime('now','localtime')),
        done_at      TEXT DEFAULT NULL)",
    "CREATE TABLE IF NOT EXISTS karaoke_play_queue (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        filename   TEXT NOT NULL,
        pitch      INTEGER DEFAULT NULL,
        player     TEXT NOT NULL DEFAULT 'mpv',
        target_mac TEXT DEFAULT NULL,
        status     TEXT NOT NULL DEFAULT 'Pending',
        note       TEXT DEFAULT NULL,
        requested_at TEXT DEFAULT (datetime('now','localtime')),
        played_at  TEXT DEFAULT NULL)",
    "CREATE TABLE IF NOT EXISTS karaoke_renames (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        old_filename TEXT NOT NULL,
        new_filename TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'Pending',
        note   TEXT DEFAULT NULL,
        requested_at TEXT DEFAULT (datetime('now','localtime')),
        done_at TEXT DEFAULT NULL)",
    "CREATE TABLE IF NOT EXISTS karaoke_deletes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        filename TEXT NOT NULL,
        status   TEXT NOT NULL DEFAULT 'Pending',
        note     TEXT DEFAULT NULL,
        requested_at TEXT DEFAULT (datetime('now','localtime')),
        done_at  TEXT DEFAULT NULL)",
    // A guest searching YouTube from their phone. The page cannot run yt-dlp itself
    // (on casAI it is not even the same machine), so the search is a request the Mac
    // answers — exactly like a play or a download. Results are a JSON blob; the row is
    // disposable and swept after a few hours.
    "CREATE TABLE IF NOT EXISTS karaoke_searches (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        query        TEXT NOT NULL,
        requested_by TEXT DEFAULT NULL,
        status       TEXT NOT NULL DEFAULT 'Pending',
        results      TEXT DEFAULT NULL,
        note         TEXT DEFAULT NULL,
        -- 1 = steer the search at karaoke and hide the rest (the normal case); 0 = the
        -- words exactly as typed, everything shown. The host's checkbox, 2026-09-14.
        want_karaoke INTEGER NOT NULL DEFAULT 1,
        requested_at TEXT DEFAULT (datetime('now','localtime')),
        done_at      TEXT DEFAULT NULL)",
    "CREATE TABLE IF NOT EXISTS karaoke_settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)",
    // Removals have to be remembered, not just done. Two Macs merge their lists by
    // taking the union of what each one has — so without a record of "this was taken
    // off, at this moment", every un-starred song would come straight back from the
    // other machine on the next sync.
    "CREATE TABLE IF NOT EXISTS karaoke_removals (
        kind TEXT NOT NULL,          -- 'best' | 'person' | 'pitch'
        k1   TEXT NOT NULL,          -- person, or filename for a pitch
        k2   TEXT NOT NULL DEFAULT '',
        at   TEXT NOT NULL,
        PRIMARY KEY (kind, k1, k2))",
    // A SINGER — the person, not a Best list. The short name is what the menu and the queue
    // show ("Maria"); full_name is what the announcer says ("Maria Rossi"); variant picks
    // the intro video — "male" | "female" | '' — and belongs to the PERSON SINGING, never to
    // who recorded the song (the owner, 2026-09-26). Photos live in data/singers/.
    "CREATE TABLE IF NOT EXISTS karaoke_singers (
        name       TEXT PRIMARY KEY COLLATE NOCASE,
        full_name  TEXT DEFAULT NULL,
        variant    TEXT NOT NULL DEFAULT '',
        photo_hash TEXT DEFAULT NULL,
        photo_updated_at TEXT DEFAULT NULL,
        created_at TEXT DEFAULT (datetime('now','localtime')))",
    // One personalized intro per singer + base video + photo. A new photo or a new variant is
    // simply a new row; old rows and their files are deleted when the photo changes.
    "CREATE TABLE IF NOT EXISTS karaoke_intros (
        name       TEXT NOT NULL COLLATE NOCASE,
        intro_id   TEXT NOT NULL,
        photo_hash TEXT NOT NULL,
        video_path TEXT DEFAULT NULL,
        status     TEXT NOT NULL DEFAULT 'pending',   -- pending | ready | failed
        error      TEXT DEFAULT NULL,
        secs       REAL DEFAULT NULL,
        rendered_at TEXT DEFAULT NULL,
        PRIMARY KEY (name, intro_id, photo_hash))",
    "CREATE TABLE IF NOT EXISTS karaoke_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        at TEXT DEFAULT (datetime('now','localtime')),
        kind TEXT, detail TEXT)",
];

/** Columns added after a version shipped. Applied on every open, failures ignored —
 *  see the note in kar_db(). Append here; never edit a line already released. */
const KAR_ADD_COLUMNS = [
    "ALTER TABLE karaoke_searches ADD COLUMN want_karaoke INTEGER NOT NULL DEFAULT 1",
    // Which duplicate rule wrote a row's dup_note - see kar_new_downloads().
    "ALTER TABLE karaoke_downloads ADD COLUMN dup_rule TEXT DEFAULT NULL",
    // When he marked the song CHECKED and took it off the 🆕 New review list.
    "ALTER TABLE karaoke_downloads ADD COLUMN reviewed_at TEXT DEFAULT NULL",
    // Best-list tiers (the owner, 2026-09-27): a 415-song search on his own singer code was
    // "not reasonable" to pick a song from - ① his favorites, ② ③ progressively wider. Every
    // existing row defaults to 1, same as casAI's matching ALTER TABLE.
    "ALTER TABLE karaoke_best ADD COLUMN tier INTEGER NOT NULL DEFAULT 1",
    // Order within a list (the owner, 2026-10-10: "I would like to decide which is number one, number two... with
    // an arrow up and an arrow down"). A song nobody has placed keeps 999999 so it sits at the BOTTOM, alphabetical among
    // its equals - which is exactly how every existing list already reads until he moves something.
    "ALTER TABLE karaoke_best ADD COLUMN pos INTEGER NOT NULL DEFAULT 999999",
];

function kar_db(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $file = kar_data_dir() . '/karaoke.sqlite';
    $fresh = !is_file($file);
    $pdo = new PDO('sqlite:' . $file, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    // WAL so a long download writing status never blocks the page reading the list.
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('PRAGMA busy_timeout=5000');
    foreach (KAR_SCHEMA as $sql) $pdo->exec($sql);
    // CREATE TABLE IF NOT EXISTS cannot add a column to a database that already exists,
    // so every new column needs a line here too — otherwise a Mac that has been running
    // Cantoria for months breaks on the first query after an update. SQLite throws
    // "duplicate column name" when it is already there, which is the expected case.
    foreach (KAR_ADD_COLUMNS as $sql) { try { $pdo->exec($sql); } catch (Throwable $e) { /* already present */ } }
    if ($fresh) kar_log('setup', 'created ' . $file);
    // A/B/C list sync (2026-12-26): inert unless this computer has data/listsync.json.
    if (is_file(__DIR__ . '/karaoke_listsync_client.php')) { require_once __DIR__ . '/karaoke_listsync_client.php'; kar_listsync_after($pdo); }
    return $pdo;
}

function kar_log(string $kind, string $detail): void {
    try {
        kar_db()->prepare('INSERT INTO karaoke_log (kind, detail) VALUES (?,?)')
                ->execute([$kind, mb_substr($detail, 0, 500)]);
    } catch (Throwable $e) { /* logging must never break a party */ }
}

// ---------------------------------------------------------------------------
// The song catalog
// ---------------------------------------------------------------------------

const KAR_MEDIA_EXT = ['mp4','mp3','m4a','mov','mid','kar','midi','avi','m4v','wav'];

/** Every song file in a folder, sorted — the standalone equivalent of the
 *  karaoke_songs.json the server is fed by karaoke_sync.py. Scanned live, so a
 *  download or a rename shows up on the next page load with nothing to push. */
function kar_songs_fresh_in(string $dir): array {
    $out = [];
    if (is_dir($dir)) {
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '' || $f[0] === '.') continue;
            if (!is_file($dir . '/' . $f)) continue;
            // The applause is allowed to live in the songs folder — that is the one folder
            // every Mac in the family definitely has — but it is not a song and must never
            // appear in the list or be picked by scheduling fairness.
            if (strcasecmp(pathinfo($f, PATHINFO_FILENAME), 'applause') === 0) continue;
            if (in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), KAR_MEDIA_EXT, true)) $out[] = $f;
        }
    }
    // Accent-aware, case-insensitive — the same order the server's sorted list has.
    usort($out, static fn($a, $b) => strcasecmp($a, $b));
    return $out;
}

function kar_songs_fresh(): array { return kar_songs_fresh_in(kar_songs_dir()); }

function kar_songs_cache_clear(): void { global $_kar_songs; $_kar_songs = null; }

/** The catalog, scanned once per request. */
function kar_songs(): array {
    global $_kar_songs;
    if ($_kar_songs === null) $_kar_songs = kar_songs_fresh();
    return $_kar_songs;
}

/** The catalog, whichever way this install learns about its songs — the folder here,
 *  the published karaoke_songs.json on the server. One reader, so the guest page and
 *  the host page can never disagree about which songs exist. */
function kar_catalog(?PDO $db = null): array {
    if (kar_is_local()) return kar_songs();
    $j = @json_decode((string)@file_get_contents('/var/www/your-server/karaoke_songs.json'), true);
    return (is_array($j) && !empty($j['database']) && is_array($j['database'])) ? array_values($j['database']) : [];
}

function kar_catalog_has(?PDO $db, string $song): bool {
    return $song !== '' && in_array($song, kar_catalog($db), true);
}

/** The same name in one fixed form. An accented letter (è, à, é) can be stored two ways that
 *  look identical; Google Drive on one Mac may hand out one form and on another Mac the other
 *  (2026-12-14: 21 songs on the owner's list showed on the minis but would not play). Compare
 *  names through this, never byte for byte. */
function kar_nfc(string $s): string {
    if (!class_exists('Normalizer')) return $s;
    $n = Normalizer::normalize($s, Normalizer::FORM_C);
    return is_string($n) ? $n : $s;
}

/** The library's own spelling of a song name, whichever accent form was asked for; null if
 *  the song is not in this library. */
function kar_real_name(string $song): ?string {
    $lib = kar_songs_fresh();
    if (in_array($song, $lib, true)) return $song;
    $want = kar_nfc($song);
    foreach ($lib as $f) { if (kar_nfc($f) === $want) return $f; }
    return null;
}

function kar_known(string $song): bool {
    return kar_real_name($song) !== null;
}

/** Give every list entry and saved pitch the library's own spelling of its song, so Play and
 *  the A/B/C letters find it. Only the accent FORM changes, never a visible letter. Standalone
 *  only; skipped when the library looks empty (an offline folder must not look like "rename
 *  everything"). Returns how many rows it changed. */
function kar_fix_name_forms(PDO $db): int {
    if (!kar_is_local()) return 0;
    $lib = kar_songs();
    if (count($lib) < 50) return 0;
    $exact = array_flip($lib); $byNfc = [];
    foreach ($lib as $f) $byNfc[kar_nfc($f)] = $f;
    $n = 0;
    foreach ([['karaoke_best', 'person'], ['karaoke_pitches_singer', 'person'], ['karaoke_pitches', null]] as [$t, $k]) {
        try {
            $rows = $db->query("SELECT " . ($k ? "$k, " : "") . "filename FROM $t")->fetchAll(PDO::FETCH_NUM);
        } catch (Throwable $e) { continue; }
        foreach ($rows as $r) {
            $f = (string)end($r);
            if (isset($exact[$f])) continue;
            $real = $byNfc[kar_nfc($f)] ?? null;
            if ($real === null || $real === $f) continue;
            $who = $k ? [$r[0]] : [];
            $w = $k ? "$k = ? AND filename = ?" : "filename = ?";
            $has = $db->prepare("SELECT COUNT(*) FROM $t WHERE $w");
            $has->execute(array_merge($who, [$real]));
            if ((int)$has->fetchColumn() > 0) $db->prepare("DELETE FROM $t WHERE $w")->execute(array_merge($who, [$f]));
            else $db->prepare("UPDATE $t SET filename = ? WHERE $w")->execute(array_merge([$real], $who, [$f]));
            $n++;
        }
    }
    return $n;
}

/** The same guard the server applies before ever touching a name. */
function kar_ok_name(string $n): bool {
    if ($n === '' || strlen($n) > 255) return false;
    if (strpos($n, '/') !== false || strpos($n, "\\") !== false || strpos($n, ':') !== false) return false;
    if ($n[0] === '.') return false;
    if (preg_match('/[\x00-\x1F]/', $n)) return false;
    return true;
}

// ---------------------------------------------------------------------------
// The player — mpv, driven straight from PHP (no queue, no SSH, no watcher)
// ---------------------------------------------------------------------------

const KAR_MPV_SOCK = '/tmp/casai-mpv.sock';

function kar_tool(string $name): string {
    // Apple Silicon and Intel keep Homebrew in different places; hardcoding either
    // means the system installs cleanly on the other and fails on the first Play.
    foreach (["/opt/homebrew/bin/$name", "/usr/local/bin/$name"] as $p) {
        if (is_file($p)) return $p;
    }
    $which = trim((string)@shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null'));
    return $which !== '' ? $which : "/opt/homebrew/bin/$name";
}

/**
 * Turn yt-dlp's own output into a reason a person can act on.
 *
 * Every failed download used to say the same eleven words — "the download did not
 * finish — try a different YouTube version" — while the real reason, which yt-dlp
 * prints every time, was thrown away. That made a failure in another house
 * impossible to diagnose at all. (the owner, 2026-09-11: "I have not been able to
 * download any song.")
 *
 * So: keep yt-dlp's own words, and put a plain-English sentence in front of the few
 * causes that have one. Never guess beyond that — the raw line is always the truth.
 */
function kar_dl_reason(string $out): string {
    $lines = array_values(array_filter(array_map('trim', explode("\n", $out)), 'strlen'));
    if (!$lines) return 'yt-dlp printed nothing at all, so it may not have run. Press "Check it worked" in the Guide.';

    // yt-dlp names the problem on an ERROR line. Keep the LAST one: a retry chain can
    // print several, and the final one is its verdict.
    $err = '';
    foreach ($lines as $l) { if (stripos($l, 'ERROR') === 0) $err = $l; }
    // No ERROR line? Then a WARNING usually holds it. Failing that, the last line — but
    // never a bare file path: yt-dlp prints the name it MEANT to write even when the
    // merge fails, and handing that back as "the reason" explains nothing.
    if ($err === '') { foreach ($lines as $l) { if (stripos($l, 'WARNING') === 0) $err = $l; } }
    if ($err === '') $err = (string)end($lines);
    if ($err !== '' && $err[0] === '/') {
        $err = 'yt-dlp ran but no finished file arrived, and it gave no reason.'
             . ' Usually the picture and sound could not be joined — check ffmpeg with'
             . ' "Check it worked" in the Guide.';
    }
    $err = preg_replace('/^ERROR:\s*/i', '', $err);
    $err = preg_replace('#^\[[^\]]+\]\s*[\w-]{6,}:\s*#', '', $err);   // drop "[youtube] dQw4w9WgXcQ:"

    // Only causes whose wording is unambiguous get a translation.
    $hints = [
        'ffmpeg' => 'ffmpeg is missing on this Mac, so the picture and the sound could not be joined into one file. Install it: brew install ffmpeg',
        'sign in to confirm'      => 'YouTube asked this Mac to prove it is not a robot. Try a different version of the song.',
        'confirm your age'        => 'YouTube wants an age check on that video. Try a different version of the song.',
        'private video'           => 'That video is private.',
        'members-only'            => 'That video is for channel members only.',
        'no space left'           => 'The disk is full.',
        'permission denied'       => 'This Mac was not allowed to write into the songs folder.',
    ];
    $hint = '';
    foreach ($hints as $needle => $text) {
        if (stripos($err, $needle) !== false) { $hint = $text . ' — '; break; }
    }
    return mb_substr($hint . $err, 0, 240);
}

function kar_mpv_send(array $cmd, float $timeout = 2.0) {
    $sock = @stream_socket_client('unix://' . KAR_MPV_SOCK, $errno, $errstr, $timeout);
    if (!$sock) return null;
    stream_set_timeout($sock, (int)$timeout, (int)(($timeout - (int)$timeout) * 1e6));
    fwrite($sock, json_encode(['command' => $cmd]) . "\n");
    $resp = fgets($sock);
    fclose($sock);
    return $resp === false ? null : $resp;
}

function kar_mpv_alive(): bool {
    if (!file_exists(KAR_MPV_SOCK)) return false;
    $r = kar_mpv_send(['get_property', 'pid']);
    return $r !== null && strpos($r, '"success"') !== false;
}

// ─────────────────────────────────────────────────────────────────────────────
// THE SINGING LINE — "tonight" and "the song is over" (the owner, 2026-10-16, a third Mac:
// "the next singer is always one off ... when I stop the song he doesn't go off right away").
// Two causes, both fixed here, in functions so they can be tested without a player:
//  1. Scheduling fairness counted EVERY request still in the table, so Wednesday's songs
//     counted as "tonight's" (the table is only emptied by Clear the queue). Now only
//     requests made in the last 12 hours count — a party, even one past midnight.
//  2. A singer was marked Done only when the song reached its END. Press Stop mid-song and
//     the player parks with nothing loaded (idle-active), the song never "ended", and the
//     singer stayed on top as "singing" — and counted as "who just sang". Now an empty
//     player also ends the turn (after the same 25 s grace for a song to open).
// ─────────────────────────────────────────────────────────────────────────────
/** $mpv lets a test stand in for the player: ['alive'=>bool, 'idle'=>bool|null, 'eof'=>bool|null]. */
function kar_q_auto_finish(PDO $db, ?array $mpv = null): bool {
    try {
        if (!(int)$db->query("SELECT COUNT(*) FROM karaoke_sing_queue WHERE status='Singing'")->fetchColumn()) return false;
        $since = (int)$db->query("SELECT v FROM karaoke_settings WHERE k='singing_since'")->fetchColumn();
        if (!$since || time() < $since + 25) return false;
        if ($mpv === null) {
            $alive = function_exists('kar_mpv_alive') && kar_mpv_alive();
            $idle = $eof = null;
            if ($alive) {
                $i = json_decode((string)kar_mpv_send(['get_property', 'idle-active']), true);
                $idle = is_array($i) ? ($i['data'] ?? null) : null;
                $e = json_decode((string)kar_mpv_send(['get_property', 'eof-reached']), true);
                $eof = is_array($e) ? ($e['data'] ?? null) : null;
            }
        } else { $alive = !empty($mpv['alive']); $idle = $mpv['idle'] ?? null; $eof = $mpv['eof'] ?? null; }
        if ($alive) {
            // Stopped (nothing loaded) = turn over. At the natural end mpv parks on the last frame
            // (eof-reached). Mid-song — even PAUSED — neither is true, and the singer stays.
            if ($idle !== true && $eof !== true) return false;
        }
        $db->exec("UPDATE karaoke_sing_queue SET status='Done' WHERE status='Singing'");
        return true;
    } catch (Throwable $e) { return false; }
}

function kar_lua_path(): string {
    // Shipped beside the page in a standalone bundle; falls back to the casAI
    // scripts folder on a machine that already has the full system.
    $m = kar_marker_path();
    foreach ([($m ? dirname($m) : '') . '/casai_pitch.lua',
              (getenv('HOME') ?: '') . '/casai/scripts/casai_pitch.lua'] as $p) {
        if ($p !== '/casai_pitch.lua' && is_file($p)) return $p;
    }
    return '';
}

/** Play a song NOW. Returns [ok, note]. */
// Words window above the browser? Default YES (2026-09-26); an explicit false in the Mac's
// settings file still wins. One place, so the launch and the reuse path can never disagree.
function kar_words_on_top(): bool {
    $cfg = kar_cfg();
    return array_key_exists('words_on_top', $cfg) ? !empty($cfg['words_on_top']) : true;
}

// ---- WORDS WINDOW MEMORY (2026-10-08) ------------------------------------------------
// the owner, on Mike's mini: "how do I make the window stay where I want, every time?"
// mpv never saves its own window, so while the player is up the page's 1-second poll
// reads the window's frame (CoreGraphics through osascript/JXA — no extra software, no
// permission grant), keeps it in karaoke_standalone.json as "lyrics_window", and the next
// launch turns it back into --geometry. Same fields as the casAI watcher's, so the QR code
// placement above reads it too. Points vs pixels: mpv geometry is pixels and counts Y from
// below the menu bar, so the screen scale and menu-bar height are stored with it.
const KAR_WIN_JXA = "ObjC.import('CoreGraphics');ObjC.import('AppKit');var s=\$.NSScreen.mainScreen,f=s.frame,v=s.visibleFrame;"
    . "var sc=s.backingScaleFactor,mb=f.size.height-(v.origin.y+v.size.height);"
    . "var l=ObjC.deepUnwrap(ObjC.castRefToObject(\$.CGWindowListCopyWindowInfo(\$.kCGWindowListOptionOnScreenOnly,\$.kCGNullWindowID)));"
    . "var best=0,out=null;l.forEach(function(w){if(w.kCGWindowOwnerName!=='mpv')return;var b=w.kCGWindowBounds,a=b.Width*b.Height;"
    . "if(a>best&&b.Width>60&&b.Height>40){best=a;out={x:Math.round(b.X),y:Math.round(b.Y),w:Math.round(b.Width),h:Math.round(b.Height),"
    . "scale:sc,menubar:mb,screen_w:Math.round(f.size.width),screen_h:Math.round(f.size.height)};}});JSON.stringify(out);";

/** The mpv --geometry for the remembered words window, or the original right-side default. */
function kar_lyrics_geometry(): string {
    $d = kar_cfg()['lyrics_window'] ?? null;
    if (is_array($d) && isset($d['x'], $d['y'], $d['w'], $d['h'], $d['scale'], $d['menubar'])) {
        $sc = (float)$d['scale'] ?: 1.0;
        $X = (int)round((float)$d['x'] * $sc); $Y = (int)round(((float)$d['y'] - (float)$d['menubar']) * $sc);
        $W = (int)round((float)$d['w'] * $sc); $H = (int)round((float)$d['h'] * $sc);
        if ($W > 100 && $H > 60) return '--geometry=' . $W . 'x' . $H . '+' . max($X, 0) . '+' . max($Y, 0);
    }
    return '--geometry=55%x70%-0+60';
}

/** Called from the page's poll while a song plays. Saves the words window's frame when it changes. */
function kar_window_remember(): void {
    if (kar_marker_path() === null || PHP_OS_FAMILY !== 'Darwin') return;
    $stamp = sys_get_temp_dir() . '/kar_win_checked';
    if (is_file($stamp) && time() - (int)@filemtime($stamp) < 3) return;      // at most every 3 seconds
    @touch($stamp);
    $out = @shell_exec('/usr/bin/osascript -l JavaScript -e ' . escapeshellarg(KAR_WIN_JXA) . ' 2>/dev/null');
    $d = json_decode(trim((string)$out), true);
    if (!is_array($d) || !isset($d['x'], $d['w'])) return;
    if ($d['w'] >= $d['screen_w'] && $d['h'] >= $d['screen_h'] - 1) return;     // full screen (F) is a mode, not a size
    if ($d['w'] < 480 || $d['h'] < 320) return;                                  // a minimising window shrinks toward the Dock
    $min = (string)kar_mpv_send(['get_property', 'window-minimized']);
    if (strpos($min, '"data":true') !== false) return;
    $old = kar_cfg()['lyrics_window'] ?? null;
    if (is_array($old) && ($old['x'] ?? null) === $d['x'] && ($old['y'] ?? null) === $d['y'] && ($old['w'] ?? null) === $d['w'] && ($old['h'] ?? null) === $d['h']) return;
    kar_cfg_save(['lyrics_window' => $d]);
}

function kar_play(string $song, int $pitch, string $singer = ''): array {
    $path = kar_songs_dir() . '/' . $song;
    if (!is_file($path)) return [false, 'file not found in the songs folder'];
    $scale = round(2 ** ($pitch / 12.0), 6);
    // A named singer means an introduction. Two shapes, depending on what we have:
    //   with a crowd VIDEO — the applause plays on screen and the song is loaded at the end
    //   without one       — the song is loaded PAUSED and released when the voice is done
    // Either way nothing of the song is heard until the presentation is over.
    $mc    = ($singer !== '' && kar_mc_on());
    $crowd = $mc ? kar_mc_applause() : '';
    if ($crowd !== '' && !kar_mc_applause_has_video($crowd)) $crowd = '';
    // The singer's own intro (their face on the singer), or the plain intro for their
    // Man/Woman choice, takes the crowd video's place. Never waits: only a READY file counts.
    $isIntro = false; $baked = false;
    // LIVE ASSEMBLY, never baked (ported from casAI's own design, 2026-09-27: the owner, testing
    // a singer with a photo already on file - "we don't have to wait for rendering to show the
    // picture of the person, which is already there... the photo should be there, and then if
    // it's not rendered, I guess we don't get the voice"). Retires the old "bake photo+words+applause+voice into one video"
    // approach entirely - that meant a singer's OWN photo, which needs no rendering at all,
    // never showed until a render finished, sometimes minutes later. The photo now takes the
    // crowd video's place exactly as the crowd video always did (same loop-file treatment,
    // same everything below); the words overlay live and the voice plays separately - both
    // already worked this way for the plain crowd-video case, in karaoke_worker.php's
    // 'announce' job, completely unchanged by this. If the voice is not ready, that job's
    // existing silent-fallback already handles it: the photo and the words still show, there
    // is simply no announcement that turn.
    $photo = $mc ? kar_singer_photo($singer) : '';
    if ($mc && $photo !== '') {
        $crowd = $photo;
    } elseif ($mc) {
        $own = kar_intro_for_play($singer);
        if ($own !== '' && is_file($own)) { $crowd = $own; $isIntro = true; }
    }
    // PLAYED ONCE (the owner, 2026-09-26: "the video... plays twice. It's been doing this all
    // along"). The loop was right for the six-second crowd clip; an 18-second intro under a
    // ~22-second presentation restarted for its last seconds. An intro is not looped — the
    // worker starts the song as it ends — and keep-open holds its last frame if the voice runs on.
    $loopIt = ($crowd !== '' && !$isIntro);
    if ($crowd !== '') $path = $crowd;          // the player opens on the crowd, not the song
    if (kar_mpv_alive()) {
        // Pause BEFORE loading: mpv keeps the property across a loadfile, so the new song
        // arrives already held. Setting it after would let a moment of audio escape.
        kar_mpv_send(['set_property', 'pause', $mc && $crowd === '']);
        // AND THE PICTURE (the owner, 2026-09-13: "the announcement is still overlapping with
        // the video"). Paused held the sound back but left the song's first frame on screen
        // behind the announcement, so the video appeared to start and then start again. With
        // the video track off the introduction happens on a black screen; the worker turns it
        // back on at the end. Set BEFORE loadfile - mpv keeps it across the load, so there is
        // not even a flash. Always reasserted, so a previous announcement cannot leave it off.
        // force-window FIRST: with no video track mpv makes no window at all, so the
        // announcement would have nowhere to appear (the owner, 2026-09-13).
        kar_mpv_send(['set_property', 'force-window', 'yes']);
        kar_mpv_send(['set_property', 'vid', ($mc && $crowd === '') ? 'no' : 'auto']);
        kar_mpv_send(['set_property', 'loop-file', $loopIt ? 'inf' : 'no']);
        // A still photo has no natural end for mpv to reach, unlike the crowd video - without
        // this it can behave as a zero-length clip and jump straight past the announcement.
        kar_mpv_send(['set_property', 'image-display-duration', 'inf']);
        kar_mpv_send(['set_property', 'volume', 100]);
        // Re-assert the words window's on-top setting on EVERY song, not only at launch.
        // A running player keeps whatever it started with, so an instance that was already
        // open when the switch was turned on would stay behind the browser for the rest of
        // the night. Sent both ways, so unticking takes effect on the next song too.
        kar_mpv_send(['set_property', 'ontop', kar_words_on_top()]);
        kar_mpv_send(['loadfile', $path, 'replace']);
        // ⚠ AFTER A SONG HAS ENDED the player (keep-open=always) sits paused at its last frame, and
        // that pause sticks to the next file: the first click loaded the song but left it held at
        // 0:00, and a SECOND click was needed to start it (the owner, Kitchen Mac, 2026-10-10 — reproduced
        // with a throwaway mpv: after the click, pause=true, time-pos=0). Setting pause=false before
        // the load is not enough, so release it again AFTER the load — except when this play is
        // meant to be held for an announcement.
        if (!($mc && $crowd === '')) kar_mpv_send(['set_property', 'pause', false]);
        // Speed persists across loads — every song starts at normal tempo.
        kar_mpv_send(['set_property', 'speed', 1.0]);
        // Through the lua script so the on-screen UP/DOWN counter stays in step.
        kar_mpv_send(['script-message', 'casai-set-pitch', (string)$pitch]);
        if ($mc) {
            // Same reassertion as every other property above, and for the same reason: a
            // player kept alive across songs (--idle=yes) keeps whatever OSD position it
            // started with. Missing here meant the lower-third fix below only applied to a
            // freshly-spawned mpv - found 2026-09-27 on Mike's mini, where mpv had been open
            // since before the fix was installed, so the words kept appearing centered on
            // the singer's face until this branch reasserted it too.
            kar_mpv_send(['set_property', 'osd-align-x', 'center']);
            kar_mpv_send(['set_property', 'osd-align-y', 'bottom']);
            kar_mpv_send(['set_property', 'osd-margin-y', 70]);
            kar_mc_spawn($song, $singer, $pitch, $crowd, $isIntro, $baked);
        }
        else     { kar_mpv_send(['show-text', sprintf('casAI player · pitch %+d · UP/DOWN arrows change it', $pitch), 5000]); }
        return [true, sprintf('pitch %+d applied%s', $pitch, $mc ? ', announcing ' . $singer : '')];
    }
    @unlink(KAR_MPV_SOCK);
    $lua = kar_lua_path();
    $args = [
        kar_tool('mpv'),
        '--input-ipc-server=' . KAR_MPV_SOCK,
        // ⚠ The @rb LABEL is mandatory — without it af-command "set-pitch" fails
        // with "error running command" and the song plays at the original key
        // while the screen cheerfully reports the pitch it was asked for.
        '--af=@rb:rubberband=pitch-scale=' . $scale,
    ];
    if ($lua !== '') {
        $args[] = '--script=' . $lua;
        $args[] = '--script-opts=casai-pitch=' . $pitch;
    }
    // NOT fullscreen: the screen is shared — words on one side, the song list on the
    // other. F toggles fullscreen when the whole screen is wanted.
    $args[] = kar_lyrics_geometry();
    // ⚠ THE PLAYER STAYS OPEN BETWEEN SONGS, and that is the point of these two options.
    // Left to itself mpv quits when a song ends and the next one opens a brand-new window
    // wherever the geometry says — so any arrangement of words-here, song-list-there is
    // undone every single song. Idle + keep-open means ONE window: put it where you want
    // it once, and every later song loads into that same window, same place, same size.
    // It also fixes the words opening behind the browser, without forcing them on top of
    // it — a background service cannot raise a window, but it does not need to if the
    // window never went away.
    $args[] = '--idle=yes';
    $args[] = '--keep-open=always';
    // Same reason as the set_property twin above: a still photo has no natural end for mpv
    // to reach on its own.
    $args[] = '--image-display-duration=inf';
    // ON by default since 2026-09-26 (the owner, on Mike's mini: the words "opened up at the
    // bottom, so I couldn't see it — make sure the text opens always on top above the Cantoria
    // page"). It used to be off to allow side-by-side windows; a party needs the words visible.
    // "words_on_top": false in karaoke_standalone.json still turns it off for a Mac that wants that.
    if (kar_words_on_top()) $args[] = '--ontop';
    $args[] = '--osd-font-size=48';
    if ($mc) {
        if ($crowd !== '') {
            if ($loopIt) $args[] = '--loop-file=inf';     // the crowd keeps going; an intro plays once
        } else {
            $args[] = '--pause';                          // held until the presentation is done
            $args[] = '--vid=no';                         // and no picture until then either
            $args[] = '--force-window=yes';               // but keep a black window for the words
        }
        // Lower-third, not centered on the singer's face — matches the same fix already made
        // on casAI's own player. Found only tonight (2026-09-27) that this OTHER copy of the
        // same setting, in the shared/published code every other Mac actually runs, never got
        // it: casAI's text position lives in karaoke_watch.py, which is casAI-only and never
        // published, so a fresh install elsewhere (Mike's mini) still centered the words
        // right over the photo until this was found and fixed here too.
        $args[] = '--osd-align-x=center';
        $args[] = '--osd-align-y=bottom';
        $args[] = '--osd-margin-y=70';
        $args[] = '--osd-duration=60000';
    }
    $args[] = $path;
    $cmd = implode(' ', array_map('escapeshellarg', $args)) . ' >/dev/null 2>&1 & echo $!';
    @exec($cmd);
    for ($i = 0; $i < 20; $i++) {
        if (kar_mpv_alive()) break;
        usleep(250000);
    }
    if ($mc) { kar_mc_spawn($song, $singer, $pitch, $crowd, $isIntro, $baked); }
    else     { kar_mpv_send(['show-text', sprintf('casAI player · pitch %+d · UP/DOWN arrows change it · F fullscreen · Q closes', $pitch), 6000]); }
    return [true, sprintf('pitch %+d applied%s', $pitch, $mc ? ', announcing ' . $singer : '')];
}

// ─────────────────────────────────────────────────────────────────────────────
// THE MC — the introduction that plays before a singer's song
//
// the owner's design, settled by ear on 10 September 2026:
//   the song is loaded but HELD PAUSED, its first frame on screen
//   the screen names the singer and the song
//   the voice, ABOVE everything — "And now… <singer> will sing… <title>, from <artist>"
//   applause with the screen still up, long enough to stand, cross the floor, take the
//     microphone, turn round and say thank you
//   only then does the song start, from the very beginning, with nothing over it
//
// Nothing here may stop the music. Every step is best-effort: if the voice cannot be
// built, or mpv does not answer, the song plays anyway without an introduction. A party
// does not care that the announcer failed.
// ─────────────────────────────────────────────────────────────────────────────

const KAR_MC_LEAD_IN  = 3.0;   // seconds of screen before the voice, to read it
const KAR_MC_WALK_UP  = 14.0;  // applause + screen, while the singer reaches the mic

// ⚠ THE SONG IS HELD PAUSED FOR THE WHOLE INTRODUCTION (the owner, 10 Sep 2026:
// "the song has to start after the presentation is complete"). An earlier version played it
// quietly underneath as walk-on music, and on a Mac hearing a song for the first time — where
// building the voice takes a few seconds — that came out as the announcement landing on top of
// the music. Paused, the overlap is not merely quiet, it is impossible.

/** The name to SAY. A person can keep more than one Best list - "Claude" for songs sung
 *  well, "Claude — practice" for ones still being learned - and the list name doubles as the
 *  singer name. Announce the part before the separator so the MC does not say "Claude —
 *  practice will sing". A dash inside a name (Jean-Paul) is untouched: the separator must
 *  have spaces around it, or be a bracket. */
function kar_mc_name(string $singer): string {
    foreach ([' — ', ' – ', ' - ', ' ('] as $sep) {
        $i = mb_strpos($singer, $sep);
        if ($i !== false) return trim(mb_substr($singer, 0, $i));
    }
    return $singer;
}

/** Is the MC switched on? Off by "announce": false in karaoke_standalone.json. */
function kar_mc_on(): bool {
    $c = kar_cfg();
    return !array_key_exists('announce', $c) || !empty($c['announce']);
}

/** Which voice speaks. Evan (Enhanced) unless the config names another.
 *
 * ⚠ Voice CLASS is what matters, not the name. Of the 185 voices macOS ships, almost all
 * are "compact" and sound like a robot — nine Italian ones were rejected one after another
 * before this was understood. Evan is Enhanced. If he is missing on this Mac, download him:
 * System Settings ▸ Accessibility ▸ Spoken Content ▸ System voice ▸ ⓘ. */
function kar_mc_voice(): string {
    $c = kar_cfg();
    $want = trim((string)($c['announce_voice'] ?? ''));
    $have = (string)@shell_exec('say -v "?" 2>/dev/null');
    if ($want !== '' && strpos($have, $want) !== false) return $want;
    if (strpos($have, 'Evan (Enhanced)') !== false) return 'Evan (Enhanced)';
    return '';   // whatever the Mac's own default voice is — worse, but it still speaks
}

/** Split a karaoke filename into the artist and the title a person would say aloud.
 *
 * Measured against the owner's real 2,058-song library: artist AND title both correct on 97%.
 * Everything stripped here describes the FILE, never the song — pitch markers like (-3),
 * the singer code codes, the karaoke singers' own names, [C]/[D] key tags, USA1/2/3 numbering, and words
 * such as Video, Lyrics, Testo, Cori, Karaoke. */
function kar_title_artist(string $file): array {
    $junk = 'lyrics?|letras?|testo|testi|karaokes?|official|video|audio|hd|hq|4k|instrumental|base|'
          . 'cover|remaster(?:ed)?|cori|con\s+cori|senza\s+voce|con\s+voce|full|version|'
          . 'originale?|live|remix|edit|clip|spanish|italian|english|usa\d*|ita\d*|esp\d*';
    $s = preg_replace('/\.[A-Za-z0-9]{2,4}$/', '', $file);
    // THE NAMING CONVENTION: "Artist - Title (Karaoke|Lyrics|Original) Singers (pitch)" - everything
    // after the type marker is singer codes and pitch, never words to say. Without this the
    // announcer said "Io per Lei Mike" wherever the singer list was not to hand (2026-09-26).
    // Everything after the type marker is singer codes and pitch, never words to say - and the
    // marker itself sometimes carries a stray digit ("Karaoke1", "Karaoke2"), which the plain
    // word missed entirely, leaving a singer code in the spoken title (the owner, 2026-09-26,
    // "Volare Mike" - found on "Tulpen uit Amsterdam (Karaoke1) Jan").
    $s = preg_replace('/\((?:karaoke|lyrics?|original)\d*\).*$/iu', ' ', $s);
    // THE PARTY/DANCE FILES have their own taxonomy and are never renamed to the standard
    // (hard rule) - but a "- Dance ..." segment is always singer codes and a dance style,
    // never words to say, with or without a type marker at all.
    $s = preg_replace('/\s*-\s*Dance\b.*$/iu', '', $s);
    $s = preg_replace('/\(\s*[+-]?\d{1,2}\s*\)/', ' ', $s);          // (0) (-3) pitch
    $s = preg_replace('/\bCSG\d*\b/i', ' ', $s);
    foreach (array_unique(array_merge(kar_singer_names(), kar_family_singer_codes())) as $p) {
        $s = preg_replace('/\b' . preg_quote($p, '/') . '\b/iu', ' ', $s);
    }
    $s = preg_replace('/[\(\[\{][^()\[\]{}]*(?:' . $junk . ')[^()\[\]{}]*[\)\]\}]/iu', ' ', $s);
    for ($i = 0; $i < 4; $i++) {
        $s = preg_replace('/\s*[-–—]\s*(?:' . $junk . ')(?:\s+(?:' . $junk . '))*\s*$/iu', '', $s);
    }
    $s = preg_replace('/\[[^\]]{0,3}\]/', ' ', $s);                  // [C] [D] [+1] key tags
    $s = preg_replace('/^\s*party\s*[-–—]\s*/i', '', $s);            // compilation prefix
    // trim() works on raw BYTES, not characters - and a dash's UTF-8 bytes can overlap with an
    // accented letter's own bytes, corrupting whatever character sat at the very edge of the
    // string ("PAPÀ" came back mangled and empty, 2026-09-26). preg_replace with /u is
    // Unicode-safe and never eats into a real character.
    $s = preg_replace('/\s{2,}/', ' ', $s);
    $s = preg_replace('/^[\s\-–—_@]+|[\s\-–—_@]+$/u', '', $s);

    $parts = preg_split('/\s+[-–—]\s*|\s*[-–—]\s+/u', $s, 2) ?: [$s];
    $artist = (count($parts) === 2 && trim($parts[1]) !== '') ? $parts[0] : '';
    $title  = (count($parts) === 2 && trim($parts[1]) !== '') ? $parts[1] : $s;

    $tidy = function (string $v) use ($junk): string {
        $v = preg_replace('/^[\s@#]+/', '', $v);
        $v = preg_replace('/\s*\b(?:feat\.?|ft\.?|featuring)\b.*$/iu', '', $v);
        $v = preg_replace('/[\(\[\{].*?[\)\]\}]/u', ' ', $v);
        for ($i = 0; $i < 5; $i++) {
            $v = preg_replace('/\s+(?:' . $junk . ')\s*$/iu', '', $v);
        }
        // Unicode-safe, same reason as the trim() above this function.
        return preg_replace('/^[\s\-–—_.,&]+|[\s\-–—_.,&]+$/u', '', preg_replace('/\s{2,}/', ' ', $v));
    };
    $artist = $tidy($artist);
    $title  = preg_replace('/\s+\d$/', '', $tidy($title));           // trailing copy number
    if ($title === '') { $artist = ''; $title = $tidy($s); }
    return [$artist, $title];
}

/** Every singer name Cantoria knows, so they can be stripped out of a filename. */
/** Singer codes used anywhere in the family's shared song library, across every Mac - not just
 *  this one's own roster (kar_singer_names() only knows that). A filename's singer codes are
 *  data written by whichever Mac downloaded the song, so any of these can appear on any Mac's
 *  copy. Best-effort and not exhaustive; add one the moment it's found leaking into a spoken
 *  title (the owner, 2026-09-26: "Volare Mike... we've got to clean that up"). Checked in ADDITION
 *  to kar_singer_names(), never instead of it.
 *
 *  ⚠ The names live in the database (karaoke_settings.family_singer_codes), NOT in this file -
 *  same reason as rollout_chain above: this file is published to a public repository, so no
 *  family member's name may sit in the source. A Mac with nothing set just gets [], which is
 *  correct for a Mac outside the family - it only ever had its own kar_singer_names() anyway. */
function kar_family_singer_codes(): array {
    static $codes = null;
    if ($codes !== null) return $codes;
    $codes = [];
    $db = kar_shared_db();
    if (!$db) return $codes;
    try {
        $raw = (string)$db->query("SELECT v FROM karaoke_settings WHERE k='family_singer_codes'")->fetchColumn();
        $j = json_decode($raw, true);
        if (is_array($j)) $codes = $j;
    } catch (Throwable $e) { /* not set, or a brand-new install */ }
    return $codes;
}

/** The RIGHT database for whichever edition is running - the standalone edition's own SQLite
 *  (kar_db()) for a Mac, or casAI's real MariaDB when running on the server. Found and fixed
 *  2026-09-26: kar_singer_names() and kar_family_singer_codes() were both silently reading the
 *  wrong (empty) database on casAI, always returning [] there and making every leak-check that
 *  relied on them pass vacuously - it had nothing to check against, not a clean bill of health. */
function kar_shared_db(): ?PDO {
    static $pdo = 'unset';
    if ($pdo !== 'unset') return $pdo;
    if (kar_is_local()) { $pdo = kar_db(); return $pdo; }
    $pdo = null;
    $cfgFile = __DIR__ . '/../config/database.php';
    if (is_file($cfgFile)) {
        try {
            $config = (require $cfgFile);
            $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', $config['host'], $config['database'], $config['charset'] ?? 'utf8mb4');
            $pdo = new PDO($dsn, $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } catch (Throwable $e) { $pdo = null; }
    }
    return $pdo;
}

function kar_singer_names(): array {
    static $names = null;
    if ($names !== null) return $names;
    $names = [];
    $db = kar_shared_db();
    if (!$db) return $names;
    try {
        foreach ($db->query('SELECT DISTINCT person FROM karaoke_best') as $r) {
            $n = trim((string)$r['person']);
            if ($n !== '' && mb_strlen($n) >= 3) $names[] = $n;
        }
    } catch (Throwable $e) { /* a brand-new install has no lists yet */ }
    return $names;
}

/** One spoken line, as a wav. Cached: a line is spoken once in the life of the system. */
function kar_mc_clip(string $text, string $voice, int $rate): string {
    $dir = kar_data_dir() . '/mc';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $out = $dir . '/' . substr(sha1($voice . '|' . $rate . '|' . $text), 0, 16) . '.aiff';
    if (is_file($out) && filesize($out) > 0) return $out;
    $cmd = 'say';
    if ($voice !== '') $cmd .= ' -v ' . escapeshellarg($voice);
    $cmd .= ' -r ' . (int)$rate . ' -o ' . escapeshellarg($out) . ' ' . escapeshellarg($text) . ' 2>/dev/null';
    @exec($cmd);
    return (is_file($out) && filesize($out) > 0) ? $out : '';
}

/** The whole announcement as one wav: three lines, real silence between them, loud.
 *
 * Kept as three separate clips joined by silence rather than one sentence — that is what
 * makes the pause a dial instead of a guess, and it survives changing the voice. */
// ── THE THREE ANNOUNCERS (the owner, 2026-09-14) ──────────────────────────────────────
// A song is announced WHOLE in its own language, by that language's voice. Six phrasings
// each (four until 2026-09-26; the owner: "never say the same thing twice"), the SAME SIX MOODS in
// every language - formal welcome · and-now · your turn · applause · welcome-to-the-stage · get-ready - so the rotation varies the wording without changing the character
// of the MC. Each line is three parts because the audio is three clips joined by real
// silence; that rhythm was settled by ear on 10 Sep and is untouched here.
//
// ⚠ THIS IS THE SECOND IMPLEMENTATION. casAI's watcher announces through
// ~/Karaoke/sounds/announce.py; this is the standalone edition's own. They must be changed
// TOGETHER or the two will drift - the phrasings and the language test below are a
// deliberate mirror of that file.
const KAR_MC_PHRASINGS = [
  'en' => [['Ladies and gentlemen',       '{singer} will sing',                   '{title}, by {artist}!'],
           ['And now',                    '{singer} will sing our next song',     '{title}, by {artist}!'],
           ['Next up',                    '{singer} is about to sing',            '{title}, by {artist}!'],
           ["Let's hear it for {singer}", 'who is going to sing',                 '{title}, by {artist}!'],
           ['Please welcome to the stage', '{singer}, singing', '{title}, by {artist}!'],
           ['Get ready, everybody', 'here comes {singer}', 'with {title}, by {artist}!']],
  'it' => [['Signore e signori',           '{singer} canterà',                     '{title}, di {artist}!'],
           ['E adesso',                    '{singer} canterà la prossima canzone', '{title}, di {artist}!'],
           ['Tocca a {singer}',            'che canta',                            '{title}, di {artist}!'],
           ['Un applauso per {singer}',    'che si appresta a cantare',            '{title}, di {artist}!'],
           ['Diamo il benvenuto a {singer}', 'che ci canterà', '{title}, di {artist}!'],
           ['Preparatevi tutti', 'ecco {singer}', 'con {title}, di {artist}!']],
  'es' => [['Señoras y señores',           '{singer} cantará',                     '{title}, de {artist}!'],
           ['Y ahora',                     '{singer} cantará la próxima canción',  '{title}, de {artist}!'],
           ['Le toca a {singer}',          'que canta',                            '{title}, de {artist}!'],
           ['Un aplauso para {singer}',    'que está a punto de cantar',           '{title}, de {artist}!'],
           ['Demos la bienvenida a {singer}', 'que nos cantará', '{title}, de {artist}!'],
           ['Prepárense todos', 'aquí viene {singer}', 'con {title}, de {artist}!']],
];

/** Which language is this song? Read from the title, where the answer honestly is. The
 *  decisive signal is shape, not vocabulary: Italian and Spanish words almost always end in
 *  a vowel (~90%), English ones rarely (~35%). Undecided answers English. */
function kar_mc_lang(string $title, string $artist = ''): string {
    $noise = ' party video lyrics lyric testo testi karaoke official audio hd hq live remastered versione version base musicale sanremo vincitore folk dance napoletano napoletana canzoni alta qualita qualità academy italia cover instrumental full album new nuovo mix spanish english csg csg0 csg1 the of ';
    $it = ' il lo la gli le un uno una di del della dei delle che non se per con mi ti ci vi ne è ma come quando dove tutto tutti questo quella quello sono sei siamo amore cuore notte vita tempo sempre più mai perché me te noi voi loro nel nella sul sulla da dal dalla alla ai al così anche solo senza dopo prima ancora niente nulla uomo donna mondo giorno sera cielo mare sole luna casa cosa canta canzone ';
    $es = ' el los las de que no si por para tu su es está están pero como cuando donde todo todos nada nadie quien corazón amor noche vida siempre nunca sin más muy bien ser estar hacer tener querer mujer hombre mundo día sol mar luna casa cosa yo ella nosotros ustedes canción ';
    $en = ' the a an of to in on for with and or but you your my me is are am was were be been do dont cant wont love heart night day time life world man woman girl boy baby never always all some this that what when where how why go going get got make take say said know now here there out up down over again away home come like just only from ';
    $t = mb_strtolower($title . ' ' . $artist);
    $t = preg_replace('/\.[a-z0-9]{2,4}$/u', '', $t);
    $t = preg_replace('/\(.*?\)|\[.*?\]/u', ' ', $t);
    $t = preg_replace("/[^a-zàèéìòùáíóúüñ'\s-]/u", ' ', $t);
    $w = [];
    foreach (preg_split('/\s+/u', trim($t)) as $x) {
        $x = trim($x, "-'");
        if (mb_strlen($x) > 1 && mb_strpos($noise, ' ' . $x . ' ') === false) $w[] = $x;
    }
    $n = count($w);
    if ($n < 2) return 'en';
    $acc = 0; $cit = 0; $ces = 0; $cen = 0; $vend = 0;
    foreach ($w as $x) {
        if (preg_match('/[àèéìòùáíóúñ]/u', $x)) $acc++;
        if (mb_strpos($it, ' ' . $x . ' ') !== false) $cit++;
        if (mb_strpos($es, ' ' . $x . ' ') !== false) $ces++;
        if (mb_strpos($en, ' ' . $x . ' ') !== false) $cen++;
        if (mb_strpos('aeiou', mb_substr($x, -1)) !== false) $vend++;
    }
    $romance = 3.0 * $acc + 1.5 * ($cit + $ces) - 1.5 * $cen + (($vend / $n) - 0.55) * 8.0;
    if ($romance <= 1.0) return 'en';
    // Spanish or Italian? Grave accents (è ò ì ù) are Italian only; Spanish uses acute and ñ.
    // Spanish ends words on consonants far more often, and the attached pronouns pair up:
    // bésame/abrázame against baciami/abbracciami.
    $txt = implode(' ', $w);
    $sp = $ces * 2 + preg_match_all('/ñ/u', $txt) * 4 + preg_match_all('/[áíóú]/u', $txt) * 2;
    $il = $cit * 2 + preg_match_all('/[èòìù]/u', $txt) * 4;
    foreach ($w as $x) {
        if (preg_match('/(ción|dad|ame|arme|arte|mos|cho|cha)$/u', $x)) $sp += 2;
        if (mb_strlen($x) > 3 && mb_strpos('snrlzd', mb_substr($x, -1)) !== false) $sp += 1;
        if (mb_strpos($x, 'gli') !== false || mb_strpos($x, 'gn') !== false) $il += 3;
        if (preg_match('/(zione|mento|ami|armi|arti|iamo|etto|ino)$/u', $x)) $il += 2;
    }
    return $sp > $il ? 'es' : 'it';
}

// THE PRESENTER'S WORDINGS for the Chatterbox announcer (spec 2026-09-26): one line each,
// with a build-up. "..." is a pause; [NAME] is spoken plain and its first-name vowel stretched;
// [SONG] and [ARTIST] are never stretched. With no artist, "di/de/by [ARTIST]" is dropped.
// Six per language, same shuffled-bag rule as the Mac voice's set above.
// EVERY WORDING NOW NAMES THE ARTIST (the owner, 2026-09-27, after noticing it never did for an
// English song: "was that a decision you made or was that oversight" - honestly, oversight; the
// original six English lines never had a slot for it at all, unlike the classic Mac voice above,
// which always said "by [artist]"). "by/di/de [ARTIST]" is dropped cleanly with no artist known -
// same mechanism already proven on the one Italian line that had it from the start.
const KAR_CB_PHRASINGS = [
  'en' => ["Ladies and gentlemen... please welcome... [NAME]! Singing... [SONG]... by [ARTIST]!",
           "And now... coming to the stage... it's [NAME]! Here's... [SONG]... by [ARTIST]!",
           "Get those hands ready, everybody... [NAME] is going to sing... [SONG]... by [ARTIST]!",
           "Up next... a big round of applause for... [NAME]! With... [SONG]... by [ARTIST]!",
           "Alright, everybody... it's time for... [NAME]! Performing... [SONG]... by [ARTIST]!",
           "Make some noise... for... [NAME]! And the song is... [SONG]... by [ARTIST]!"],
  'it' => ["Signore e signori... un grande applauso per... [NAME]! Con... [SONG]... di [ARTIST]!",
           "E adesso... sul palco... ecco a voi... [NAME]! Canta... [SONG]... di [ARTIST]!",
           "Preparate le mani... [NAME] sta per cantare... [SONG]... di [ARTIST]!",
           "Un applauso per... [NAME]... che si appresta a cantare... [SONG]... di [ARTIST]!",
           "Forza, tutti insieme... è il momento di... [NAME]! Con... [SONG]... di [ARTIST]!",
           "Fate rumore... per... [NAME]! E la canzone è... [SONG]... di [ARTIST]!"],
  'es' => ["Señoras y señores... [NAME] cantará... [SONG]... de [ARTIST]!",
           "Y ahora... [NAME] cantará la próxima canción... [SONG]... de [ARTIST]!",
           "Le toca a... [NAME]... que canta... [SONG]... de [ARTIST]!",
           "Un aplauso para... [NAME]... que está a punto de cantar... [SONG]... de [ARTIST]!",
           "Demos la bienvenida a... [NAME]... que nos cantará... [SONG]... de [ARTIST]!",
           "Prepárense todos... aquí viene... [NAME]! Con... [SONG]... de [ARTIST]!"],
];

/** Intro: Short (the owner and Sean, 2026-12-23): only the singer's name and the song title are said. */
const KAR_CB_SHORT = '[NAME]... [SONG]!';
function kar_cb_short(): bool { return !empty(kar_cfg()['intro_short']); }

/** The words on a photo intro, under the name: "Maria Rossi will sing" / the song. */
const KAR_CB_WILL = ['en' => 'will sing', 'it' => 'canterà', 'es' => 'cantará'];

/** A shuffled bag, not a cycle: never the same phrasing twice running, and all six are
 *  used before any repeats. $set/$bagKey let the Chatterbox wordings keep their own bag. */
function kar_mc_phrasing(string $lang, ?array $sets = null, string $bagKey = '') {
    $sets = $sets ?? KAR_MC_PHRASINGS;
    $set  = $sets[$lang] ?? $sets['en'];
    $lang = $bagKey . $lang;
    $f   = kar_data_dir() . '/mc/phrasing_bag.json';
    $bag = is_file($f) ? (json_decode((string)@file_get_contents($f), true) ?: []) : [];
    $left = $bag[$lang] ?? [];
    if (!$left) {
        $left = range(0, count($set) - 1);
        shuffle($left);
        $last = $bag[$lang . '_last'] ?? null;
        if ($last !== null && count($left) > 1 && $left[0] === $last) { $left[] = array_shift($left); }
    }
    $i = (int)array_shift($left);
    $bag[$lang] = array_values($left);
    $bag[$lang . '_last'] = $i;
    @mkdir(dirname($f), 0775, true);
    @file_put_contents($f, json_encode($bag));
    return $set[$i];
}

/** The best announcer voice for a language THAT IS ACTUALLY INSTALLED on this Mac.
 *
 * ⚠ WHY THIS EXISTS. The Enhanced voices are a separate download in System Settings, so on a
 * Mac that has never been set up for Cantoria they are simply absent. Naming one anyway made
 * `say` fail, kar_mc_clip return '', kar_mc_build return '' — and the announcement went SILENT
 * with nothing on screen to say why, only "FAILED TO BUILD" in data/mc.log. That is the worst
 * shape of bug for a brand-new install: everything looks fine and one feature is quietly dead.
 *
 * So: take what the owner configured if it is installed, else the best installed voice for that
 * language, else ANY voice in that language, else '' — which makes kar_mc_clip drop the -v flag
 * and use the Mac's own default. Worse, but it still speaks. Never silent. */
function kar_mc_voice_for(string $lang): string {
    static $have = null;
    if ($have === null) $have = (string)@shell_exec('say -v "?" 2>/dev/null');
    $c = kar_cfg();

    // 1) what the owner asked for, if this Mac actually has it
    $want = trim((string)($c['announce_voice_' . $lang] ?? ''));
    if ($want !== '' && strpos($have, $want) !== false) return $want;

    // 2) the nicest voice we know of for that language, if installed
    $pref = [
        'en' => ['Ava (Premium)', 'Evan (Enhanced)', 'Samantha (Enhanced)', 'Samantha', 'Alex'],
        'it' => ['Alice (Enhanced)', 'Alice', 'Federica (Enhanced)', 'Luca (Enhanced)'],
        'es' => ['Mónica (Enhanced)', 'Mónica', 'Diego (Enhanced)', 'Diego', 'Paulina'],
    ];
    foreach (($pref[$lang] ?? []) as $v) {
        if (strpos($have, $v) !== false) return $v;
    }

    // 3) any installed voice at all in that language — `say -v "?"` lists "Name   xx_YY   # sample"
    $code = ['en' => 'en_', 'it' => 'it_', 'es' => 'es_'][$lang] ?? 'en_';
    foreach (explode("\n", $have) as $line) {
        if (preg_match('/^(.+?)\s{2,}' . $code . '/', $line, $m)) return trim($m[1]);
    }

    // 4) the Mac's own default. Not ideal, but it speaks.
    return '';
}

function kar_mc_build(string $singer, string $title, string $artist): string {
    // ONLY ONE VOICE, EVER, ONCE A MAC HAS IT (the owner, 2026-09-26: "get rid of all the other
    // voices... only keep the voice that we want to use... so there will be no misunderstanding
    // going forward" - and confirmed this applies to every Mac, not only casAI's laptop, since
    // the voice engine is now part of every install and every software update). Once
    // kar_cb_dir() is set on this Mac, the classic `say`-based voice below is NEVER used again -
    // not as a fallback, not for anything. If our own voice has nothing ready, the caller gets
    // silence for the walk-up rather than a different voice standing in for it. The classic
    // voice remains this function's ONLY voice on a Mac that has not yet received the engine.
    if (kar_cb_dir() !== '') {
        $ready = kar_cb_file($singer, $title, $artist);
        if (is_file($ready) && filesize($ready) > 0) return $ready;
        kar_cb_kick();
        $greet = kar_cb_greeting_file($singer, kar_mc_lang($title, $artist));
        if (is_file($greet) && filesize($greet) > 0) return $greet;
        return '';
    }
    $c      = kar_cfg();
    $pause  = (float)($c['announce_pause'] ?? 0.9);
    // The song picks its own announcer: language from the title, then that language's voice
    // and one of its six phrasings.
    $lang   = kar_mc_lang($title, $artist);
    $voice  = kar_mc_voice_for($lang);
    [$p1, $p2, $p3] = kar_mc_phrasing($lang);
    if ($artist === '') $p3 = '{title}!';
    $fill = function (string $x) use ($singer, $title, $artist): string {
        return str_replace(['{singer}', '{title}', '{artist}'], [$singer, $title, $artist], $x);
    };
    $lead = $fill($p1); $mid = $fill($p2); $tail = $fill($p3);
    $a = kar_mc_clip($lead, $voice, 178);
    $b = kar_mc_clip($mid !== '' ? $mid : ' ', $voice, 178);
    $d = kar_mc_clip($tail, $voice, 115);
    if ($a === '' || $b === '' || $d === '') return '';

    $dir = kar_data_dir() . '/mc';
    $out = $dir . '/' . substr(sha1($voice . '|' . $lead . '|' . $mid . '|' . $tail . '|' . $pause), 0, 16) . '.wav';
    if (is_file($out) && filesize($out) > 0) return $out;
    return kar_mc_assemble($a, $b, $d, $out, $pause);
}

/** Three clips -> one loud announcement wav with real silence between the lines. */
function kar_mc_assemble(string $a, string $b, string $d, string $out, float $pause): string {
    $ff = kar_tool('ffmpeg');
    if ($ff === '') return '';
    // Loud and plain. loudnorm ERRORS above I=-5 rather than clamping, so normalise to its
    // ceiling and drive that into a limiter — louder than loudnorm alone can go, still clean.
    $filter = '[0:a]volume=3.2[s1];[1:a]volume=3.3[s2];[2:a]atempo=0.94,volume=3.8[s3];'
            . 'aevalsrc=0:d=' . $pause . ':s=24000[p1];aevalsrc=0:d=' . $pause . ':s=24000[p2];'
            . '[s1][p1][s2][p2][s3]concat=n=5:v=0:a=1,'
            . 'acompressor=threshold=0.06:ratio=6:attack=3:release=100,'
            . 'loudnorm=I=-5:TP=-0.5,volume=1.7,alimiter=limit=0.98:level=disabled';
    $cmd = escapeshellarg($ff) . ' -y -v error'
         . ' -i ' . escapeshellarg($a) . ' -i ' . escapeshellarg($b) . ' -i ' . escapeshellarg($d)
         . ' -filter_complex ' . escapeshellarg($filter)
         . ' -ar 44100 -ac 2 ' . escapeshellarg($out) . ' 2>/dev/null';
    @exec($cmd);
    return (is_file($out) && filesize($out) > 0) ? $out : '';
}

/** The applause that carries the walk to the microphone.
 *
 * ⚠ NO APPLAUSE RECORDING SHIPS WITH CANTORIA, and that is deliberate. The one used in the
 * original house came from YouTube under an uploader's "no copyright" label — a claim, not a
 * licence. Fine inside one family; not something to publish in a public repository.
 *
 * So it is looked for instead, in three places, in this order:
 *   1. whatever "applause" names in karaoke_standalone.json
 *   2. sounds/applause.wav next to the app
 *   3. NEXT TO THE SONGS — "@ Cantoria/sounds/applause.wav" beside the songs folder
 *
 * Three is the useful one. A family that shares its songs through Drive shares this too: put
 * the file there once and every Mac in the house has it, with nothing to copy and nothing
 * published. With no file at all the walk-up simply runs in silence. */
function kar_mc_applause(): string {
    $c     = kar_cfg();
    $songs = kar_songs_dir();
    $near  = $songs !== '' ? dirname($songs) . '/@ Cantoria/sounds/' : '';
    // A VIDEO is preferred over a sound file: a cheering crowd on screen while the singer
    // walks up beats a frozen frame of the song, and it plays through the player itself
    // rather than a separate afplay — one less thing to go wrong on someone else's Mac.
    $tries = [trim((string)($c['applause'] ?? ''))];
    foreach (['mp4', 'mov', 'm4v', 'wav', 'mp3', 'm4a'] as $ext) {
        $tries[] = __DIR__ . '/sounds/applause.' . $ext;
        // Shipped with the bundle, flat beside the page — update.sh copies files with a plain
        // `cp`, so a subdirectory would never arrive. This is the CC0 recording every install
        // gets out of the box, so a fresh Mac is never silent during the walk to the mic.
        $tries[] = __DIR__ . '/applause.' . $ext;
        if ($near  !== '') $tries[] = $near . 'applause.' . $ext;
        if ($songs !== '') $tries[] = $songs . '/applause.' . $ext;
    }
    foreach ($tries as $p) {
        if ($p !== '' && is_file($p)) return $p;
    }
    return '';
}

/** Does the applause we found have a picture, or is it only sound? */
function kar_mc_applause_has_video(string $file = ''): bool {
    $f = $file !== '' ? $file : kar_mc_applause();
    if ($f === '') return false;
    return in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), ['mp4', 'mov', 'm4v'], true);
}

/** The applause, looped long enough to actually cover the presentation.
 *
 * The recording itself is about six seconds. The walk to the microphone alone is fourteen, and
 * the announcement is on top of that — so played once it stopped a third of the way in and left
 * the room in silence, which is exactly how it sounded. This loops it out to a comfortable
 * length once, caches it, and fades the last second so the end is never a cliff. */
function kar_mc_applause_loop(float $seconds = 45.0): string {
    $src = kar_mc_applause();
    if ($src === '') return '';
    $ff = kar_tool('ffmpeg');
    if ($ff === '') return $src;                     // no ffmpeg: better six seconds than none
    $dir = kar_data_dir() . '/mc';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $out = $dir . '/applause_' . (int)$seconds . 's_' . substr(sha1($src . filemtime($src)), 0, 10) . '.wav';
    if (is_file($out) && filesize($out) > 0) return $out;
    $cmd = escapeshellarg($ff) . ' -y -v error -stream_loop -1 -i ' . escapeshellarg($src)
         . ' -t ' . (int)$seconds
         . ' -af ' . escapeshellarg('afade=t=out:st=' . ((int)$seconds - 1) . ':d=1')
         . ' -ar 44100 -ac 2 ' . escapeshellarg($out) . ' 2>/dev/null';
    @exec($cmd);
    return (is_file($out) && filesize($out) > 0) ? $out : $src;
}

/** Start the introduction in the background so the web request returns at once. */
function kar_mc_spawn(string $song, string $singer, int $pitch, string $crowd = '', bool $intro = false, bool $baked = false): void {
    $worker = __DIR__ . '/karaoke_worker.php';
    if (!is_file($worker)) return;
    $php = PHP_BINARY ?: 'php';
    // 'crowd' = the video kar_play actually put on screen, so the worker never has to guess.
    $arg = base64_encode(json_encode(['song' => $song, 'singer' => $singer, 'pitch' => $pitch, 'crowd' => $crowd, 'intro' => $intro, 'baked' => $baked]));
    // Deliberately NOT behind the worker lock: a download running is no reason for the
    // party to lose its announcements.
    @exec(escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' '
        . escapeshellarg(kar_marker_path() ?: '') . ' announce ' . escapeshellarg($arg)
        . ' >/dev/null 2>&1 &');
}

// ─────────────────────────────────────────────────────────────────────────────
// THE CHATTERBOX ANNOUNCER VOICE (the owner, 2026-09-26: "I want to see the announcer voice, the
// new one... implement that one")
//
// Chatterbox (open source, MIT, runs on this Mac) speaks in a voice cloned from the owner's chosen
// sample ("announcer-sample-B-toned-down.wav"). It is far too slow to speak on the spot — about
// 50 s to load, then seconds per line — so each announcement is MADE IN ADVANCE: when a song joins
// the queue, karaoke_worker.php 'mcvoice' (one at a time, behind data/mcvoice.lock) speaks the
// three lines for every queued song that has none yet. kar_mc_build uses the ready file; if it is
// not ready the Mac's own voice announces as before. The show never waits.
//
// Switched on per Mac by "announce_chatterbox": "/path/to/cantoria_announcer" in
// karaoke_standalone.json. That folder (venv + model cache, several GB) is NOT in the public
// bundle. Remove the key and every announcement is the Mac's voice again.
// ─────────────────────────────────────────────────────────────────────────────
function kar_cb_dir(): string {
    $d = rtrim(trim((string)(kar_cfg()['announce_chatterbox'] ?? '')), '/');
    return ($d !== '' && is_file($d . '/cantoria_mc_intro.py') && is_file($d . '/.venv/bin/python')) ? $d : '';
}

/** Where the ready announcement for this singer + song lives. Keyed by the SPOKEN name, so
 *  changing someone's full name makes a new announcement rather than reusing the old one. */
function kar_cb_file(string $spoken, string $title, string $artist): string {
    // "v2" = the presenter treatment (stretched name, stadium FX); v1 files were the plain voice.
    $say = kar_cb_say_as($spoken, kar_mc_lang($title, $artist));
    return kar_data_dir() . '/mc/cb/' . substr(sha1((kar_cb_short() ? 'short1|' : 'v5|') . $spoken . '|' . $say . '|' . $title . '|' . $artist), 0, 16) . '.wav';
}

/** The singer's short greeting in voice B, per language — the fallback when a song's own
 *  announcement is still being made. Made by the worker first, before the full intros. */
const KAR_CB_GREETING = ['en' => 'Ladies and gentlemen... please welcome... [NAME]!',
                         'it' => 'Signore e signori... un grande applauso per... [NAME]!',
                         'es' => 'Señoras y señores... un aplauso para... [NAME]!'];
function kar_cb_greeting_file(string $spoken, string $lang): string {
    return kar_data_dir() . '/mc/cb/' . substr(sha1('greet3|' . $lang . '|' . $spoken . '|' . kar_cb_say_as($spoken, $lang)), 0, 16) . '.wav';
}

/** How the VOICE should say a name, per language — the screen still shows the real name.
 *  From "announce_pronounce" in karaoke_standalone.json (kept on the Mac, never in the public
 *  code), e.g. {"Maria Rossi": {"it": "Marìa, Rossi"}}. Found by listening with Whisper: the Italian
 *  voice said "Cloud" for Claude until it was given "Clod" (2026-09-26). */
function kar_cb_say_as(string $spoken, string $lang): string {
    $map = kar_cfg()['announce_pronounce'] ?? [];
    $e = is_array($map) ? ($map[$spoken] ?? null) : null;
    if (is_string($e) && $e !== '') return $e;
    if (is_array($e) && !empty($e[$lang])) return (string)$e[$lang];
    return $spoken;
}

function kar_cb_kick(): void {
    if (kar_cb_dir() === '') return;
    @exec(escapeshellarg(PHP_BINARY ?: 'php') . ' ' . escapeshellarg(__DIR__ . '/karaoke_worker.php') . ' '
        . escapeshellarg(kar_marker_path() ?: '') . ' mcvoice >/dev/null 2>&1 &');
}

/** VOICE B FOR EVERYONE, AHEAD OF TIME (the owner, 2026-09-27, extending the design already
 *  built for casAI to every Mac: "each computer needs to render the songs in advance,
 *  otherwise this feature is useless"): the moment a name goes on a list, its greeting is
 *  made in all three languages - a few at a time, so a newly queued song is never kept
 *  waiting behind this. Returns [] once everyone already has theirs, so the caller knows to
 *  move on to the backlog.
 *  Batch raised 2 -> 6 the same day, on a library of 7 singers / 362 songs: each render pays
 *  a fixed ~75s model-load cost before it even starts on the actual line, so a small batch
 *  spends most of its time paying that cost over and over. Confirmed acceptable on a Mac
 *  "dedicated to this, nothing else running" - the real cost is a newly-queued song's own
 *  announcement waiting for the CURRENT batch to finish rather than jumping the queue
 *  instantly; worth revisiting if that's ever felt live at a party. */
function kar_cb_everyone_jobs(string $ref, int $batch = 6): array {
    $db = kar_db();
    $names = [];
    foreach ($db->query('SELECT DISTINCT person FROM karaoke_best') as $r) {
        if (trim((string)$r['person']) !== '') $names[(string)$r['person']] = 1;
    }
    foreach ($db->query('SELECT name FROM karaoke_singers') as $r) {
        if (trim((string)$r['name']) !== '') $names[(string)$r['name']] = 1;
    }
    $jobs = [];
    foreach (array_keys($names) as $nm) {
        $spoken = kar_singer_spoken($nm);
        foreach (['en', 'it', 'es'] as $lang) {
            $g = kar_cb_greeting_file($spoken, $lang);
            if (is_file($g) && filesize($g) > 0) continue;
            $jobs[] = ['mode' => 'voice', 'lang' => $lang, 'template' => KAR_CB_GREETING[$lang],
                       'name' => $spoken, 'name_say' => kar_cb_say_as($spoken, $lang), 'song' => '', 'artist' => '',
                       'voice' => $ref, 'out' => $g, 'who' => "$spoken (greeting, $lang)"];
            if (count($jobs) >= $batch) return $jobs;
        }
    }
    return $jobs;
}

/** Whether this (singer, song) pair already has a ready render - the same shape of check
 *  kar_cb_backlog_jobs() uses to decide what still needs doing, kept as its own function so
 *  the progress panel below can answer "is it ready?" without duplicating a render job's
 *  worth of setup. */
function kar_cb_song_ready(string $person, string $filename, string $crowdv): bool {
    // $crowdv kept in the signature for every caller's sake, but no longer used: the old
    // baked photo+words+applause+voice video is retired (2026-09-27) in favour of showing
    // the photo live and playing the plain voice separately - so "ready" now means only the
    // plain voice recording, exactly as it does for a singer with no photo at all.
    $spoken = kar_singer_spoken($person);
    [$artist, $title] = kar_title_artist($filename);
    $out = kar_cb_file($spoken, $title, $artist);
    return is_file($out) && filesize($out) > 0;
}

/** THE BACKLOG (same ask as above): every song already on ANY singer's own list, worked
 *  through a little at a time, entirely between turns - never waited for, never blocking a
 *  live party. Resumes from where it left off across cycles (kept in karaoke_settings,
 *  since each worker run is a fresh process with no memory of the last one) rather than
 *  restarting at the top every time, so a long list still makes steady progress. Ported
 *  from casAI's own cantoria_photo_intros.py::_prepare_backlog() - same priority order,
 *  same resumable position, same look-ahead so an all-ready stretch of the list doesn't
 *  stall progress each cycle. */
function kar_cb_backlog_jobs(string $ref, string $crowdv, int $batch = 6): array {
    $db = kar_db();
    $rows = array_values(array_filter(
        $db->query('SELECT person, filename FROM karaoke_best ORDER BY person, filename')->fetchAll(PDO::FETCH_NUM),
        fn($r) => trim((string)$r[0]) !== '' && trim((string)$r[1]) !== ''
    ));
    $n = count($rows);
    if ($n === 0) return [];
    $pos = ((int)kar_get_setting('cb_backlog_pos')) % $n;
    $order = array_merge(array_slice($rows, $pos), array_slice($rows, 0, $pos));
    $jobs = []; $checked = 0; $lookahead = $batch * 6;
    foreach ($order as [$person, $filename]) {
        $checked++;
        $spoken = kar_singer_spoken($person);
        [$artist, $title] = kar_title_artist($filename);
        // Always the plain voice now (2026-09-27) - the photo, if there is one, shows live at
        // play time and needs no render of its own; see kar_cb_song_ready() above.
        $out = kar_cb_file($spoken, $title, $artist);
        if (!(is_file($out) && filesize($out) > 0)) {
            $lang = kar_mc_lang($title, $artist);
            $jobs[] = ['mode' => 'voice', 'lang' => $lang,
                    'template' => kar_cb_short() ? KAR_CB_SHORT : kar_mc_phrasing($lang, KAR_CB_PHRASINGS, 'cb_'),
                    'name' => $spoken, 'name_say' => kar_cb_say_as($spoken, $lang), 'song' => $title, 'artist' => $artist,
                    'voice' => $ref, 'out' => $out, 'who' => "$spoken / $title (backlog)"];
        }
        if (count($jobs) >= $batch || $checked >= $lookahead) break;
    }
    kar_set_setting('cb_backlog_pos', (string)(($pos + $checked) % $n));
    return $jobs;
}

/** PHOTO INTROS (the owner, 2026-09-26): at Next singer the screen shows the singer's own PHOTO,
 *  "Maria Rossi will sing" and the song, over applause and cheering taken from the crowd
 *  video, with the announcer on top — all one file, made in advance when the song is queued
 *  (worker 'mcvoice'). On whenever the Chatterbox voice is on. The face-swap video is not used. */
function kar_photo_intros_on(): bool { return kar_cb_dir() !== ''; }

/** The ready photo intro for this singer + song, or ''. Keyed by the photo too, so a new photo
 *  makes a new intro. */
function kar_photo_intro_file(string $singer, string $song): string {
    $s = kar_singer($singer);
    if (!$s || empty($s['photo_hash'])) return '';
    [$artist, $title] = kar_title_artist($song);
    $spoken = kar_singer_spoken($singer);
    $say = kar_cb_say_as($spoken, kar_mc_lang($title, $artist));
    return kar_data_dir() . '/mc/cb/' . substr(sha1('v6|' . $spoken . '|' . $say . '|' . $title . '|' . $artist . '|' . $s['photo_hash']), 0, 16) . '.mp4';
}

/** One property from the player, decoded; null when it does not answer. */
function kar_mpv_get(string $prop) {
    $r = kar_mpv_send(['get_property', $prop]);
    if ($r === null) return null;
    $j = json_decode($r, true);
    return (is_array($j) && ($j['error'] ?? '') === 'success') ? ($j['data'] ?? null) : null;
}

// ─────────────────────────────────────────────────────────────────────────────
// PERSONALIZED INTROS — the singer's face on the intro video (2026-09-26)
//
// A singer has a photo and a Man/Woman choice. A photo starts a render in the background
// (karaoke_worker.php 'intro', ~8-9 minutes on an M2 Max). When "Next singer" plays and that
// singer's intro is READY for their current photo, it is the video on screen during the
// announcement; otherwise the plain intro for their variant; otherwise the old crowd video.
// The show never waits on a render.
//
// The engine (Python + insightface + inswapper + GFPGAN, ~1.2 GB) is NOT part of the public
// bundle — inswapper is licensed for non-commercial use only. It is found through
// "faceswap_engine" in karaoke_standalone.json; without it the whole feature is simply off.
// ─────────────────────────────────────────────────────────────────────────────

const KAR_INTRO_BY_VARIANT = ['male' => 'male-singer-intro-18s', 'female' => 'female-singer-intro-18s'];

function kar_fx_engine(): string {
    $e = rtrim(trim((string)(kar_cfg()['faceswap_engine'] ?? '')), '/');
    return ($e !== '' && is_file($e . '/cantoria_intro.py') && is_file($e . '/.venv/bin/python')) ? $e : '';
}
function kar_fx_on(): bool { return kar_fx_engine() !== ''; }

/** Where the base intro videos and their .faces.json sidecars live on this Mac. */
function kar_intros_dir(): string {
    $c = kar_cfg();
    if (!empty($c['intros_folder'])) return rtrim($c['intros_folder'], '/');
    $m = kar_marker_path();
    return ($m ? dirname($m) : sys_get_temp_dir()) . '/intros';
}

/** The singer record for a queue/list name. "Claude — practice" is the person "Claude". */
function kar_singer(string $name): ?array {
    $name = trim($name);
    if ($name === '') return null;
    $st = kar_db()->prepare('SELECT * FROM karaoke_singers WHERE name = ?');
    foreach (array_unique([$name, kar_mc_name($name)]) as $n) {
        $st->execute([$n]);
        if ($r = $st->fetch()) return $r;
    }
    return null;
}

/** What the announcer says: the full name if one is set, else the short name. */
function kar_singer_spoken(string $name): string {
    $r = kar_singer($name);
    $full = $r ? trim((string)($r['full_name'] ?? '')) : '';
    return $full !== '' ? $full : kar_mc_name($name);
}

function kar_singer_dir(string $name): string {
    $slug = preg_replace('/[^a-z0-9]+/', '-', mb_strtolower(kar_mc_name($name)));
    return kar_data_dir() . '/singers/' . trim($slug, '-') . '-' . substr(sha1(mb_strtolower($name)), 0, 6);
}
function kar_singer_photo(string $name): string {
    $f = kar_singer_dir($name) . '/photo.jpg';
    return is_file($f) ? $f : '';
}

/** Run the engine: returns [exit code, last line of output]. */
function kar_fx_run(array $args, int $timeout = 60): array {
    $e = kar_fx_engine();
    if ($e === '') return [1, 'face swap engine not installed on this Mac'];
    $cmd = 'cd ' . escapeshellarg($e) . ' && CANTORIA_INTROS=' . escapeshellarg(kar_intros_dir())
         . ' ' . escapeshellarg($e . '/.venv/bin/python') . ' cantoria_intro.py '
         . implode(' ', array_map('escapeshellarg', $args)) . ' 2>/dev/null';
    $out = []; $rc = 0;
    @exec($cmd, $out, $rc);
    $last = '';
    foreach (array_reverse($out) as $l) { if (trim($l) !== '') { $last = trim($l); break; } }
    return [$rc, $last];
}

/** Save an uploaded photo for a singer: normalise to JPEG ≤1024px, then insist on exactly one
 *  face before anything is replaced. Returns [ok, message]. */
function kar_singer_set_photo(string $name, string $tmp): array {
    if (!is_file($tmp)) return [false, 'the photo did not arrive'];
    $dir = kar_singer_dir($name);
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $cand = $dir . '/incoming.jpg';
    @exec('sips -s format jpeg -Z 1024 ' . escapeshellarg($tmp) . ' --out ' . escapeshellarg($cand) . ' >/dev/null 2>&1');
    if (!is_file($cand) || filesize($cand) === 0) return [false, 'That file is not a picture Cantoria can read.'];
    if (kar_fx_on()) {
        [$rc, $msg] = kar_fx_run(['check', $cand], 120);
        if ($rc !== 0) { @unlink($cand); return [false, preg_replace('/^PHOTO REJECTED:\s*/', '', $msg ?: 'The photo could not be checked.')]; }
    }
    $old = kar_singer_photo($name);
    rename($cand, $dir . '/photo.jpg');
    $hash = substr(hash_file('sha256', $dir . '/photo.jpg'), 0, 16);
    $db = kar_db();
    $db->prepare("INSERT INTO karaoke_singers (name, photo_hash, photo_updated_at) VALUES (?,?,datetime('now','localtime'))
                  ON CONFLICT(name) DO UPDATE SET photo_hash=excluded.photo_hash, photo_updated_at=excluded.photo_updated_at")
       ->execute([$name, $hash]);
    kar_intros_forget($name, $hash);
    kar_log('singer', 'photo ' . ($old ? 'changed' : 'added') . ' for ' . $name);
    return [true, 'Photo saved.'];
}

/** Delete this singer's cached intros, except those for $keepHash. */
function kar_intros_forget(string $name, string $keepHash = ''): void {
    $db = kar_db();
    $st = $db->prepare('SELECT video_path, photo_hash FROM karaoke_intros WHERE name = ?');
    $st->execute([$name]);
    foreach ($st->fetchAll() as $r) {
        if ($r['photo_hash'] === $keepHash) continue;
        if (!empty($r['video_path']) && is_file($r['video_path'])) @unlink($r['video_path']);
    }
    $db->prepare('DELETE FROM karaoke_intros WHERE name = ? AND photo_hash <> ?')->execute([$name, $keepHash]);
}

function kar_singer_remove_photo(string $name): void {
    $p = kar_singer_photo($name);
    if ($p !== '') @unlink($p);
    kar_intros_forget($name, '');
    kar_db()->prepare('UPDATE karaoke_singers SET photo_hash = NULL, photo_updated_at = NULL WHERE name = ?')->execute([$name]);
    kar_log('singer', 'photo removed for ' . $name);
}

/** Which base intro this singer gets, or '' if their variant is not set / the video is missing. */
function kar_intro_id_for(?array $singer): string {
    $v = $singer ? (string)$singer['variant'] : '';
    $id = KAR_INTRO_BY_VARIANT[$v] ?? '';
    return ($id !== '' && is_file(kar_intros_dir() . '/' . $id . '.mp4')) ? $id : '';
}

/** State of this singer's personalized intro: [status, video path]. status is one of
 *  none (no photo or no variant) | pending | ready | failed. */
function kar_intro_state(string $name): array {
    $s = kar_singer($name);
    $id = kar_intro_id_for($s);
    if (!$s || $id === '' || empty($s['photo_hash']) || !kar_fx_on()) return ['none', ''];
    $st = kar_db()->prepare('SELECT status, video_path FROM karaoke_intros WHERE name = ? AND intro_id = ? AND photo_hash = ?');
    $st->execute([$s['name'], $id, $s['photo_hash']]);
    $r = $st->fetch();
    if (!$r) return ['pending', ''];
    if ($r['status'] === 'ready' && is_file((string)$r['video_path'])) return ['ready', $r['video_path']];
    return [$r['status'] === 'ready' ? 'failed' : $r['status'], ''];
}

/** Start this singer's render in the background, unless it is ready or already running. */
function kar_intro_spawn(string $name): void {
    // Photo intros replaced the face-swap video (the owner, 2026-09-26: "the video is terrible,
    // the people don't even look like themselves... let's go for a simple photo").
    if (kar_photo_intros_on()) return;
    $s = kar_singer($name);
    $id = kar_intro_id_for($s);
    if (!$s || $id === '' || empty($s['photo_hash']) || !kar_fx_on()) return;
    [$state] = kar_intro_state($s['name']);
    if ($state === 'ready') return;
    $db = kar_db();
    $st = $db->prepare("SELECT status, rendered_at FROM karaoke_intros WHERE name=? AND intro_id=? AND photo_hash=?");
    $st->execute([$s['name'], $id, $s['photo_hash']]);
    $row = $st->fetch();
    if (!$row || $row['status'] !== 'pending') {
        $db->prepare("INSERT INTO karaoke_intros (name, intro_id, photo_hash, status) VALUES (?,?,?,'pending')
                      ON CONFLICT(name, intro_id, photo_hash) DO UPDATE SET status='pending', error=NULL")
           ->execute([$s['name'], $id, $s['photo_hash']]);
    }
    kar_intro_kick();
}

/** Make sure ONE intro worker is running. ⚠ Never one per singer: on 2026-09-26 ten photos saved
 *  in a row started ten renders at once, load average 150, each ~10x slower and ~2 GB of memory
 *  apiece. The worker holds a lock and works the queue oldest-first; a second one exits at once. */
function kar_intro_kick(): void {
    $worker = __DIR__ . '/karaoke_worker.php';
    @exec(escapeshellarg(PHP_BINARY ?: 'php') . ' ' . escapeshellarg($worker) . ' '
        . escapeshellarg(kar_marker_path() ?: '') . ' intro >/dev/null 2>&1 &');
}

/** The video to show during a singer's announcement: their own intro if ready, else the plain
 *  intro for their variant, else '' (the caller falls back to the crowd video). */
function kar_intro_for_play(string $singer): string {
    [$state, $path] = kar_intro_state($singer);
    if ($state === 'ready') return $path;
    $id = kar_intro_id_for(kar_singer($singer));
    return $id !== '' ? kar_intros_dir() . '/' . $id . '.mp4' : '';
}

function kar_qmidi_available(): bool { return is_dir('/Applications/QMidi Pro.app'); }

/** The blue ▶ QMidi button. Optional in standalone — a Mac that has never had QMidi
 *  gets told so plainly rather than hearing the song come out of the other player. */
function kar_play_qmidi(string $song, int $pitch): array {
    if (!kar_qmidi_available()) {
        return [false, 'QMidi is not installed on this Mac — use the green ▶ Play button, which needs nothing else'];
    }
    $path = kar_songs_dir() . '/' . $song;
    if (!is_file($path)) return [false, 'file not found in the songs folder'];
    if (kar_mpv_alive()) kar_mpv_send(['quit']);       // never two songs at once
    @exec('open -a ' . escapeshellarg('QMidi Pro') . ' ' . escapeshellarg($path) . ' >/dev/null 2>&1');
    // QMidi has no absolute pitch command — reset, then step. The is-running guard matters:
    // a bare tell would LAUNCH it.
    $dir = $pitch >= 0 ? 'pitch up' : 'pitch down';
    $lines = ['if application "QMidi Pro" is running then', 'tell application "QMidi Pro"', 'delay 1.5', 'reset pitch'];
    for ($i = 0; $i < min(abs($pitch), 12); $i++) $lines[] = $dir;
    $lines[] = 'end tell'; $lines[] = 'end if';
    @exec('osascript -e ' . escapeshellarg(implode("\n", $lines)) . ' >/dev/null 2>&1');
    return [true, sprintf('pitch %+d applied (QMidi)', $pitch)];
}

function kar_stop_all(): string {
    $notes = [];
    if (kar_mpv_alive()) { kar_mpv_send(['quit']); $notes[] = 'player closed'; }
    else $notes[] = 'player was not running';
    // QMidi is optional in standalone — only ever touched if it is actually there,
    // and the "is running" guard matters: a bare tell would LAUNCH it.
    if (is_dir('/Applications/QMidi Pro.app')) {
        @exec('osascript -e ' . escapeshellarg(
            'if application "QMidi Pro" is running then' . "\n" .
            'tell application "QMidi Pro" to stop' . "\n" . 'delay 0.7' . "\n" .
            'tell application "QMidi Pro" to stop' . "\n" . 'end if') . ' >/dev/null 2>&1');
        $notes[] = 'QMidi stopped';
    }
    return implode('; ', $notes);
}

// ---------------------------------------------------------------------------
// Downloads — a detached worker, so a multi-minute fetch never blocks ▶ Play
// ---------------------------------------------------------------------------

function kar_worker_spawn(): void {
    $worker = __DIR__ . '/karaoke_worker.php';
    if (!is_file($worker)) return;
    $lock = kar_data_dir() . '/worker.lock';
    // One worker at a time. A lock older than 40 minutes is a crashed run, not a
    // live one — the longest single download the worker itself allows is 30.
    if (is_file($lock) && (time() - (int)@filemtime($lock)) < 2400) return;
    @touch($lock);
    $php = PHP_BINARY ?: 'php';
    $marker = kar_marker_path() ?: '';
    @exec(escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' ' . escapeshellarg($marker) . ' >/dev/null 2>&1 &');
}

// ---------------------------------------------------------------------------
// "Do we already have this song?"  —  the owner, 2026-09-20
// ---------------------------------------------------------------------------
// His words, and they are the specification:
//   "Say we already have this ONLY if it is the same song from the same singer.
//    It needs to be minimum two words of the SONG NAME, not the singer name.
//    Adriano Celentano is the singer name — if you match the singer name you get
//    ALL the songs, which is not the right thing to do. The words that make up the
//    title may be in the wrong sequence, but those words need to be there. Maybe
//    one character is wrong, in which case you have to figure that out."
//
// ⚠ THE OLD RULE WAS "2 SHARED WORDS ANYWHERE" ($need = min(2, count($toks))). "Adriano
//   Celentano" is two words, so every Celentano song matched every other Celentano song
//   and he was shown a warning naming three unrelated songs. Do not go back to token
//   overlap, and do not let the ARTIST alone satisfy the match — that was his correction.
//
// ⚠ THIS LOGIC EXISTS TWICE. dup_is_same_song() in scripts/karaoke_watch.py is the same
//   rule for casAI. Change one and change the other, or casAI and the Macs will disagree
//   about what a duplicate is.
//
// Measured on his real library (1,975 songs) before it shipped:
//   recall   74 of 74 known duplicate pairs (the ones removed 19 Sep) still recognised
//   noise    64 warnings -> 26 across his own 30 real searches, every one the right song
//   false +  36 of 49,191 same-artist/different-title pairs, and every one inspected by
//            hand was genuinely the same song ("Baila Morena"/"Balla Morena",
//            "Take Me Home, Country Road"/"Roads")

// Bump this whenever kar_dup_same() changes: every machine then recomputes its stored
// Duplicate column on its next page load, including the ones nobody can log into.
const KAR_DUP_RULE = '2026-09-20';
const KAR_TYPE_MARK = '/\((?:karaoke|lyrics?|original|testo|live|acoustic|instrumental|audio|video)\b/i';
const KAR_NOISE_WORDS = ['karaoke','lyrics','lyric','video','official','testo','testi','audio',
    'cover','version','versione','instrumental','strumentale','base','musicale','feat','featuring',
    'live','remastered','hd','hq','4k','full','con','subtitles','sottotitoli','music','song',
    'canzone','letra','letras','mp3','the','academy','karafun','zoom','sing','backing','track',
    'italia','italiano',
    // Language markers — the library writes them as (English)/(Spanish) and sometimes as
    // "- Spanish", so they must never decide whether two names are the same song.
    'english','spanish','french','francese','inglese','spagnolo','napoletano','siciliano'];

/** Lowercase and strip accents, so "perché" and "perche" are the same word. */
function kar_dup_fold(string $s): string {
    // GENERATED from Python's own unicodedata NFD-strip, so this PHP fold and the
    // Python one in scripts/karaoke_watch.py can never disagree. iconv('ASCII//TRANSLIT')
    // was tried first and is NOT portable - on this Mac it turned "perché" into
    // something Python did not, and three real duplicate pairs stopped matching.
    static $from = ['À','Á','Â','Ã','Ä','Å','Ç','È','É','Ê','Ë','Ì','Í','Î','Ï','Ñ','Ò','Ó','Ô','Õ','Ö','Ù','Ú','Û','Ü','Ý','à','á','â','ã','ä','å','ç','è','é','ê','ë','ì','í','î','ï','ñ','ò','ó','ô','õ','ö','ù','ú','û','ü','ý','ÿ','Ā','ā','Ă','ă','Ą','ą','Ć','ć','Ĉ','ĉ','Ċ','ċ','Č','č','Ď','ď','Ē','ē','Ĕ','ĕ','Ė','ė','Ę','ę','Ě','ě','Ĝ','ĝ','Ğ','ğ','Ġ','ġ','Ģ','ģ','Ĥ','ĥ','Ĩ','ĩ','Ī','ī','Ĭ','ĭ','Į','į','İ','Ĵ','ĵ','Ķ','ķ','Ĺ','ĺ','Ļ','ļ','Ľ','ľ','Ń','ń','Ņ','ņ','Ň','ň','Ō','ō','Ŏ','ŏ','Ő','ő','Ŕ','ŕ','Ŗ','ŗ','Ř','ř','Ś','ś','Ŝ','ŝ','Ş','ş','Š','š','Ţ','ţ','Ť','ť','Ũ','ũ','Ū','ū','Ŭ','ŭ','Ů','ů','Ű','ű','Ų','ų','Ŵ','ŵ','Ŷ','ŷ','Ÿ','Ź','ź','Ż','ż','Ž','ž','Ḁ','ḁ','Ḃ','ḃ','Ḅ','ḅ','Ḇ','ḇ','Ḉ','ḉ','Ḋ','ḋ','Ḍ','ḍ','Ḏ','ḏ','Ḑ','ḑ','Ḓ','ḓ','Ḕ','ḕ','Ḗ','ḗ','Ḙ','ḙ','Ḛ','ḛ','Ḝ','ḝ','Ḟ','ḟ','Ḡ','ḡ','Ḣ','ḣ','Ḥ','ḥ','Ḧ','ḧ','Ḩ','ḩ','Ḫ','ḫ','Ḭ','ḭ','Ḯ','ḯ','Ḱ','ḱ','Ḳ','ḳ','Ḵ','ḵ','Ḷ','ḷ','Ḹ','ḹ','Ḻ','ḻ','Ḽ','ḽ','Ḿ','ḿ','Ṁ','ṁ','Ṃ','ṃ','Ṅ','ṅ','Ṇ','ṇ','Ṉ','ṉ','Ṋ','ṋ','Ṍ','ṍ','Ṏ','ṏ','Ṑ','ṑ','Ṓ','ṓ','Ṕ','ṕ','Ṗ','ṗ','Ṙ','ṙ','Ṛ','ṛ','Ṝ','ṝ','Ṟ','ṟ','Ṡ','ṡ','Ṣ','ṣ','Ṥ','ṥ','Ṧ','ṧ','Ṩ','ṩ','Ṫ','ṫ','Ṭ','ṭ','Ṯ','ṯ','Ṱ','ṱ','Ṳ','ṳ','Ṵ','ṵ','Ṷ','ṷ','Ṹ','ṹ','Ṻ','ṻ','Ṽ','ṽ','Ṿ','ṿ','Ẁ','ẁ','Ẃ','ẃ','Ẅ','ẅ','Ẇ','ẇ','Ẉ','ẉ','Ẋ','ẋ','Ẍ','ẍ','Ẏ','ẏ','Ẑ','ẑ','Ẓ','ẓ','Ẕ','ẕ','ẖ','ẗ','ẘ','ẙ','Ạ','ạ','Ả','ả','Ấ','ấ','Ầ','ầ','Ẩ','ẩ','Ẫ','ẫ','Ậ','ậ','Ắ','ắ','Ằ','ằ','Ẳ','ẳ','Ẵ','ẵ','Ặ','ặ','Ẹ','ẹ','Ẻ','ẻ','Ẽ','ẽ','Ế','ế','Ề','ề','Ể','ể','Ễ','ễ','Ệ','ệ','Ỉ','ỉ','Ị','ị','Ọ','ọ','Ỏ','ỏ','Ố','ố','Ồ','ồ','Ổ','ổ','Ỗ','ỗ','Ộ','ộ','Ớ','ớ','Ờ','ờ','Ở','ở','Ỡ','ỡ','Ợ','ợ','Ụ','ụ','Ủ','ủ','Ứ','ứ','Ừ','ừ','Ử','ử','Ữ','ữ','Ự','ự','Ỳ','ỳ','Ỵ','ỵ','Ỷ','ỷ','Ỹ','ỹ'];
    static $to   = ['A','A','A','A','A','A','C','E','E','E','E','I','I','I','I','N','O','O','O','O','O','U','U','U','U','Y','a','a','a','a','a','a','c','e','e','e','e','i','i','i','i','n','o','o','o','o','o','u','u','u','u','y','y','A','a','A','a','A','a','C','c','C','c','C','c','C','c','D','d','E','e','E','e','E','e','E','e','E','e','G','g','G','g','G','g','G','g','H','h','I','i','I','i','I','i','I','i','I','J','j','K','k','L','l','L','l','L','l','N','n','N','n','N','n','O','o','O','o','O','o','R','r','R','r','R','r','S','s','S','s','S','s','S','s','T','t','T','t','U','u','U','u','U','u','U','u','U','u','U','u','W','w','Y','y','Y','Z','z','Z','z','Z','z','A','a','B','b','B','b','B','b','C','c','D','d','D','d','D','d','D','d','D','d','E','e','E','e','E','e','E','e','E','e','F','f','G','g','H','h','H','h','H','h','H','h','H','h','I','i','I','i','K','k','K','k','K','k','L','l','L','l','L','l','L','l','M','m','M','m','M','m','N','n','N','n','N','n','N','n','O','o','O','o','O','o','O','o','P','p','P','p','R','r','R','r','R','r','R','r','S','s','S','s','S','s','S','s','S','s','T','t','T','t','T','t','T','t','U','u','U','u','U','u','U','u','U','u','V','v','V','v','W','w','W','w','W','w','W','w','W','w','X','x','X','x','Y','y','Z','z','Z','z','Z','z','h','t','w','y','A','a','A','a','A','a','A','a','A','a','A','a','A','a','A','a','A','a','A','a','A','a','A','a','E','e','E','e','E','e','E','e','E','e','E','e','E','e','E','e','I','i','I','i','O','o','O','o','O','o','O','o','O','o','O','o','O','o','O','o','O','o','O','o','O','o','O','o','U','u','U','u','U','u','U','u','U','u','U','u','U','u','Y','y','Y','y','Y','y','Y','y'];
    return mb_strtolower(str_replace($from, $to, $s));
}

/**
 * What identifies the song, with the decoration stripped: the library's own trailing
 * metadata (type, singer codes, Best marker, pitch) and YouTube's.
 */
function kar_dup_core(string $name, bool $isFile = false): string {
    $s = $name;
    if ($isFile) $s = preg_replace('/\.[A-Za-z0-9]{2,4}$/', '', $s);
    $s = str_replace(["\u{ff5c}", "\u{2044}", "\u{29f8}"], ['|', '/', '/'], $s);
    $s = explode('|', $s)[0];
    if (preg_match(KAR_TYPE_MARK, $s, $m, PREG_OFFSET_CAPTURE)) {
        $s = substr($s, 0, $m[0][1]);   // the convention: everything after (Type) is singers
    }
    // KEEP what is inside the brackets and strip only the brackets themselves. Deleting the
    // groups wholesale removed REAL title words and cost three known duplicates in testing:
    // "I (Who Have Nothing)", "Alone Again (Naturally)", "Historia De Un Amor (Spanish)".
    // Genuine metadata sits AFTER the (Type) marker and is already gone.
    $s = preg_replace('/[()\[\]]/', ' ', $s);
    return trim($s, " -\t");
}

/**
 * [artist, title] from a LIBRARY filename, whose convention is "Artist - Title".
 * ONLY the filename is ever split — a YouTube title is far too messy to parse and is
 * only ever searched ("Mina   Amor mio karaoke", "One of Us - ABBA | KaraFun").
 */
function kar_dup_split(string $cored): array {
    $p = preg_split('/\s+-\s+/', $cored, 2);
    return count($p) === 2 ? [$p[0], $p[1]] : ['', $cored];
}

function kar_dup_toks(string $s, bool $dropNoise = true): array {
    preg_match_all('/[a-z0-9]+/', kar_dup_fold($s), $m);
    $ws = $dropNoise ? array_values(array_diff($m[0] ?? [], KAR_NOISE_WORDS)) : ($m[0] ?? []);
    // a trailing "2" is a disambiguator, not part of the name
    while (count($ws) > 1 && preg_match('/^\d{1,2}$/', (string)end($ws))) array_pop($ws);
    return array_values($ws);
}

function kar_dup_lev(string $a, string $b, int $cap): int {
    $la = strlen($a); $lb = strlen($b);
    if (abs($la - $lb) > $cap) return $cap + 1;
    $prev = range(0, $lb);
    for ($i = 1; $i <= $la; $i++) {
        $cur = [$i];
        for ($j = 1; $j <= $lb; $j++) {
            $cur[$j] = min($prev[$j] + 1, $cur[$j-1] + 1,
                           $prev[$j-1] + ($a[$i-1] !== $b[$j-1] ? 1 : 0));
        }
        if (min($cur) > $cap) return $cap + 1;
        $prev = $cur;
    }
    return $prev[$lb];
}

/**
 * His "maybe one character is wrong". Short words must be exact: one edit turns "se"
 * into "si" and "mio" into "mia", which are different words, not typos.
 */
function kar_dup_near(string $a, string $b): bool {
    if ($a === $b) return true;
    $n = min(strlen($a), strlen($b));
    if ($n >= 7) return kar_dup_lev($a, $b, 2) <= 2;
    if ($n >= 4) return kar_dup_lev($a, $b, 1) <= 1;
    return false;
}

function kar_dup_has(string $w, array $pool): bool {
    foreach ($pool as $x) if (kar_dup_near($w, $x)) return true;
    return false;
}

/** True only when the SINGER matches AND the SONG TITLE matches. */
function kar_dup_same(string $incoming, string $filename): bool {
    $inc = kar_dup_toks(kar_dup_core($incoming));
    if (!$inc) return false;
    [$artist, $title] = kar_dup_split(kar_dup_core($filename, true));
    $ta = kar_dup_toks($artist);
    $tt = kar_dup_toks($title);
    // ⚠ A TITLE CAN BE MADE ENTIRELY OF NOISE WORDS. "L'Italiano" is Toto Cutugno's most
    // famous song and it reduced to the single letter "l", so it could never match - he had
    // it twice and the chart check called it missing (found 2026-09-20). When stripping
    // leaves nothing usable, compare the raw words instead - on BOTH sides, or they cannot
    // meet.
    if (!$tt || (count($tt) === 1 && strlen($tt[0]) < 4)) {
        $tt  = kar_dup_toks($title, false);
        $inc = kar_dup_toks(kar_dup_core($incoming), false);
    }
    if (!$tt) return false;
    // THE TITLE — every word of it has to be there, in any order, one typo forgiven.
    foreach ($tt as $w) if (!kar_dup_has($w, $inc)) return false;
    // A one-word title is only ever accepted on an EXACT match: a single fuzzy hit on a
    // short word is how "Soli" would come to mean "Sole", and one word is not a song.
    if (count($tt) === 1 && (strlen($tt[0]) < 4 || !in_array($tt[0], $inc, true))) return false;
    // THE SINGER — one word of the artist is enough (people write "Morandi", not "Gianni
    // Morandi"), but the artist can NEVER carry the match on its own: the title test above
    // has already had to pass, which is the whole point of his correction.
    if (!$ta) return true;
    foreach ($ta as $w) if (kar_dup_has($w, $inc)) return true;
    return false;
}

/**
 * Every library file that is the same song, closest name first.
 * $files lets a caller pass a catalog instead of reading the folder - casAI has the
 * catalog but no songs folder, and both editions share this function.
 * $skip excludes the file being examined, or every song would flag itself.
 */
function kar_dup_scan(string $title, int $limit, ?array $files = null, string $skip = ''): array {
    $want = count(kar_dup_toks(kar_dup_core($title)));
    $out = [];
    foreach ($files ?? kar_songs_fresh() as $f) {
        if ($skip !== '' && $f === $skip) continue;
        if (strcasecmp(pathinfo($f, PATHINFO_FILENAME), 'applause') === 0) continue;
        if (kar_dup_same($title, $f)) {
            $out[] = [abs(count(kar_dup_toks(kar_dup_core($f, true))) - $want), $f];
        }
    }
    usort($out, static fn($a, $b) => $a[0] <=> $b[0] ?: strcasecmp($a[1], $b[1]));
    return array_column(array_slice($out, 0, $limit), 1);
}

/** His step-0 rule: does the library already hold this song, BEFORE downloading? */
function kar_dedup_matches(string $title): array {
    return array_map(static fn($f) => pathinfo($f, PATHINFO_FILENAME), kar_dup_scan($title, 3));
}

// ---------------------------------------------------------------------------
// Guest access — the QR points at THIS Mac on the house Wi-Fi
// ---------------------------------------------------------------------------

/**
 * A guest's FIRST name, and nothing else — the singer list is a list of first names,
 * so a guest who types their full name still becomes just the first word and the
 * dropdown stays tidy. Everything unsafe for a filename is stripped on the way.
 */
/* ─── NAMING A DOWNLOAD TO THE HOUSE CONVENTION ────────────────────────────────
 * Artist - Title (Karaoke|Lyrics) Singers (-0)        the owner, 2026-09-20:
 *   "the artist name, the song name, the singers … either karaoke or lyrics. Not
 *    karaoke session, karaoke version, just karaoke … and then at the end, in
 *    parentheses, minus zero. If there's no pitch, default to minus zero."
 * The minus is there on purpose: changing -0 to -1 is then one keystroke, not two.
 *
 * ⚠ THIS RULE LIVES TWICE — convention_name() in scripts/karaoke_watch.py is casAI's
 * copy. Change BOTH or they drift; parity is proven on his real corpus.
 *
 * ⚠ ONLY unambiguous channel branding may be trimmed from the ends of a name.
 * "with", "in", "on", "by", "the", "live", "song" are real title words — an earlier,
 * greedier list turned "With Or Without You" into "Or Without You". */
const KAR_EDGE_JUNK = ['karaoke','lyrics','lyric','version','versione','official','video',
    'audio','hd','hq','4k','karafun','instrumental','strumentale','testo','testi',
    'subtitles','sottotitoli','remastered','academy','originale'];
const KAR_BRAND_EXTRA = ['cover','base','musicale','live','full','music','song','songs',
    'canzone','letra','letras','mp3','zoom','sing','backing','track','italia','italiano',
    'fair','use','onscreen','screen','key','with','on','by','in','di','del','della','con',
    'senza','voce','style','stile','english','spanish','napoletano'];
const KAR_BRANDING = [
    '/karaoke\s+songs\s+with\s+lyrics\s*-\s*original\s+key/iu',
    '/versione\s+karaoke\s+academy\s+italia/iu', '/karaoke\s+academy\s+italia/iu',
    '/base\s+karaoke\s+italiano/iu', '/karaoke\s+version(?:\s+from\s+[\w\s]+)?/iu',
    '/official\s+lyric\s+video/iu', '/official\s+music\s+video/iu', '/official\s+video/iu',
    '/video\s+ufficiale/iu', '/with\s+lyrics\s+on\s+screen/iu', '/onscreen\s+lyrics/iu',
    '/lyrics?\s+video/iu', '/fair\s+use/iu', '/karafun/iu', '/sing\s+king/iu',
    '/zoom\s+karaoke/iu', '/original\s+key/iu', '/in\s+the\s+style\s+of[\w\s]*/iu',
    '/karaoke\s+con\s+testo/iu',
];
/* Channels that write "Title - Artist". Their own branding identifies them exactly. */
const KAR_REVERSED = '/karaoke\s+songs\s+with\s+lyrics|original\s+key/iu';
const KAR_CAP_RE   = '/^[A-Z0-9ÀÁÂÄÈÉÊËÌÍÎÏÒÓÔÖÙÚÛÜÑÇ"\'(]/u';

/** Same key as the Python side: fold (which is itself generated from Python's own
 *  unicodedata) and then keep only letters and digits. */
function kar_name_key(string $s): string {
    return preg_replace('/[^a-z0-9]+/u', '', kar_dup_fold($s));
}

/** The artist half of every already-conventional filename — the only authority we
 *  have on which side of the dash is the artist. One scandir, cached per request. */
function kar_library_artists(?string $dir = null): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    $dir = $dir ?: kar_songs_dir();
    foreach (@scandir($dir) ?: [] as $f) {
        if ($f[0] === '.' || strncmp($f, 'Party', 5) === 0) continue;
        $stem = preg_replace('/\.[^.]+$/', '', $f);
        if (strpos($stem, ' - ') === false) continue;
        if (!preg_match('/\((?:Karaoke|Lyrics|Original)\)/u', $stem)) continue;
        $a = kar_name_key(explode(' - ', $stem)[0]);
        if (strlen($a) > 2) $cache[$a] = true;
    }
    return $cache;
}

function kar_name_clean(string $s): string {
    $s = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2190}-\x{27BF}\x{FE0F}]/u', ' ', $s);
    $s = str_replace(['｜', '：'], ['|', ':'], $s);
    return trim(preg_replace('/\s+/u', ' ', $s));
}

function kar_name_tidy(string $p): string {
    $p = preg_replace('/[\s\-–—_·•|｜\/\\\\⧸]+$/u', '', $p);
    $p = preg_replace('/^[\s\-–—_·•|｜\/\\\\⧸]+/u', '', $p);
    $p = preg_replace('/\s*[,;]\s*$/u', '', trim($p));
    return trim(preg_replace('/\s+/u', ' ', $p));
}

function kar_name_edge_strip(string $part): string {
    $ws = preg_split('/\s+/u', $part, -1, PREG_SPLIT_NO_EMPTY);
    if (!$ws) return $part;
    $j = array_flip(KAR_EDGE_JUNK);
    while (count($ws) > 1 && isset($j[preg_replace('/[^a-z]/u', '', mb_strtolower(end($ws)))])) array_pop($ws);
    while (count($ws) > 1 && isset($j[preg_replace('/[^a-z]/u', '', mb_strtolower($ws[0]))]))   array_shift($ws);
    return $ws ? implode(' ', $ws) : $part;
}

function kar_name_strip_branding(string $s): string {
    foreach (KAR_BRANDING as $b) $s = preg_replace($b, ' ', $s);
    $noise = array_flip(array_merge(KAR_EDGE_JUNK, KAR_BRAND_EXTRA));
    $drop = function ($m) use ($noise) {
        preg_match_all('/[a-zA-Z]+/u', mb_strtolower($m[1]), $w);
        if (!$w[0]) return $m[0];
        foreach ($w[0] as $x) if (!isset($noise[$x])) return $m[0];
        return ' ';
    };
    for ($i = 0; $i < 3; $i++) {
        $s = preg_replace_callback('/\(([^()]*)\)/u', $drop, $s);
        $s = preg_replace_callback('/\[([^\[\]]*)\]/u', $drop, $s);
    }
    /* Removing a phrase from INSIDE a group leaves the separator that joined it to the
     * rest: "(Karaoke Version - Sanremo 2026)" -> "( - Sanremo 2026)". The brackets are
     * still balanced, so the orphan check below cannot see it — tidy within the group. */
    $s = preg_replace('/\(\s*[-–—,;|]+\s*/u', '(', $s);
    $s = preg_replace('/\s*[-–—,;|]+\s*\)/u', ')', $s);
    $s = preg_replace('/\(\s*\)|\[\s*\]|\{\s*\}/u', ' ', $s);
    /* Stripping a phrase from INSIDE a group leaves an orphan bracket behind:
     * "(Karaoke Version - Sanremo)" -> "( - Sanremo)". Drop a bracket with no partner. */
    if (substr_count($s, '(') !== substr_count($s, ')')) $s = str_replace(['(', ')'], ' ', $s);
    if (substr_count($s, '[') !== substr_count($s, ']')) $s = str_replace(['[', ']'], ' ', $s);
    return trim(preg_replace('/\s+/u', ' ', $s));
}

/** THREE types (the owner, 2026-09-27, widened from two): Karaoke, Lyrics, and Original.
 *  He never types the word "original" itself — a real (non-karaoke) recording is signalled
 *  by phrasing like "sung by [artist]" or the Italian "cantato da/dal/dalla ..." instead, so
 *  that is what this looks for. Checked FIRST: a deliberate phrase like that outranks an
 *  incidental "karaoke"/"lyrics" keyword elsewhere in the title. Best-effort by design — he
 *  said as much ("if you can figure that out; if not, a little bit open, and I'll do it
 *  manually") — so a title that says neither still falls through to Karaoke/Lyrics below. */
function kar_detect_type(string $raw): string {
    if (preg_match('/\b(?:sung|sang|performed)\s+by\b|\bcantat[oa]\s+da\w*\b/iu', $raw)) return 'Original';
    if (preg_match('/karaoke|strumental|instrumental|\bbase\b|backing track/iu', $raw)) return 'Karaoke';
    if (preg_match('/\blyric|\btesto\b|\btesti\b/iu', $raw)) return 'Lyrics';
    return 'Karaoke';
}

/** A YouTube title -> "Artist - Title (Type) Singers (-0)", or '' when the artist
 *  cannot be determined. NEVER guesses an artist: no artist means the file keeps the
 *  name it arrived with, which is honest rather than wrong. */
function kar_convention_name(string $title, ?array $artists = null, string $singers = '', ?string $pitch = null): string {
    $raw = kar_name_clean($title);
    if ($raw === '') return '';
    /* ⚠ ORDER MATTERS AND IS NOT OBVIOUS: the PITCH comes off first. The singer block
     * is anchored to the END of the name, so while "(-3)" is still there the singer
     * regex can never match — "… (Karaoke) ABC (-3)" then kept the code glued to the title.
     * Caught 2026-09-20 sizing a bulk rename, on 613 files. Do not swap these back. */
    if (preg_match('/\s*\(([-+]?\d{1,2})\)\s*([^()]{0,24})?\s*$/u', $raw, $m, PREG_OFFSET_CAPTURE)) {
        if ($pitch === null) $pitch = $m[1][0];
        if ($singers === '' && trim($m[2][0] ?? '') !== '') $singers = trim($m[2][0]);
        $raw = trim(mb_substr($raw, 0, mb_strlen(substr($raw, 0, $m[0][1]))));
    }
    /* A singer block already sits after the type marker in the library's convention
     * ("… (Karaoke) ABC"). Lift it out, or the branding strip leaves it stuck to the
     * end of the TITLE — which is how "Ave (Karaoke) Maria" came about. */
    if (preg_match('/\((?:Karaoke|Lyrics|Original)\)\s+([A-Za-z][\w\'’ ]{0,40})$/u', $raw, $ms, PREG_OFFSET_CAPTURE)) {
        if ($singers === '') $singers = trim($ms[1][0]);
        $raw = trim(mb_substr($raw, 0, mb_strlen(substr($raw, 0, $ms[1][1]))));
    }
    $typ = kar_detect_type($raw);
    $s   = kar_name_strip_branding($raw);
    $segs = [];
    foreach (preg_split('/\s*\|\s*/u', $s) as $p) {
        $p = kar_name_tidy($p);
        if ($p !== '' && preg_match('/[A-Za-z0-9]/u', $p)) $segs[] = $p;
    }
    if (count($segs) >= 2) $s = (strpos($segs[0], ' - ') !== false) ? $segs[0] : $segs[0] . ' - ' . $segs[1];
    $parts = [];
    foreach (preg_split('/\s+[-–—]\s+/u', $s) as $p) { $p = kar_name_tidy($p); if ($p !== '') $parts[] = $p; }
    if (count($parts) < 2) return '';            // no artist to be had — leave it alone
    $a = kar_name_tidy(kar_name_edge_strip($parts[0]));
    $t = kar_name_tidy(kar_name_edge_strip($parts[1]));
    $kn = $artists === null ? [] : $artists;
    $flip = (isset($kn[kar_name_key($t)]) && !isset($kn[kar_name_key($a)])) || preg_match(KAR_REVERSED, $raw);
    if ($flip) { $x = $a; $a = $t; $t = $x; }
    if ($a === '' || $t === '' || mb_strlen($a) > 60 || mb_strlen($t) > 90) return '';
    /* A dash can separate a title from a DESCRIPTION rather than from an artist —
     * "Torna A Surriento - with full orchestra, no lead instrument". A name is
     * capitalised; a description is not. Refuse rather than invent an artist. */
    if (!isset($kn[kar_name_key($a)]) && (!preg_match(KAR_CAP_RE, $a) || !preg_match(KAR_CAP_RE, $t))) return '';
    $out = $a . ' - ' . $t . ' (' . $typ . ')';
    if ($singers !== '') $out .= ' ' . trim(preg_replace('/\s+/u', ' ', $singers));
    // No pitch number on a NEW name (the owner, 2026-10-05): his key lives in Cantoria's saved pitches. A name that already carries one keeps it.
    return $pitch === null ? $out : $out . ' (' . $pitch . ')';
}

/** Rename a just-downloaded file to the convention. Returns the final basename — the
 *  ORIGINAL one on any doubt, because a download must never be lost to a tidy-up. */
function kar_apply_convention(string $path, string $singers = ''): string {
    try {
        $dir  = dirname($path);
        $base = basename($path);
        $ext  = preg_match('/(\.[^.\/]+)$/', $base, $e) ? $e[1] : '';
        $stem = $ext !== '' ? substr($base, 0, -strlen($ext)) : $base;
        $want = kar_convention_name($stem, kar_library_artists($dir), $singers);
        if ($want === '' || $want === $stem) return $base;
        $want = mb_substr(preg_replace('#[/\\\\:]#u', '-', $want), 0, 180);
        $target = $dir . '/' . $want . $ext;
        $n = 2;
        while (file_exists($target) && realpath($target) !== realpath($path)) {
            $target = $dir . '/' . $want . ' ' . $n . $ext;
            if (++$n > 30) return $base;
        }
        return @rename($path, $target) ? basename($target) : $base;
    } catch (Throwable $e) {
        return basename($path);
    }
}

function kar_first_name(string $raw): string {
    $n = trim(preg_replace('/\s+/u', ' ', $raw));
    $n = preg_replace('#[/\\:*?"<>|%]#u', '', $n);   // % too: it breaks a yt-dlp -o template
    $n = trim(explode(' ', $n)[0] ?? '');
    return mb_substr($n, 0, 20);
}

/**
 * Is somebody already singing under this name at this party? Only the live queue and the
 * last few hours of activity count — a name nobody is using is handed straight over, so
 * the real Mike is still Mike every time he walks in.
 */
function kar_name_busy(PDO $db, string $n): bool {
    if ($n === '') return false;
    // The 12-hour bound matters (2026-09-17): without it a queue nobody cleared after the last
    // party keeps every name in it "taken" for ever, and the next person to walk in under their
    // own name is quietly renamed. That is how Ella became Ella G six minutes into her own
    // evening - and, because scheduling fairness counts by name, how she started getting two
    // turns a round while everyone else got one.
    $st = $db->prepare("SELECT COUNT(*) FROM karaoke_sing_queue
                        WHERE LOWER(singer) = LOWER(?) AND status IN ('Waiting','Singing')
                          AND created_at > " . kar_ago(12, 'hours'));
    $st->execute([$n]);
    if ((int)$st->fetchColumn() > 0) return true;
    $st = $db->prepare("SELECT COUNT(*) FROM karaoke_downloads
                        WHERE LOWER(requested_by) = LOWER(?)
                          AND requested_at > " . kar_ago(6, 'hours'));
    $st->execute([$n]);
    return (int)$st->fetchColumn() > 0;
}

/**
 * Two people called Mike at one party must not share a Best list. Rather than number them
 * — "Mike 2" means nothing to anyone and leaves the host renaming it later — the page asks
 * the second one for the first letter of their surname and they become Mike G
 * (the owner, 2026-09-08). A number is only ever a last resort, if even that collides.
 */
function kar_claim_name(PDO $db, string $first, string $initial = ''): string {
    $first = kar_first_name($first);
    if ($first === '') return '';
    $initial = strtoupper(preg_replace('/[^A-Za-z]/', '', $initial));
    if ($initial !== '') {
        $withInitial = $first . ' ' . mb_substr($initial, 0, 1);
        if (!kar_name_busy($db, $withInitial)) return $withInitial;
        $first = $withInitial;          // even that is taken — fall through to numbering
    } elseif (!kar_name_busy($db, $first)) {
        return $first;
    }
    for ($i = 2; $i <= 20; $i++) if (!kar_name_busy($db, $first . ' ' . $i)) return $first . ' ' . $i;
    return $first . ' ' . random_int(21, 99);
}

/**
 * Search YouTube with yt-dlp — no API key, no account, nothing to run out of mid-party.
 * "karaoke" is added to the words the guest typed, because someone asking for "Volare"
 * at a party wants the backing track, not Modugno singing it (the owner, 2026-09-08).
 * --flat-playlist keeps it to one request instead of one per result, which is the
 * difference between three seconds and twenty.
 */
/**
 * The same duplicate test as kar_dedup_matches, but returning the real file so the guest
 * page can offer "sing ours" — a request has to name a file the catalogue will accept,
 * and the display name has the extension stripped off.
 */
function kar_have_matches(string $title): array {
    return array_map(
        static fn($f) => ['file' => $f, 'label' => pathinfo($f, PATHINFO_FILENAME)],
        kar_dup_scan($title, 2));
}

/**
 * The three words that mean "somebody can sing along to this" — the owner's own list
 * (2026-09-14), measured against his real downloads before it was built: 14 of 14 genuine
 * searches carry one of them. Two details earn their keep:
 *   "lyric" is a PREFIX — ABBA's is "Official Lyric Video", singular, and an exact match
 *                         on "lyrics" would have thrown it away.
 *   "testo" is Italian  — half the library says Testo where YouTube's English results say
 *                         Lyrics; an English-only list would quietly discard exactly the
 *                         results he downloads most. The \b keeps "contesto" out.
 *   deliberately NOT "instrumental" / "base" / "backing track" — an instrumental has the
 *                         lead vocal stripped but NO words on screen, so it is singable only
 *                         if you already know the song by heart. Two of his 2,057 files say
 *                         instrumental and both are dance music. the owner, 2026-09-14: "we
 *                         don't need an instrumental. If anyone wants, he can download it as
 *                         a non-karaoke and non-lyrics" — i.e. by unticking the box. Do not
 *                         add it back without asking him.
 * The u modifier is not optional: without it the pattern is read as bytes and a title with
 * an accent can silently fail to match (the em-dash lesson, 2026-08-21).
 */
function kar_looks_karaoke(string $title, string $chan = ''): bool {
    // Title OR channel: "Karaoke Academy Italia" is a channel, and some channels never put
    // the word in the title at all.
    return (bool)preg_match('/karaoke|\blyric|\btesto/ui', $title . ' ' . $chan);
}

function kar_yt_search(string $query, int $limit = 30, bool $wantKaraoke = true): array {
    $q = trim(preg_replace('/\s+/u', ' ', $query));
    if ($q === '') return [];
    $limit = max(1, min(40, $limit));   // over-fetch: ask for 30, the page shows the dozen
                                        // that pass the filter. One request either way.
    $cfg = kar_cfg();
    $cookies = !empty($cfg['browser_cookies'])
        ? ' --cookies-from-browser ' . escapeshellarg((string)$cfg['browser_cookies']) : '';
    // With the box ticked YouTube is asked TWICE in the same call - the words + "karaoke" and the words + "lyrics" -
    // so lyric videos are no longer pushed out of the results (the person asked for both, 2026-10-23). Unticked = one plain search.
    // The word added to the query is the bigger lever of the two; the page filter only hides what came back.
    if ($wantKaraoke) {
        $per = max(10, min(25, intdiv($limit * 2 + 2, 3)));
        $searchArgs = escapeshellarg('ytsearch' . $per . ':' . $q . ' karaoke') . ' ' . escapeshellarg('ytsearch' . $per . ':' . $q . ' lyrics');
    } else {
        $searchArgs = escapeshellarg('ytsearch' . $limit . ':' . $q);
    }
    $cmd = escapeshellarg(kar_tool('yt-dlp'))
         . ' --no-warnings --flat-playlist --skip-download'
         . ' --print ' . escapeshellarg("%(id)s\t%(title)s\t%(duration)s\t%(channel)s\t%(playlist_index)s\t%(view_count)s")
         . $cookies . ' ' . $searchArgs . ' 2>/dev/null';
    $out = (string)@shell_exec($cmd);
    $rows = []; $batches = [[]]; $prevIx = PHP_INT_MAX;   // one batch per search; yt-dlp restarts playlist_index at 1 for each
    foreach (explode("\n", $out) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $p = explode("\t", $line);
        if (count($p) < 2 || $p[0] === '' || $p[0] === 'NA') continue;
        $ix = (isset($p[4]) && ctype_digit((string)$p[4])) ? (int)$p[4] : 0;
        if ($ix && $ix <= $prevIx && !empty($batches[count($batches) - 1])) $batches[] = [];
        if ($ix) $prevIx = $ix;
        $secs = (isset($p[2]) && is_numeric($p[2])) ? (int)$p[2] : 0;
        $chan = $p[3] ?? '';
        $batches[count($batches) - 1][] = [
            'id'    => $p[0],
            'url'   => 'https://www.youtube.com/watch?v=' . $p[0],
            'title' => $p[1],
            'secs'  => $secs,
            'len'   => $secs > 0 ? sprintf('%d:%02d', intdiv($secs, 60), $secs % 60) : '',
            'chan'  => $chan,
            'views' => (isset($p[5]) && is_numeric($p[5])) ? (int)$p[5] : 0,   // YouTube view count; 0 = not given
            // built from the id rather than asked for: always present, always valid
            'thumb' => 'https://i.ytimg.com/vi/' . $p[0] . '/mqdefault.jpg',
            // Full filenames, not display names: the page offers "sing ours", and that
            // request has to name a real file the catalogue will accept.
            'have'  => kar_have_matches($p[1]),
            // The filter INFORMS, it never decides alone: every row is kept and tagged, so
            // the page can say how many it is holding back and reveal them on a click.
            'ok'    => kar_looks_karaoke($p[1], $chan),
        ];
    }
    $seen = [];                                  // merge the batches one-for-one (karaoke, lyrics, karaoke, lyrics...), each video once
    $most = 0; foreach ($batches as $b) $most = max($most, count($b));
    for ($k = 0; $k < $most; $k++) foreach ($batches as $b) {
        if (isset($b[$k]) && !isset($seen[$b[$k]['id']])) { $seen[$b[$k]['id']] = 1; $rows[] = $b[$k]; }
    }
    return $rows;
}

/**
 * The guest QR, on top of the lyrics screen.
 *
 * The panel holding the QR is exclusive — opening it closes whatever else was open — so the
 * code was only ever on screen when the host was NOT running the party (the owner, 2026-09-14).
 * This parks it in the corner of the lyrics screen instead, where the whole room is already
 * looking, in its own borderless window.
 *
 * Deliberately NOT painted into the video: that would mean changing how the player builds the
 * picture, and the player is the one thing that must not fail mid-party. A separate window can
 * be closed on its own and the music carries on. It also has no IPC socket, so ⏹ Stop and the
 * mutual silencing — which only ever quit mpv through that socket — cannot take it down.
 *
 * --ontop alone is NOT enough: a window in true fullscreen gets its own macOS Space and an
 * ordinary floating window from another app vanishes behind it. --ontop-level=system raises it
 * above the menu-bar level (measured on macOS 26: layer 3 -> layer 26) and --on-all-workspaces
 * puts it on every Space.
 */
const KAR_QR_PNG = '/tmp/casai-guest-qr.png';
const KAR_QR_PID = '/tmp/casai-guest-qr.pid';

function kar_qr_hide(): void {
    $pid = (int)@file_get_contents(KAR_QR_PID);
    if ($pid > 1) @exec('kill ' . $pid . ' 2>/dev/null');
    @unlink(KAR_QR_PID);
}

function kar_qr_show(string $dataUrl): string {
    // The picture is drawn by the browser and sent here: this Mac has no QR library, and
    // adding one would be a dependency on every family machine.
    if (!preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) {
        throw new Exception('that is not a picture of a code');
    }
    $bytes = base64_decode($m[1], true);
    if ($bytes === false || strlen($bytes) < 64) throw new Exception('the picture did not decode');
    file_put_contents(KAR_QR_PNG, $bytes);

    // Size and place it against the lyrics window when one has been remembered, so the code
    // lands ON that screen and is big enough to scan from across a room.
    $pad = 24; $side = 240; $x = 60; $y = 60;
    $d = kar_cfg()['lyrics_window'] ?? null;
    if (is_array($d) && isset($d['x'], $d['y'], $d['w'], $d['h'], $d['scale'], $d['menubar'])) {
        $sc = (float)$d['scale'] ?: 1.0;
        $side = (int)max(200, min(460, round((float)$d['h'] * $sc * 0.22)));
        $x = (int)max(0, round(((float)$d['x'] + (float)$d['w']) * $sc) - $side - $pad);
        $y = (int)max(0, round(((float)$d['y'] - (float)$d['menubar']) * $sc) + $pad);
    }

    kar_qr_hide();
    $args = [kar_tool('mpv'), '--ontop', '--ontop-level=system', '--on-all-workspaces',
             '--no-border', '--no-osc', '--no-input-default-bindings',
             '--image-display-duration=inf', '--loop', '--really-quiet',
             '--geometry=' . $side . 'x' . $side . '+' . $x . '+' . $y, KAR_QR_PNG];
    $out = [];
    @exec(implode(' ', array_map('escapeshellarg', $args)) . ' >/dev/null 2>&1 & echo $!', $out);
    if (!empty($out[0])) file_put_contents(KAR_QR_PID, trim($out[0]));
    return $side . 'x' . $side . '+' . $x . '+' . $y;
}

function kar_lan_ip(): string {
    $out = [];
    // The interface actually carrying traffic, asked of the routing table rather
    // than guessed from a list of candidates.
    $iface = trim((string)@shell_exec("route -n get default 2>/dev/null | awk '/interface:/{print $2}'"));
    if ($iface !== '') {
        $ip = trim((string)@shell_exec('ipconfig getifaddr ' . escapeshellarg($iface) . ' 2>/dev/null'));
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    foreach (['en0', 'en1'] as $i) {
        $ip = trim((string)@shell_exec("ipconfig getifaddr $i 2>/dev/null"));
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    return $_SERVER['SERVER_ADDR'] ?? '127.0.0.1';
}

/** One-row settings, the standalone twin of casAI's karaoke_settings upsert. */
function kar_get_setting(string $k): string {
    return (string)kar_db()->query("SELECT v FROM karaoke_settings WHERE k=" . kar_db()->quote($k))->fetchColumn();
}
function kar_set_setting(string $k, string $v): void {
    kar_db()->prepare("INSERT INTO karaoke_settings (k,v) VALUES (?,?)
                       ON CONFLICT(k) DO UPDATE SET v=excluded.v")->execute([$k, $v]);
}

function kar_guest_url(string $token): string {
    $c = kar_cfg();
    // The port the page is REALLY being served on wins over the one written in the
    // settings. They are normally the same; when they are not, the settings file is the
    // one that is wrong, and believing it would print a QR code that answers nowhere.
    $port = (string)($_SERVER['SERVER_PORT'] ?? '') ?: (string)($c['port'] ?? '8899');
    $host = !empty($c['lan_host']) ? $c['lan_host'] : kar_lan_ip();
    return 'http://' . $host . ':' . $port . '/karaoke_guest.php?t=' . $token;
}

function kar_guest_token(bool $rotate = false): string {
    $db = kar_db();
    $tok = (string)$db->query("SELECT v FROM karaoke_settings WHERE k='guest_token'")->fetchColumn();
    if ($rotate || $tok === '') {
        $tok = bin2hex(random_bytes(8));
        $db->prepare("INSERT INTO karaoke_settings (k,v) VALUES ('guest_token',?)
                      ON CONFLICT(k) DO UPDATE SET v=excluded.v")->execute([$tok]);
    }
    return $tok;
}

/** Which version of the program this Mac is running, if it was installed from the
 *  internet. A copy put here by hand has no VERSION file, and says so. */
function kar_installed_version(): string {
    $m = kar_marker_path();
    $f = ($m ? dirname($m) : __DIR__) . '/VERSION';
    $v = is_file($f) ? trim((string)file_get_contents($f)) : '';
    return $v !== '' ? $v : 'installed by hand — no version recorded';
}

// ---------------------------------------------------------------------------
// LIST AND PITCH SHARING BETWEEN THE OWNER'S MACS — ON, FOR NAMED SINGERS ONLY
// ---------------------------------------------------------------------------
//
// History. From 2026-09-20 to 2026-12-11 every Mac kept its own lists and nothing travelled:
// the old sync trusted 439 stale "remove" notes and one run would have wiped 95% of another
// Mac's lists. On 2026-12-11 the owner asked for it back, for HIS OWN lists only: "the list
// gets synchronized, and the pitches get synchronized as well ... the last change is in
// charge, and everybody also changes with it". Other singers stay per Mac.
//
// How it works (all of it below; nothing else in the program knows about it):
//   * Switched on by ONE file in the shared Drive folder "@ Cantoria sync" INSIDE the songs
//     folder (see kar_sync_dir() for why inside): sync_settings.json = {"singers": [...], "max_removals": 5}. A Mac that
//     does not share that Drive folder (a friend's Mac with its own songs) never sees it,
//     so it never syncs. No file → this whole section does nothing.
//   * Each Mac keeps a journal (data/sync_state.json): for every list entry and every saved
//     pitch of those singers, its value and WHEN it last changed (unix time). A change is
//     found by comparing the database with the journal, so every way of editing a list
//     (A/B/C letters, arrows, Save pitch, clear a list, delete a song) is covered without
//     touching those code paths.
//   * Each Mac writes ONLY its own file, "@ Cantoria sync/lists-<this Mac>.json", and reads
//     the others'. Per entry, the newest change wins. A removal is a dated note, so it wins
//     only if it is newer than the add or move it would undo.
//   * The brake: if a merge would remove more than max_removals entries at once (songs off a
//     list, or saved pitches),
//     nothing is applied; data/sync_warning.json is written and the page shows a bar with
//     two choices (take them off here too / keep them and put them back everywhere).
//   * Before anything is applied, the database is backed up to data/backups/ (last 30 kept).
//   * First run on a Mac: "@ Cantoria sync/baseline.json" (the lists every Mac was given on
//     2026-12-11) is the starting journal. Anything that differs from it counts as a change
//     made here — EXCEPT a song missing here, which is NOT treated as a removal (a Mac that
//     simply never had a song must not wipe it from the others).

/** The shared folder, only if sharing is switched on. Never created by the program.
 *  It lives INSIDE the songs folder ("@ Cantoria sync"): a Mac keeps its songs folder
 *  "Available offline", so Google Drive downloads every new sync file there by itself. In a
 *  folder that is not kept offline the Cantoria server cannot fetch a changed file (macOS
 *  lets only some programs download from Drive) — that stalled the first rollout,
 *  2026-12-11. The old sibling folder "@ Karaoke Sync" is still read if the new one is absent. */
function kar_sync_dir(): ?string {
    if (!kar_is_local()) return null;
    foreach ([kar_songs_dir() . '/@ Cantoria sync', dirname(kar_songs_dir()) . '/@ Karaoke Sync'] as $d) {
        if (is_file($d . '/sync_settings.json')) return $d;
    }
    return null;
}

function kar_sync_settings(string $dir): array {
    $s = @json_decode((string)@file_get_contents($dir . '/sync_settings.json'), true);
    if (!is_array($s)) return [];
    $singers = array_values(array_filter(array_map('strval', (array)($s['singers'] ?? [])), 'strlen'));
    return ['singers' => $singers, 'max_removals' => max(0, (int)($s['max_removals'] ?? 5))];
}

/** This Mac's name, used only to name its own file in the shared folder. */
function kar_machine(): string {
    $c = kar_cfg();
    $n = (string)($c['machine'] ?? '');
    if ($n === '') $n = trim((string)@shell_exec('scutil --get ComputerName 2>/dev/null'));
    if ($n === '') $n = (string)gethostname();
    $n = preg_replace('/[^A-Za-z0-9 _-]/', '', $n);
    return trim($n) !== '' ? trim($n) : 'this-Mac';
}

/** What the database holds right now for the shared singers.
 *  best:  "person\x1ffile" => [tier, pos]      pitch: "person\x1ffile" => pitch */
function kar_sync_local(PDO $db, array $singers): array {
    $best = []; $pitch = [];
    if (!$singers) return ['best' => $best, 'pitch' => $pitch];
    $in = implode(',', array_fill(0, count($singers), '?'));
    $st = $db->prepare("SELECT person, filename, tier, pos FROM karaoke_best WHERE person IN ($in)");
    $st->execute($singers);
    foreach ($st as $r) $best[$r['person'] . "\x1f" . kar_nfc($r['filename'])] = [(int)($r['tier'] ?: 1), (int)$r['pos']];
    $st = $db->prepare("SELECT person, filename, pitch FROM karaoke_pitches_singer WHERE person IN ($in)");
    $st->execute($singers);
    foreach ($st as $r) $pitch[$r['person'] . "\x1f" . kar_nfc($r['filename'])] = (int)$r['pitch'];
    return ['best' => $best, 'pitch' => $pitch];
}

/** A journal/file side: kind => key => [value|null, time]. Bad shapes are dropped. */
function kar_sync_read(string $f): ?array {
    if (!is_file($f)) return null;
    $j = @json_decode((string)@file_get_contents($f), true);
    if (!is_array($j)) return null;
    $out = ['best' => [], 'pitch' => []];
    foreach (['best', 'pitch'] as $k) {
        foreach ((array)($j[$k] ?? []) as $key => $e) {
            if (!is_array($e) || count($e) !== 2 || !is_numeric($e[1])) continue;
            // Keys are compared in one accent form (kar_nfc); files written before 2026-12-14
            // may hold either form, so fold them here and keep the newer of any pair.
            $key = (string)$key; $parts = explode("\x1f", $key, 2);
            if (count($parts) === 2) $key = $parts[0] . "\x1f" . kar_nfc($parts[1]);
            $e = [$e[0], (int)$e[1]];
            if (!isset($out[$k][$key]) || kar_sync_beats($e, $out[$k][$key])) $out[$k][$key] = $e;
        }
    }
    return $out;
}

function kar_sync_write(string $f, array $state, array $extra = []): bool {
    $tmp = $f . '.tmp-' . getmypid();
    $j = json_encode($extra + ['best' => $state['best'], 'pitch' => $state['pitch']], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($j === false || @file_put_contents($tmp, $j) === false) return false;
    return @rename($tmp, $f);
}

/** Does entry a beat entry b? Newer wins; on a tie, present beats removed, then a fixed order. */
function kar_sync_beats(array $a, array $b): bool {
    if ($a[1] !== $b[1]) return $a[1] > $b[1];
    if (($a[0] === null) !== ($b[0] === null)) return $a[0] !== null;
    return strcmp(json_encode($a[0]), json_encode($b[0])) > 0;
}

function kar_sync_backup(): void {
    $src = kar_data_dir() . '/karaoke.sqlite';
    $dir = kar_data_dir() . '/backups';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    @copy($src, $dir . '/before-sync-' . date('Y-m-d_His') . '.sqlite');
    $old = glob($dir . '/before-sync-*.sqlite') ?: [];
    sort($old);
    while (count($old) > 30) @unlink(array_shift($old));
}

/** Kept for the callers in karaoke_api.php; the journal finds removals by itself. */
function kar_sync_record_removal(PDO $db, string $kind, string $k1, string $k2 = ''): void {
}

/** The warning the page shows when the brake stopped a sync, or null. */
function kar_sync_warning(): ?array {
    if (!kar_sync_dir()) return null;
    $w = @json_decode((string)@file_get_contents(kar_data_dir() . '/sync_warning.json'), true);
    return is_array($w) ? $w : null;
}

/**
 * One sync pass. Throttled to once a minute unless $force (after an edit on this Mac).
 * $decision: '' normally; 'allow' = apply the removals the brake held back; 'keep' = keep
 * this Mac's entries and make them the newest, so they go back onto the other Macs.
 * Returns true if anything was applied here.
 */
function kar_sync(PDO $db, bool $force = false, string $decision = ''): bool {
    $dir = kar_sync_dir();
    if (!$dir) return false;
    $set = kar_sync_settings($dir);
    if (empty($set['singers'])) return false;              // settings not readable yet, or nobody named
    $data = kar_data_dir();
    $last = $data . '/sync_last';
    if (!$force && $decision === '' && is_file($last) && time() - (int)@filemtime($last) < 60) return false;
    $lk = @fopen($data . '/sync.lock', 'c');
    if (!$lk || !flock($lk, LOCK_EX | LOCK_NB)) return false;   // another request is syncing
    @touch($last);
    try {
        kar_fix_name_forms($db);
        $now = time();
        $me = kar_machine();
        $local = kar_sync_local($db, $set['singers']);
        $jfile = $data . '/sync_state.json';
        $journal = kar_sync_read($jfile);
        $first = $journal === null;
        if ($first) {
            // ⚠ A first pass WITHOUT the baseline would stamp every entry on this Mac as brand new
            // and override everyone's later changes (happened on 2026-12-11 when the baseline was
            // still "online only" on a Mac). No readable baseline → do nothing this time.
            if (is_file($dir . '/baseline.json')) {
                $journal = kar_sync_read($dir . '/baseline.json');
                if ($journal === null) return false;
            } else {
                $journal = ['best' => [], 'pitch' => []];
            }
        }

        // 1. What changed on THIS Mac since the last pass.
        foreach (['best', 'pitch'] as $k) {
            $keys = array_unique(array_merge(array_keys($local[$k]), array_keys($journal[$k])));
            foreach ($keys as $key) {
                $person = explode("\x1f", $key, 2)[0];
                if (!in_array($person, $set['singers'], true)) { unset($journal[$k][$key]); continue; }
                $lv = $local[$k][$key] ?? null;
                $jv = $journal[$k][$key][0] ?? null;
                if ($lv === $jv) continue;
                if ($lv === null && $first) continue;          // never had it here ≠ removed it
                $journal[$k][$key] = [$lv, $now];
            }
        }
        if ($decision === 'keep') {
            // Re-stamp what the brake was about to remove, so this Mac's copy wins everywhere.
            $w = kar_sync_warning();
            foreach ((array)($w['keys'] ?? []) as $rk) {
                [$k, $key] = array_pad(explode("\x1e", (string)$rk, 2), 2, '');
                if (isset($local[$k][$key])) $journal[$k][$key] = [$local[$k][$key], $now];
            }
        }

        // 2. Merge with every other Mac's file: newest change wins, entry by entry.
        $merged = $journal; $from = [];
        $others = [];
        foreach (glob($dir . '/lists-*.json') ?: [] as $f) {
            if (basename($f) === 'lists-' . $me . '.json') continue;
            $o = kar_sync_read($f);
            // A file this Mac cannot read yet (still downloading, or "online only"): skip the
            // whole pass rather than merge with part of the picture. The next pass tries again.
            if ($o === null) { @file_put_contents($data . '/sync_unreadable', basename($f) . ' ' . date('c')); return false; }
            $others[$f] = $o;
        }
        @unlink($data . '/sync_unreadable');
        foreach ($others as $f => $o) {
            $who = substr(basename($f, '.json'), 6);
            foreach (['best', 'pitch'] as $k) {
                foreach ($o[$k] as $key => $e) {
                    if (!in_array(explode("\x1f", $key, 2)[0], $set['singers'], true)) continue;
                    if (!isset($merged[$k][$key]) || kar_sync_beats($e, $merged[$k][$key])) {
                        $merged[$k][$key] = $e; $from[$k][$key] = $who;
                    }
                }
            }
        }

        // 3. What would change here, and the brake.
        $ops = ['best' => [], 'pitch' => []]; $removals = [];
        foreach (['best', 'pitch'] as $k) {
            foreach ($merged[$k] as $key => $e) {
                $lv = $local[$k][$key] ?? null;
                if ($e[0] === $lv) continue;
                if ($k === 'best' && is_array($e[0]) && is_array($lv) && $e[0] == $lv) continue;
                $ops[$k][$key] = $e[0];
                if ($e[0] === null) $removals[$k . "\x1e" . $key] = $from[$k][$key] ?? '';
            }
        }
        $wfile = $data . '/sync_warning.json';
        if (count($removals) > $set['max_removals'] && $decision !== 'allow' && $decision !== 'keep') {
            $songs = [];
            foreach (array_keys($removals) as $rk) { [$k, $key] = explode("\x1e", $rk, 2); [$p, $f] = explode("\x1f", $key, 2); $songs[] = $p . ': ' . $f . ($k === 'pitch' ? ' (saved pitch)' : ''); }
            @file_put_contents($wfile, json_encode(['at' => date('Y-m-d H:i'), 'count' => count($removals),
                'from' => array_values(array_unique(array_filter($removals))), 'songs' => $songs,
                'keys' => array_keys($removals)], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            // Hold the removals back, but still share this Mac's own changes and take the rest.
            foreach (array_keys($removals) as $rk) { [$k, $key] = explode("\x1e", $rk, 2); unset($ops[$k][$key]); $merged[$k][$key] = $journal[$k][$key] ?? [$local[$k][$key], 0]; }
        } else {
            @unlink($wfile);
        }

        // 4. Apply (after a backup), then remember the result.
        $applied = false;
        if ($ops['best'] || $ops['pitch']) {
            kar_sync_backup();
            $db->beginTransaction();
            try {
                // Keys are in one accent form; the database holds this library's own spelling.
                $byNfc = []; foreach (kar_songs() as $lf) $byNfc[kar_nfc($lf)] = $lf;
                $realF = function (string $p, string $f, string $table) use ($db, $byNfc) {
                    $st = $db->prepare("SELECT filename FROM $table WHERE person = ?");
                    $st->execute([$p]);
                    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $have) { if (kar_nfc($have) === $f) return $have; }
                    return $byNfc[$f] ?? $f;
                };
                $up = $db->prepare("INSERT INTO karaoke_best (person, filename, tier, pos) VALUES (?, ?, ?, ?)
                                    ON CONFLICT(person, filename) DO UPDATE SET tier = excluded.tier, pos = excluded.pos");
                $del = $db->prepare("DELETE FROM karaoke_best WHERE person = ? AND filename = ?");
                foreach ($ops['best'] as $key => $v) {
                    [$p, $f] = explode("\x1f", $key, 2);
                    $f = $realF($p, $f, 'karaoke_best');
                    if ($v === null) $del->execute([$p, $f]);
                    else $up->execute([$p, $f, (int)$v[0], (int)$v[1]]);
                }
                $pu = $db->prepare("INSERT INTO karaoke_pitches_singer (person, filename, pitch) VALUES (?, ?, ?)
                                    ON CONFLICT(person, filename) DO UPDATE SET pitch = excluded.pitch,
                                    updated_at = datetime('now','localtime')");
                $pd = $db->prepare("DELETE FROM karaoke_pitches_singer WHERE person = ? AND filename = ?");
                foreach ($ops['pitch'] as $key => $v) {
                    [$p, $f] = explode("\x1f", $key, 2);
                    $f = $realF($p, $f, 'karaoke_pitches_singer');
                    if ($v === null) $pd->execute([$p, $f]);
                    else $pu->execute([$p, $f, (int)$v]);
                }
                $db->commit();
                $applied = true;
            } catch (Throwable $e) {
                $db->rollBack();
                return false;                     // journal untouched: the next pass tries again
            }
        }
        // Write only when something changed: Drive uploads every write, and the page polls
        // all evening.
        $own = $dir . '/lists-' . $me . '.json';
        $same = !$first && !$applied && $merged == kar_sync_read($jfile) && $merged == kar_sync_read($own);
        if (!$same) {
            kar_sync_write($jfile, $merged);
            kar_sync_write($own, $merged, ['machine' => $me, 'written_at' => date('c'), 'singers' => $set['singers']]);
        }
        return $applied;
    } finally {
        flock($lk, LOCK_UN);
        fclose($lk);
    }
}

// ---------------------------------------------------------------------------
// Shared read helpers — the page uses these in BOTH modes
// ---------------------------------------------------------------------------

/** Best lists keyed by person, alphabetical, starting from whatever this install seeds. */
/** Who is in the singer dropdown before anybody has starred a song.
 *  This is DATA, not code — the same reason the Mac list became a table. A household's
 *  names have no business being written into a program other households run; a fresh
 *  install starts with nobody and fills up as people are added.
 *    server    — the karaoke_settings row 'default_singers' (comma separated)
 *    local     — the "singers" key in karaoke_standalone.json                        */
function kar_best_seed(?PDO $db = null): array {
    if (kar_is_local()) {
        $c = kar_cfg();
        return (!empty($c['singers']) && is_array($c['singers'])) ? array_values($c['singers']) : [];
    }
    if (!$db) return [];
    try {
        $v = (string)$db->query("SELECT v FROM karaoke_settings WHERE k='default_singers'")->fetchColumn();
    } catch (Throwable $e) { return []; }
    return $v === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $v)), 'strlen'));
}

/** Each entry is [filename, tier] - tier 1/2/3 (the owner, 2026-09-27), so a singer's own Best
 *  list can be narrowed to just their favorites instead of searching everything at once. */
/**
 * Put one singer's list (one tier) in the order he chose. $order is the names IN THE ORDER he wants them, as the page shows
 * them. Anything on that list the page did not mention (a song this Mac hides because its file is not in this library) keeps
 * its relative place, after the named ones - nothing is ever lost. Returns the final order of the whole tier.
 */
function kar_best_reorder(PDO $db, string $person, int $tier, array $order): array {
    $st = $db->prepare('SELECT filename FROM karaoke_best WHERE person = ? AND tier = ? ORDER BY pos, filename');
    $st->execute([$person, $tier]);
    $have = $st->fetchAll(PDO::FETCH_COLUMN);
    $haveSet = array_flip($have);
    $final = []; $seen = [];
    foreach ($order as $f) { $f = (string)$f; if (isset($haveSet[$f]) && !isset($seen[$f])) { $final[] = $f; $seen[$f] = true; } }
    foreach ($have as $f) { if (!isset($seen[$f])) { $final[] = $f; $seen[$f] = true; } }
    $up = $db->prepare('UPDATE karaoke_best SET pos = ? WHERE person = ? AND filename = ? AND tier = ?');
    $db->beginTransaction();
    try { foreach ($final as $i => $f) $up->execute([$i + 1, $person, $f, $tier]); $db->commit(); }
    catch (Throwable $e) { $db->rollBack(); throw $e; }
    return $final;
}

function kar_best_lists(PDO $db): array {
    $out = [];
    foreach (kar_best_seed($db) as $person) $out[(string)$person] = [];
    try {
        foreach ($db->query("SELECT person, filename, tier FROM karaoke_best ORDER BY person, tier, pos, filename") as $r) {
            $out[$r['person']][] = [$r['filename'], (int)($r['tier'] ?: 1)];
        }
    } catch (Throwable $e) { /* table missing → empty lists, page still works */ }
    // A Mac keeps its OWN lists, but its songs arrive from the shared library: when a song is deleted somewhere else (the quality clean-up of 2026-10-05) the file disappears
    // here while the list still names it - and Play then says "not there" (the owner, Kitchen Mac, Gianni Morandi 'La fisarmonica'). So a list entry whose file is not in this Mac's
    // library is HIDDEN (never deleted: if the songs folder is merely offline or still syncing, nothing is lost and the entries come back). Skipped when the library looks empty.
    if (function_exists('kar_is_local') && kar_is_local()) {
        try {
            $have = [];
            foreach (kar_songs() as $f) { $f = (string)$f; $have[$f] = true; if (class_exists('Normalizer')) { $have[Normalizer::normalize($f, Normalizer::FORM_C)] = true; $have[Normalizer::normalize($f, Normalizer::FORM_D)] = true; } }
            if (count($have) >= 50) {
                foreach ($out as $person => $rows) {
                    $out[$person] = array_values(array_filter($rows, function ($r) use ($have) { $f = (string)$r[0]; return isset($have[$f]) || (class_exists('Normalizer') && isset($have[Normalizer::normalize($f, Normalizer::FORM_C)])); }));
                }
            }
        } catch (Throwable $e) { /* never break the page over this */ }
    }
    uksort($out, 'strcasecmp');
    return $out;
}

/** Whose Best list the page opens on. The seeded name if it is there (so casAI still
 *  opens on Claude, not on whoever happens to sort first), otherwise the first real
 *  person, otherwise nobody — which a brand-new Mac legitimately is. */
function kar_best_default(array $lists, ?PDO $db = null): string {
    foreach (kar_best_seed($db) as $person) {
        if (isset($lists[(string)$person])) return (string)$person;
    }
    return $lists ? (string)array_key_first($lists) : '';
}

function kar_pitch_map(PDO $db): array {
    $out = [];
    try {
        foreach ($db->query("SELECT filename, pitch FROM karaoke_pitches") as $r) {
            $out[$r['filename']] = (int)$r['pitch'];
        }
    } catch (Throwable $e) { $out = []; }
    return $out;
}

/** Every singer's own pitch overrides, nested by person - same shape idea as kar_best_lists(),
 *  loaded once at page load so switching singers needs no round trip (the owner, 2026-09-28:
 *  "the pitch be associated with a singer only and not all of them"). */
function kar_pitch_map_by_singer(PDO $db): array {
    $out = [];
    try {
        foreach ($db->query("SELECT person, filename, pitch FROM karaoke_pitches_singer") as $r) {
            $out[$r['person']][$r['filename']] = (int)$r['pitch'];
        }
    } catch (Throwable $e) { $out = []; }
    return $out;
}

/**
 * 🆕 New: downloads of the last 5 days, newest first, intersected with the live
 * catalog so a renamed-out or removed file never shows as a ghost.
 *
 * THE DUPLICATE COLUMN HEALS ITSELF (the owner, 2026-09-20).  dup_note is written once at
 * download time, which is right — the finding has to survive until he sits down to review
 * days later.  But when the RULE changes, every stored note is suddenly wrong, and on
 * 2026-09-20 they were: "Un albero di trenta piani" was flagged against "Per averti",
 * "Torna A Surriento" against Richard Marx.  They also named files from before the 18 Sep
 * library rename, so they were stale twice over.
 * So each row records WHICH rule wrote it.  A row written under an older rule is
 * recomputed here, once, and stored — which also reaches the Macs that nobody can log
 * into.  Bump KAR_DUP_RULE whenever kar_dup_same() changes and every machine repairs
 * itself on its next page load.
 * It compares the FILE against the rest of the catalog, not the old YouTube title: by now
 * the song has his own name, and the question he is actually asking at review time is
 * "do I already have this one under a different name?"
 */
function kar_new_downloads(PDO $db, array $catalog): array {
    $new = []; $dup = [];
    // A song stays on the bench until he presses Checked (the owner, 2026-12-24: "leave it there until we check it"; was 5 days).
    // The fixed start date is what was on the bench that day, so no Mac suddenly gets its whole download history back.
    $cut = "'2026-12-19'";
    $set = array_flip($catalog);
    $redo = [];
    try {
        // reviewed_at IS NULL: 🆕 New is a review BENCH, not an archive. Once he has done
        // the due diligence on a song it leaves the bench on his word rather than waiting
        // out the 30 days (the owner, 2026-09-20: "rather than waiting a month for the songs
        // to stay there when I already did the due diligence"). The song itself is never
        // touched - it stays in the song database exactly as it was.
        $q = $db->query("SELECT filename, dup_note, dup_rule FROM karaoke_downloads
                         WHERE status='Done' AND filename IS NOT NULL AND done_at > $cut
                           AND reviewed_at IS NULL
                         ORDER BY done_at DESC");
        foreach ($q as $r) {
            if (isset($set[$r['filename']]) && !in_array($r['filename'], $new, true)) {
                $new[] = $r['filename'];
                if (($r['dup_rule'] ?? '') !== KAR_DUP_RULE) {
                    $redo[] = $r['filename'];
                } elseif (!empty($r['dup_note'])) {
                    $dup[$r['filename']] = $r['dup_note'];
                }
            }
        }
    } catch (Throwable $e) { return [[], []]; }

    // Repair at most a handful per load, so a long backlog can never stall the page —
    // whatever is left heals on the next one.
    foreach (array_slice($redo, 0, 12) as $f) {
        try {
            $hits = kar_dup_scan($f, 3, $catalog, $f);
            $note = $hits ? implode(' · ', array_map(
                static fn($h) => pathinfo($h, PATHINFO_FILENAME), $hits)) : null;
            if ($note !== null) $note = mb_substr($note, 0, 390);
            $st = $db->prepare("UPDATE karaoke_downloads SET dup_note = ?, dup_rule = ?
                                WHERE filename = ?");
            $st->execute([$note, KAR_DUP_RULE, $f]);
            if ($note !== null) $dup[$f] = $note;
        } catch (Throwable $e) { /* a repair that fails just waits for the next load */ }
    }
    return [$new, $dup];
}
