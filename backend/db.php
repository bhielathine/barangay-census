<?php
// Connects to XAMPP MySQL (root, no password) and creates + seeds the database on first request.
// shortcut: credentials hardcoded for local XAMPP, move to env/config before any real deployment.
date_default_timezone_set('Asia/Manila');

function db(): PDO {
    static $d;
    if ($d) return $d;
    $d = new PDO('mysql:host=127.0.0.1;charset=utf8mb4', 'root', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $d->exec('CREATE DATABASE IF NOT EXISTS barangay_census CHARACTER SET utf8mb4');
    $d->exec('USE barangay_census');
    if (!$d->query("SHOW TABLES LIKE 'users'")->fetch()) {
        $d->exec(file_get_contents(__DIR__ . '/database/schema.sql'));
        $d->exec("INSERT INTO barangays(name) VALUES ('Demo Barangay')");
        $s = $d->prepare('INSERT INTO users(username,password_hash,role,barangay_id,full_name,purok) VALUES(?,?,?,?,?,?)');
        foreach ([['admin', 'super', null, 'Super Administrator', null], ['secretary', 'secretary', 1, 'Demo Secretary', null],
                  ['captain', 'captain', 1, 'Demo Captain', null], ['enumerator', 'enumerator', 1, 'Demo Enumerator', 'Purok 1']] as [$u, $r, $b, $n, $p])
            $s->execute([$u, password_hash($u . '123', PASSWORD_DEFAULT), $r, $b, $n, $p]);
    }
    if (!$d->query("SHOW COLUMNS FROM residents LIKE 'photo'")->fetch()) $d->exec('ALTER TABLE residents ADD photo VARCHAR(60) NULL'); // upgrade for databases made before photos
    return $d;
}
function q(string $sql, array $a = []): PDOStatement { $s = db()->prepare($sql); $s->execute($a); return $s; }
function now(): string { return date('Y-m-d H:i:s'); }
