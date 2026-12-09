<?php
require __DIR__ . '/db.php';

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$okOrigin = $origin === 'http://localhost:3000';
if ($okOrigin) {
    header("Access-Control-Allow-Origin: $origin");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Allow-Methods: GET,POST,DELETE,OPTIONS');
}
header('Content-Type: application/json');
$M = $_SERVER['REQUEST_METHOD'];
if ($M === 'OPTIONS') exit;

function out($d, int $c = 200) { http_response_code($c); echo json_encode($d); exit; }
function fail(string $m, int $c = 400) { out(['error' => $m], $c); }
if ($M !== 'GET' && !$okOrigin) fail('Forbidden origin', 403); // CSRF guard: writes only from the frontend

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
session_start();
if (isset($_SESSION['t']) && time() - $_SESSION['t'] > 1800) $_SESSION = []; // 30-minute timeout
$_SESSION['t'] = time();

function u() { return $_SESSION['u'] ?? null; }
function need(string ...$roles) {
    $u = u();
    if (!$u) fail('Please sign in', 401);
    if ($roles && !in_array($u['role'], $roles, true)) fail('Not allowed', 403);
    return $u;
}
function audit(string $a, $d = '') { $u = u(); q('INSERT INTO audit(user_id,role,action,detail,at) VALUES(?,?,?,?,?)', [$u['id'] ?? null, $u['role'] ?? '', $a, (string)$d, now()]); }
// Duplicate rule (the spec leaves it open): similar_text % over "last, first birthdate". 100 only on an exact match.
function sim(string $x, string $y): float {
    $x = strtolower($x); $y = strtolower($y);
    if ($x === $y) return 100;
    similar_text($x, $y, $p);
    return min(99, floor($p));
}
function pkey(array $m): string { return trim(($m['last_name'] ?? '') . ', ' . ($m['first_name'] ?? '')) . ' ' . ($m['birthdate'] ?? ''); }
function dups(int $B, array $m): array {
    $best = ['score' => 0, 'name' => ''];
    foreach (q('SELECT first_name,last_name,birthdate FROM residents WHERE barangay_id=? AND deleted_at IS NULL', [$B])->fetchAll() as $r) {
        $s = sim(pkey($r), pkey($m));
        if ($s > $best['score']) $best = ['score' => $s, 'name' => $r['first_name'] . ' ' . $r['last_name']];
    }
    return $best;
}
function sub(int $id, array $u): array {
    $s = q('SELECT * FROM submissions WHERE id=? AND barangay_id=?', [$id, $u['barangay_id']])->fetch();
    if (!$s || ($u['role'] === 'enumerator' && $s['enumerator_id'] != $u['id'])) fail('Not found', 404);
    return $s;
}

$p = explode('/', trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'));
$b = json_decode(file_get_contents('php://input'), true) ?: [];
$r = $M . ' ' . $p[0] . (isset($p[2]) ? '/' . $p[2] : '');
$id = (int)($p[1] ?? 0);
$B = (int)(u()['barangay_id'] ?? 0); // every query below is scoped to this barangay

try {
    switch ($r) {
    // ---- public / session
    case 'GET me': out(['user' => u()]);
    case 'GET barangays': out(q('SELECT id,name FROM barangays ORDER BY name')->fetchAll());
    case 'POST login':
        $x = q('SELECT * FROM users WHERE username=?', [trim($b['username'] ?? '')])->fetch();
        if ($x && $x['locked_until'] && $x['locked_until'] > now()) fail('Account locked for 15 minutes after 5 failed sign-ins.', 423);
        if (!$x || !password_verify($b['password'] ?? '', $x['password_hash'])) {
            if ($x) { $f = $x['fails'] + 1; q('UPDATE users SET fails=?, locked_until=? WHERE id=?', [$f >= 5 ? 0 : $f, $f >= 5 ? date('Y-m-d H:i:s', time() + 900) : null, $x['id']]); }
            fail('Wrong username or password', 401);
        }
        if ($x['status'] !== 'active') fail('Your account is waiting for the Secretary to confirm your identity.', 403);
        q('UPDATE users SET fails=0, locked_until=NULL WHERE id=?', [$x['id']]);
        session_regenerate_id(true);
        $bn = $x['barangay_id'] ? q('SELECT name FROM barangays WHERE id=?', [$x['barangay_id']])->fetchColumn() : null;
        $_SESSION['u'] = ['id' => (int)$x['id'], 'role' => $x['role'], 'barangay_id' => $x['barangay_id'] ? (int)$x['barangay_id'] : null,
            'full_name' => $x['full_name'], 'household_no' => $x['household_no'], 'barangay' => $bn];
        audit('login'); out(['user' => $_SESSION['u']]);
    case 'POST logout': audit('logout'); $_SESSION = []; out(['ok' => 1]);
    case 'POST register':
        foreach (['first_name', 'last_name', 'birthdate', 'household_no', 'contact', 'password', 'barangay_id'] as $k)
            if (!trim((string)($b[$k] ?? ''))) fail("Missing $k");
        if (strlen($b['password']) < 8) fail('Password must be at least 8 characters');
        if (empty($b['consent'])) fail('Please accept the privacy notice');
        if (!q('SELECT 1 FROM barangays WHERE id=?', [(int)$b['barangay_id']])->fetch()) fail('Choose a barangay');
        q('INSERT INTO users(username,password_hash,role,barangay_id,full_name,contact,birthdate,household_no,status) VALUES(?,?,?,?,?,?,?,?,?)',
            [trim($b['contact']), password_hash($b['password'], PASSWORD_DEFAULT), 'resident', (int)$b['barangay_id'],
             trim($b['first_name'] . ' ' . $b['last_name']), trim($b['contact']), $b['birthdate'], trim($b['household_no']), 'pending']);
        out(['ok' => 1]);

    // ---- super administrator
    case 'POST barangays':
        need('super');
        if (!trim($b['name'] ?? '')) fail('Name is required');
        q('INSERT INTO barangays(name) VALUES(?)', [trim($b['name'])]); audit('create barangay', $b['name']); out(['ok' => 1]);
    case 'GET staff':
        need('super');
        out(q("SELECT u.id,u.username,u.full_name,u.role,u.purok,b.name AS barangay FROM users u LEFT JOIN barangays b ON b.id=u.barangay_id WHERE u.role<>'resident' ORDER BY u.id")->fetchAll());
    case 'POST staff':
        need('super');
        if (!in_array($b['role'] ?? '', ['secretary', 'captain', 'enumerator'], true)) fail('Choose a role');
        foreach (['full_name', 'username', 'password', 'barangay_id'] as $k) if (!trim((string)($b[$k] ?? ''))) fail("Missing $k");
        if (strlen($b['password']) < 8) fail('Password must be at least 8 characters');
        q('INSERT INTO users(username,password_hash,role,barangay_id,full_name,purok) VALUES(?,?,?,?,?,?)',
            [trim($b['username']), password_hash($b['password'], PASSWORD_DEFAULT), $b['role'], (int)$b['barangay_id'], trim($b['full_name']), trim($b['purok'] ?? '') ?: null]);
        audit('create staff', $b['username']); out(['ok' => 1]);
    case 'GET audit': need('super'); out(q('SELECT role,action,detail,at FROM audit ORDER BY id DESC LIMIT 200')->fetchAll());

    // ---- search and reports
    case 'GET search':
        $u = need('secretary', 'captain', 'enumerator');
        $t = trim($_GET['q'] ?? ''); $like = "%$t%";
        if ($u['role'] === 'enumerator') { // limited fields for the duplicate check
            if (strlen($t) < 2) out([]);
            out(q("SELECT r.first_name,r.last_name,YEAR(r.birthdate) AS birth_year,h.household_no FROM residents r JOIN households h ON h.id=r.household_id
                   WHERE r.barangay_id=? AND r.deleted_at IS NULL AND CONCAT(r.first_name,' ',r.last_name) LIKE ? LIMIT 20", [$B, $like])->fetchAll());
        }
        $hh = q("SELECT DISTINCT h.* FROM households h LEFT JOIN residents r ON r.household_id=h.id AND r.deleted_at IS NULL
                 WHERE h.barangay_id=? AND h.deleted_at IS NULL AND (?='' OR CONCAT_WS(' ',h.household_no,h.block,h.lot,h.street,r.first_name,r.last_name,r.contact) LIKE ?)
                 ORDER BY h.household_no LIMIT 100", [$B, $t, $like])->fetchAll();
        foreach ($hh as &$h) $h['members'] = q('SELECT id,first_name,last_name,birthdate,sex,contact,photo FROM residents WHERE household_id=? AND deleted_at IS NULL', [$h['id']])->fetchAll();
        out($hh);
    case 'POST dupcheck': need('secretary', 'enumerator'); out(dups($B, $b));
    case 'GET report':
        need('secretary', 'captain');
        $g = fn($sql) => q($sql, [$B])->fetchAll();
        out(['households' => (int)q('SELECT COUNT(*) FROM households WHERE barangay_id=? AND deleted_at IS NULL', [$B])->fetchColumn(),
             'residents' => (int)q('SELECT COUNT(*) FROM residents WHERE barangay_id=? AND deleted_at IS NULL', [$B])->fetchColumn(),
             'by_sex' => $g("SELECT IFNULL(NULLIF(sex,''),'Unspecified') k, COUNT(*) n FROM residents WHERE barangay_id=? AND deleted_at IS NULL GROUP BY k"),
             'by_age' => $g("SELECT CASE WHEN TIMESTAMPDIFF(YEAR,birthdate,CURDATE())<18 THEN '0-17' WHEN TIMESTAMPDIFF(YEAR,birthdate,CURDATE())<60 THEN '18-59' ELSE '60+' END k, COUNT(*) n FROM residents WHERE barangay_id=? AND deleted_at IS NULL GROUP BY k"),
             'by_purok' => $g('SELECT h.purok k, COUNT(*) n FROM residents r JOIN households h ON h.id=r.household_id WHERE r.barangay_id=? AND r.deleted_at IS NULL GROUP BY k')]);

    // ---- census cycles
    case 'GET cycles': need('secretary', 'captain', 'enumerator'); out(q('SELECT id,name,status FROM cycles WHERE barangay_id=? ORDER BY id DESC', [$B])->fetchAll());
    case 'POST cycles':
        need('secretary');
        if (!trim($b['name'] ?? '')) fail('Name is required');
        q('INSERT INTO cycles(barangay_id,name) VALUES(?,?)', [$B, trim($b['name'])]); audit('create cycle', $b['name']); out(['ok' => 1]);
    case 'POST cycles/status':
        $u = need('secretary', 'captain');
        $c = q('SELECT * FROM cycles WHERE id=? AND barangay_id=?', [$id, $B])->fetch();
        if (!$c) fail('Not found', 404);
        $to = $b['status'] ?? '';
        if ((['Draft>Open' => 'secretary', 'Open>Closed' => 'secretary', 'Closed>Approved' => 'captain'][$c['status'] . '>' . $to] ?? '') !== $u['role']) fail('That change is not allowed for your role');
        if ($to === 'Open' && q("SELECT 1 FROM cycles WHERE barangay_id=? AND status='Open'", [$B])->fetch()) fail('Another cycle is already open');
        if ($to === 'Closed' && q("SELECT 1 FROM submissions WHERE cycle_id=? AND status='submitted'", [$id])->fetch()) fail('Verify or return all submitted forms first');
        q('UPDATE cycles SET status=? WHERE id=?', [$to, $id]); audit("cycle $to", $c['name']); out(['ok' => 1]);

    // ---- people (secretary)
    case 'GET enumerators': need('secretary'); out(q("SELECT id,full_name,purok FROM users WHERE role='enumerator' AND barangay_id=?", [$B])->fetchAll());
    case 'POST enumerators':
        need('secretary');
        q("UPDATE users SET purok=? WHERE id=? AND role='enumerator' AND barangay_id=?", [trim($b['purok'] ?? '') ?: null, $id, $B]); audit('assign purok', $id); out(['ok' => 1]);
    case 'GET people': need('secretary'); out(q("SELECT id,full_name,contact,birthdate,household_no FROM users WHERE role='resident' AND status='pending' AND barangay_id=?", [$B])->fetchAll());
    case 'POST people': need('secretary'); q("UPDATE users SET status='active' WHERE id=? AND role='resident' AND barangay_id=?", [$id, $B]); audit('confirm resident', $id); out(['ok' => 1]);
    case 'DELETE people': need('secretary'); q("DELETE FROM users WHERE id=? AND role='resident' AND status='pending' AND barangay_id=?", [$id, $B]); audit('reject resident', $id); out(['ok' => 1]);

    // ---- census forms: enumerator draft -> submit -> secretary verify/return
    case 'GET submissions':
        $u = need('secretary', 'captain', 'enumerator');
        $w = $u['role'] === 'enumerator' ? ' AND s.enumerator_id=' . (int)$u['id'] : '';
        out(q("SELECT s.id,s.status,s.note,s.payload,c.name cycle,e.full_name enumerator FROM submissions s JOIN cycles c ON c.id=s.cycle_id JOIN users e ON e.id=s.enumerator_id WHERE s.barangay_id=?$w ORDER BY s.id DESC LIMIT 100", [$B])->fetchAll());
    case 'POST submissions': // autosave: create on first call, update after
        $u = need('enumerator'); $pl = json_encode($b['payload'] ?? []);
        if ($id) {
            $s = sub($id, $u);
            if (!in_array($s['status'], ['draft', 'returned'], true)) fail('This form can no longer be edited');
            q('UPDATE submissions SET payload=?,updated_at=? WHERE id=?', [$pl, now(), $id]); out(['id' => $id]);
        }
        $c = q("SELECT id FROM cycles WHERE barangay_id=? AND status='Open'", [$B])->fetchColumn();
        if (!$c) fail('No census cycle is open');
        q('INSERT INTO submissions(barangay_id,cycle_id,enumerator_id,payload,updated_at) VALUES(?,?,?,?,?)', [$B, $c, $u['id'], $pl, now()]);
        out(['id' => (int)db()->lastInsertId()]);
    case 'POST submissions/submit':
        $u = need('enumerator'); $s = sub($id, $u);
        if (!in_array($s['status'], ['draft', 'returned'], true)) fail('Already submitted');
        if (q('SELECT status FROM cycles WHERE id=?', [$s['cycle_id']])->fetchColumn() !== 'Open') fail('This cycle is not open');
        $pl = json_decode($s['payload'], true); $h = $pl['household'] ?? []; $m = $pl['members'] ?? [];
        foreach (['household_no', 'block', 'lot', 'street', 'purok'] as $k) if (!trim($h[$k] ?? '')) fail("Household $k is required");
        $pk = q('SELECT purok FROM users WHERE id=?', [$u['id']])->fetchColumn();
        if ($pk && $pk !== trim($h['purok'])) fail("You are assigned to $pk only");
        if (!$m) fail('Add at least one member');
        foreach ($m as $i => $x) {
            foreach (['first_name', 'last_name', 'birthdate'] as $k) if (!trim($x[$k] ?? '')) fail('Member ' . ($i + 1) . ": $k is required");
            if (dups($B, $x)['score'] >= 100) fail('Member ' . ($i + 1) . ' already exists in the records');
        }
        q("UPDATE submissions SET status='submitted',note=NULL,updated_at=? WHERE id=?", [now(), $id]); audit('submit form', $id); out(['ok' => 1]);
    case 'POST submissions/verify':
        $u = need('secretary'); $s = sub($id, $u);
        if ($s['status'] !== 'submitted') fail('Not waiting for review');
        $pl = json_decode($s['payload'], true); $h = $pl['household'];
        foreach ($pl['members'] as $x) if (dups($B, $x)['score'] >= 100) fail($x['first_name'] . ' ' . $x['last_name'] . ' already exists in the records');
        $d = db(); $d->beginTransaction();
        $hid = q('SELECT id FROM households WHERE barangay_id=? AND household_no=? AND deleted_at IS NULL', [$B, trim($h['household_no'])])->fetchColumn();
        $hv = [trim($h['block']), trim($h['lot']), trim($h['street']), trim($h['purok'])];
        if ($hid) q('UPDATE households SET block=?,lot=?,street=?,purok=?,cycle_id=?,updated_by=?,updated_at=? WHERE id=?', [...$hv, $s['cycle_id'], $u['id'], now(), $hid]);
        else { q('INSERT INTO households(barangay_id,cycle_id,household_no,block,lot,street,purok,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?)',
                 [$B, $s['cycle_id'], trim($h['household_no']), ...$hv, $s['enumerator_id'], now()]); $hid = (int)$d->lastInsertId(); }
        foreach ($pl['members'] as $x)
            q('INSERT INTO residents(barangay_id,household_id,first_name,last_name,birthdate,sex,contact,photo,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)',
              [$B, $hid, trim($x['first_name']), trim($x['last_name']), $x['birthdate'], $x['sex'] ?? '', $x['contact'] ?? '',
               preg_match("/^B{$B}_[a-f0-9]{16}\.jpg$/", $x['photo'] ?? '') ? $x['photo'] : null, $s['enumerator_id'], now()]);
        q("UPDATE submissions SET status='verified',updated_at=? WHERE id=?", [now(), $id]);
        $d->commit(); audit('verify form', $id); out(['ok' => 1]);
    case 'POST submissions/return':
        $u = need('secretary'); $s = sub($id, $u);
        if ($s['status'] !== 'submitted') fail('Not waiting for review');
        q("UPDATE submissions SET status='returned',note=?,updated_at=? WHERE id=?", [substr(trim($b['note'] ?? ''), 0, 250), now(), $id]); audit('return form', $id); out(['ok' => 1]);

    // ---- records, soft delete, recycle bin
    case 'POST households/edit':
        $u = need('secretary');
        q('UPDATE households SET block=?,lot=?,street=?,purok=?,updated_by=?,updated_at=? WHERE id=? AND barangay_id=? AND deleted_at IS NULL',
          [trim($b['block'] ?? ''), trim($b['lot'] ?? ''), trim($b['street'] ?? ''), trim($b['purok'] ?? ''), $u['id'], now(), $id, $B]);
        audit('edit household', $id); out(['ok' => 1]);
    case 'DELETE households':
        $u = need('secretary');
        $h = q('SELECT c.status cs FROM households h LEFT JOIN cycles c ON c.id=h.cycle_id WHERE h.id=? AND h.barangay_id=? AND h.deleted_at IS NULL', [$id, $B])->fetch();
        if (!$h) fail('Not found', 404);
        if (in_array($h['cs'], ['Closed', 'Approved'], true)) fail('Records of a closed or approved cycle cannot be deleted');
        $t = now();
        q('UPDATE residents SET deleted_at=?,deleted_by=? WHERE household_id=? AND deleted_at IS NULL', [$t, $u['id'], $id]);
        q('UPDATE households SET deleted_at=?,deleted_by=? WHERE id=?', [$t, $u['id'], $id]);
        audit('delete household', $id); out(['ok' => 1]);
    case 'DELETE residents':
        $u = need('secretary');
        $h = q('SELECT c.status cs FROM residents r JOIN households h ON h.id=r.household_id LEFT JOIN cycles c ON c.id=h.cycle_id WHERE r.id=? AND r.barangay_id=? AND r.deleted_at IS NULL', [$id, $B])->fetch();
        if (!$h) fail('Not found', 404);
        if (in_array($h['cs'], ['Closed', 'Approved'], true)) fail('Records of a closed or approved cycle cannot be deleted');
        q('UPDATE residents SET deleted_at=?,deleted_by=? WHERE id=?', [now(), $u['id'], $id]);
        audit('delete resident', $id); out(['ok' => 1]);
    case 'GET bin':
        need('secretary'); $old = date('Y-m-d H:i:s', time() - 30 * 86400); // 30-day purge (assumption from PRODUCT.md)
        q('DELETE FROM residents WHERE barangay_id=? AND deleted_at<?', [$B, $old]);
        q('DELETE FROM households WHERE barangay_id=? AND deleted_at<? AND NOT EXISTS (SELECT 1 FROM residents r WHERE r.household_id=households.id)', [$B, $old]);
        out(['households' => q('SELECT id,household_no,block,lot,street,deleted_at FROM households WHERE barangay_id=? AND deleted_at IS NOT NULL', [$B])->fetchAll(),
             'residents' => q('SELECT r.id,r.first_name,r.last_name,h.household_no,r.deleted_at FROM residents r JOIN households h ON h.id=r.household_id WHERE r.barangay_id=? AND r.deleted_at IS NOT NULL AND h.deleted_at IS NULL', [$B])->fetchAll()]);
    case 'POST bin':
        need('secretary'); $id = (int)($b['id'] ?? 0);
        if (($b['type'] ?? '') === 'households') {
            $h = q('SELECT deleted_at FROM households WHERE id=? AND barangay_id=? AND deleted_at IS NOT NULL', [$id, $B])->fetch();
            if (!$h) fail('Not found', 404);
            q('UPDATE residents SET deleted_at=NULL,deleted_by=NULL WHERE household_id=? AND deleted_at=?', [$id, $h['deleted_at']]);
            q('UPDATE households SET deleted_at=NULL,deleted_by=NULL WHERE id=?', [$id]);
        } elseif (!q('UPDATE residents r JOIN households h ON h.id=r.household_id SET r.deleted_at=NULL,r.deleted_by=NULL WHERE r.id=? AND r.barangay_id=? AND h.deleted_at IS NULL', [$id, $B])->rowCount())
            fail('Restore the household first', 409);
        audit('restore', ($b['type'] ?? '') . " $id"); out(['ok' => 1]);

    // ---- photos (camera capture in the census form). Stored outside the web root, served only to same-barangay staff.
    case 'POST photo':
        need('enumerator');
        $raw = base64_decode(preg_replace('#^data:image/jpeg;base64,#', '', $b['data'] ?? ''), true);
        if (!$raw || strlen($raw) > 1500000 || !($im = @getimagesizefromstring($raw)) || $im[2] !== IMAGETYPE_JPEG) fail('Photo must be a JPEG under 1.5 MB');
        $dir = __DIR__ . '/../storage/photos'; if (!is_dir($dir)) mkdir($dir, 0775, true);
        $n = "B{$B}_" . bin2hex(random_bytes(8)) . '.jpg'; file_put_contents("$dir/$n", $raw); out(['name' => $n]);
    case 'GET photo':
        need('secretary', 'captain', 'enumerator'); $n = $p[1] ?? '';
        if (!preg_match('/^B(\d+)_[a-f0-9]{16}\.jpg$/', $n, $mm) || (int)$mm[1] !== $B || !is_file($f = __DIR__ . "/../storage/photos/$n")) fail('Not found', 404);
        header('Content-Type: image/jpeg'); header('Cache-Control: private, max-age=3600'); readfile($f); exit;

    // ---- backup (super administrator): SQL dump download
    case 'GET backup':
        need('super'); $d = db(); $o = "SET FOREIGN_KEY_CHECKS=0;\n"; // shortcut: whole dump built in memory, stream it once data grows large
        foreach ($d->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $o .= "DROP TABLE IF EXISTS `$t`;\n" . $d->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1] . ";\n";
            foreach ($d->query("SELECT * FROM `$t`")->fetchAll(PDO::FETCH_NUM) as $row)
                $o .= "INSERT INTO `$t` VALUES(" . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $d->quote((string)$v), $row)) . ");\n";
        }
        audit('backup');
        header('Content-Type: application/sql'); header('Content-Disposition: attachment; filename="barangay_census_' . date('Ymd_His') . '.sql"');
        echo $o . "SET FOREIGN_KEY_CHECKS=1;\n"; exit;

    // ---- resident edit (secretary)
    case 'POST residents/edit':
        $u = need('secretary');
        foreach (['first_name', 'last_name', 'birthdate'] as $k) if (!trim($b[$k] ?? '')) fail("Missing $k");
        q('UPDATE residents SET first_name=?,last_name=?,birthdate=?,sex=?,contact=?,updated_by=?,updated_at=? WHERE id=? AND barangay_id=? AND deleted_at IS NULL',
          [trim($b['first_name']), trim($b['last_name']), $b['birthdate'], trim($b['sex'] ?? ''), trim($b['contact'] ?? ''), $u['id'], now(), $id, $B]);
        audit('edit resident', $id); out(['ok' => 1]);

    // ---- resident self-service
    case 'GET household':
        $u = need('resident');
        out(q('SELECT r.first_name,r.last_name,r.birthdate,r.sex,h.household_no,h.block,h.lot,h.street,h.purok FROM residents r JOIN households h ON h.id=r.household_id
               WHERE h.barangay_id=? AND h.household_no=? AND r.deleted_at IS NULL AND h.deleted_at IS NULL', [$B, $u['household_no']])->fetchAll());
    case 'GET requests':
        $u = need('secretary', 'resident');
        out($u['role'] === 'resident'
            ? q('SELECT id,type,details,status FROM requests WHERE user_id=? ORDER BY id DESC', [$u['id']])->fetchAll()
            : q('SELECT q.id,q.type,q.details,q.status,s.full_name FROM requests q JOIN users s ON s.id=q.user_id WHERE q.barangay_id=? ORDER BY q.id DESC', [$B])->fetchAll());
    case 'POST requests':
        $u = need('resident');
        if (!in_array($b['type'] ?? '', ['Birth', 'Death', 'Transfer', 'Change of details'], true) || !trim($b['details'] ?? '')) fail('Choose a type and describe the change');
        q('INSERT INTO requests(barangay_id,user_id,type,details,created_at) VALUES(?,?,?,?,?)', [$B, $u['id'], $b['type'], trim($b['details']), now()]); out(['ok' => 1]);
    case 'POST requests/review':
        need('secretary');
        if (!in_array($b['status'] ?? '', ['approved', 'rejected'], true)) fail('Invalid status');
        q("UPDATE requests SET status=? WHERE id=? AND barangay_id=? AND status='pending'", [$b['status'], $id, $B]); audit('review request ' . $b['status'], $id); out(['ok' => 1]);
    }
    fail('Not found', 404);
} catch (PDOException $x) {
    if ($x->getCode() == 2002 || $x->getCode() == 1045) fail('Cannot reach MySQL. Start MySQL in the XAMPP Control Panel.', 503);
    if ($x->getCode() == 23000) fail('That value already exists or is invalid.', 409);
    fail('Database error', 500);
}
