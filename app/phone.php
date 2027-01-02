<?php
// Cantoria on the iPhone (the owner, 2026-12-24). The iPad's Cantoria (pocket.php) redone for a small screen, with ONE difference: nothing is stored on the phone -
// every song plays straight from the server copy (/srv/cantoria_ipad), so it needs Wi-Fi or mobile data. The A B C lists are the casAI lists as they are now
// (read live, and written there when a letter is tapped). Repertoires live on the phone, as they do on the iPad. For the owner only. pocket.php and the Mac are untouched.
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
$ROOT  = getenv('POCKET_ROOT') ?: '/srv/cantoria_ipad';   // POCKET_ROOT / POCKET_DIRECT / PHONE_TEST are for testing on the laptop only
$TEST  = (bool)getenv('PHONE_TEST');                      // no database: lists come from the catalog file and nothing is written
const PH_OWNER = 1;                                       // app_users.id - only for him for now
const PH_PASS  = 'iPhone (owner)';                        // the name his phone's pass carries on /pocket_devices.php, where it can be revoked

// LOCAL (the owner, 2026-12-25: "we would not be dependent on the server"): a standalone Cantoria serves this same page to its own phone, from its own songs and
// lists. Told apart by the marker file every standalone has; the casAI server never has one, so nothing below changes there.
$LOCAL = is_file(__DIR__ . '/karaoke_standalone.json');
if ($LOCAL) require_once __DIR__ . '/karaoke_backend.php';
function ph_local_songs() {                                // id => file name in this computer's own song folder
    static $m = null; if ($m !== null) return $m;
    $m = []; foreach (kar_songs() as $f) if (strtolower(pathinfo($f, PATHINFO_EXTENSION)) === 'mp4') $m[ph_id($f)] = $f;
    return $m;
}
function ph_local_baked() {                                // id => the pitch-changed versions this computer has already made (folder named "pitch_folder" in the marker file)
    static $m = null; if ($m !== null) return $m;
    $m = [];
    foreach ((array)(kar_cfg()['pitch_folder'] ?? []) as $dir) {   // one folder, or several
        $dir = rtrim((string)$dir, '/');
        $j = $dir !== '' ? json_decode((string)@file_get_contents("$dir/manifest.json"), true) : null;
        foreach ((array)($j['songs'] ?? []) as $name => $e) {
            if (($e['kind'] ?? '') === 'original' || (int)($e['pitch'] ?? 0) === 0 || empty($e['ok']) || !is_file("$dir/$name")) continue;
            $song = ph_id($e['song']);
            if (isset(ph_local_songs()[$song])) $m[ph_id('baked|' . $name)] = ['song' => $song, 'pitch' => (int)$e['pitch'], 'path' => "$dir/$name"];
        }
    }
    return $m;
}
function ph_parse($file) {                                 // "Artist - Title (Karaoke) CSG Mike (0).mp4", as scripts/pocket_catalog.py reads it
    $stem = pathinfo(ph_nfc($file), PATHINFO_FILENAME);
    if (strpos($stem, ' - ') === false) return ['artist' => '', 'title' => $stem, 'version' => ''];
    list($artist, $rest) = explode(' - ', $stem, 2);
    if (preg_match('/\s*\((Karaoke|Lyrics|Original)\)/i', $rest, $m, PREG_OFFSET_CAPTURE)) { $title = substr($rest, 0, $m[0][1]); $ver = ucfirst(strtolower($m[1][0])); }
    else { $title = preg_replace('/(\s*\(-?\d+\))+\s*$/', '', $rest); $ver = ''; }
    return ['artist' => trim($artist), 'title' => trim($title) ?: trim($rest), 'version' => $ver];
}
function ph_send($path) {                                  // a song from this computer, in pieces as the iPhone asks for them
    $size = filesize($path); $from = 0; $to = $size - 1;
    if (preg_match('/^bytes=(\d*)-(\d*)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') $from = max(0, $size - (int)$m[2]); else { $from = (int)$m[1]; if ($m[2] !== '') $to = min($to, (int)$m[2]); }
        if ($from > $to) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
        http_response_code(206); header("Content-Range: bytes $from-$to/$size");
    }
    header('Accept-Ranges: bytes'); header('Content-Length: ' . ($to - $from + 1));
    set_time_limit(0); $h = fopen($path, 'rb'); fseek($h, $from);
    for ($left = $to - $from + 1; $left > 0 && !feof($h) && !connection_aborted(); $left -= strlen($chunk)) { $chunk = fread($h, min(262144, $left)); echo $chunk; flush(); }
    fclose($h); exit;
}

function ph_db() {
    global $LOCAL; if ($LOCAL) return kar_db();
    static $db = null; if ($db) return $db;
    $cfg = require dirname(__DIR__) . '/config/database.php';
    $db = new PDO("mysql:host={$cfg['host']};dbname={$cfg['database']};charset={$cfg['charset']}", $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    return $db;
}
function ph_nfc($s) { return class_exists('Normalizer') ? (Normalizer::normalize($s, Normalizer::FORM_C) ?: $s) : $s; }
function ph_id($file) { return substr(sha1(ph_nfc($file)), 0, 10); }   // the same id scripts/pocket_catalog.py gives a song
function ph_json($a) { header('X-Phone: 1'); header('Content-Type: application/json'); header('Cache-Control: no-store'); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }

// ---- who may open it: the owner, signed in to casAI - or his iPhone, which keeps a pass for a year after he has signed in on it once. The pass opens THIS page only. ----
$uid = (int)($_SESSION['user_id'] ?? 0);
$pass = false;
$tok = (string)($_COOKIE['pk_phone'] ?? '');
if ($LOCAL && isset($_GET['icon'])) {                      // the microphone picture for the Home Screen (the one inside karaoke.php); iOS fetches it on its own, so no key
    $home = is_file(__DIR__ . '/karaoke.php') ? __DIR__ : rtrim((string)(kar_cfg()['worker_home'] ?? ''), '/');
    $src = (string)@file_get_contents("$home/karaoke.php");
    if (preg_match("/kar_icon'\\] \\?\\? ''\\) === 'touch'.*?base64_decode\\(\\s*((?:'[A-Za-z0-9+\\/=]*'\\s*\\.?\\s*)+)\\)/s", $src, $m)) {
        header('Content-Type: image/png'); echo base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $m[1])); exit;
    }
    http_response_code(404); exit;
}
if ($LOCAL) {                                              // this computer's own phone key: asked once in the address, then kept
    $kf = kar_data_dir() . '/phone_key';
    if (!is_file($kf)) { file_put_contents($kf, bin2hex(random_bytes(16))); chmod($kf, 0600); }
    $key = trim((string)file_get_contents($kf));
    $pass = $key !== '' && (hash_equals($key, (string)($_GET['k'] ?? '')) || hash_equals($key, (string)($_COOKIE['pk_local'] ?? '')));
    if (!$pass) { http_response_code(403); header('Content-Type: text/plain'); echo 'Open Cantoria with the phone link from this computer.'; exit; }
    if (isset($_GET['k'])) setcookie('pk_local', $key, ['expires' => time() + 365 * 86400, 'path' => '/phone.php', 'httponly' => true, 'samesite' => 'Lax']);
}
if (!$LOCAL && !$TEST && preg_match('/^[0-9a-f]{64}$/', $tok)) {
    try {
        $q = ph_db()->prepare("SELECT id, last_seen FROM karaoke_pocket_devices WHERE token_hash = ? AND name = ? AND revoked_at IS NULL");
        $q->execute([hash('sha256', $tok), PH_PASS]);
        if ($row = $q->fetch(PDO::FETCH_ASSOC)) {
            $pass = true;
            if (!$row['last_seen'] || strtotime($row['last_seen']) < time() - 300) ph_db()->prepare('UPDATE karaoke_pocket_devices SET last_seen = NOW() WHERE id = ?')->execute([$row['id']]);
        }
    } catch (Throwable $e) { $pass = false; }
}
if (!$TEST && !$pass && $uid !== PH_OWNER) {
    if ($uid) { http_response_code(403); header('Content-Type: text/plain'); echo 'Cantoria on the iPhone is not open to this account yet.'; exit; }
    if (isset($_GET['catalog']) || isset($_GET['lists']) || isset($_GET['m']) || isset($_GET['save'])) { http_response_code(401); exit; }
    $_SESSION['login_back'] = '/phone.php'; header('Location: /login.php'); exit;
}

if (isset($_GET['sw'])) {                                  // keeps the page, song list and A B C on the phone, so Cantoria opens with no connection
    session_write_close();
    header('Content-Type: application/javascript'); header('Cache-Control: no-cache');
    echo <<<'JS'
const C = 'phone-shell-v1', URLS = ['/phone.php', '/phone.php?catalog=1', '/phone.php?lists=1'];
const okApp = r => r && r.ok && !r.redirected && r.headers.get('X-Phone') === '1';
async function precache() { const c = await caches.open(C); for (const u of URLS) { try { const r = await fetch(u, { credentials: 'same-origin', cache: 'no-store' }); if (okApp(r)) await c.put(u, r); } catch (err) {} } }
self.addEventListener('install', e => { e.waitUntil(precache()); self.skipWaiting(); });
self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));
self.addEventListener('fetch', e => {
  const u = new URL(e.request.url);
  if (u.origin !== location.origin || u.pathname !== '/phone.php' || e.request.method !== 'GET') return;
  if (u.searchParams.has('m') || u.searchParams.has('sw')) return;          // saved songs are read by the page itself
  const key = u.searchParams.has('catalog') ? URLS[1] : u.searchParams.has('lists') ? URLS[2] : URLS[0];
  e.respondWith((async () => {
    const c = await caches.open(C), hit = await c.match(key);
    try {                                                                    // the newest from casAI first; a weak party Wi-Fi gets 5 seconds
      const r = await (hit ? Promise.race([fetch(e.request), new Promise((ok, no) => setTimeout(() => no(new Error('slow')), 5000))]) : fetch(e.request));
      if (okApp(r)) { await c.put(key, r.clone()); return r; }
      return r.status >= 500 && hit ? hit : r;                               // a sign-in page is passed through, so he can sign in
    } catch (err) { return hit || new Response('No connection, and Cantoria is not saved on this phone yet.', { status: 503 }); }
  })());
});
JS;
    exit;
}
if ($LOCAL && isset($_GET['catalog'])) {
    session_write_close(); $songs = [];
    foreach (ph_local_songs() as $id => $f) $songs[] = ['id' => (string)$id, 'file' => ph_nfc($f), 'size' => (int)@filesize(kar_songs_dir() . '/' . $f)] + ph_parse($f);
    $baked = [];
    foreach (ph_local_baked() as $id => $b) $baked[] = ['id' => (string)$id, 'song' => (string)$b['song'], 'pitch' => $b['pitch'], 'size' => (int)@filesize($b['path'])];
    ph_json(['built_at' => date('c'), 'songs' => $songs, 'baked' => $baked, 'singers' => new stdClass()]);
}
if ($LOCAL && isset($_GET['m'])) {
    $id = (string)$_GET['m']; $f = ph_local_songs()[$id] ?? '';
    $path = $f !== '' ? kar_songs_dir() . '/' . $f : (ph_local_baked()[$id]['path'] ?? '');
    if ($path === '') { http_response_code(404); exit; }
    session_write_close(); header('Content-Type: video/mp4'); ph_send($path);
}
// YouTube on the phone, standalone only: this computer searches and downloads, exactly as its own Cantoria page does (same queues, same worker).
if ($LOCAL && isset($_GET['yt'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || empty($_SERVER['HTTP_X_CANTORIA_PHONE'])) { http_response_code(400); exit; }
    session_write_close();
    $db = kar_db(); $op = (string)$_GET['yt'];
    $work = function () {                                  // start the computer's worker (the one beside this page, or the Cantoria named "worker_home")
        $home = is_file(__DIR__ . '/karaoke_worker.php') ? __DIR__ : rtrim((string)(kar_cfg()['worker_home'] ?? ''), '/');
        $lock = kar_data_dir() . '/worker.lock';
        if (!is_file("$home/karaoke_worker.php") || (is_file($lock) && time() - (int)@filemtime($lock) < 2400)) return;
        @touch($lock);
        @exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$home/karaoke_worker.php") . ' ' . escapeshellarg("$home/karaoke_standalone.json") . ' >/dev/null 2>&1 &');
    };
    if ($op === 'search') {
        $qq = trim((string)($_POST['q'] ?? ''));
        if ($qq === '' || mb_strlen($qq) > 120) ph_json(['ok' => false, 'error' => 'Type the singer or the song.']);
        $db->prepare("INSERT INTO karaoke_searches (query, requested_by, want_karaoke) VALUES (?, 'host', 1)")->execute([$qq]);
        $id = (int)$db->lastInsertId(); $work(); ph_json(['ok' => true, 'id' => $id]);
    }
    if ($op === 'results') {
        $st = $db->prepare('SELECT status, results, note FROM karaoke_searches WHERE id = ?'); $st->execute([(int)($_POST['id'] ?? 0)]); $r = $st->fetch();
        if (!$r) ph_json(['ok' => false, 'error' => 'That search is gone - search again.']);
        if ($r['status'] === 'Pending') $work();
        ph_json(['ok' => true, 'status' => $r['status'], 'results' => json_decode((string)$r['results'], true) ?: [], 'note' => (string)$r['note']]);
    }
    if ($op === 'get') {
        $url = trim((string)($_POST['url'] ?? ''));
        if (!preg_match('#^https://www\.youtube\.com/watch\?v=[A-Za-z0-9_-]{6,20}$#', $url)) ph_json(['ok' => false, 'error' => 'bad link']);
        $db->prepare("INSERT INTO karaoke_downloads (url, status) VALUES (?, 'Pending')")->execute([$url]);
        $id = (int)$db->lastInsertId(); $work(); ph_json(['ok' => true, 'id' => $id]);
    }
    if ($op === 'state') {
        $st = $db->prepare('SELECT status, note, filename FROM karaoke_downloads WHERE id = ?'); $st->execute([(int)($_POST['id'] ?? 0)]); $r = $st->fetch();
        if (!$r) ph_json(['ok' => true, 'status' => 'Gone']);
        if ($r['status'] === 'Pending') $work();
        ph_json(['ok' => true, 'status' => $r['status'], 'note' => (string)$r['note'], 'song' => $r['filename'] ? ph_id($r['filename']) : '']);
    }
    ph_json(['ok' => false, 'error' => 'bad request']);
}
if (isset($_GET['catalog'])) {
    $p = $ROOT . '/catalog.json';
    if (!is_file($p)) { http_response_code(404); exit; }
    session_write_close();
    header('X-Phone: 1'); header('Content-Type: application/json'); header('Cache-Control: no-cache'); readfile($p); exit;
}
if (isset($_GET['m'])) {                                   // one song, sent by nginx (byte ranges, so it streams and can be wound forward)
    $id = (string)$_GET['m'];
    if (!preg_match('/^[0-9a-f]{10}$/', $id) || !is_file("$ROOT/media/$id.mp4")) { http_response_code(404); exit; }
    session_write_close();
    header('Content-Type: video/mp4');
    if (getenv('POCKET_DIRECT')) { header('Content-Length: ' . filesize("$ROOT/media/$id.mp4")); readfile("$ROOT/media/$id.mp4"); exit; }
    header('X-Accel-Redirect: /_pocket_media/' . $id . '.mp4'); exit;
}
if (isset($_GET['lists'])) {                               // the casAI lists, live: every singer's A B C in his order, with that singer's saved pitch
    session_write_close();
    if ($TEST) { $c = json_decode((string)@file_get_contents($ROOT . '/catalog.json'), true); ph_json(['ok' => true, 'people' => (object)($c['singers'] ?? [])]); }
    $rows = ph_db()->query("SELECT b.person, b.tier, b.filename, COALESCE(ps.pitch, p.pitch, 0) pitch FROM karaoke_best b
                            LEFT JOIN karaoke_pitches_singer ps ON ps.person = b.person AND ps.filename = b.filename
                            LEFT JOIN karaoke_pitches p ON p.filename = b.filename ORDER BY b.person, b.tier, b.pos, b.filename")->fetchAll(PDO::FETCH_ASSOC);
    $people = [];
    foreach ($rows as $r) {
        if ($r['person'] === 'Warm-Up') continue;          // left out on the iPad too
        if (!isset($people[$r['person']])) $people[$r['person']] = ['A' => [], 'B' => [], 'C' => []];
        $T = ['A', 'B', 'C'][max(1, min(3, (int)$r['tier'])) - 1];
        $people[$r['person']][$T][] = ['s' => ph_id($r['filename']), 'p' => (int)$r['pitch'], 'f' => $r['filename']];
    }
    if ($LOCAL) foreach (ph_db()->query('SELECT name FROM karaoke_singers ORDER BY name') as $r) {   // a singer just added has no songs yet
        if ($r['name'] !== 'Warm-Up' && !isset($people[$r['name']])) $people[$r['name']] = ['A' => [], 'B' => [], 'C' => []];
    }
    ph_json(['ok' => true, 'people' => (object)$people]);
}
if (isset($_GET['save'])) {                                // a letter tapped, or a song moved up/down: written to casAI exactly as the casAI page does it
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || empty($_SERVER['HTTP_X_CANTORIA_PHONE'])) { http_response_code(400); exit; }   // the header stops another web site posting here
    session_write_close();
    $op = (string)($_POST['op'] ?? ''); $person = trim((string)($_POST['person'] ?? '')); $tier = (int)($_POST['tier'] ?? 0);
    if ($person === '' || mb_strlen($person) > 40 || strpbrk($person, '/\\') !== false || $tier < 0 || $tier > 3) ph_json(['ok' => false, 'error' => 'bad request']);
    if ($TEST) ph_json(['ok' => true]);
    $db = ph_db();
    if ($op === 'delsinger' && $LOCAL) {                    // the singer and that singer's lists; the songs themselves stay
        $db->prepare('DELETE FROM karaoke_best WHERE person = ?')->execute([$person]);
        $db->prepare('DELETE FROM karaoke_singers WHERE name = ?')->execute([$person]);
        ph_json(['ok' => true]);
    }
    if ($op === 'singer' && $LOCAL) { $db->prepare('INSERT INTO karaoke_singers (name) VALUES (?) ON CONFLICT(name) DO NOTHING')->execute([$person]); ph_json(['ok' => true]); }
    $mine = $db->prepare('SELECT filename, tier FROM karaoke_best WHERE person = ? ORDER BY pos, filename'); $mine->execute([$person]);
    $mine = $mine->fetchAll(PDO::FETCH_ASSOC);
    if ($op === 'tier') {
        $sid = (string)($_POST['s'] ?? ''); $file = '';
        foreach ($mine as $r) if (ph_id($r['filename']) === $sid) { $file = $r['filename']; break; }
        if ($file === '') {
            $k = $LOCAL ? ['database' => kar_songs()] : json_decode((string)@file_get_contents(dirname(__DIR__) . '/karaoke_songs.json'), true);
            foreach ((array)($k['database'] ?? []) as $f) if (ph_id($f) === $sid) { $file = $f; break; }
        }
        if ($file === '') ph_json(['ok' => false, 'error' => 'unknown song']);
        if ($tier > 0) {                                   // a new song, or one moved to another list, goes to the TOP of it (same rule as casAI)
            $t = $db->prepare('SELECT COALESCE(MIN(pos), 1) - 1 FROM karaoke_best WHERE person = ? AND tier = ? AND pos < 999999'); $t->execute([$person, $tier]); $top = (int)$t->fetchColumn();
            $db->prepare($LOCAL ? 'INSERT INTO karaoke_best (person, filename, tier, pos) VALUES (?, ?, ?, ?) ON CONFLICT(person, filename) DO UPDATE SET pos = CASE WHEN tier <> excluded.tier THEN excluded.pos ELSE pos END, tier = excluded.tier'
                                : 'INSERT INTO karaoke_best (person, filename, tier, pos) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE pos = IF(tier <> VALUES(tier), VALUES(pos), pos), tier = VALUES(tier)')->execute([$person, $file, $tier, $top]);
        } else $db->prepare('DELETE FROM karaoke_best WHERE person = ? AND filename = ?')->execute([$person, $file]);
        ph_json(['ok' => true]);
    }
    if ($op === 'order' && $tier > 0) {
        $order = json_decode((string)($_POST['order'] ?? '[]'), true);
        if (!is_array($order) || count($order) > 5000) ph_json(['ok' => false, 'error' => 'bad order']);
        $byId = []; foreach ($mine as $r) if ((int)$r['tier'] === $tier) $byId[ph_id($r['filename'])] = $r['filename'];
        $final = []; foreach ($order as $sid) { $sid = (string)$sid; if (isset($byId[$sid])) { $final[] = $byId[$sid]; unset($byId[$sid]); } }
        foreach ($byId as $f) $final[] = $f;               // anything the phone did not name keeps its place after the named ones - nothing is lost
        $up = $db->prepare('UPDATE karaoke_best SET pos = ? WHERE person = ? AND filename = ? AND tier = ?');
        $db->beginTransaction(); foreach ($final as $i => $f) $up->execute([$i + 1, $person, $f, $tier]); $db->commit();
        ph_json(['ok' => true]);
    }
    ph_json(['ok' => false, 'error' => 'bad request']);
}

// The page itself. Signed in as the owner on an iPhone with no pass yet: give this iPhone one, so it does not ask for the password every time.
if (!$LOCAL && !$TEST && !$pass && $uid === PH_OWNER && stripos((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 'iPhone') !== false) {
    try {
        $t = bin2hex(random_bytes(32));
        ph_db()->prepare('INSERT INTO karaoke_pocket_devices (name, token_hash, created_at, claimed_at, last_seen, ua) VALUES (?, ?, NOW(), NOW(), NOW(), ?)')->execute([PH_PASS, hash('sha256', $t), substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 200)]);
        setcookie('pk_phone', $t, ['expires' => time() + 365 * 86400, 'path' => '/phone.php', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
    } catch (Throwable $e) {}
}
header('X-Phone: 1'); header('Cache-Control: no-store');
?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Cantoria">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<link rel="apple-touch-icon" href="<?= $LOCAL ? '/phone.php?icon=1' : '/karaoke.php?kar_icon=touch' ?>">
<title>Cantoria</title>
<style>
  :root { --bg:#141a26; --panel:#1e2636; --line:#2f3b52; --text:#e8edf5; --muted:#93a1b8; --blue:#60A5FA; --green:#34d399; --amber:#fbbf24; --gold:#D2AD6C; }
  * { box-sizing:border-box; -webkit-tap-highlight-color:transparent; }
  html,body { margin:0; background:var(--bg); color:var(--text); font-family:-apple-system,BlinkMacSystemFont,sans-serif; -webkit-text-size-adjust:100%; }
  body { padding:0 12px calc(env(safe-area-inset-bottom) + 86px); }
  button, input, select { font:inherit; font-size:16px; color:var(--text); background:var(--panel); border:1px solid var(--line); border-radius:12px; }
  button { font-weight:700; min-height:44px; padding:0 12px; cursor:pointer; }
  button.pri { background:var(--blue); border-color:var(--blue); color:#0b1220; }
  button.on { background:#274a7a; border-color:var(--blue); color:#fff; }
  button:disabled { opacity:.4; }
  #top { position:sticky; top:0; z-index:5; background:var(--bg); margin:0 -12px; padding:calc(env(safe-area-inset-top) + 8px) 12px 8px; border-bottom:1px solid var(--line); }
  #searchline { display:flex; gap:8px; }
  #q { flex:1; min-width:0; height:46px; padding:0 14px; font-size:17px; font-weight:600; background:#e8edf4; color:#0b1220; border:2px solid #9db4d3; -webkit-appearance:none; }
  #q::placeholder { color:#5d6b82; font-weight:500; }
  #info, #reload { flex:none; width:46px; min-height:46px; padding:0; font-size:20px; }
  #reload { display:flex; align-items:center; justify-content:center; }
  #sub { display:none; gap:8px; margin-top:8px; align-items:center; }
  #sub .who { flex:none; max-width:44%; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
  #sub .seg { display:flex; flex:1; gap:4px; }
  #sub .seg button { flex:1; padding:0 2px; font-size:15px; }
  #sub .rep { flex:1; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; color:var(--gold); border-color:var(--gold); text-align:left; }
  #sub { flex-wrap:wrap; }
  #repmenu { flex:1 0 100%; display:flex; flex-direction:column; gap:4px; max-height:55vh; overflow-y:auto; }
  #repmenu button { flex:none; min-height:48px; text-align:left; }
  #repmenu #repedit { color:var(--muted); font-weight:600; }
  #sub .ticknote { flex:1 0 100%; font-size:14px; color:var(--muted); } #sub .ticknote i { font-style:normal; color:var(--green); font-weight:800; }
  #sub #offb { flex:1 0 100%; }
  #sub #offb.saved { color:var(--green); border-color:var(--green); }
  #sub #pickb { flex:1 0 100%; }
  .row.swipe { touch-action:pan-y; -webkit-user-select:none; user-select:none; }
  .row.open .play { display:none; }
  .row .del { flex:none; min-height:48px; background:#dc2626; border-color:#dc2626; color:#fff; }
  .row .tick { flex:none; width:28px; height:28px; border-radius:50%; border:2px solid var(--muted); display:flex; align-items:center; justify-content:center; font-weight:800; pointer-events:none; }
  .row .tb { flex:none; width:40px; padding:0; background:none; border:0; display:flex; align-items:center; justify-content:center; }
  .row.picked .tick { background:var(--blue); border-color:var(--blue); color:#0b1220; }
  .row.picked { box-shadow:inset 0 0 0 2px var(--blue); margin:0 -8px 2px; padding:0 8px; border-radius:10px; }
  #pickbar { display:none; position:fixed; left:0; right:0; bottom:calc(env(safe-area-inset-bottom) + 67px); z-index:7; padding:8px; background:#0f141f; border-top:2px solid var(--blue); }
  #pickbar { gap:8px; } #pickbar button { min-height:50px; } #addpicked { flex:1; min-width:0; }
  #again { display:none; position:fixed; left:0; right:0; bottom:calc(env(safe-area-inset-bottom) + 67px); z-index:6; padding:8px; background:#0f141f; border-top:2px solid #FFF3AE; }
  #again button { width:100%; min-height:52px; font-weight:800; overflow:hidden; white-space:nowrap; text-overflow:ellipsis; }
  body.again #again { display:block; } body.again { padding-bottom:calc(env(safe-area-inset-bottom) + 160px); } body.again #msg { bottom:calc(env(safe-area-inset-bottom) + 146px); }
  body.picking #again { display:none; }
  .row.last { box-shadow:inset 0 0 0 2px #FFF3AE; margin:0 -8px 2px; padding:0 8px; border-radius:10px; }
  body.picking { padding-bottom:calc(env(safe-area-inset-bottom) + 160px); }
  #msg { position:fixed; left:12px; right:12px; bottom:calc(env(safe-area-inset-bottom) + 78px); z-index:9; pointer-events:none; color:var(--amber); font-size:15px; font-weight:700; text-align:center; }   /* floats over the list: nothing moves when a message comes or goes */
  #msg:not(:empty) { padding:10px 12px; background:#0f141f; border:1px solid var(--line); border-radius:12px; } body.picking #msg { bottom:calc(env(safe-area-inset-bottom) + 146px); }
  .row { display:flex; align-items:center; gap:8px; border-bottom:1px solid var(--line); min-height:62px; }
  .row .t { flex:1; min-width:0; text-align:left; background:none; border:0; border-radius:0; padding:9px 0; font-weight:400; }
  .row .t b { display:block; font-size:17px; font-weight:650; line-height:1.25; overflow:hidden; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow-wrap:anywhere; }
  .row .t span { display:block; font-size:13.5px; color:var(--muted); overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
  .row .t em { font-style:normal; font-weight:800; color:var(--blue); } .row .t em.w { color:var(--amber); }
  .row .t b i { font-style:normal; color:var(--green); }   /* already in the chosen repertoire */
  .row .abc { flex:none; display:flex; gap:4px; } .row .abc button { width:32px; min-height:44px; padding:0; font-weight:800; font-size:15px; } .row .abc button.on { background:#FFF3AE; border-color:#FFF3AE; color:#111; }
  .row .t .kl { display:inline-block; min-width:18px; margin-right:6px; padding:0 3px; border-radius:4px; background:#B7E4C6; color:#111; font-size:13px; font-weight:800; font-style:normal; text-align:center; } .row .t .kl.l { background:#FFF3AE; } .row .t .kl.o { background:#D5DBE6; }
  .row .t span.sub2 { display:flex; white-space:nowrap; } .row .t span.sub2 i { font-style:normal; min-width:0; overflow:hidden; text-overflow:ellipsis; } .row .t span.sub2 u { text-decoration:none; flex:none; white-space:pre; }
  .row .num { flex:none; min-width:26px; font-size:17px; font-weight:800; text-align:right; }
  .row .alt { flex:none; padding:0 9px; font-size:14px; min-width:44px; }
  .row .play { flex:none; width:54px; min-height:48px; padding:0; font-size:19px; }
  .row.gone { opacity:.55; }
  #more { padding:16px 0; text-align:center; color:var(--muted); font-size:14px; }
  #tabs { position:fixed; left:0; right:0; bottom:0; z-index:8; display:flex; gap:6px; padding:8px 8px calc(env(safe-area-inset-bottom) + 8px); background:#0f141f; border-top:1px solid var(--line); }
  #tabs button { flex:1; min-height:50px; padding:0 4px; font-size:15px; }
  #shade { display:none; position:fixed; inset:0; z-index:20; background:rgba(0,0,0,.6); }
  #sheet { display:none; position:fixed; left:0; right:0; bottom:0; z-index:21; max-height:85vh; overflow-y:auto; overscroll-behavior:contain; background:#1b2332; border-top:2px solid var(--blue); border-radius:18px 18px 0 0; padding:14px 14px calc(env(safe-area-inset-bottom) + 18px); }
  #sheet h2 { margin:0; font-size:19px; overflow-wrap:anywhere; } #sheet .by { color:var(--muted); font-size:14px; margin-top:2px; }
  #sheet h3 { margin:16px 0 8px; font-size:14px; color:var(--muted); font-weight:700; }
  #sheet .line { display:flex; gap:8px; flex-wrap:wrap; } #sheet .line button { flex:1; min-width:74px; min-height:50px; }
  #sheet .item { display:flex; gap:8px; margin-bottom:8px; } #sheet .item button:first-child { flex:1; min-width:0; text-align:left; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
  #sheet input[type=text] { width:100%; height:48px; padding:0 12px; margin-bottom:8px; }
  #sheet p { color:var(--muted); font-size:14.5px; line-height:1.45; margin:8px 0; }
  #sheet .close { width:100%; margin-top:16px; min-height:50px; }
  #player { display:none; position:fixed; inset:0; z-index:40; background:#000; flex-direction:column; }
  #player.on { display:flex; }
  #player video { flex:1; width:100%; min-height:0; background:#000; }
  #wait { position:absolute; left:0; right:0; top:42%; text-align:center; color:var(--muted); font-size:15px; pointer-events:none; }
  #pbar { padding:10px 12px calc(env(safe-area-inset-bottom) + 10px); background:#0b0f17; }
  #pbar .n b { display:block; font-size:15px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; } #pbar .n span { font-size:13px; color:var(--muted); }
  #pbar .s { display:flex; align-items:center; gap:8px; margin:6px 0; } #pbar input[type=range] { flex:1; min-width:0; height:32px; border:0; background:none; } #ptime { font-size:13px; color:var(--muted); white-space:nowrap; }
  #pbar .b { display:flex; gap:8px; } #pbar .b button { flex:1; min-height:52px; }
  @media (orientation:landscape) {          /* phone on its side: the picture (with the lyrics) takes the whole screen; a tap shows the controls */
    #player video { height:100%; }
    #pbar { position:absolute; left:0; right:0; bottom:0; background:rgba(11,15,23,.85); padding:6px max(12px, env(safe-area-inset-left)) calc(env(safe-area-inset-bottom) + 6px); }
    #pbar .n { display:none; } #pbar .s { margin:0 0 4px; } #pbar .b button { min-height:40px; }
    #player.clean #pbar { display:none; }
  }
</style></head>
<body>
<div id="top">
  <div id="searchline"><input id="q" type="search" placeholder="Search songs or artists" autocomplete="off" autocorrect="off" spellcheck="false" enterkeyhint="search"><button id="reload" class="pri" aria-label="Refresh"><svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 12a8 8 0 1 1-2.34-5.66"/><path d="M20.5 3.5v5h-5"/></svg></button><button id="info" aria-label="About and settings">ⓘ</button></div>
  <div id="sub"></div>
  <div id="msg"></div>
</div>
<div id="list"></div>
<div id="more">Loading…</div>
<div id="pickbar"><button id="unpick">Clear</button><button class="pri" id="addpicked"></button><button id="otherrep" aria-label="Add to a different repertoire">Other ▾</button></div>
<nav id="tabs"><button data-m="songs" class="on">Songs</button><button data-m="singers">Singers</button><button data-m="reps">Repertoires</button></nav>
<div id="shade"></div><div id="sheet"></div>
<div id="again"><button id="aresume">▶ Resume</button></div>
<div id="player">
  <video id="vid" playsinline webkit-playsinline preload="auto"></video>
  <div id="wait">Loading the song…</div>
  <div id="pbar">
    <div class="n"><b id="pname"></b><span id="pinfo"></span></div>
    <div class="s"><input id="pseek" type="range" min="0" max="1000" value="0" aria-label="Position in the song"><span id="ptime">0:00</span></div>
    <div class="b"><button id="pstop">■ Stop</button><button id="prestart">⟲ Restart</button><button id="ppp" class="pri">⏸</button><button id="pnext" style="display:none">⏭ Next</button></div>
  </div>
</div>
<script>
(function () {
  'use strict';
  var $ = function (s) { return document.querySelector(s); };
  var MINUS = '−', TIERS = ['A', 'B', 'C'];
  var songs = {}, baked = {}, LISTS = {}, ready = false;
  var mode = 'songs', tab = 'ALL', q = '', ME = <?= $LOCAL ? "'Me'" : "'Claude'" ?>, singer = ME;
  try { singer = localStorage.getItem('ph_singer') || ME; tab = localStorage.getItem('ph_tab') || 'ALL'; } catch (e) {}
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function fmtP(p) { return p === 0 ? 'Original' : (p > 0 ? '+' + p : MINUS + Math.abs(p)); }
  function norm(s) { return String(s).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); }
  var msgTimer = null;
  function toast(t, color) { var m = $('#msg'); m.textContent = t || ''; m.style.color = color || '#fbbf24'; clearTimeout(msgTimer); if (t) msgTimer = setTimeout(function () { m.textContent = ''; }, 5000); }

  // ===== THE A B C LISTS. Everything the page does with them goes through these three calls. Today they are the casAI lists. A separate set of lists kept on the
  // phone, later, is a second object with the same three calls (and a switch in ⓘ) - nothing else in the page has to change. =====
  async function ask(url, opt) {
    var r = await fetch(url, Object.assign({ credentials: 'same-origin', cache: 'no-store' }, opt || {}));
    if (r.status === 401 || r.redirected) { location.reload(); throw new Error('sign in again'); }
    if (!r.ok) throw new Error('server ' + r.status);
    return r.json();
  }
  async function post(data) {
    var fd = new FormData(); Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
    var d = await ask('/phone.php?save=1', { method: 'POST', body: fd, headers: { 'X-Cantoria-Phone': '1' } });
    if (!d.ok) throw new Error(d.error || 'not saved');
  }
  var ABC = {
    load: async function () { return (await ask('/phone.php?lists=1')).people || {}; },
    setTier: function (person, sid, n) { return post({ op: 'tier', person: person, s: sid, tier: n }); },
    order: function (person, n, ids) { return post({ op: 'order', person: person, tier: n, order: JSON.stringify(ids) }); }
  };
  function listOf(n, t) { return ((LISTS[n] || {})[t]) || []; }
  function tierOf(n, sid) { for (var i = 0; i < 3; i++) if (listOf(n, TIERS[i]).some(function (e) { return e.s === sid; })) return TIERS[i]; return null; }
  function savedPitch(n, sid) { for (var i = 0; i < 3; i++) { var a = listOf(n, TIERS[i]); for (var k = 0; k < a.length; k++) if (a[k].s === sid) return a[k].p; } return 0; }

  // ----- versions of a song: the original, and any pre-made pitch -----
  function versions(sid) { return [{ id: sid, pitch: 0 }].concat((baked[sid] || []).slice().sort(function (a, b) { return a.pitch - b.pitch; })); }
  function atPitch(sid, p) { var v = versions(sid); for (var i = 0; i < v.length; i++) if (v[i].pitch === p) return v[i]; return null; }
  function pitchOf(sid, vid) { var v = versions(sid); for (var i = 0; i < v.length; i++) if (v[i].id === vid) return v[i].pitch; return 0; }

  // ----- repertoires: kept on this phone, as the iPad keeps its own -----
  var REP = { cur: 0, list: [] };
  try { var rj = JSON.parse(localStorage.getItem('ph_reps') || 'null'); if (rj && rj.list) REP = rj; } catch (e) {}
  function saveReps() { try { localStorage.setItem('ph_reps', JSON.stringify(REP)); } catch (e) {} }
  function repCur() { for (var i = 0; i < REP.list.length; i++) if (REP.list[i].id === REP.cur) return REP.list[i]; return REP.list[0] || null; }

  // ---------- the list on screen ----------
  function fileName(f) { return String(f || '').replace(/\.mp4$/i, ''); }
  function listEntry(e, T, ix) { return { s: songs[e.s] || { id: e.s, title: fileName(e.f) || 'A song', artist: '', version: '', gone: true }, p: e.p, tier: T, ix: ix, kind: 'list' }; }
  function allSongs() { return Object.keys(songs).map(function (id) { return { s: songs[id], kind: 'lib' }; }); }
  function byName(a, b) { var x = norm(a.s.artist + a.s.title), y = norm(b.s.artist + b.s.title); return x < y ? -1 : x > y ? 1 : 0; }
  function entries() {
    if (mode === 'singers') { var out = []; (tab === 'ALL' ? TIERS : [tab]).forEach(function (T) { listOf(singer, T).forEach(function (e, ix) { out.push(listEntry(e, T, ix)); }); }); return out; }
    if (mode === 'reps') { var r = repCur(); return (r ? r.items : []).map(function (it, ix) { return { s: songs[it.s] || { id: it.s, title: 'A song that is no longer in the library', artist: '', version: '', gone: true }, v: it.v, ix: ix, kind: 'rep' }; }); }
    return allSongs().sort(byName);
  }
  // Forgiving spelling (the owner, 2026-12-25): a typed word counts when some word of the song is only a letter or two away from it (or from its beginning).
  function near(w, h) {
    var max = w.length >= 7 ? 2 : w.length >= 4 ? 1 : 0;
    if (!max) return false;
    var one = function (t) { return t.replace(/([a-z])\1+/g, '$1'); };     // "azuro" for Azzurro: doubled letters never count against him
    w = one(w); h = one(h);
    if (w.length < 4) return false;                                          // too little left to judge
    max = w.length >= 7 ? 2 : 1;
    if (h.indexOf(w) >= 0) return true;
    return h.split(/[^a-z0-9]+/).some(function (x) {
      if (x.length < w.length - max) return false;
      var prev = [], i, j; for (j = 0; j <= x.length; j++) prev[j] = j;
      for (i = 1; i <= w.length; i++) {
        var row = [i];
        for (j = 1; j <= x.length; j++) row[j] = Math.min(prev[j] + 1, row[j - 1] + 1, prev[j - 1] + (w[i - 1] === x[j - 1] ? 0 : 1));
        prev = row;
      }
      return Math.min.apply(null, prev.slice(Math.max(0, w.length - max))) <= max;
    });
  }
  function matcher(loose) {                                // words search artist, title, version, file name; -2 / +1 / original / "minus 2" search by pitch
    var qq = norm(q).replace(/[−–—]/g, '-').replace(/\bminus\s*(\d)/g, '-$1').replace(/\bplus\s*(\d)/g, '+$1'), pit = [], words = [], orig = false;
    if (/^\s*(-|minus)\s*$/.test(qq)) return function (e) {   // just a dash: every song taken down, by any amount
      if (e.kind === 'list') return e.p < 0;
      if (e.kind === 'rep') return pitchOf(e.s.id, e.v) < 0;
      return savedPitch(singer, e.s.id) < 0 || /\(\s*-[1-9]\d?\s*\)/.test(e.s.file || '') || versions(e.s.id).some(function (v) { return v.pitch < 0; });
    };
    qq.split(/\s+/).filter(Boolean).forEach(function (w) { if (/^[-+]\d{1,2}$/.test(w)) pit.push(parseInt(w, 10)); else if (w === 'original') orig = true; else words.push(w); });
    return function (e) {
      var h = norm(e.s.artist + ' ' + e.s.title + ' ' + e.s.version + ' ' + (e.s.file || ''));
      if (!words.every(function (w) { return h.indexOf(w) >= 0 || (loose && near(w, h)); })) return false;
      var ps = e.kind === 'list' ? [e.p] : e.kind === 'rep' ? [pitchOf(e.s.id, e.v)] : versions(e.s.id).map(function (v) { return v.pitch; });
      var named = function (x) { return e.kind !== 'list' && e.kind !== 'rep' && savedPitch(singer, e.s.id) === x && x !== 0 || e.kind !== 'list' && e.kind !== 'rep' && new RegExp('\\(\\s*' + (x > 0 ? '\\+?' + x : x) + '\\s*\\)').test(e.s.file || ''); };   // the (-2) written in the file name counts too
      if (pit.length && !pit.some(function (x) { return ps.indexOf(x) >= 0 || named(x); })) return false;
      return !orig || ps.indexOf(0) >= 0;
    };
  }
  var cur = [], shown = 0;
  function rowHtml(e, i) {
    var s = e.s, info = '', alt = '', vid = s.id, num = '';
    if (e.kind === 'list') {
      var v = e.p !== 0 ? atPitch(s.id, e.p) : null; if (v) vid = v.id;
      info = (tab === 'ALL' && !q ? ' · List ' + e.tier : '') + (e.p === 0 ? '' : v ? ' · <em>plays ' + fmtP(e.p) + '</em>' : ' · <em class="w">' + fmtP(e.p) + ', plays 0</em>');
    } else if (e.kind === 'rep') {
      vid = e.v; var rp = pitchOf(s.id, e.v); if (rp !== 0) info = ' · <em>plays ' + fmtP(rp) + '</em>'; if (!q) num = '<span class="num">' + (e.ix + 1) + '</span>';
    } else {
      versions(s.id).slice(1, 3).forEach(function (b) { alt += '<button class="alt" data-play="' + b.id + '" data-i="' + i + '">' + fmtP(b.pitch) + '</button>'; });
    }
    var wn = /\(\s*([-+][1-9]\d?)\s*\)/.exec(s.file || '');   // the -2 written in the file name, shown where a long title cannot hide it
    if ((wn || (e.kind !== 'list' && versions(s.id).length > 1)) && e.kind !== 'rep' && !(e.kind === 'list' && e.p !== 0)) {   // a changed copy exists: it is what plays   // say what ▶ will really play: the changed version if this computer has made it
      var kept = savedPitch(singer, s.id), want = kept || (wn ? +wn[1] : 0), made = want ? atPitch(s.id, want) : null;   // a key saved since the file was named wins over the name
      if (!made && !kept && versions(s.id).length === 2) made = versions(s.id)[1];   // one made copy only: that is the key chosen for this song
      if (made) { vid = made.id; alt = ''; info += ' · <em>plays ' + fmtP(made.pitch) + '</em>'; }
      else if (want) info += ' · <em class="w">' + fmtP(want) + ', plays 0</em>';
    }
    if (s.gone) info += ' · <em class="w">not on the server yet</em>';
    var kl = s.gone ? '' : s.version === 'Original' ? '<span class="kl o" aria-label="Original">O</span>' : s.version === 'Lyrics' ? '<span class="kl l" aria-label="Lyrics">L</span>' : '<span class="kl" aria-label="Karaoke">K</span>';   // in front of the title, where it is never cut off; neither word in the file = karaoke (his rule, 26 Dec 2026)
    var rc = repCur(), mark = '', picked = '';                          // so he can see what is already in
    if (mode !== 'reps' && rc && rc.items.some(function (x) { return x.s === s.id; })) mark = ' <i aria-label="already in the repertoire">✓</i>';
    var sw = e.kind === 'rep' ? ' swipe' : '', ix = e.kind === 'rep' ? ' data-ix="' + e.ix + '"' : '';
    if (songsPick && mode === 'songs') {                          // picking several: the whole row is one tap, no play buttons
      var on = PICK.indexOf(s.id) >= 0;
      return '<div class="row' + (on ? ' picked' : '') + '"><span class="tick">' + (on ? '✓' : '') + '</span><button class="t" data-pick="' + s.id + '"><b>' + kl + esc(s.title) + mark + '</b><span>' + esc(s.artist) + info + '</span></button></div>';
    }
    if (mode === 'singers' || (mode === 'songs' && !s.gone)) {   // the circles are there by default, on Songs too (his rule): tick several, then Add at the bottom
      var tk = PICK.indexOf(s.id) >= 0; if (tk) picked = ' picked';
      num = '<button class="tb" data-pick="' + s.id + '" aria-label="Tick for a repertoire"><span class="tick">' + (tk ? '✓' : '') + '</span></button>';
    }
    if (ME === 'Me' && mode === 'songs' && !s.gone) {       // A B C in front of every song: one tap puts it on that singer's list
      var tn = tierOf(singer, s.id);
      num += '<span class="abc">' + TIERS.map(function (T, k) { return '<button data-tier="' + (k + 1) + '" data-s="' + s.id + '"' + (tn === T ? ' class="on"' : '') + ' aria-label="List ' + T + '">' + T + '</button>'; }).join('') + '</span>';
    }
    if (LAST && LAST.s.id === s.id) picked += ' last';
    return '<div class="row' + (s.gone ? ' gone' : '') + picked + sw + '"' + ix + '>' + num + '<button class="t" data-more="' + i + '"><b>' + kl + esc(s.title) + mark + '</b><span class="sub2"><i>' + esc(s.artist) + '</i><u>' + info + '</u></span></button>' + alt +
      (s.gone ? '' : '<button class="play pri" data-play="' + vid + '" data-i="' + i + '" aria-label="Play">▶</button>') + '</div>';
  }
  function grow() {
    var end = Math.min(cur.length, shown + 120), h = '';
    for (var i = shown; i < end; i++) h += rowHtml(cur[i], i);
    $('#list').insertAdjacentHTML('beforeend', h); shown = end;
    $('#more').textContent = shown < cur.length ? 'More songs…' : cur.length ? cur.length + (cur.length === 1 ? ' song' : ' songs') + (mode === 'reps' && !q ? ' · swipe one left to remove it' : '') : q ? 'No songs match.' : mode === 'reps' ? (REP.list.length ? 'This repertoire is empty. Tap a song anywhere, then choose the repertoire.' : 'No repertoires yet. Tap the gold button above to make one.') : 'Nothing on this list.';
  }
  function render(keepPlace) {
    if (!ready) return;
    var y = window.scrollY, n = shown;
    paintSub();
    var m = matcher();
    cur = entries().filter(m);
    if (q && mode !== 'songs') {                           // a search looks everywhere: this list's matches first, then the rest of the library
      var mine = {}; cur.forEach(function (e) { mine[e.s.id] = 1; });
      cur = cur.concat(allSongs().filter(function (e) { return !mine[e.s.id] && m(e); }).sort(byName));
    }
    if (q && !cur.length) {                                // nothing spelled exactly like that: take the close ones
      var loose = matcher(true), seen = {};
      cur = entries().filter(loose); cur.forEach(function (e) { seen[e.s.id] = 1; });
      if (mode !== 'songs') cur = cur.concat(allSongs().filter(function (e) { return !seen[e.s.id] && loose(e); }).sort(byName));
    }
    shown = 0; $('#list').innerHTML = ''; grow();
    if (keepPlace) { while (shown < Math.min(n, cur.length)) grow(); window.scrollTo(0, y); } else window.scrollTo(0, 0);
  }
  window.addEventListener('scroll', function () { if (shown < cur.length && window.innerHeight + window.scrollY > document.body.scrollHeight - 700) grow(); }, { passive: true });

  // ----- several songs at once into a repertoire -----
  var PICK = [], songsPick = false;                         // ticked song ids in the order tapped. His lists always have circles; Songs only after the button
  function pickButton() { return '<button id="pickb"' + (songsPick ? ' class="on">Cancel picking' : '>☑ Pick several for a repertoire') + '</button>'; }
  function paintPick() {
    var n = mode === 'reps' ? 0 : PICK.length, on = n > 0 || (mode === 'songs' && songsPick), r = repCur();
    $('#unpick').style.display = n ? '' : 'none';
    document.body.classList.toggle('picking', on); $('#pickbar').style.display = on ? 'flex' : 'none';
    $('#addpicked').disabled = !n;
    $('#addpicked').textContent = !n ? 'Tap the songs you want' : 'Add ' + n + (n === 1 ? ' song' : ' songs') + (r ? ' to ' + r.name : ' to a new repertoire…');
    $('#otherrep').style.display = n && REP.list.length > 1 ? '' : 'none';
  }
  function addPicked(r) {
    var have = r.items.map(function (x) { return x.s; }), n = 0, now = Date.now();
    PICK.forEach(function (sid) { if (have.indexOf(sid) >= 0) return; var sp = atPitch(sid, savedPitch(singer, sid)); r.items.push({ s: sid, v: sp ? sp.id : sid, t: now + n }); n++; });
    REP.cur = r.id; saveReps(); PICK = []; songsPick = false;
    mode = 'reps'; q = ''; $('#q').value = '';                // then show him what is in it
    if (sheetPaint) closeSheet();
    render(false);
    toast(n ? '✓ ' + n + (n === 1 ? ' song' : ' songs') + ' added to ' + r.name : 'Those are already in ' + r.name, '#34d399');
  }
  function newRepFromPicked() { nameSheet('New repertoire', '', function (name) { var r = { id: Date.now(), name: name, items: [] }; REP.list.push(r); addPicked(r); }); }
  $('#unpick').onclick = function () { PICK = []; render(true); };
  $('#addpicked').onclick = function () { var r = repCur(); if (r) addPicked(r); else newRepFromPicked(); };   // straight into the one he chose
  $('#otherrep').onclick = function () {
    openSheet(function (sh) {
      el(sh, 'h2', '', 'Add to which repertoire?');
      REP.list.forEach(function (r) { btn(el(sh, 'div', 'item'), r.name + '  ·  ' + r.items.length, repCur() === r ? 'on' : '', function () { addPicked(r); }); });
      btn(sh, '＋ New repertoire…', '', newRepFromPicked);
    });
  };

  function repMenu() {                                     // a plain list right under the name; a second tap on the name closes it
    var m = $('#repmenu'); if (m) { m.parentNode.removeChild(m); return; }
    var now = repCur(); m = el($('#sub'), 'div'); m.id = 'repmenu';
    REP.list.forEach(function (r) { el(m, 'button', r === now ? 'on' : '', (r === now ? '✓ ' : '') + r.name + '  ·  ' + r.items.length).setAttribute('data-rep', r.id); });
    el(m, 'button', '', '＋ New, rename or delete…').id = 'repedit';
  }
  // ----- save a repertoire on the phone, for a place with no connection -----
  var SONGC = 'phone-songs', blobs = {}, busy = null;       // blobs: song id -> address of the copy on this phone
  function songUrl(vid) { return '/phone.php?m=' + vid; }
  async function loadSaved() {
    var c = await caches.open(SONGC), keys = await c.keys();
    for (var i = 0; i < keys.length; i++) { var id = new URL(keys[i].url).searchParams.get('m'); if (id && !blobs[id]) blobs[id] = URL.createObjectURL(await (await c.match(keys[i])).blob()); }
  }
  function missingOf(r) { return r.items.filter(function (x) { return songs[x.s] && !blobs[x.v]; }); }
  function offButton(r) {
    if (busy && busy.id === r.id) return '<button id="offb" disabled>Saving ' + Math.min(busy.done + 1, busy.total) + ' of ' + busy.total + '… keep Cantoria open</button>';
    var n = missingOf(r).length;
    if (!r.offline) return '<button id="offb">⬇ Save for offline</button>';
    if (n) return '<button id="offb">⬇ Save ' + n + (n === 1 ? ' song' : ' songs') + ' not yet on the phone</button>';
    return '<button id="offb" class="saved">✓ Saved on this phone · Remove</button>';
  }
  async function saveShell() {                              // the page, the song list and A B C, and the helper that serves them offline
    var reg = await navigator.serviceWorker.register('/phone.php?sw=1', { scope: '/phone.php' });
    for (var w = 0; !reg.active && w < 80; w++) await new Promise(function (ok) { setTimeout(ok, 100); });
    if (!reg.active) throw new Error('not ready');
    var c = await caches.open('phone-shell-v1'), urls = ['/phone.php', '/phone.php?catalog=1', '/phone.php?lists=1'];
    for (var i = 0; i < urls.length; i++) { var r = await fetch(urls[i], { credentials: 'same-origin', cache: 'no-store' }); if (!r.ok || r.redirected) throw new Error('sign in again'); await c.put(urls[i], r); }
  }
  async function saveOffline(r) {
    if (busy) return;
    if (!('serviceWorker' in navigator) || !window.caches) return toast('This browser cannot keep songs for offline.');
    var list = r.items.filter(function (x) { return songs[x.s]; }), skipped = r.items.length - list.length;
    busy = { id: r.id, done: 0, total: list.length }; r.offline = true; saveReps(); render(true); wake(true);
    try {
      if (navigator.storage && navigator.storage.persist) navigator.storage.persist().catch(function () {});
      await saveShell();
      var c = await caches.open(SONGC);
      for (var i = 0; i < list.length; i++) {
        var vid = list[i].v;
        if (!blobs[vid]) {
          var res = await fetch(songUrl(vid), { credentials: 'same-origin', cache: 'no-store' });
          if (!res.ok || res.redirected || !/video/.test(res.headers.get('content-type') || '')) throw new Error('not a song');
          await c.put(songUrl(vid), new Response(await res.blob(), { headers: { 'Content-Type': 'video/mp4' } }));
          blobs[vid] = URL.createObjectURL(await (await c.match(songUrl(vid))).blob());
        }
        busy.done++; render(true);
      }
      toast('✓ ' + r.name + ' is on this phone' + (skipped ? ' (' + skipped + ' not on the server yet)' : '') + '.', '#34d399');
    } catch (e) { toast('Saved ' + busy.done + ' of ' + busy.total + '. Tap the button again with a better connection (or check the phone’s free space).'); }
    busy = null; wake(false); render(true);
  }
  async function pruneSaved() {                             // drop copies no saved repertoire needs any more
    if (busy || !window.caches) return;
    var need = {}; REP.list.forEach(function (r) { if (r.offline) r.items.forEach(function (x) { need[x.v] = 1; }); });
    var c = await caches.open(SONGC);
    for (var id in blobs) if (!need[id]) { await c.delete(songUrl(id)); URL.revokeObjectURL(blobs[id]); delete blobs[id]; }
    render(true);
  }

  function paintSub() {
    var b = $('#sub');
    if (mode === 'singers') {
      var total = listOf(singer, 'A').length + listOf(singer, 'B').length + listOf(singer, 'C').length;
      b.innerHTML = '<button class="who" id="whob">' + esc(singer) + ' ▾</button><div class="seg">' + ['ALL', 'A', 'B', 'C'].map(function (t) { return '<button data-tab="' + t + '" class="' + (tab === t ? 'on' : '') + '">' + (t === 'ALL' ? 'All ' + total : t + ' ' + listOf(singer, t).length) + '</button>'; }).join('') + '</div>';
      b.style.display = 'flex';
    } else if (mode === 'reps') {
      var r = repCur();
      b.innerHTML = '<button class="rep" id="repb">' + (r ? esc(r.name) + ' · ' + r.items.length : '＋ New repertoire') + ' ▾</button>' + (r && r.items.length ? '<button class="pri" id="runall">▶ Play all</button>' + offButton(r) : '');
      b.style.display = 'flex';
    } else {                                                // Songs: how many there are, at the top (his rule, 26 Dec 2026: no scrolling to the bottom for it)
      var mine = listOf(singer, 'A').length + listOf(singer, 'B').length + listOf(singer, 'C').length;
      b.innerHTML = (ME === 'Me' && !songsPick ? '<button id="whob">A B C adds to: ' + esc(singer) + ' ▾</button>' : '') +
        '<div class="ticknote">' + Object.keys(songs).length + ' songs in all · ' + mine + ' on ' + esc(singer) + '’s lists</div>';
      b.style.display = 'flex'; }
    var rk = repCur();                                      // which repertoire the ✓ marks belong to, and how many it has
    if (mode !== 'reps' && rk) b.insertAdjacentHTML('beforeend', '<div class="ticknote"><i>✓</i> = in ' + esc(rk.name) + ' · ' + rk.items.length + (rk.items.length === 1 ? ' song' : ' songs') + '</div>');
    paintPick();
    Array.prototype.forEach.call(document.querySelectorAll('#tabs button'), function (x) { x.classList.toggle('on', x.getAttribute('data-m') === mode); });
  }

  // ---------- the sheet that opens from the bottom ----------
  var sheetPaint = null;
  function openSheet(paint) { sheetPaint = paint; repaintSheet(); $('#shade').style.display = $('#sheet').style.display = 'block'; $('#sheet').scrollTop = 0; }
  function repaintSheet() {
    if (!sheetPaint) return;
    var sh = $('#sheet'), y = sh.scrollTop; sh.innerHTML = ''; sheetPaint(sh);
    var c = document.createElement('button'); c.className = 'close'; c.textContent = 'Close'; c.onclick = closeSheet; sh.appendChild(c); sh.scrollTop = y;
  }
  function closeSheet() { sheetPaint = null; $('#shade').style.display = $('#sheet').style.display = 'none'; render(true); }
  $('#shade').onclick = closeSheet;
  function el(parent, tag, cls, text) { var x = document.createElement(tag); if (cls) x.className = cls; if (text !== undefined) x.textContent = text; parent.appendChild(x); return x; }
  function btn(parent, text, cls, fn) { var b = el(parent, 'button', cls, text); b.onclick = fn; return b; }

  function setSinger(n) { singer = n; try { localStorage.setItem('ph_singer', n); } catch (e) {} }
  function singerSheet(after) {
    openSheet(function (sh) {
      el(sh, 'h2', '', 'Singers');
      el(sh, 'h3', '', 'Whose lists?');
      Object.keys(LISTS).sort().forEach(function (n) { var it = el(sh, 'div', 'item'); btn(it, n + '  ·  ' + listOf(n, 'A').length + ' in A', n === singer ? 'on' : '', function () { setSinger(n); if (after) after(); else { tab = 'ALL'; closeSheet(); render(false); } });
        if (ME !== 'Me') return;
        var sure = false, del = btn(it, 'Delete', '', async function () {
          if (!sure) { sure = true; del.textContent = 'Tap again to delete'; del.style.background = '#b91c1c'; return; }
          try { await post({ op: 'delsinger', person: n, tier: 0 }); LISTS = await ABC.load(); if (singer === n) setSinger(Object.keys(LISTS)[0] || ME); PICK = []; closeSheet(); render(false); toast('✓ ' + n + ' deleted. The songs are still there.', '#34d399'); }
          catch (e) { toast('Not deleted (' + (e.message || e) + ').'); }
        });
        del.style.flex = '0 0 auto';
      });
      if (ME === 'Me') btn(sh, '＋ Add a singer', 'pri', function () {
        nameSheet('New singer', '', async function (n) {
          n = n.trim().slice(0, 40); if (!n) return;
          try { await post({ op: 'singer', person: n, tier: 0 }); LISTS = await ABC.load(); setSinger(n); tab = 'ALL'; closeSheet(); render(false); toast('✓ ' + n + ' added.', '#34d399'); }
          catch (e) { toast('Not added (' + (e.message || e) + ').'); }
        }, 'The singer’s name');
      }).style.width = '100%';
    });
  }

  var saving = false;
  async function change(fn, done) {                        // write to casAI, then show what casAI now says
    if (saving) return; saving = true;
    try { await fn(); LISTS = await ABC.load(); if (done) toast(done, '#34d399'); }
    catch (e) { toast('Not saved (' + (e.message || e) + ').'); try { LISTS = await ABC.load(); } catch (x) {} }
    saving = false; repaintSheet(); render(true);
  }

  function songSheet(e) {
    openSheet(function (sh) {
      var s = e.s;
      el(sh, 'h2', '', s.title); el(sh, 'div', 'by', s.artist + (s.version ? ' · ' + s.version : ''));
      if (!s.gone) {
        el(sh, 'h3', '', 'Play');
        var line = el(sh, 'div', 'line');
        versions(s.id).forEach(function (v) { btn(line, '▶ ' + fmtP(v.pitch), v.pitch === 0 ? 'pri' : '', function () { audioPrep(); closeSheet(); RUN = null; play(v.id, s); }); });
      }
      el(sh, 'h3', '', singer + '’s list');
      var l2 = el(sh, 'div', 'line'), now = tierOf(singer, s.id);
      TIERS.forEach(function (t, i) { btn(l2, t + (now === t ? ' ✓' : ''), now === t ? 'on' : '', function () { change(function () { return ABC.setTier(singer, s.id, now === t ? 0 : i + 1); }, now === t ? 'Taken off List ' + t + '.' : 'On List ' + t + '.'); }); });
      btn(l2, 'Singer ▾', '', function () { singerSheet(function () { songSheet(e); }); });
      var saved = savedPitch(singer, s.id); if (saved !== 0) el(sh, 'p', '', singer + '’s saved pitch: ' + fmtP(saved) + (atPitch(s.id, saved) ? '' : ' (there is no ready-made version, so it plays at the original pitch)'));
      // move up / down: inside one list, or inside the repertoire on screen
      if (!q && e.kind === 'list' && tab !== 'ALL') {
        var arr = listOf(singer, tab), ix = arr.map(function (x) { return x.s; }).indexOf(s.id);
        if (ix >= 0) {
          el(sh, 'h3', '', 'Number ' + (ix + 1) + ' of ' + arr.length + ' on List ' + tab);
          var l3 = el(sh, 'div', 'line');
          var move = function (to) { var ids = arr.map(function (x) { return x.s; }); ids.splice(ix, 1); ids.splice(to, 0, s.id); change(function () { return ABC.order(singer, TIERS.indexOf(tab) + 1, ids); }); };
          btn(l3, '⤒ Top', '', function () { move(0); }).disabled = ix === 0;
          btn(l3, '↑ Up', '', function () { move(ix - 1); }).disabled = ix === 0;
          btn(l3, '↓ Down', '', function () { move(ix + 1); }).disabled = ix === arr.length - 1;
        }
      }
      var rep = repCur();
      if (!q && e.kind === 'rep' && rep) {
        var j = rep.items.map(function (x) { return x.s; }).indexOf(s.id);
        if (j >= 0) {
          el(sh, 'h3', '', 'Number ' + (j + 1) + ' of ' + rep.items.length + ' in ' + rep.name);
          var l4 = el(sh, 'div', 'line');
          var shift = function (to) { var it = rep.items.splice(j, 1)[0]; rep.items.splice(to, 0, it); saveReps(); repaintSheet(); };
          btn(l4, '⤒ Top', '', function () { shift(0); }).disabled = j === 0;
          btn(l4, '↑ Up', '', function () { shift(j - 1); }).disabled = j === 0;
          btn(l4, '↓ Down', '', function () { shift(j + 1); }).disabled = j === rep.items.length - 1;
          if (versions(s.id).length > 1) btn(l4, 'Pitch here: ' + fmtP(pitchOf(s.id, rep.items[j].v)), '', function () { var v = versions(s.id), k = 0; v.forEach(function (x, n) { if (x.id === rep.items[j].v) k = n; }); rep.items[j].v = v[(k + 1) % v.length].id; saveReps(); repaintSheet(); });
        }
      }
      el(sh, 'h3', '', 'Repertoires');
      REP.list.forEach(function (r) {
        var at = r.items.map(function (x) { return x.s; }).indexOf(s.id), it = el(sh, 'div', 'item');
        btn(it, (at >= 0 ? '✓ ' : '＋ ') + r.name, at >= 0 ? 'on' : '', function () { if (at >= 0) r.items.splice(at, 1); else { var sp = atPitch(s.id, savedPitch(singer, s.id)); r.items.push({ s: s.id, v: sp ? sp.id : s.id, t: Date.now() }); if (mode !== 'reps') REP.cur = r.id; } saveReps(); repaintSheet(); });
      });
      btn(sh, '＋ New repertoire…', '', function () { nameSheet('New repertoire', '', function (n) { var r = { id: Date.now(), name: n, items: [{ s: s.id, v: s.id, t: Date.now() }] }; REP.list.push(r); REP.cur = r.id; saveReps(); songSheet(e); }); });
    });
  }
  function nameSheet(title, value, done, hint) {
    openSheet(function (sh) {
      el(sh, 'h2', '', title); el(sh, 'h3', '', hint || 'Name (Birthday, Anniversary, Wedding…)');
      var inp = el(sh, 'input'); inp.type = 'text'; inp.value = value; inp.maxLength = 40;
      btn(sh, 'Save', 'pri', function () { var n = inp.value.trim(); if (n) done(n); }).style.width = '100%';
    });
  }
  function repSheet() {
    openSheet(function (sh) {
      el(sh, 'h2', '', 'Repertoires'); el(sh, 'p', '', 'Kept on this phone.');
      REP.list.forEach(function (r) {
        var it = el(sh, 'div', 'item');
        btn(it, r.name + '  ·  ' + r.items.length, repCur() === r ? 'on' : '', function () { REP.cur = r.id; saveReps(); closeSheet(); render(false); });
        btn(it, '✎', '', function () { nameSheet('Rename', r.name, function (n) { r.name = n; saveReps(); repSheet(); }); });
        var del = btn(it, '🗑', '', function () {
          if (del.getAttribute('data-sure')) { REP.list = REP.list.filter(function (x) { return x !== r; }); saveReps(); repaintSheet(); pruneSaved(); return; }
          del.setAttribute('data-sure', '1'); del.textContent = 'Delete?';          // a second tap on the same button confirms
        });
      });
      btn(sh, '＋ New repertoire…', 'pri', function () { nameSheet('New repertoire', '', function (n) { var r = { id: Date.now(), name: n, items: [] }; REP.list.push(r); REP.cur = r.id; saveReps(); closeSheet(); render(false); }); }).style.width = '100%';
    });
  }
  function infoSheet() {
    openSheet(function (sh) {
      el(sh, 'h2', '', 'Cantoria on this iPhone');
      el(sh, 'p', '', 'Songs play from <?= $LOCAL ? 'your computer, which has to be switched on' : 'the server over Wi-Fi or mobile data' ?>. For a place with no connection, open a repertoire and tap Save for offline.');
      el(sh, 'p', '', 'Tap a song’s name for A B C, repertoires, pitch versions and moving it. Turn the phone sideways while a song plays to read the lyrics large.');
      el(sh, 'p', '', 'For an icon like an app: in Safari tap Share, then Add to Home Screen.');
      el(sh, 'p', '', Object.keys(songs).length.toLocaleString('en-US') + ' songs.');
      btn(sh, 'Get new songs and lists', 'pri', async function () { closeSheet(); toast('Getting the latest…', '#93c5fd'); try { await load(); toast('✓ Up to date.', '#34d399'); } catch (e) { toast('No connection. Nothing changed.'); } }).style.width = '100%';
      var av = btn(sh, 'Automatic song volume: ' + (AUTO_VOL ? 'on' : 'off'), '', function () { try { AUTO_VOL = !AUTO_VOL; localStorage.setItem('ph_autovol', AUTO_VOL ? '1' : '0'); } catch (e) {} repaintSheet(); });
      av.style.width = '100%'; av.style.marginTop = '8px';
      // Moving repertoires from one Cantoria icon to another (each icon keeps its own): copy them in one, paste them in the other.
      var cp = btn(sh, 'Copy my repertoires (' + REP.list.length + ')', '', function () {
        var text = JSON.stringify({ cantoria: 1, list: REP.list.map(function (r) { return { id: r.id, name: r.name, items: r.items }; }) });
        var done = function () { cp.textContent = '✓ Copied. Now open the other icon, tap ⓘ, then Paste repertoires.'; };
        var byHand = function () { var a = el(sh, 'textarea', ''); a.value = text; a.style.cssText = 'width:100%;height:90px'; a.select(); cp.textContent = 'Hold on the box below, Select All, Copy'; };
        if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, byHand); else byHand();
      });
      cp.style.width = '100%'; cp.style.marginTop = '8px';
      var ps = btn(sh, 'Paste repertoires', '', function () {
        ps.style.display = 'none';
        var a = el(sh, 'textarea', ''); a.placeholder = 'Hold your finger here, then tap Paste'; a.style.cssText = 'width:100%;height:90px;margin-top:8px;font-size:16px';
        a.addEventListener('input', function () {
          var j = null; try { j = JSON.parse(a.value); } catch (e) {}
          if (!j || j.cantoria !== 1 || !Array.isArray(j.list)) return toast('That is not a copy of your repertoires.', '#f87171');
          var n = 0;
          j.list.forEach(function (r) {                                  // same name = add what is missing; nothing is ever removed
            var mine = REP.list.filter(function (x) { return x.name === r.name; })[0];
            if (!mine) { mine = { id: Date.now() + n, name: String(r.name), items: [] }; REP.list.push(mine); }
            (r.items || []).forEach(function (it) { if (it && it.s && !mine.items.some(function (x) { return x.s === it.s; })) mine.items.push({ s: it.s, v: it.v || it.s, t: it.t || Date.now() }); });
            n++;
          });
          if (!repCur() && REP.list.length) REP.cur = REP.list[0].id;
          saveReps(); closeSheet(); render(false); toast('✓ ' + n + (n === 1 ? ' repertoire' : ' repertoires') + ' brought over.', '#34d399');
        });
        a.focus();
      });
      ps.style.width = '100%'; ps.style.marginTop = '8px';
    });
  }

  // ---------- playing ----------
  var AUTO_VOL = true; try { AUTO_VOL = localStorage.getItem('ph_autovol') !== '0'; } catch (e) {}
  var AC = null, srcNode = null, gainNode = null;
  function audioPrep() {                                   // inside the tap, before anything else - iOS only lets a tap start sound
    try { if (navigator.audioSession) navigator.audioSession.type = 'playback'; } catch (e) {}   // sound even with the ring switch on silent
    if (!AUTO_VOL) return;
    try { if (!AC) AC = new (window.AudioContext || window.webkitAudioContext)(); if (AC.state !== 'running') AC.resume().catch(function () {}); } catch (e) { AC = null; }
  }
  function audioRoute(v, db) {                             // the same automatic level as the iPad: turn loud songs down, never up past the limiter
    if (!AC) return;
    if (!AUTO_VOL) { if (gainNode) gainNode.gain.value = 1; return; }   // switched off: songs play as they are
    try {
      if (!srcNode) {
        srcNode = AC.createMediaElementSource(v); gainNode = AC.createGain();
        var lim = AC.createDynamicsCompressor(); lim.threshold.value = -1; lim.knee.value = 0; lim.ratio.value = 20; lim.attack.value = 0.003; lim.release.value = 0.1;
        srcNode.connect(gainNode); gainNode.connect(lim); lim.connect(AC.destination);
        v.addEventListener('playing', function () { if (AC.state !== 'running') AC.resume().catch(function () {}); });
        document.addEventListener('visibilitychange', function () { if (!document.hidden && AC.state !== 'running') AC.resume().catch(function () {}); });
      }
      gainNode.gain.value = Math.pow(10, (db || 0) / 20);
    } catch (e) {}
  }
  var wl = null;
  function wake(on) {
    if (on && navigator.wakeLock && !wl) navigator.wakeLock.request('screen').then(function (x) { wl = x; x.addEventListener('release', function () { wl = null; }); }).catch(function () {});
    if (!on && wl) { wl.release().catch(function () {}); wl = null; }
  }
  var v = $('#vid'), seek = $('#pseek'), dragging = false, RUN = null, hideTimer = null;
  function mmss(x) { x = Math.max(0, Math.floor(x || 0)); return Math.floor(x / 60) + ':' + ('0' + (x % 60)).slice(-2); }
  function showBar() { var p = $('#player'); p.classList.remove('clean'); clearTimeout(hideTimer); hideTimer = setTimeout(function () { if (!v.paused && !dragging) p.classList.add('clean'); }, 4000); }
  var SEEK = 0;                                              // where Resume picks the song up; 0 = from the beginning
  function play(vid, s, at) {
    SEEK = at || 0;
    var b = (baked[s.id] || []).filter(function (x) { return x.id === vid; })[0], p = b ? b.pitch : 0;
    $('#wait').textContent = 'Loading the song…'; $('#wait').style.display = '';
    v.src = blobs[vid] || songUrl(vid); audioRoute(v, (b || s).g || 0);
    $('#pname').textContent = s.title + ' — ' + s.artist;
    $('#pinfo').textContent = (p === 0 ? 'Original pitch' : 'Pitch ' + fmtP(p)) + (RUN ? ' · song ' + (RUN.idx + 1) + ' of ' + RUN.items.length : '');
    $('#pnext').style.display = RUN && RUN.idx + 1 < RUN.items.length ? '' : 'none';
    seek.value = 0; $('#ptime').textContent = '0:00';
    $('#player').classList.add('on'); showBar(); wake(true);
    v.play().catch(function () {});
    NOW = { vid: vid, s: s };
  }
  var NOW = null, LAST = null;                              // LAST = the song just closed: Resume stays at the bottom and picks it up where it stopped; a tap on that song plays it from the beginning (Claude, 1 Jan 2027)
  function closePlayer() {
    var sung = v.ended || (v.duration && v.currentTime > v.duration * 0.8);
    if (NOW) LAST = { vid: NOW.vid, s: NOW.s, run: RUN, idx: RUN ? RUN.idx : 0, at: v.ended ? 0 : (v.currentTime || SEEK) };
    NOW = null; RUN = null; v.pause(); v.removeAttribute('src'); v.load(); $('#player').classList.remove('on'); wake(false);
    if (LAST) { document.body.classList.add('again'); $('#aresume').textContent = (LAST.at >= 1 ? '▶ Resume — ' : '▶ Play again — ') + LAST.s.title; }
    if (q && sung) { q = ''; $('#q').value = ''; render(false); } else if (ready) render(true);   // the search is done once a song is sung; stopped early, the list stays where it was
  }
  function playLast(at) { audioPrep(); RUN = LAST.run; if (RUN) RUN.idx = LAST.idx; play(LAST.vid, LAST.s, at); }
  $('#aresume').onclick = function () { if (LAST) playLast(LAST.at); };
  v.addEventListener('loadedmetadata', function () { if (SEEK) { v.currentTime = SEEK; SEEK = 0; } });
  function runPlay(i) {
    if (!RUN) return;
    while (i < RUN.items.length && !songs[RUN.items[i].s]) i++;
    if (i >= RUN.items.length) { closePlayer(); toast('✓ That was the last song.', '#34d399'); return; }
    RUN.idx = i; var it = RUN.items[i]; play(it.v, songs[it.s]);
  }
  v.addEventListener('playing', function () { $('#wait').style.display = 'none'; $('#ppp').textContent = '⏸'; showBar(); wake(true); });
  v.addEventListener('pause', function () { $('#ppp').textContent = '▶'; $('#player').classList.remove('clean'); });
  v.addEventListener('waiting', function () { $('#wait').textContent = 'Waiting for the connection…'; $('#wait').style.display = ''; });
  v.addEventListener('error', function () { if (!v.getAttribute('src')) return; $('#wait').textContent = 'This song could not be played. Check Wi-Fi, tap Stop and try again.'; $('#wait').style.display = ''; });
  v.addEventListener('ended', function () { if (RUN) runPlay(RUN.idx + 1); });
  v.addEventListener('timeupdate', function () { if (!dragging && v.duration) seek.value = Math.round(v.currentTime / v.duration * 1000); $('#ptime').textContent = mmss(v.currentTime) + ' / ' + mmss(v.duration); });
  seek.addEventListener('input', function () { dragging = true; });
  seek.addEventListener('change', function () { dragging = false; if (v.duration) v.currentTime = seek.value / 1000 * v.duration; showBar(); });
  v.addEventListener('click', function () { if ($('#player').classList.contains('clean')) showBar(); else if (!v.paused) $('#player').classList.add('clean'); });
  $('#ppp').onclick = function () { audioPrep(); if (v.paused) v.play().catch(function () {}); else v.pause(); };
  $('#prestart').onclick = function () { v.currentTime = 0; v.play().catch(function () {}); };
  $('#pstop').onclick = closePlayer;
  $('#pnext').onclick = function () { if (RUN) runPlay(RUN.idx + 1); };

  // ---------- taps ----------
  $('#list').addEventListener('click', function (ev) {
    if (Date.now() - swipedAt < 400) return;                // the end of a swipe is not a tap
    var t = ev.target.closest('button'), open = $('#list .row.open');
    if (t && t.className === 'del') { var rp = repCur(); rp.items.splice(+t.parentNode.getAttribute('data-ix'), 1); saveReps(); render(true); return; }
    if (open) { closeRow(open); return; }
    if (!t) return;
    if (t.hasAttribute('data-tier')) {                     // the lit letter again takes the song off the list
      var sid2 = t.getAttribute('data-s'), k = +t.getAttribute('data-tier'), off = tierOf(singer, sid2) === TIERS[k - 1];
      change(function () { return ABC.setTier(singer, sid2, off ? 0 : k); }, off ? '✓ Taken off ' + singer + '’s list ' + TIERS[k - 1] + '.' : '✓ On ' + singer + '’s list ' + TIERS[k - 1] + '.');
      return;
    }
    if (t.hasAttribute('data-pick')) {
      var sid = t.getAttribute('data-pick'), at = PICK.indexOf(sid); if (at >= 0) PICK.splice(at, 1); else PICK.push(sid);
      var row = t.closest('.row'); row.classList.toggle('picked', at < 0); row.querySelector('.tick').textContent = at < 0 ? '✓' : ''; paintPick(); return;
    }
    if (t.hasAttribute('data-play')) { var e = cur[+t.getAttribute('data-i')]; audioPrep(); RUN = null; play(t.getAttribute('data-play'), e.s); return; }
    if (t.hasAttribute('data-more')) { var m = cur[+t.getAttribute('data-more')]; if (LAST && m.s.id === LAST.s.id) playLast(); else songSheet(m); }
  });
  // swipe a song in a repertoire to the left and a Remove button appears, as in Mail
  var sx = 0, sy = 0, swiping = null, swipedAt = 0;
  function closeRow(row) { row.classList.remove('open'); var d = row.querySelector('.del'); if (d) row.removeChild(d); }
  $('#list').addEventListener('pointerdown', function (ev) { swiping = ev.target.closest('.row.swipe'); sx = ev.clientX; sy = ev.clientY; });
  $('#list').addEventListener('pointercancel', function () { swiping = null; });
  $('#list').addEventListener('pointermove', function (ev) {
    if (!swiping) return;
    var dx = ev.clientX - sx, dy = ev.clientY - sy; if (Math.abs(dx) < 40 || Math.abs(dx) < Math.abs(dy) * 1.5) return;
    var other = $('#list .row.open'); if (other && other !== swiping) closeRow(other);
    if (dx < 0 && !swiping.classList.contains('open')) { swiping.classList.add('open'); el(swiping, 'button', 'del', 'Remove'); }
    else if (dx > 0) closeRow(swiping);
    swipedAt = Date.now(); swiping = null;
  });
  $('#sub').addEventListener('click', function (ev) {
    var t = ev.target.closest('button'); if (!t) return;
    if (t.id === 'pickb') { songsPick = !songsPick; PICK = []; toast(''); render(true); }
    else if (t.id === 'whob') singerSheet();
    else if (t.id === 'repb') { if (REP.list.length) repMenu(); else repSheet(); }
    else if (t.id === 'repedit') repSheet();
    else if (t.id === 'offb') {
      var rr = repCur(); if (!rr) return;
      if (!rr.offline || missingOf(rr).length) saveOffline(rr);
      else if (t.getAttribute('data-sure')) { rr.offline = false; saveReps(); pruneSaved(); toast('Removed from the phone. The repertoire is still here.', '#34d399'); }
      else { t.setAttribute('data-sure', '1'); t.textContent = 'Tap again to remove from the phone'; }
    }
    else if (t.hasAttribute('data-rep')) { REP.cur = +t.getAttribute('data-rep'); saveReps(); render(false); }
    else if (t.id === 'runall') { var r = repCur(); if (!r) return; audioPrep(); RUN = { items: r.items.slice(), idx: 0 }; runPlay(0); }
    else if (t.hasAttribute('data-tab')) { tab = t.getAttribute('data-tab'); try { localStorage.setItem('ph_tab', tab); } catch (e) {} render(false); }
  });
  $('#tabs').addEventListener('click', function (ev) { var t = ev.target.closest('button'); if (!t) return; mode = t.getAttribute('data-m'); PICK = []; songsPick = false; q = ''; $('#q').value = ''; toast(''); render(false); });
  var qt = null; $('#q').addEventListener('input', function () { q = this.value; clearTimeout(qt); qt = setTimeout(function () { render(false); }, 150); });
  $('#q').addEventListener('keydown', function (e) { if (e.key === 'Enter') this.blur(); });
  $('#info').onclick = infoSheet;
  $('#reload').onclick = function () {                      // the whole app again, newest version; he lands on the same tab
    try { sessionStorage.setItem('ph_mode', mode); } catch (e) {}
    location.reload();
  };
  try { var was = sessionStorage.getItem('ph_mode'); if (was) { mode = was; sessionStorage.removeItem('ph_mode'); } } catch (e) {}

  // ---------- loading ----------
  async function load() {
    var cat = await ask('/phone.php?catalog=1'), lists = await ABC.load();
    songs = {}; baked = {};
    cat.songs.forEach(function (s) { songs[s.id] = s; });
    cat.baked.forEach(function (b) { (baked[b.song] = baked[b.song] || []).push(b); });
    LISTS = lists;
    if (!LISTS[singer]) singer = LISTS[ME] ? ME : (Object.keys(LISTS)[0] || ME);
    try { await loadSaved(); } catch (e) {}
    REP.list.forEach(function (r) { r.items.forEach(function (it) {   // a pitch was changed on the laptop and the old version retired: take the new one
      if (!songs[it.s] || versions(it.s).some(function (v) { return v.id === it.v; })) return;
      var n = atPitch(it.s, savedPitch(singer, it.s)); it.v = n ? n.id : it.s; saveReps();
    }); });
    ready = true; render(false);
    if ('serviceWorker' in navigator) navigator.serviceWorker.register('/phone.php?sw=1', { scope: '/phone.php' }).catch(function () {});
  }
  document.addEventListener('visibilitychange', async function () {      // coming back to the app: the lists may have changed on the Mac
    if (document.hidden || !ready || $('#player').classList.contains('on') || sheetPaint) return;
    try { LISTS = await ABC.load(); render(true); } catch (e) {}
  });
<?php if ($LOCAL): ?>
  // ----- YouTube: search here, the computer fetches, the song goes onto a list -----
  (function () {
    var waiting = []; try { waiting = JSON.parse(localStorage.getItem('ph_yt') || '[]'); } catch (e) {}
    var found = [], note = '', into = 1; try { into = +localStorage.getItem('ph_yt_list') || 1; } catch (e) {}
    var bar = document.createElement('button'); bar.id = 'ytopen'; $('#q').placeholder = 'Search your songs first';
    function label() {                                     // YouTube is offered only after he has looked in his own songs (or while a download is on its way)
      var t = $('#q').value.trim(), n = waiting.filter(function (w) { return !w.over; }).length; if (/^([-+−]\s*\d{0,2}|minus\s*\d{0,2})$/i.test(t)) t = '';   // a pitch search is not a song to look for on YouTube
      bar.style.display = t || n ? '' : 'none';
      bar.textContent = t ? '▶ Not there? Search YouTube for “' + t + '”' : '▶ Getting your new song…';
    }
    setInterval(label, 300);
    bar.style.cssText = 'display:none;width:100%;margin-top:8px;border-color:#ff5a5a;overflow:hidden;text-overflow:ellipsis;white-space:nowrap'; $('#top').appendChild(bar);
    var pane = document.createElement('div'); pane.style.cssText = 'display:none;position:fixed;inset:0;z-index:40;background:var(--bg);overflow-y:auto;padding:calc(env(safe-area-inset-top) + 10px) 12px 40px';
    pane.innerHTML = '<div style="display:flex;gap:8px"><input id="ytq" type="search" placeholder="Singer and song" style="flex:1;min-width:0;height:46px;padding:0 12px"><button id="ytgo" class="pri">Search</button><button id="ytx">✕</button></div><div id="ytl" style="display:flex;gap:6px;align-items:center;margin-top:8px"><span style="white-space:nowrap">Put it on</span></div><div id="ytw" style="margin-top:8px;color:#fbbf24"></div><div id="ytr"></div>';
    document.body.appendChild(pane);
    function keep() { try { localStorage.setItem('ph_yt', JSON.stringify(waiting)); } catch (e) {} }
    function call(op, data) { var fd = new FormData(); for (var k in data) fd.append(k, data[k]); return ask('/phone.php?yt=' + op, { method: 'POST', body: fd, headers: { 'X-Cantoria-Phone': '1' } }); }
    function paint() {
      $('#ytl').innerHTML = '<span style="white-space:nowrap">Put it on</span>' + [1, 2, 3].map(function (t) { return '<button data-l="' + t + '" class="' + (into === t ? 'pri' : '') + '" style="flex:1">List ' + 'ABC'[t - 1] + '</button>'; }).join('');
      $('#ytw').innerHTML = (note ? '<div>' + esc(note) + '</div>' : '') + waiting.map(function (w, n) { return '<div style="margin-bottom:6px">' + esc(w.msg || ('Getting “' + w.title + '” for List ' + 'ABC'[w.tier - 1] + '…')) + (w.ok ? '<button data-go="' + n + '" class="pri" style="display:block;width:100%;margin-top:6px">Go to List ' + 'ABC'[w.tier - 1] + ' ›</button>' : '') + '</div>'; }).join('');
      $('#ytr').innerHTML = found.map(function (r, i) {
        return '<div style="border-bottom:1px solid var(--line);padding:10px 0"><b>' + esc(r.title) + '</b><div style="color:var(--muted);font-size:14px">' + esc([r.len, r.chan, r.views ? Number(r.views).toLocaleString() + ' views' : '', r.have && r.have.length ? '✓ you have this song' : ''].filter(Boolean).join(' · ')) + '</div>' +
          '<button data-i="' + i + '" style="width:100%;margin-top:6px' + (r.picked ? ';background:var(--green);border-color:var(--green);color:#0b1220">✓ On List ' + 'ABC'[r.picked - 1] : '">+ Add to List ' + 'ABC'[into - 1]) + '</button></div>';
      }).join('');
    }
    async function search() {
      var text = $('#ytq').value.trim(); if (!text) return;
      $('#ytq').blur(); found = []; note = 'Your computer is searching YouTube…'; paint();
      try {
        var a = await call('search', { q: text }); if (!a.ok) throw new Error(a.error);
        for (var i = 0; i < 60; i++) {
          await new Promise(function (r) { setTimeout(r, 1500); });
          var d = await call('results', { id: a.id }); if (!d.ok) throw new Error(d.error);
          if (d.status !== 'Pending') { found = d.results.filter(function (x) { return x.ok; }); note = d.status === 'Error' ? d.note : found.length ? '' : 'Nothing found - try other words.'; paint(); return; }
        }
        note = 'No answer from the computer yet - try again.';
      } catch (e) { note = 'Search failed: ' + (e.message || e); }
      paint();
    }
    var busy = false;
    async function check() {
      if (busy) return; busy = true;
      for (var w of waiting.slice()) {
        if (w.over) continue;
        try {
          var d = await call('state', { id: w.id });
          if (d.status === 'Done') {
            var r = await post({ op: 'tier', person: w.person, s: d.song, tier: w.tier }); if (r && r.ok === false) throw new Error(r.error);
            await load(); w.over = 1; w.ok = 1; pane.scrollTop = 0; w.msg = '✓ “' + w.title + '” is on List ' + 'ABC'[w.tier - 1] + '.';
            toast(w.msg, '#34d399');
          } else if (d.status === 'Error' || d.status === 'Gone') { w.over = 1; w.msg = 'Could not get “' + w.title + '”: ' + (d.note || 'it was removed'); }
        } catch (e) {}
      }
      keep(); paint(); busy = false;
    }
    bar.addEventListener('click', function () { waiting = waiting.filter(function (w) { return !w.over; }); keep(); pane.style.display = 'block'; $('#ytq').value = $('#q').value; paint(); if ($('#ytq').value) search(); else $('#ytq').focus(); });
    pane.addEventListener('click', async function (ev) {
      var b = ev.target.closest('button'); if (!b) return;
      if (b.id === 'ytx') { pane.style.display = 'none'; return; }
      if (b.id === 'ytgo') return search();
      if (b.getAttribute('data-go')) {                     // straight to the list the new song went on
        var w = waiting[+b.getAttribute('data-go')]; if (!w) return;
        pane.style.display = 'none'; mode = 'singers'; setSinger(w.person); tab = 'ABC'[w.tier - 1]; q = ''; $('#q').value = ''; PICK = []; songsPick = false;
        try { localStorage.setItem('ph_tab', tab); } catch (e) {}
        document.querySelectorAll('#tabs button').forEach(function (x) { x.classList.toggle('on', x.getAttribute('data-m') === 'singers'); });
        render(false); return;
      }
      if (b.getAttribute('data-l')) { into = +b.getAttribute('data-l'); try { localStorage.setItem('ph_yt_list', into); } catch (e) {} paint(); return; }
      var r = found[b.getAttribute('data-i')]; if (!r || r.picked) return; r.picked = into; paint();   // the chosen list lights up at once
      try { var a = await call('get', { url: r.url }); if (!a.ok) throw new Error(a.error); waiting.push({ id: a.id, title: r.title, tier: r.picked, person: singer }); keep(); note = ''; paint(); }
      catch (e) { r.picked = 0; paint(); toast('Not started: ' + (e.message || e), '#f87171'); }
    });
    $('#ytq').addEventListener('keydown', function (e) { if (e.key === 'Enter') search(); });
    setInterval(function () { if (!document.hidden && waiting.some(function (w) { return !w.over; })) check(); }, 5000);
  })();
<?php endif; ?>
  load().catch(function (e) { $('#more').textContent = 'Could not load the songs (' + (e.message || e) + '). Check Wi-Fi and reload.'; });
})();
</script>
</body></html>
