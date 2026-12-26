<?php
// A/B/C list sync, this computer's side (2026-12-26). One master list on the server.
// Does nothing at all unless data/listsync.json (address + key) exists on this computer.
// Each change made here is noted by the database itself, sent on its own, and then this
// computer copies the master. Whole lists are never merged, except once, the first time,
// when songs the master lacks are added to it (nothing is removed by that).

function kar_listsync_cfg(): ?array {
    $c = @json_decode((string)@file_get_contents(kar_data_dir() . '/listsync.json'), true);
    return is_array($c) && !empty($c['url']) && !empty($c['key']) ? $c : null;
}

function kar_listsync_install(PDO $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS list_outbox (id INTEGER PRIMARY KEY AUTOINCREMENT, op TEXT, person TEXT, filename TEXT, tier INTEGER, pos INTEGER)');
    $db->exec('CREATE TABLE IF NOT EXISTS list_applying (x INTEGER)');
    $when = 'WHEN (SELECT COUNT(*) FROM list_applying) = 0';
    $set  = "INSERT INTO list_outbox (op, person, filename, tier, pos) VALUES ('set', NEW.person, NEW.filename, NEW.tier, NEW.pos);";
    $del  = "INSERT INTO list_outbox (op, person, filename, tier, pos) SELECT 'del', OLD.person, OLD.filename, OLD.tier, OLD.pos";
    $db->exec("CREATE TRIGGER IF NOT EXISTS list_ins AFTER INSERT ON karaoke_best $when BEGIN $set END");
    $db->exec("CREATE TRIGGER IF NOT EXISTS list_upd AFTER UPDATE ON karaoke_best $when BEGIN $del WHERE OLD.person <> NEW.person OR OLD.filename <> NEW.filename; $set END");
    $db->exec("CREATE TRIGGER IF NOT EXISTS list_del AFTER DELETE ON karaoke_best $when BEGIN $del; END");
}

/** One pass: send what changed here, then copy the master. True when the master was copied. */
function kar_listsync(PDO $db, int $timeout = 20): bool {
    $cfg = kar_listsync_cfg();
    if (!$cfg) return false;
    $data = kar_data_dir();
    $lk = @fopen($data . '/listsync.lock', 'c');
    if (!$lk || !flock($lk, LOCK_EX | LOCK_NB)) return false;
    try {
        kar_listsync_install($db);
        @touch($data . '/listsync.last');
        $first = !is_file($data . '/listsync.joined');
        $ops = [];
        if ($first) {
            $bk = $data . '/lists_before_sync.sqlite';
            if (!is_file($bk)) $db->exec('VACUUM INTO ' . $db->quote($bk));
            foreach ($db->query('SELECT person, filename, tier, pos FROM karaoke_best')->fetchAll() as $r) $ops[] = ['op' => 'add'] + $r;
        }
        $out  = $db->query('SELECT id, op, person, filename, tier, pos FROM list_outbox ORDER BY id LIMIT 4000')->fetchAll();
        $upto = $out ? (int)end($out)['id'] : 0;
        if (!$first) $ops = $out;                                    // on joining, what is there now is what counts
        $body = json_encode(['ops' => $ops], JSON_UNESCAPED_UNICODE);
        $res = @file_get_contents($cfg['url'], false, stream_context_create(['http' => [
            'method' => 'POST', 'timeout' => $timeout, 'ignore_errors' => true,
            'header' => "Content-Type: application/json\r\nX-List-Key: {$cfg['key']}\r\n", 'content' => $body]]));
        $j = is_string($res) ? json_decode($res, true) : null;
        if (!is_array($j) || empty($j['ok']) || !is_array($j['lists'] ?? null)) return false;   // offline: keep everything, try later

        $nfc = fn($s) => class_exists('Normalizer') ? (Normalizer::normalize((string)$s, Normalizer::FORM_C) ?: (string)$s) : (string)$s;
        $key = fn($p, $f) => mb_strtolower($nfc($p)) . "\x1f" . mb_strtolower($nfc($f));
        $master = [];
        foreach ($j['lists'] as $r) $master[$key($r['person'], $r['filename'])] = $r;

        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->prepare('DELETE FROM list_outbox WHERE id <= ?')->execute([$upto]);
            // Something changed while we were talking: send that first, copy on the next pass.
            if ((int)$db->query('SELECT COUNT(*) FROM list_outbox')->fetchColumn() > 0) { $db->exec('COMMIT'); @touch($data . '/listsync.joined'); return false; }
            $local = $db->query('SELECT id, person, filename, tier, pos FROM karaoke_best')->fetchAll();
            if (count($master) < count($local) / 2 && count($local) > 40) {   // the master looks broken: keep ours
                $db->exec('COMMIT');
                kar_log('listsync', 'not copied: the master has ' . count($master) . ', this computer ' . count($local));
                return false;
            }
            $db->exec('INSERT INTO list_applying VALUES (1)');
            $gone = $db->prepare('DELETE FROM karaoke_best WHERE id = ?');
            $upd  = $db->prepare('UPDATE karaoke_best SET tier = ?, pos = ? WHERE id = ?');
            $seen = [];
            foreach ($local as $r) {
                $k = $key($r['person'], $r['filename']);
                if (!isset($master[$k]) || isset($seen[$k])) { $gone->execute([$r['id']]); continue; }
                $seen[$k] = true; $m = $master[$k];
                if ((int)$m['tier'] !== (int)$r['tier'] || (int)$m['pos'] !== (int)$r['pos']) $upd->execute([$m['tier'], $m['pos'], $r['id']]);
            }
            $ins = $db->prepare('INSERT OR IGNORE INTO karaoke_best (person, filename, tier, pos) VALUES (?,?,?,?)');
            foreach ($master as $k => $m) if (!isset($seen[$k])) $ins->execute([$m['person'], $m['filename'], $m['tier'], $m['pos']]);
            $who = $db->prepare('INSERT OR IGNORE INTO karaoke_singers (name, full_name, variant) VALUES (?,?,?)');
            foreach ((array)($j['singers'] ?? []) as $s) $who->execute([$s['name'], $s['full_name'] ?: null, (string)$s['variant']]);
            $db->exec('DELETE FROM list_applying');
            $db->exec('COMMIT');
        } catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
        @touch($data . '/listsync.joined');
        if (!empty($j['held'])) kar_log('listsync', 'safety brake: ' . $j['held'] . ' removals were not applied');
        return true;
    } catch (Throwable $e) {
        kar_log('listsync', $e->getMessage());
        return false;
    } finally { flock($lk, LOCK_UN); }
}

/** After any request: send changes (or look for others' changes) without making anyone wait. */
function kar_listsync_after(PDO $db): void {
    register_shutdown_function(function () use ($db) {
        try {
            if (!kar_listsync_cfg()) return;
            $last = kar_data_dir() . '/listsync.last';
            clearstatcache();
            $age = is_file($last) ? time() - (int)filemtime($last) : 999999;
            $waiting = false;
            try { $waiting = (bool)$db->query('SELECT 1 FROM list_outbox LIMIT 1')->fetchColumn(); } catch (Throwable $e) {}
            if (($waiting && $age >= 3) || $age >= 60)
                @exec(escapeshellarg(PHP_BINARY ?: 'php') . ' ' . escapeshellarg(__FILE__) . ' run > /dev/null 2>&1 &');
        } catch (Throwable $e) { /* never break a party */ }
    });
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__ && ($argv[1] ?? '') === 'run') {
    require_once __DIR__ . '/karaoke_backend.php';
    sleep(2);                                                        // let a burst of taps finish
    kar_listsync(kar_db());
}
