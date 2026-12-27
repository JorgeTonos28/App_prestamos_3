<?php

// PHPUnit runs this before any test can invoke RefreshDatabase.
if (getenv('APP_ENV') !== 'testing') throw new RuntimeException('Testing environment required.');
$driver = getenv('DB_CONNECTION');
if ($driver === 'sqlite') {
    if (getenv('DB_DATABASE') !== ':memory:' || getenv('DB_URL') || getenv('DB_SOCKET')) {
        throw new RuntimeException('In-memory SQLite required.');
    }
} elseif ($driver === 'mysql') {
    if (getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_DATABASE') !== 'presto_phase1_audit_test'
        || !getenv('PRESTO_LAB_GUARD') || getenv('DB_PORT') !== getenv('PRESTO_LAB_PORT')
        || getenv('DB_URL') || getenv('DB_SOCKET')) throw new RuntimeException('Disposable MariaDB required.');
    $pdo = new PDO('mysql:host=127.0.0.1;port='.getenv('DB_PORT').';dbname=presto_phase1_audit_test',
        getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $token = $pdo->query('SELECT token FROM presto_phase5_lab_guard')->fetchColumn();
    if (!hash_equals(getenv('PRESTO_LAB_GUARD'), (string) $token)) throw new RuntimeException('MariaDB guard failed.');
    $pdo = null;
} else {
    throw new RuntimeException('Unsupported test database.');
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
