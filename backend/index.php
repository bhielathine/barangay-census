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

// The user is re-read from the database on every request, so dropping, deleting or moving a user takes effect at once.
// A resident is blocked when their own record or their household is in the recycle bin.
function fresh(int $id) {
    $x = q('SELECT u.id,u.role,u.barangay_id,u.full_name,u.must_change,u.deleted_at,u.purged_at,r.id rid,r.photo,r.deleted_at rd,h.deleted_at hd,b.name barangay
            FROM users u LEFT JOIN residents r ON r.user_id=u.id LEFT JOIN households h ON h.id=r.household_id LEFT JOIN barangays b ON b.id=u.barangay_id WHERE u.id=?', [$id])->fetch();
    if (!$x || $x['deleted_at'] || $x['purged_at'] || $x['rd'] || $x['hd']) return null;
    return ['id' => (int)$x['id'], 'role' => $x['role'], 'barangay_id' => $x['barangay_id'] ? (int)$x['barangay_id'] : null, 'full_name' => $x['full_name'],
            'barangay' => $x['barangay'], 'rid' => $x['rid'] ? (int)$x['rid'] : null, 'photo' => $x['photo'], 'must_change' => (int)$x['must_change']];
}
function u() { global $CU; return $CU; }
function need(string ...$roles) {
    global $r;
    $u = u();
    if (!$u) fail('Please sign in', 401);
    if ($u['must_change'] && $r !== 'POST password') fail('Set a new password first', 403);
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
    foreach (q('SELECT first_name,last_name,birthdate FROM residents WHERE barangay_id=? AND deleted_at IS NULL', [$B])->fetchAll() as $x) {
        $s = sim(pkey($x), pkey($m));
        if ($s > $best['score']) $best = ['score' => $s, 'name' => $x['first_name'] . ' ' . $x['last_name']];
    }
    return $best;
}
function sub(int $id, array $u): array {
    $s = q('SELECT * FROM submissions WHERE id=? AND barangay_id=?', [$id, $u['barangay_id']])->fetch();
    if (!$s || ($u['role'] === 'enumerator' && $s['enumerator_id'] != $u['id'])) fail('Not found', 404);
    return $s;
}
function digits(array $h) { foreach (['block', 'lot', 'purok'] as $k) if (!preg_match('/^\d+$/', trim($h[$k] ?? ''))) fail(ucfirst($k) . ' must be numbers only'); }
// Removes residents (and their logins) 30 days after "delete permanently". Staff rows are never removed, so history keeps its authors.
function sweep() {
    $old = date('Y-m-d H:i:s', time() - 30 * 86400); // shortcut: runs when a bin page opens; move to a scheduled job if bins are opened rarely
    q('DELETE u FROM users u JOIN residents r ON r.user_id=u.id WHERE r.purged_at<?', [$old]);
    q('DELETE FROM residents WHERE purged_at<?', [$old]);
    q('DELETE FROM households WHERE purged_at<? AND NOT EXISTS (SELECT 1 FROM residents r WHERE r.household_id=households.id)', [$old]);
}

$p = explode('/', trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'));
$b = json_decode(file_get_contents('php://input'), true) ?: [];
$r = $M . ' ' . $p[0] . (isset($p[2]) ? '/' . $p[2] : '');
$id = (int)($p[1] ?? 0);

try {
    $CU = isset($_SESSION['uid']) ? fresh($_SESSION['uid']) : null;
    if (!$CU) unset($_SESSION['uid']);
    $B = (int)($CU['barangay_id'] ?? 0); // every query below is scoped to this barangay

    switch ($r) {
    // ---- session
    case 'GET me': out(['user' => $CU]);
    case 'GET barangays': out(q('SELECT id,name FROM barangays ORDER BY name')->fetchAll());
    case 'POST login':
        $x = q('SELECT * FROM users WHERE username=?', [trim($b['username'] ?? '')])->fetch();
        if ($x && $x['locked_until'] && $x['locked_until'] > now()) fail('Account locked for 15 minutes after 5 failed sign-ins.', 423);
        if (!$x || !password_verify($b['password'] ?? '', $x['password_hash'])) {
            if ($x) { $f = $x['fails'] + 1; q('UPDATE users SET fails=?, locked_until=? WHERE id=?', [$f >= 5 ? 0 : $f, $f >= 5 ? date('Y-m-d H:i:s', time() + 900) : null, $x['id']]); }
            fail('Wrong user ID or password', 401);
        }
        q('UPDATE users SET fails=0, locked_until=NULL WHERE id=?', [$x['id']]);
        if (!($CU = fresh((int)$x['id']))) fail('Your access has been turned off. Please contact the Secretary.', 403);
        session_regenerate_id(true);
        $_SESSION['uid'] = $CU['id'];
        if ($CU['role'] !== 'resident') audit('login'); // residents sign in far too often for the audit log
        out(['user' => $CU]);
    case 'POST logout': if ($CU && $CU['role'] !== 'resident') audit('logout'); $_SESSION = []; out(['ok' => 1]);
    case 'POST password': // residents' own changes are not written to the audit log (requested); the time is kept on the user row
        $u = need();
        if (!password_verify($b['current'] ?? '', q('SELECT password_hash FROM users WHERE id=?', [$u['id']])->fetchColumn())) fail('Current password is wrong');
        if (strlen($b['new'] ?? '') < 8) fail('New password must be at least 8 characters');
        if (($b['new'] ?? '') === $b['current']) fail('Choose a different password');
        if ($u['must_change'] && trim($b['birthdate'] ?? '') !== (string)q('SELECT birthdate FROM residents WHERE user_id=?', [$u['id']])->fetchColumn()) fail('Birthdate does not match our records');
        q('UPDATE users SET password_hash=?,must_change=0,password_changed_at=? WHERE id=?', [password_hash($b['new'], PASSWORD_DEFAULT), now(), $u['id']]);
        if ($u['role'] !== 'resident') audit('change password');
        out(['ok' => 1]);

    // ---- super administrator
    case 'POST barangays':
        need('super');
        if (!trim($b['name'] ?? '')) fail('Name is required');
        q('INSERT INTO barangays(name) VALUES(?)', [trim($b['name'])]); audit('create barangay', $b['name']); out(['ok' => 1]);
    case 'GET staff':
        need('super');
        out(q("SELECT u.id,u.username,u.full_name,u.role,b.name AS barangay FROM users u LEFT JOIN barangays b ON b.id=u.barangay_id WHERE u.role<>'resident' AND u.deleted_at IS NULL AND u.purged_at IS NULL ORDER BY u.id")->fetchAll());
    case 'POST staff':
        need('super');
        if (!in_array($b['role'] ?? '', ['secretary', 'captain', 'enumerator'], true)) fail('Choose a role');
        foreach (['full_name', 'username', 'password', 'barangay_id'] as $k) if (!trim((string)($b[$k] ?? ''))) fail("Missing $k");
        if (strlen($b['password']) < 8) fail('Password must be at least 8 characters');
        q('INSERT INTO users(username,password_hash,role,barangay_id,full_name) VALUES(?,?,?,?,?)',
            [trim($b['username']), password_hash($b['password'], PASSWORD_DEFAULT), $b['role'], (int)$b['barangay_id'], trim($b['full_name'])]);
        audit('create staff', $b['username']); out(['ok' => 1]);
    case 'POST staff/barangay':
        need('super');
        $x = q("SELECT role FROM users WHERE id=? AND role IN ('secretary','captain','enumerator') AND deleted_at IS NULL", [$id])->fetch();
        if (!$x) fail('Not found', 404);
        if ($x['role'] === 'enumerator' && q("SELECT 1 FROM submissions WHERE enumerator_id=? AND status IN ('draft','submitted','returned')", [$id])->fetch()) fail('This enumerator has unfinished forms. Verify or return them first.');
        q('UPDATE users SET barangay_id=? WHERE id=?', [(int)($b['barangay_id'] ?? 0), $id]); audit('move staff', "$id to barangay " . (int)$b['barangay_id']); out(['ok' => 1]);
    case 'DELETE staff':
        $u = need('super');
        if ($id === $u['id']) fail('You cannot delete your own account');
        q("UPDATE users SET deleted_at=? WHERE id=? AND role IN ('secretary','captain','enumerator') AND deleted_at IS NULL", [now(), $id]); audit('delete staff', $id); out(['ok' => 1]);
    case 'GET audit': need('super'); out(q('SELECT role,action,detail,at FROM audit ORDER BY id DESC LIMIT 200')->fetchAll());
    case 'GET deleted': // everything the Secretary deleted permanently, plus deleted staff
        need('super'); sweep();
        out(['users' => q("SELECT u.id,u.username,u.full_name,u.role,b.name barangay,IFNULL(u.deleted_at,u.purged_at) deleted_at FROM users u LEFT JOIN barangays b ON b.id=u.barangay_id WHERE u.role<>'resident' AND (u.deleted_at IS NOT NULL OR u.purged_at IS NOT NULL)")->fetchAll(),
             'households' => q('SELECT h.id,h.name,b.name barangay,h.purged_at deleted_at FROM households h JOIN barangays b ON b.id=h.barangay_id WHERE h.purged_at IS NOT NULL')->fetchAll(),
             'residents' => q('SELECT r.id,r.first_name,r.last_name,b.name barangay,r.purged_at deleted_at FROM residents r JOIN barangays b ON b.id=r.barangay_id WHERE r.purged_at IS NOT NULL')->fetchAll()]);
    case 'POST deleted':
        need('super'); $id = (int)($b['id'] ?? 0); $t = $b['type'] ?? '';
        if ($t === 'users') q("UPDATE users SET deleted_at=NULL,purged_at=NULL WHERE id=? AND role<>'resident'", [$id]);
        elseif ($t === 'households') {
            $h = q('SELECT deleted_at FROM households WHERE id=?', [$id])->fetch();
            if (!$h) fail('Not found', 404);
            q('UPDATE residents SET deleted_at=NULL,purged_at=NULL WHERE household_id=? AND deleted_at=?', [$id, $h['deleted_at']]);
            q('UPDATE households SET deleted_at=NULL,purged_at=NULL WHERE id=?', [$id]);
        } elseif ($t === 'residents') {
            if (!q('UPDATE residents r JOIN households h ON h.id=r.household_id SET r.deleted_at=NULL,r.purged_at=NULL WHERE r.id=? AND h.deleted_at IS NULL', [$id])->rowCount()) fail('Restore the household first', 409);
        } else fail('Invalid type');
        audit('restore (super admin)', "$t $id"); out(['ok' => 1]);

    // ---- search and reports
    case 'GET search':
        $u = need('secretary', 'captain', 'enumerator');
        $t = trim($_GET['q'] ?? ''); $like = "%$t%";
        if ($u['role'] === 'enumerator') { // limited fields for the duplicate check
            if (strlen($t) < 2) out([]);
            out(q("SELECT r.first_name,r.last_name,YEAR(r.birthdate) AS birth_year,h.name AS household_name FROM residents r JOIN households h ON h.id=r.household_id
                   WHERE r.barangay_id=? AND r.deleted_at IS NULL AND CONCAT(r.first_name,' ',r.last_name) LIKE ? LIMIT 20", [$B, $like])->fetchAll());
        }
        $hh = q("SELECT DISTINCT h.* FROM households h LEFT JOIN residents r ON r.household_id=h.id AND r.deleted_at IS NULL
                 WHERE h.barangay_id=? AND h.deleted_at IS NULL AND (?='' OR CONCAT_WS(' ',h.name,h.block,h.lot,h.street,r.first_name,r.last_name,r.contact) LIKE ?)
                 ORDER BY h.name LIMIT 100", [$B, $t, $like])->fetchAll();
        foreach ($hh as &$h) {
            $h['members'] = q('SELECT r.id,r.first_name,r.last_name,r.birthdate,r.sex,r.contact,r.photo,r.pwd,x.username login_id FROM residents r LEFT JOIN users x ON x.id=r.user_id WHERE r.household_id=? AND r.deleted_at IS NULL', [$h['id']])->fetchAll();
            if ($u['role'] !== 'secretary') foreach ($h['members'] as &$m) unset($m['login_id']); // only the Secretary hands out login IDs
            unset($m);
        }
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

    // ---- enumerators (secretary): KPI and drop
    case 'GET enumerators':
        need('secretary'); // recorded = forms sent in, verified = forms the Secretary verified; all cycles
        out(q("SELECT u.id,u.full_name,IFNULL(SUM(s.status<>'draft'),0) recorded,IFNULL(SUM(s.status='verified'),0) verified FROM users u LEFT JOIN submissions s ON s.enumerator_id=u.id
               WHERE u.role='enumerator' AND u.barangay_id=? AND u.deleted_at IS NULL GROUP BY u.id", [$B])->fetchAll());
    case 'DELETE enumerators':
        need('secretary');
        q("UPDATE users SET deleted_at=? WHERE id=? AND role='enumerator' AND barangay_id=? AND deleted_at IS NULL", [now(), $id, $B]); audit('drop enumerator', $id); out(['ok' => 1]);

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
        foreach (['name', 'block', 'lot', 'street', 'purok'] as $k) if (!trim($h[$k] ?? '')) fail("Household $k is required");
        digits($h);
        if (!$m) fail('Add at least one member');
        foreach ($m as $i => $x) {
            foreach (['first_name', 'last_name', 'birthdate'] as $k) if (!trim($x[$k] ?? '')) fail('Member ' . ($i + 1) . ": $k is required");
            if (dups($B, $x)['score'] >= 100) fail('Member ' . ($i + 1) . ' already exists in the records');
        }
        q("UPDATE submissions SET status='submitted',note=NULL,updated_at=? WHERE id=?", [now(), $id]); audit('submit form', $id); out(['ok' => 1]);
    case 'POST submissions/verify': // also creates each resident's login: user ID = year-enumeratorId-userId, password = last name (must be changed at first login)
        $u = need('secretary'); $s = sub($id, $u);
        if ($s['status'] !== 'submitted') fail('Not waiting for review');
        $pl = json_decode($s['payload'], true); $h = $pl['household'];
        foreach ($pl['members'] as $x) if (dups($B, $x)['score'] >= 100) fail($x['first_name'] . ' ' . $x['last_name'] . ' already exists in the records');
        $d = db(); $d->beginTransaction();
        $hv = [trim($h['name']), trim($h['block']), trim($h['lot']), trim($h['street']), trim($h['purok'])];
        $hid = q('SELECT id FROM households WHERE barangay_id=? AND block=? AND lot=? AND street=? AND purok=? AND deleted_at IS NULL', [$B, $hv[1], $hv[2], $hv[3], $hv[4]])->fetchColumn(); // same address = same household
        if ($hid) q('UPDATE households SET name=?,cycle_id=?,updated_by=?,updated_at=? WHERE id=?', [$hv[0], $s['cycle_id'], $u['id'], now(), $hid]);
        else { q('INSERT INTO households(barangay_id,cycle_id,name,block,lot,street,purok,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?)', [$B, $s['cycle_id'], ...$hv, $s['enumerator_id'], now()]); $hid = (int)$d->lastInsertId(); }
        $made = [];
        foreach ($pl['members'] as $x) {
            $full = trim($x['first_name'] . ' ' . $x['last_name']);
            q('INSERT INTO users(username,password_hash,role,barangay_id,full_name,must_change) VALUES(?,?,?,?,?,1)', [bin2hex(random_bytes(8)), password_hash(trim($x['last_name']), PASSWORD_DEFAULT), 'resident', $B, $full]);
            $uid = (int)$d->lastInsertId(); $login = date('Y') . "-{$s['enumerator_id']}-$uid";
            q('UPDATE users SET username=? WHERE id=?', [$login, $uid]);
            q('INSERT INTO residents(barangay_id,household_id,user_id,first_name,last_name,birthdate,sex,contact,pwd,photo,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
              [$B, $hid, $uid, trim($x['first_name']), trim($x['last_name']), $x['birthdate'], $x['sex'] ?? '', $x['contact'] ?? '', empty($x['pwd']) ? 0 : 1,
               preg_match("/^B{$B}_[a-f0-9]{16}\\.jpg$/", $x['photo'] ?? '') ? $x['photo'] : null, $s['enumerator_id'], now()]);
            $made[] = ['name' => $full, 'login' => $login];
        }
        q("UPDATE submissions SET status='verified',updated_at=? WHERE id=?", [now(), $id]);
        $d->commit(); audit('verify form', $id); out(['ok' => 1, 'accounts' => $made]);
    case 'POST submissions/return':
        $u = need('secretary'); $s = sub($id, $u);
        if ($s['status'] !== 'submitted') fail('Not waiting for review');
        q("UPDATE submissions SET status='returned',note=?,updated_at=? WHERE id=?", [substr(trim($b['note'] ?? ''), 0, 250), now(), $id]); audit('return form', $id); out(['ok' => 1]);

    // ---- photos (camera capture in the census form). Stored outside the web root, served only to same-barangay users.
    case 'POST photo':
        need('enumerator');
        $raw = base64_decode(preg_replace('#^data:image/jpeg;base64,#', '', $b['data'] ?? ''), true);
        if (!$raw || strlen($raw) > 1500000 || !($im = @getimagesizefromstring($raw)) || $im[2] !== IMAGETYPE_JPEG) fail('Photo must be a JPEG under 1.5 MB');
        $dir = __DIR__ . '/../storage/photos'; if (!is_dir($dir)) mkdir($dir, 0775, true);
        $n = "B{$B}_" . bin2hex(random_bytes(8)) . '.jpg'; file_put_contents("$dir/$n", $raw); out(['name' => $n]);
    case 'GET photo':
        $u = need('secretary', 'captain', 'enumerator', 'resident'); $n = $p[1] ?? '';
        if (!preg_match('/^B(\d+)_[a-f0-9]{16}\.jpg$/', $n, $mm) || (int)$mm[1] !== $B || !is_file($f = __DIR__ . "/../storage/photos/$n")) fail('Not found', 404);
        if ($u['role'] === 'resident' && !q('SELECT 1 FROM residents WHERE id=? AND photo=?', [$u['rid'], $n])->fetch()) fail('Not found', 404); // residents see only their own photo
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

    // ---- records (secretary): edit, soft delete, recycle bin
    case 'POST households/edit':
        $u = need('secretary'); digits($b);
        if (!trim($b['name'] ?? '') || !trim($b['street'] ?? '')) fail('Household name and street are required');
        q('UPDATE households SET name=?,block=?,lot=?,street=?,purok=?,updated_by=?,updated_at=? WHERE id=? AND barangay_id=? AND deleted_at IS NULL',
          [trim($b['name']), trim($b['block']), trim($b['lot']), trim($b['street']), trim($b['purok']), $u['id'], now(), $id, $B]);
        audit('edit household', $id); out(['ok' => 1]);
    case 'POST residents/edit':
        $u = need('secretary');
        foreach (['first_name', 'last_name', 'birthdate'] as $k) if (!trim($b[$k] ?? '')) fail("Missing $k");
        q('UPDATE residents SET first_name=?,last_name=?,birthdate=?,sex=?,contact=?,updated_by=?,updated_at=? WHERE id=? AND barangay_id=? AND deleted_at IS NULL',
          [trim($b['first_name']), trim($b['last_name']), $b['birthdate'], trim($b['sex'] ?? ''), trim($b['contact'] ?? ''), $u['id'], now(), $id, $B]);
        q('UPDATE users SET full_name=? WHERE id=(SELECT user_id FROM residents WHERE id=? AND barangay_id=?)', [trim($b['first_name'] . ' ' . $b['last_name']), $id, $B]);
        audit('edit resident', $id); out(['ok' => 1]);
    case 'POST residents/reset': // forgotten password: back to the last name, must be changed again
        need('secretary');
        $x = q('SELECT user_id,last_name FROM residents WHERE id=? AND barangay_id=? AND deleted_at IS NULL', [$id, $B])->fetch();
        if (!$x) fail('Not found', 404);
        q('UPDATE users SET password_hash=?,must_change=1,fails=0,locked_until=NULL WHERE id=?', [password_hash(trim($x['last_name']), PASSWORD_DEFAULT), $x['user_id']]);
        audit('reset resident password', $id); out(['ok' => 1]);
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
        need('secretary'); sweep();
        out(['households' => q('SELECT id,name,block,lot,street,deleted_at FROM households WHERE barangay_id=? AND deleted_at IS NOT NULL AND purged_at IS NULL', [$B])->fetchAll(),
             'residents' => q('SELECT r.id,r.first_name,r.last_name,h.name household,r.deleted_at FROM residents r JOIN households h ON h.id=r.household_id WHERE r.barangay_id=? AND r.deleted_at IS NOT NULL AND r.purged_at IS NULL AND h.deleted_at IS NULL', [$B])->fetchAll(),
             'enumerators' => q("SELECT id,full_name,deleted_at FROM users WHERE role='enumerator' AND barangay_id=? AND deleted_at IS NOT NULL AND purged_at IS NULL", [$B])->fetchAll()]);
    case 'POST bin':
        need('secretary'); $id = (int)($b['id'] ?? 0); $t = $b['type'] ?? '';
        if ($t === 'households') {
            $h = q('SELECT deleted_at FROM households WHERE id=? AND barangay_id=? AND deleted_at IS NOT NULL AND purged_at IS NULL', [$id, $B])->fetch();
            if (!$h) fail('Not found', 404);
            q('UPDATE residents SET deleted_at=NULL,deleted_by=NULL WHERE household_id=? AND deleted_at=?', [$id, $h['deleted_at']]);
            q('UPDATE households SET deleted_at=NULL,deleted_by=NULL WHERE id=?', [$id]);
        } elseif ($t === 'residents') {
            if (!q('UPDATE residents r JOIN households h ON h.id=r.household_id SET r.deleted_at=NULL,r.deleted_by=NULL WHERE r.id=? AND r.barangay_id=? AND r.purged_at IS NULL AND h.deleted_at IS NULL', [$id, $B])->rowCount()) fail('Restore the household first', 409);
        } elseif ($t === 'enumerators') {
            q("UPDATE users SET deleted_at=NULL WHERE id=? AND role='enumerator' AND barangay_id=? AND purged_at IS NULL", [$id, $B]);
        } else fail('Invalid type');
        audit('restore', "$t $id"); out(['ok' => 1]);
    case 'POST bin/purge': // "delete permanently": hidden from the Secretary now, still restorable by the Super Administrator for 30 days
        need('secretary'); $id = (int)($b['id'] ?? 0); $t = $b['type'] ?? ''; $now = now();
        if ($t === 'households') {
            $h = q('SELECT deleted_at FROM households WHERE id=? AND barangay_id=? AND deleted_at IS NOT NULL AND purged_at IS NULL', [$id, $B])->fetch();
            if (!$h) fail('Not found', 404);
            q('UPDATE residents SET purged_at=? WHERE household_id=? AND deleted_at=?', [$now, $id, $h['deleted_at']]);
            q('UPDATE households SET purged_at=? WHERE id=?', [$now, $id]);
        } elseif ($t === 'residents') q('UPDATE residents SET purged_at=? WHERE id=? AND barangay_id=? AND deleted_at IS NOT NULL AND purged_at IS NULL', [$now, $id, $B]);
        elseif ($t === 'enumerators') q("UPDATE users SET purged_at=? WHERE id=? AND role='enumerator' AND barangay_id=? AND deleted_at IS NOT NULL AND purged_at IS NULL", [$now, $id, $B]);
        else fail('Invalid type');
        audit('delete permanently', "$t $id"); out(['ok' => 1]);

    // ---- resident self-service (own household only; no contact numbers or PWD flags, others' photos hidden)
    case 'GET household':
        $u = need('resident');
        out(q('SELECT r.first_name,r.last_name,r.birthdate,r.sex,h.name household_name,h.block,h.lot,h.street,h.purok,r.id=me.id AS mine,IF(r.id=me.id,r.photo,NULL) photo
               FROM residents me JOIN households h ON h.id=me.household_id JOIN residents r ON r.household_id=h.id AND r.deleted_at IS NULL WHERE me.id=?', [$u['rid']])->fetchAll());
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
