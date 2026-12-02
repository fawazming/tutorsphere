<?php
declare(strict_types=1);
require_once BASE . '/config/config.php';

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $c = db_config();
    if (($c['driver'] ?? 'sqlite') === 'mysql') {
        $m = $c['mysql'];
        $dsn = "mysql:host={$m['host']};port=" . ($m['port'] ?? 3306) . ";dbname={$m['name']};charset=utf8mb4";
        $pdo = new PDO($dsn, $m['user'], $m['pass']);
    } else {
        $pdo = new PDO('sqlite:' . STORAGE . '/app.sqlite');
        $pdo->exec('PRAGMA foreign_keys=ON');
        $pdo->exec('PRAGMA journal_mode=WAL');
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $pdo;
}

function q(string $sql, array $p = []): PDOStatement {
    $s = db()->prepare($sql);
    $s->execute($p);
    return $s;
}
function all(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function one(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r ?: null; }
function val(string $sql, array $p = []) { $v = q($sql, $p)->fetchColumn(); return $v === false ? null : $v; }
function ins(string $t, array $d): int {
    $c = array_keys($d);
    $s = db()->prepare("INSERT INTO $t (" . implode(',', $c) . ") VALUES (" . implode(',', array_fill(0, count($c), '?')) . ")");
    $s->execute(array_values($d));
    return (int)db()->lastInsertId();
}
function upd(string $t, array $d, string $w, array $wp = []): void {
    $set = implode(',', array_map(fn($k) => "$k=?", array_keys($d)));
    q("UPDATE $t SET $set WHERE $w", [...array_values($d), ...$wp]);
}
function del(string $t, string $w, array $p = []): void { q("DELETE FROM $t WHERE $w", $p); }
