<?php
// Run with the backend server on :5000 and the demo database: C:\xampp\php\php.exe backend\tests\access.php
// Checks that a dropped enumerator loses access at once (even with an open session) and gets it back on restore.
function call($jar, $m, $path, $b = null) {
    $c = curl_init("http://localhost:5000/$path");
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_HTTPHEADER => ['Origin: http://localhost:3000', 'Content-Type: application/json'], CURLOPT_POSTFIELDS => $b ? json_encode($b) : null]);
    $r = json_decode(curl_exec($c), true) ?: [];
    $r['_code'] = curl_getinfo($c, CURLINFO_HTTP_CODE);
    return $r;
}
function check($ok, $what) { echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n"; if (!$ok) exit(1); }
$e = tempnam(sys_get_temp_dir(), 'e'); $s = tempnam(sys_get_temp_dir(), 's');
check(call($e, 'POST', 'login', ['username' => 'enumerator', 'password' => 'enumerator123'])['_code'] === 200, 'enumerator signs in');
check(call($e, 'GET', 'cycles')['_code'] === 200, 'enumerator can use the API');
call($s, 'POST', 'login', ['username' => 'secretary', 'password' => 'secretary123']);
$id = call($s, 'GET', 'enumerators')[0]['id'] ?? 0;
check(call($s, 'DELETE', "enumerators/$id")['_code'] === 200, 'secretary drops the enumerator');
check(call($e, 'GET', 'cycles')['_code'] === 401, 'dropped enumerator is refused on the existing session');
call($s, 'POST', 'bin', ['type' => 'enumerators', 'id' => $id]);
check(call($e, 'POST', 'login', ['username' => 'enumerator', 'password' => 'enumerator123'])['_code'] === 200, 'restored enumerator signs in again');
