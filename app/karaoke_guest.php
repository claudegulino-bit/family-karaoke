<?php
// karaoke_guest.php — song requests from guests' own phones (2026-09-06).
// NO login: gated by a rotating party token (?t=...) carried in the QR code shown on the
// Up Next panel. Request-ONLY: a guest can search the song database and put (their name,
// a song) into the Up Next line — nothing else. No play, no pitch, no delete, no rename.
// Caps: 3 waiting songs per name, 50 waiting total. The host runs the line from karaoke.php.
//
// Two worlds, one page (2026-09-08): on casAI the guests reach it over the internet at
// the shared server; on a standalone Mac they reach the Mac itself on the house Wi-Fi. What a
// guest can do is identical, and identically small.
require_once __DIR__ . '/karaoke_backend.php';
$KAR_LOCAL = kar_is_local();

header('Cache-Control: no-store');
function gh($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

if ($KAR_LOCAL) {
    $pdo = kar_db();
} else {
    $cfg = require __DIR__ . '/../config/database.php';
    $pdo = new PDO("mysql:host={$cfg['host']};dbname={$cfg['database']};charset=utf8mb4",
        $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}
// "12 hours ago", in whichever dialect this install speaks — the guest caps are the same
// either way, only the way of saying it differs.
$KAR_12H = kar_ago(12, 'hours');

$tok = trim($_REQUEST['t'] ?? '');
$real = '';
try { $real = (string)$pdo->query("SELECT v FROM karaoke_settings WHERE k='guest_token'")->fetchColumn(); } catch (Throwable $e) {}
$tokenOk = $real !== '' && $tok !== '' && hash_equals($real, $tok);

// ---- JSON actions (request / line state) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    if (!$tokenOk) { echo json_encode(['ok' => false, 'error' => 'This party code is no longer valid — scan the QR code on the screen again.']); exit; }
    $act = $_POST['action'] ?? '';
    /** @var bool $KAR_LOCAL */
    $qState = function() use ($pdo) {
        $rows = [];
        foreach ($pdo->query("SELECT singer, filename, status FROM karaoke_sing_queue WHERE status IN ('Singing','Waiting') ORDER BY (status='Singing') DESC, position ASC, id ASC") as $r) {
            $rows[] = ['singer' => $r['singer'], 'song' => preg_replace('/\.[a-z0-9]{2,4}$/i', '', $r['filename']), 'status' => $r['status']];
        }
        return $rows;
    };
    // The guest's own download requests (last 12h) — shown as live status on their phone.
    $dlState = function($name) use ($pdo, $KAR_12H) {
        if ($name === '') return [];
        $st = $pdo->prepare("SELECT id, status, title, note FROM karaoke_downloads WHERE requested_by = ? AND requested_at > $KAR_12H ORDER BY id DESC LIMIT 5");
        $st->execute([$name]);
        $rows = [];
        foreach ($st as $r) {
            // The id is what lets the page tell an old request from a new one — without it the
            // baseline matches on undefined and hides EVERY request, new ones included.
            $rows[] = ['id' => (int)$r['id'], 'status' => $r['status'],
                       'title' => (string)$r['title'], 'note' => (string)$r['note']];
        }
        return $rows;
    };
    $gName = trim($_POST['name'] ?? '');
    try {
        if ($act === 'claim') {
            // The guest tells us their first name; we tell them the name they actually get.
            // If somebody is already singing under it, we ask for the first letter of their
            // surname rather than numbering them — "Mike G" means something, "Mike 2" does not.
            $first = kar_first_name($gName);
            if ($first === '') throw new Exception('Please type your first name.');
            $initial = trim((string)($_POST['initial'] ?? ''));
            if ($initial === '' && kar_name_busy($pdo, $first)) {
                echo json_encode(['ok' => true, 'error' => '', 'needs_initial' => true, 'first' => $first,
                                  'queue' => $qState(), 'dls' => []], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $granted = kar_claim_name($pdo, $first, $initial);
            echo json_encode(['ok' => true, 'error' => '', 'name' => $granted,
                              'queue' => $qState(), 'dls' => $dlState($granted)], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($act === 'ytsearch') {
            // The page cannot run yt-dlp itself, so the search is a request the Mac answers.
            if ($gName === '') throw new Exception('Please type your first name first.');
            $q = trim((string)($_POST['q'] ?? ''));
            if ($q === '' || mb_strlen($q) > 120) throw new Exception('Type the singer or the name of the song.');
            $recent = $pdo->prepare("SELECT COUNT(*) FROM karaoke_searches
                                     WHERE requested_by = ? AND requested_at > " . kar_ago(1, 'minutes'));
            $recent->execute([$gName]);
            if ((int)$recent->fetchColumn() >= 8) throw new Exception('Give it a moment — too many searches at once.');
            $pdo->prepare("INSERT INTO karaoke_searches (query, requested_by) VALUES (?,?)")->execute([$q, $gName]);
            $sid = (int)$pdo->lastInsertId();
            if ($KAR_LOCAL) kar_worker_spawn();   // nothing polls a queue here — start it now
            echo json_encode(['ok' => true, 'error' => '', 'sid' => $sid], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($act === 'ytpoll') {
            $sid = (int)($_POST['sid'] ?? 0);
            $st = $pdo->prepare("SELECT status, results, note FROM karaoke_searches WHERE id = ?");
            $st->execute([$sid]);
            $r = $st->fetch();
            if (!$r) throw new Exception('That search expired — try again.');
            echo json_encode(['ok' => true, 'error' => '', 'status' => $r['status'],
                              'results' => $r['results'] ? json_decode($r['results'], true) : [],
                              'note' => (string)$r['note']], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($act === 'dlreq') {
            // Guest brings a NEW song: paste a YouTube link -> the Mac downloads it into the
            // library, adds it to the guest's own Best list, and puts them in the Up Next line
            // (the owner's design, 2026-09-07). Caps keep it a party feature, not a firehose.
            $name = $gName;
            $url  = trim($_POST['url'] ?? '');
            if ($name === '' || mb_strlen($name) > 40 || strpos($name, '/') !== false || strpos($name, '\\') !== false) throw new Exception('Please enter your name first (up to 40 letters).');
            if (strlen($url) > 500 || !preg_match('#^https://(www\.|m\.|music\.)?(youtube\.com/(watch\?|shorts/)|youtu\.be/)[^\s]+$#', $url)) throw new Exception('That does not look like a YouTube link — in YouTube tap Share, then Copy link, and paste it here.');
            // TWO AT A TIME, not two a night (the owner, 2026-09-30: "up to two songs at a time... after
            // you sing those two songs, you can put two more in"). What counts is what this guest
            // has IN FLIGHT: new songs still downloading, plus the ones they brought that are
            // downloaded and still waiting in the queue to be sung. Once one is sung, there is room
            // for another. (It was 2 per night until 2026-09-30.)
            $fly = $pdo->prepare("SELECT COUNT(*) FROM karaoke_downloads WHERE requested_by = ? AND requested_at > $KAR_12H
                                  AND status IN ('Queued','Pending','Downloading')");
            $fly->execute([$name]);
            $wait = $pdo->prepare("SELECT COUNT(DISTINCT q.id) FROM karaoke_sing_queue q JOIN karaoke_downloads d
                                     ON d.filename = q.filename AND d.requested_by = q.singer
                                   WHERE q.singer = ? AND q.status = 'Waiting' AND d.requested_at > $KAR_12H");
            $wait->execute([$name]);
            if ((int)$fly->fetchColumn() + (int)$wait->fetchColumn() >= 2) throw new Exception('You already have 2 new songs on the way — sing one, then add another!');
            $all = $pdo->query("SELECT COUNT(*) FROM karaoke_downloads WHERE requested_by IS NOT NULL AND requested_at > $KAR_12H AND status <> 'Error'")->fetchColumn();
            if ((int)$all >= 15) throw new Exception('The download list is full for tonight — ask the host to add it.');
            $dup = $pdo->prepare("SELECT COUNT(*) FROM karaoke_downloads WHERE url = ? AND status IN ('Queued','Pending','Downloading')");
            $dup->execute([$url]);
            if ((int)$dup->fetchColumn() > 0) throw new Exception('That song is already being fetched — give it a few minutes.');
            // Straight to Pending: the Mac starts right away, nobody has to press anything.
            $pdo->prepare("INSERT INTO karaoke_downloads (url, requested_by, auto_sing, status) VALUES (?, ?, 1, 'Pending')")->execute([$url, $name]);
            if ($KAR_LOCAL) kar_worker_spawn();   // nobody is watching a queue here — start it now
            echo json_encode(['ok' => true, 'error' => '', 'queue' => $qState(), 'dls' => $dlState($name)], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($act === 'req') {
            $name = trim($_POST['name'] ?? '');
            $song = trim($_POST['song'] ?? '');
            if ($name === '' || mb_strlen($name) > 40 || strpos($name, '/') !== false || strpos($name, '\\') !== false) throw new Exception('Please enter your name (up to 40 letters).');
            if (!kar_catalog_has($pdo, $song)) throw new Exception('That song is not in the database anymore — search again.');
            $mine = $pdo->prepare("SELECT COUNT(*) FROM karaoke_sing_queue WHERE status='Waiting' AND singer = ?");
            $mine->execute([$name]);
            if ((int)$mine->fetchColumn() >= 3) throw new Exception('You already have 3 songs waiting — sing one first!');
            if ((int)$pdo->query("SELECT COUNT(*) FROM karaoke_sing_queue WHERE status='Waiting'")->fetchColumn() >= 50) throw new Exception('The queue is full right now — try again in a little while.');
            kar_q_before_add($pdo);   // a quiet gap of 3 h (or the first request ever) starts a new party
            $pos = (int)$pdo->query("SELECT COALESCE(MAX(position),0) FROM karaoke_sing_queue")->fetchColumn() + 1;
            // A saved singer gets their saved key; anybody else the original — the host can adjust it live.
            $pdo->prepare("INSERT INTO karaoke_sing_queue (singer, filename, pitch, status, position) VALUES (?,?,?,'Waiting',?)")->execute([$name, $song, kar_q_saved_pitch($pdo, $name, $song), $pos]);
            kar_q_save_to_a($pdo, $name, $song);
            kar_q_after_add($pdo);   // fairness on: a guest's request is placed fairly too (a guest once sang twice in a row)
        }
        echo json_encode(['ok' => true, 'error' => '', 'queue' => $qState(), 'dls' => $dlState($gName)], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage(), 'queue' => $qState(), 'dls' => $dlState($gName)], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ---- the page ----
$_db = $tokenOk ? kar_catalog() : [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Cantoria</title>
<style>
  * { box-sizing: border-box; }
  body { margin:0; background:#1A1F2C; color:#e2e8f0; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif; }
  .wrap { max-width:560px; margin:0 auto; padding:16px 14px 40px; }
  input { font-family:inherit; }
  /* Three sections, built identically so their titles line up and they read as three
     (the owner, 2026-09-14). Only the accent colour differs: gold = the queue, blue = the
     songs we already have, red = YouTube — red means YouTube everywhere in Cantoria. */
  .g-sec { margin-top:16px; border-radius:12px; padding:12px 14px; border:1px solid; }
  .g-sec-t { margin:0 0 6px; font-size:14.5px; font-weight:800; }
  .g-sec-s { margin:0 0 9px; color:#94a3b8; font-size:11.5px; line-height:1.45; }
</style>
</head>
<body>
<div class="wrap">
  <h1 style="margin:0 0 4px;font-size:20px;font-weight:800;color:#f3f4f6">🎤 Cantoria</h1>
<?php if (!$tokenOk): ?>
  <p style="color:#f87171;font-size:14px;margin-top:14px">This link isn't active. Scan the QR code on the karaoke screen to get in — and if you already did, ask the host to show the code again (it may have been renewed).</p>
<?php else: ?>
  <p style="color:#94a3b8;font-size:12.5px;margin:0 0 12px">Song requests — choose your name, find your song, tap Request, and you'll see your place in the queue.</p>
<?php
  // Everybody who already sings here (the owner, 2026-12-23: guests were making a second
  // copy of a singer under a slightly different name). They pick; typing is for newcomers.
  $gKnown = [];
  $gAdd = function($n) use (&$gKnown) { $n = trim((string)$n); if ($n !== '' && !in_array($n, ['Dance','Warm-Up'], true)) $gKnown[mb_strtolower($n)] = $gKnown[mb_strtolower($n)] ?? $n; };
  try { foreach ($pdo->query("SELECT name FROM karaoke_singers ORDER BY name") as $r) $gAdd($r['name']); } catch (Throwable $e) {}
  try { foreach ($pdo->query("SELECT DISTINCT person FROM karaoke_best ORDER BY person") as $r) $gAdd($r['person']); } catch (Throwable $e) {}
  ksort($gKnown); $gKnown = array_values($gKnown);
?>
  <select id="g-pick" aria-label="Your name" style="width:100%;background:#121620;border:1px solid #334155;border-radius:10px;color:#e2e8f0;font-family:inherit;font-size:16px;padding:11px 13px">
    <option value="">Choose your name…</option>
<?php foreach ($gKnown as $gk): ?>    <option value="<?= gh($gk) ?>"><?= gh($gk) ?></option>
<?php endforeach; ?>    <option value="+new">➕ New singer (my name is not here)</option>
  </select>
  <input id="g-name" type="text" placeholder="Type your first name" maxlength="20" autocomplete="given-name" style="display:none;margin-top:8px;width:100%;background:#121620;border:1px solid #334155;border-radius:10px;color:#e2e8f0;font-size:16px;padding:11px 13px">
  <button type="button" id="g-ok" onclick="gDone()" style="display:none;margin-top:8px;width:100%;font-family:inherit;background:#166534;border:1px solid #16a34a;color:#fff;cursor:pointer;font-size:15px;font-weight:700;padding:11px 0;border-radius:10px">That's my name</button>
  <div id="g-maybe" style="display:none;margin-top:8px;background:rgba(210,173,108,.08);border:1px solid rgba(210,173,108,.35);border-radius:10px;padding:10px 12px">
    <p style="margin:0 0 8px;color:#D2AD6C;font-size:13px;font-weight:700">Are you one of these?</p>
    <div id="g-maybe-list" style="display:flex;flex-wrap:wrap;gap:8px"></div>
  </div>
  <div id="g-initial-row" style="display:none;margin-top:8px;background:rgba(210,173,108,.08);border:1px solid rgba(210,173,108,.35);border-radius:10px;padding:10px 12px">
    <p id="g-initial-msg" style="margin:0 0 7px;color:#D2AD6C;font-size:12.5px"></p>
    <div style="display:flex;gap:8px">
      <input id="g-initial" type="text" maxlength="1" placeholder="G" style="flex:0 0 58px;text-align:center;background:#121620;border:1px solid #334155;border-radius:9px;color:#e2e8f0;font-size:16px;font-weight:700;padding:9px 0">
      <button type="button" onclick="gClaim(true)" style="flex:1;font-family:inherit;background:#3b3324;border:1px solid #D2AD6C;color:#f3d9a4;cursor:pointer;font-size:13.5px;font-weight:700;padding:9px 0;border-radius:9px">That's me</button>
    </div>
  </div>
  <div id="g-whoami" style="margin-top:6px;font-size:12px;color:#6ee7b7"></div>
  <div class="g-sec" style="background:rgba(210,173,108,.07);border-color:rgba(210,173,108,.35)">
    <p class="g-sec-t" style="color:#D2AD6C">🎶 Current queue</p>
    <p class="g-sec-s">Everyone waiting to sing, in order. Yours is highlighted.</p>
    <div id="g-line"></div>
  </div>
  <div class="g-sec" style="background:rgba(96,165,250,.07);border-color:rgba(96,165,250,.35)">
    <p class="g-sec-t" style="color:#93c5fd">🎵 Search for your song in our library</p>
    <p class="g-sec-s"><b style="color:#cbd5e1"><?= count($_db) ?> songs</b> are already here. Start typing and they appear — no button to press.</p>
    <input id="g-search" type="text" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" placeholder="Type an artist or a song title…" style="width:100%;background:#121620;border:1px solid #334155;border-radius:10px;color:#e2e8f0;font-size:16px;padding:11px 12px">
    <div id="g-results" style="margin-top:8px"></div>
  </div>
  <div class="g-sec" style="background:rgba(239,68,68,.07);border-color:rgba(239,68,68,.35)">
    <p class="g-sec-t" style="color:#fca5a5">▶ Search for your song on YouTube</p>
    <p class="g-sec-s">If your song is not in the list above, look for it on YouTube. It is fetched for you and added to the queue under your name — it takes a few minutes.</p>
    <div style="display:flex;gap:8px">
      <input id="g-yt" type="text" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" placeholder="e.g. Volare, or Andrea Bocelli" maxlength="120" style="flex:1;background:#121620;border:1px solid #334155;border-radius:10px;color:#e2e8f0;font-size:14px;padding:10px 12px">
      <button type="button" id="g-ytbtn" onclick="gYt()" style="flex:0 0 auto;font-family:inherit;background:#166534;border:1px solid #16a34a;color:#fff;cursor:pointer;font-size:14px;font-weight:700;padding:10px 16px;border-radius:10px">Search</button>
    </div>
    <div id="g-ytres" style="margin-top:10px"></div>
    <div id="g-dls" style="margin-top:6px"></div>
    <p style="margin:8px 0 0;color:#64748b;font-size:10.5px">The song downloads in a few minutes, joins the party list under your name, and you join the queue to sing it. Up to 2 new songs at a time — sing one and you can add another.</p>
  </div>
  <p style="color:#64748b;font-size:11px;margin-top:18px">Up to 3 songs waiting per person. A saved singer's songs play in their saved key, others at the original — the host can adjust it live.</p>
<script>
  var G_DB = <?= json_encode($_db, JSON_UNESCAPED_UNICODE) ?>;
  var G_TOK = <?= json_encode($tok) ?>;
  var gQueue = [];
  function gEsc(s){ return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
  var nameEl = document.getElementById('g-name');
  var pickEl = document.getElementById('g-pick');
  var G_KNOWN = <?= json_encode($gKnown, JSON_UNESCAPED_UNICODE) ?>;
  var G_ME = '', G_NEW = '', G_ASK = false;   // G_ASK: "are you one of these?" is waiting for an answer
  function gKey(s){ return String(s).normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().replace(/[^a-z0-9 ]/g,'').replace(/\s+/g,' ').trim(); }
  function gExact(n){ var k = gKey(n); return G_KNOWN.filter(function(x){ return gKey(x) === k; })[0] || ''; }
  // Short and formal forms of the same first name, English and Italian.
  var G_NICK = ['joe joseph joey giuseppe peppe pino','mike michael michele','tony anthony antonio antony','vicky vickie vicki victoria vittoria',
    'john johnny jon giovanni gianni','bob bobby rob robert roberto','bill billy will william guglielmo','sal salvatore salvo turi',
    'dan danny daniel daniele','rose rosie rosa rosalia','steve steven stephen stefano','nick nicky nicholas nicola nico',
    'frank francis francesco franco ciccio','carm carmela carmen melina','al alwyn alwin alvin','ella gabriella isabella','gio giovanni giorgio',
    'jim jimmy james giacomo','chris christopher christian cristina christina','kathy kate katie katherine caterina catherine','liz beth elizabeth elisabetta',
    'maria mary marie','angie angela angelina angelo','vinny vince vincent vincenzo enzo','lou louie louis luigi gigi'];
  function gDist(a,b){
    var d = [], i, j;
    for (i = 0; i <= a.length; i++) d[i] = [i];
    for (j = 0; j <= b.length; j++) d[0][j] = j;
    for (i = 1; i <= a.length; i++) for (j = 1; j <= b.length; j++) {
      d[i][j] = Math.min(d[i-1][j]+1, d[i][j-1]+1, d[i-1][j-1] + (a[i-1] === b[j-1] ? 0 : 1));
      if (i > 1 && j > 1 && a[i-1] === b[j-2] && a[i-2] === b[j-1]) d[i][j] = Math.min(d[i][j], d[i-2][j-2]+1);
    }
    return d[a.length][b.length];
  }
  function gLike(typed){
    var t = gKey(typed).split(' ')[0]; if (!t) return [];
    return G_KNOWN.filter(function(x){
      var k = gKey(x).split(' ')[0];
      if (!k) return false;
      if (k === t) return true;
      if (Math.min(t.length, k.length) >= 3 && (k.indexOf(t) === 0 || t.indexOf(k) === 0)) return true;
      if (Math.min(t.length, k.length) >= 3 && gDist(t, k) <= (Math.max(t.length, k.length) >= 6 ? 2 : 1)) return true;
      return G_NICK.some(function(g){ var w = g.split(' '); return w.indexOf(t) >= 0 && w.indexOf(k) >= 0; });
    }).slice(0, 4);
  }
  function gSave(typed, granted){ try { localStorage.setItem('kguest_name', typed); localStorage.setItem('kguest_granted', granted); } catch(e){} }
  function gGood(){
    var m = document.getElementById('g-need-name'); if (m) m.remove();
    [nameEl, pickEl].forEach(function(el){ el.style.borderColor = ''; el.style.boxShadow = ''; });
  }
  function gHideAsk(){
    G_ASK = false;
    document.getElementById('g-maybe').style.display = 'none';
    document.getElementById('g-initial-row').style.display = 'none';
  }
  function gIsKnown(name){        // a singer picked from the list: used exactly as saved
    pickEl.value = name; nameEl.value = name; nameEl.style.display = 'none'; document.getElementById('g-ok').style.display = 'none';
    gHideAsk(); G_ME = name; gSave(name, name); gShowMe(); gGood(); gLine();
  }
  function gAskMaybe(like, typed){
    var box = document.getElementById('g-maybe-list'); box.innerHTML = '';
    var add = function(label, strong, fn){
      var b = document.createElement('button'); b.type = 'button'; b.textContent = label; b.onclick = fn;
      b.style.cssText = 'font-family:inherit;cursor:pointer;font-size:13.5px;font-weight:700;padding:10px 14px;border-radius:9px;'
        + (strong ? 'background:#3b3324;border:1px solid #D2AD6C;color:#f3d9a4' : 'background:#1e293b;border:1px solid #475569;color:#cbd5e1');
      box.appendChild(b);
    };
    like.forEach(function(n){ add("Yes, I'm " + n, true, function(){ gIsKnown(n); }); });
    add("No, I'm new: " + typed, false, function(){ clearTimeout(G_TYPING); G_NEW = typed; gHideAsk(); gClaim(false); });
    G_ASK = true; document.getElementById('g-maybe').style.display = '';
  }
  pickEl.addEventListener('change', function(){
    gHideAsk(); G_ME = ''; gShowMe();
    if (pickEl.value === '+new') { nameEl.value = ''; nameEl.style.display = ''; document.getElementById('g-ok').style.display = ''; nameEl.focus(); return; }
    nameEl.style.display = 'none'; document.getElementById('g-ok').style.display = 'none'; nameEl.value = pickEl.value;
    if (pickEl.value) gIsKnown(pickEl.value);
  });
  function gWho(){ return G_ASK ? '' : (G_ME || (pickEl.value === '+new' ? nameEl.value.trim() : '')); }
  function gNeedName(){
    var msg = document.getElementById('g-need-name');
    if (!msg) {
      msg = document.createElement('p');
      msg.id = 'g-need-name';
      msg.style.cssText = 'margin:10px 0 0;padding:9px 12px;border-radius:8px;background:rgba(239,68,68,.14);'
        + 'border:1px solid #ef4444;color:#fecaca;font-size:13px;font-weight:700';
      nameEl.parentNode.insertBefore(msg, nameEl.nextSibling);
    }
    var at = G_ASK ? document.getElementById('g-maybe') : (pickEl.value === '+new' ? nameEl : pickEl);
    msg.textContent = G_ASK ? 'Answer the question about your name first.' : 'Choose your name here first, so the host knows who is singing.';
    if (at !== document.getElementById('g-maybe')) { at.style.borderColor = '#ef4444'; at.style.boxShadow = '0 0 0 3px rgba(239,68,68,.35)'; }
    try { at.scrollIntoView({block:'center', behavior:'smooth'}); } catch(e) { at.scrollIntoView(); }
    if (at.focus) at.focus();
  }
  // Typing a name clears the warning - nothing lingers once it is answered.
  // The check must not wait for the guest to leave the box (the owner, 2026-12-23: "I put
  // down Claudia. Nothing happens"): it looks after a short pause in the typing.
  var G_TYPING = null;
  nameEl.addEventListener('input', function(){
    if (nameEl.value.trim()) gGood();
    gHideAsk(); G_ME = ''; gShowMe();
    clearTimeout(G_TYPING);
    G_TYPING = setTimeout(function(){
      var typed = nameEl.value.trim(); if (typed.length < 3 || gExact(typed)) return;
      var like = gLike(typed); if (like.length) gAskMaybe(like, typed);
    }, 500);
  });
  nameEl.addEventListener('keydown', function(e){ if (e.key === 'Enter') { e.preventDefault(); gDone(); nameEl.blur(); } });
  function gShowMe(){
    var el = document.getElementById('g-whoami');
    if (el) el.textContent = G_ME ? '\u2713 You are singing as ' + G_ME : '';
  }
  nameEl.addEventListener('change', function(){ gDone(); });
  function gDone(){
    clearTimeout(G_TYPING);
    var typed = nameEl.value.trim(); if (!typed) { nameEl.focus(); return; }
    var same = gExact(typed); if (same) { gIsKnown(same); return; }
    gHideAsk(); G_ME = ''; gShowMe();
    var like = typed === G_NEW ? [] : gLike(typed);   // already said "I'm new": not asked twice
    if (like.length) gAskMaybe(like, typed); else gClaim(false);
  }

  function gClaim(withInitial){
    var first = nameEl.value.trim();
    if (!first) { G_ME = ''; gShowMe(); return Promise.resolve(''); }
    var row = document.getElementById('g-initial-row');
    var f = { action:'claim', name:first };
    if (withInitial) {
      var ini = document.getElementById('g-initial').value.trim();
      if (!ini) { document.getElementById('g-initial').focus(); return Promise.resolve(''); }
      f.initial = ini;
    }
    return gPost(f).then(function(d){
      if (!d.ok) { alert(d.error || 'Could not take that name.'); return ''; }
      if (d.needs_initial) {
        document.getElementById('g-initial-msg').textContent =
          'There is already a ' + d.first + ' here tonight — what is the first letter of your last name?';
        row.style.display = '';
        document.getElementById('g-initial').focus();
        return '';
      }
      row.style.display = 'none';
      G_ME = d.name || first;
      try { localStorage.setItem('kguest_granted', G_ME); } catch(e){}
      gShowMe(); gLine();
      return G_ME;
    }).catch(function(){ return ''; });
  }

  function gPost(fields){
    var fd = new FormData();
    fd.append('t', G_TOK);
    if (!('name' in fields)) fd.append('name', gWho());  // so 'state' can fetch this guest's downloads
    for (var k in fields) fd.append(k, fields[k]);
    return fetch('/karaoke_guest.php?t=' + encodeURIComponent(G_TOK), { method:'POST', body: fd })
      .then(function(r){ return r.json(); })
      .then(function(d){ if (d.queue) { gQueue = d.queue; gLine(); } gDls(d.dls); return d; });
  }
  // Requests are remembered on the server for 12 hours so a guest can watch their song
  // arrive. But re-opening the page later — a fresh scan of the code, usually — then showed
  // last night's songs with a green tick beside them, which reads as something happening now
  // (the owner, 2026-09-14: "it keeps the Dean Martin ... I think we should start from blank").
  // So the first answer after a load is a BASELINE: whatever was already there is noted and
  // never drawn. Only what the guest asks for during THIS visit appears.
  var G_DLS_SEEN = null;
  function gDls(list){
    var el = document.getElementById('g-dls');
    if (!el) return;
    list = list || [];
    if (G_DLS_SEEN === null) {
      G_DLS_SEEN = {};
      for (var b = 0; b < list.length; b++) { if (list[b].id != null) G_DLS_SEEN[list[b].id] = 1; }
      el.innerHTML = '';
      return;
    }
    var fresh = [];
    for (var f = 0; f < list.length; f++) { if (!G_DLS_SEEN[list[f].id]) fresh.push(list[f]); }
    list = fresh;
    if (!list.length) { el.innerHTML = ''; return; }
    var out = [];
    for (var i = 0; i < list.length; i++) {
      var d = list[i], txt, col;
      if (d.status === 'Done') { txt = '✅ ' + (d.title || 'Your song') + ' — ready! You are in the queue to sing it.'; col = '#6ee7b7'; }
      else if (d.status === 'Error') { txt = '✕ ' + (d.title || 'Your song') + ' — could not be fetched. Try a different YouTube version.'; col = '#f87171'; }
      else { txt = '⏳ ' + (d.title || 'Your song') + ' — on its way, give it a few minutes…'; col = '#D2AD6C'; }
      out.push('<div style="padding:4px 0;font-size:12.5px;color:' + col + '">' + gEsc(txt) + '</div>');
    }
    el.innerHTML = out.join('');
  }
  var G_HITS = [];
  var G_POLL = null;

  // Search YouTube. The page cannot run yt-dlp, so this is a request the Mac answers —
  // the same shape as a play or a download.
  function gYt(){
    var who = gWho();
    if (!who) { gNeedName(); return; }
    var q = document.getElementById('g-yt').value.trim();
    if (!q) { document.getElementById('g-yt').focus(); return; }
    var btn = document.getElementById('g-ytbtn'), res = document.getElementById('g-ytres');
    btn.disabled = true; btn.textContent = '…';
    res.innerHTML = '<div style="color:#D2AD6C;font-size:12.5px;padding:6px 2px">Looking on YouTube…</div>';
    if (G_POLL) { clearInterval(G_POLL); G_POLL = null; }
    gPost({ action:'ytsearch', q:q }).then(function(d){
      if (!d.ok) { btn.disabled = false; btn.textContent = 'Search'; res.innerHTML = '<div style="color:#f87171;font-size:12.5px">' + gEsc(d.error || 'Search failed.') + '</div>'; return; }
      var tries = 0;
      G_POLL = setInterval(function(){
        tries++;
        if (tries > 30) { clearInterval(G_POLL); G_POLL = null; btn.disabled = false; btn.textContent = 'Search';
          res.innerHTML = '<div style="color:#f87171;font-size:12.5px">That took too long — try again.</div>'; return; }
        gPost({ action:'ytpoll', sid:d.sid }).then(function(r){
          if (!r.ok || r.status === 'Pending') return;
          clearInterval(G_POLL); G_POLL = null;
          btn.disabled = false; btn.textContent = 'Search';
          G_HITS = r.results || [];
          gYtRender();
        });
      }, 1200);
    }).catch(function(){ btn.disabled = false; btn.textContent = 'Search'; res.innerHTML = '<div style="color:#f87171;font-size:12.5px">Network hiccup — try again.</div>'; });
  }

  // Only results whose title or channel says karaoke / lyric / testo (the owner, 2026-09-14).
  // A guest gets no toggle — the phone should show the singable ones and nothing else. If a
  // search turns up none at all, the full list is shown rather than an empty page.
  function gYtRender(){
    var res = document.getElementById('g-ytres');
    if (!G_HITS.length) { res.innerHTML = '<div style="color:#94a3b8;font-size:12.5px;padding:6px 2px">Nothing found — try the singer\'s name, or fewer words.</div>'; return; }
    // ORIGINAL indices: gPick() indexes G_HITS, so a filtered list must not renumber them.
    var pass = [];
    for (var k = 0; k < G_HITS.length; k++) { if (G_HITS[k].ok) pass.push(k); }
    if (!pass.length) { for (var m = 0; m < G_HITS.length; m++) pass.push(m); }
    // Every match is shown: there is no "more" button on a phone, so a cap here would
    // not hide a result, it would lose it.
    var show = pass;
    var out = [];
    for (var n = 0; n < show.length; n++) {
      var i = show[n], h = G_HITS[i];
      out.push('<div id="g-hit-' + i + '" class="g-hit" onclick="gPick(' + i + ')" style="display:flex;gap:9px;align-items:center;padding:7px 4px;border-top:1px solid #1e293b;cursor:pointer">'
        + '<img src="' + gEsc(h.thumb) + '" alt="" style="flex:0 0 64px;width:64px;height:36px;object-fit:cover;border-radius:5px;background:#1e293b">'
        + '<div style="flex:1;min-width:0">'
        + '<div style="color:#e2e8f0;font-size:12.5px;font-weight:600;line-height:1.35">' + gEsc(h.title) + '</div>'
        + '<div style="color:#64748b;font-size:11px">' + gEsc(h.chan) + (h.len ? ' · ' + gEsc(h.len) : '') + (h.views ? ' · ' + Number(h.views).toLocaleString('en-US') + ' views' : '') + '</div>'
        + '</div></div>');
    }
    res.innerHTML = out.join('') + '<div id="g-confirm"></div>';
  }

  // Tapping a result never downloads straight away — one confirm, so a mis-tap on a
  // forty-minute compilation does not land in the library. If we already have the song
  // it is offered here too: singing the host's copy needs no download at all.
  function gPick(i){
    var h = G_HITS[i]; if (!h) return;
    var box = document.getElementById('g-confirm'); if (!box) return;
    // The confirm used to sit at the END of the results — on a phone, screens below the song you tapped, so the tap
    // looked dead (the owner, 2026-10-16: "she clicked on the song and it was dead"). It now opens right UNDER the tapped song.
    var rowEl = document.getElementById('g-hit-' + i);
    if (rowEl && rowEl.parentNode) {
      var all = rowEl.parentNode.querySelectorAll('.g-hit'); for (var q = 0; q < all.length; q++) all[q].style.background = '';
      rowEl.style.background = 'rgba(210,173,108,.12)';
      rowEl.parentNode.insertBefore(box, rowEl.nextSibling);
    }
    var html = '<div style="margin-top:10px;background:#121620;border:1px solid #334155;border-radius:10px;padding:11px 12px">'
      + '<div style="color:#e2e8f0;font-size:13px;font-weight:700;line-height:1.35">' + gEsc(h.title) + '</div>'
      + '<div style="color:#64748b;font-size:11px;margin-bottom:9px">' + gEsc(h.chan) + (h.len ? ' · ' + gEsc(h.len) : '') + (h.views ? ' · ' + Number(h.views).toLocaleString('en-US') + ' views' : '') + '</div>';
    if (h.have && h.have.length) {
      html += '<div style="color:#D2AD6C;font-size:12px;margin-bottom:8px">We already have: <b>' + gEsc(h.have[0].label) + '</b></div>'
        + '<button type="button" onclick="gSingOurs(' + i + ')" style="width:100%;font-family:inherit;background:#3b3324;border:1px solid #D2AD6C;color:#f3d9a4;cursor:pointer;font-size:13.5px;font-weight:700;padding:10px 0;border-radius:9px">🎤 Sing ours — ready now</button>'
        + '<button type="button" onclick="gGetIt(' + i + ')" style="margin-top:7px;width:100%;font-family:inherit;background:#1a2436;border:1px solid #334155;color:#cbd5e1;cursor:pointer;font-size:13px;font-weight:600;padding:9px 0;border-radius:9px">Get this version anyway</button>';
    } else {
      html += '<button type="button" onclick="gGetIt(' + i + ')" style="width:100%;font-family:inherit;background:#166534;border:1px solid #16a34a;color:#fff;cursor:pointer;font-size:13.5px;font-weight:700;padding:10px 0;border-radius:9px">🎁 Get this one</button>';
    }
    box.innerHTML = html + '</div>';
    try { box.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (e) { try { box.scrollIntoView(); } catch (e2) {} }
  }

  function gGetIt(i){
    var h = G_HITS[i]; if (!h) return;
    var who = gWho();
    if (!who) { gNeedName(); return; }
    var box = document.getElementById('g-confirm');
    box.innerHTML = '<div style="color:#D2AD6C;font-size:12.5px;padding:8px 2px">Sending it to the karaoke…</div>';
    gPost({ action:'dlreq', name:who, url:h.url }).then(function(d){
      box.innerHTML = d.ok
        ? '<div style="color:#6ee7b7;font-size:12.5px;padding:8px 2px">On its way — you will be in the queue as soon as it lands.</div>'
        : '<div style="color:#f87171;font-size:12.5px;padding:8px 2px">' + gEsc(d.error || 'Not sent.') + '</div>';
    }).catch(function(){ box.innerHTML = '<div style="color:#f87171;font-size:12.5px;padding:8px 2px">Network hiccup — try again.</div>'; });
  }

  function gSingOurs(i){
    var h = G_HITS[i]; if (!h || !h.have || !h.have.length) return;
    var who = gWho();
    if (!who) { gNeedName(); return; }
    var box = document.getElementById('g-confirm');
    box.innerHTML = '<div style="color:#D2AD6C;font-size:12.5px;padding:8px 2px">Adding you to the queue…</div>';
    gPost({ action:'req', name:who, song:h.have[0].file }).then(function(d){
      box.innerHTML = d.ok
        ? '<div style="color:#6ee7b7;font-size:12.5px;padding:8px 2px">You are in the queue — nothing to wait for.</div>'
        : '<div style="color:#f87171;font-size:12.5px;padding:8px 2px">' + gEsc(d.error || 'Not sent.') + '</div>';
    }).catch(function(){ box.innerHTML = '<div style="color:#f87171;font-size:12.5px;padding:8px 2px">Network hiccup — try again.</div>'; });
  }

  function gLine(){
    var me = gWho().toLowerCase();
    var singing = gQueue.filter(function(e){ return e.status === 'Singing'; })[0];
    var waiting = gQueue.filter(function(e){ return e.status === 'Waiting'; });
    var out = [];
    if (singing) out.push('<div style="color:#D2AD6C;font-size:13.5px;font-weight:700;padding:6px 2px">🎤 Now singing: ' + gEsc(singing.singer) + ' — ' + gEsc(singing.song) + '</div>');
    for (var i = 0; i < waiting.length; i++) {
      var e = waiting[i];
      var mine = me && e.singer.toLowerCase() === me;
      out.push('<div style="display:flex;gap:9px;align-items:flex-start;padding:8px 4px;border-top:1px solid #1e293b;border-radius:7px;' + (mine ? 'background:rgba(210,173,108,.08);border-radius:6px' : '') + '">'
        + '<span style="flex:0 0 20px;color:#64748b;font-size:12.5px;font-weight:700">' + (i + 1) + '.</span>'
        // Name and song on ONE line, wrapping if it must: a line each would double the
        // height of a busy queue and be harder to read, not easier.
        + '<span style="flex:1;min-width:0;font-size:12.5px;line-height:1.45;word-break:break-word">'
        +   '<b style="color:' + (mine ? '#D2AD6C' : '#e2e8f0') + ';font-weight:800">' + gEsc(e.singer) + '</b>'
        +   '<span style="color:#94a3b8"> — ' + gEsc(e.song) + '</span>'
        + '</span></div>');
    }
    // The heading lives in the markup now, so the section is always there and lines up with
    // the other two. An empty queue says so rather than vanishing.
    document.getElementById('g-line').innerHTML = out.length ? out.join('')
      : '<p style="margin:0;color:#64748b;font-size:12.5px">Nobody is waiting yet — be the first.</p>';
  }
  var srch = document.getElementById('g-search');
  srch.addEventListener('input', gResults);
  function gResults(){
    var q = srch.value.trim().toLowerCase();
    var res = document.getElementById('g-results');
    if (q.length < 2) { res.innerHTML = ''; return; }
    var out = [], n = 0;
    for (var i = 0; i < G_DB.length && n < 40; i++) {
      if (G_DB[i].toLowerCase().indexOf(q) === -1) continue;
      n++;
      out.push('<div style="display:flex;align-items:center;gap:8px;padding:9px 4px;border-top:1px solid #1e293b;cursor:pointer">'
        + '<span style="flex:1;color:#e2e8f0;font-size:13px">' + gEsc(G_DB[i].replace(/\.[a-z0-9]{2,4}$/i,'')) + '</span>'
        + '<button type="button" data-i="' + i + '" style="font-family:inherit;flex:0 0 auto;background:#166534;border:1px solid #16a34a;color:#fff;cursor:pointer;font-size:12.5px;font-weight:700;padding:6px 12px;border-radius:8px">Request</button>'
        + '</div>');
    }
    res.innerHTML = out.length ? out.join('') : '<p style="color:#64748b;font-size:12.5px">No songs match.</p>';
  }
  document.getElementById('g-results').addEventListener('click', function(ev){
    // TAP ANYWHERE ON THE ROW, not only the small green button (the owner, 2026-09-13:
    // "I click on one song and it doesn't do anything"). The YouTube results below already
    // work that way, so the library results were the odd ones out - and on a phone the row
    // is the obvious thing to hit.
    var b = ev.target.closest ? ev.target.closest('button') : null;
    if (!b) {
      var row = ev.target.closest ? ev.target.closest('div') : null;
      b = row ? row.querySelector('button[data-i]') : null;
    }
    if (!b || b.disabled) return;
    var name = gWho();
    if (!name) { gNeedName(); return; }
    var song = G_DB[parseInt(b.getAttribute('data-i'), 10)];
    b.disabled = true; b.textContent = '…';
    gPost({ action:'req', name:name, song:song }).then(function(d){
      if (!d.ok) { b.disabled = false; b.textContent = 'Request'; alert(d.error || 'Not added.'); return; }
      b.textContent = '✓ In line!'; b.style.background = '#1d4ed8'; b.style.borderColor = '#2563eb';
    }).catch(function(){ b.disabled = false; b.textContent = 'Request'; alert('Network hiccup — try again.'); });
  });
  gPost({ action:'state' }).catch(function(){});
  // Scanning the code usually re-opens the SAME tab, and Safari hands it back exactly as it
  // was left — old search results, an open confirmation, a half-typed song. The name is the
  // one thing worth keeping; everything else starts blank.
  function gFreshStart(){
    var q = document.getElementById('g-yt'); if (q) q.value = '';
    var r = document.getElementById('g-ytres'); if (r) r.innerHTML = '';
    var c = document.getElementById('g-confirm'); if (c) c.innerHTML = '';
    var sq = document.getElementById('g-search'); if (sq) sq.value = '';
    var sr = document.getElementById('g-results'); if (sr) sr.innerHTML = '';
    // A half-finished "another guest is already called Claude" prompt is worse than none.
    var ir = document.getElementById('g-initial-row'); if (ir) ir.style.display = 'none';
    var ii = document.getElementById('g-initial'); if (ii) ii.value = '';
    var d = document.getElementById('g-dls'); if (d) d.innerHTML = '';
    G_HITS = []; G_DLS_SEEN = null;   // re-baseline: nothing from before this scan is shown
    if (G_POLL) { clearInterval(G_POLL); G_POLL = null; }
  }
  gFreshStart();
  // Restored from the back/forward cache: the page never re-ran, so clear it by hand.
  window.addEventListener('pageshow', function(ev){ if (ev.persisted) { gFreshStart(); gPost({ action:'state' }).catch(function(){}); } });

  setInterval(function(){ gPost({ action:'state' }).catch(function(){}); }, 12000);
  (function(){
    var was = '', typed = '';
    try { was = localStorage.getItem('kguest_granted') || ''; typed = localStorage.getItem('kguest_name') || ''; } catch(e){}
    var same = gExact(was || typed);
    if (same) { gIsKnown(same); return; }
    if (was) { pickEl.value = '+new'; nameEl.style.display = ''; document.getElementById('g-ok').style.display = ''; nameEl.value = typed || was; G_ME = was; gShowMe(); }
  })();
</script>
<?php endif; ?>
</div>
</body>
</html>
