<?php

// Read-only metadata probe. Run via SSH stdin from the legacy application root.
// No row values, credentials, exceptions or configuration are printed.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
putenv('LOG_CHANNEL=null');
ob_start();
$pdo = null;
$started = false;
$result = ['error' => 'inventory_failed'];

try {
    $root = realpath(getcwd());
    if ($root !== '/home/solucionesbtp/caro.solucionesbtp.com') {
        throw new RuntimeException('Unexpected source');
    }
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $pdo = Illuminate\Support\Facades\DB::connection()->getPdo();
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        throw new RuntimeException('Unexpected driver');
    }
    $pdo->exec('START TRANSACTION READ ONLY');
    $started = true;
    $rows = $pdo->query("SELECT TABLE_NAME, ENGINE, DATA_LENGTH, INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) > 120) {
        throw new RuntimeException('Inventory exceeds limit');
    }
    $identifier = static function (string $name): string {
        if (! preg_match('/\A[a-zA-Z0-9_]+\z/D', $name)) {
            throw new RuntimeException('Unexpected identifier');
        }

        return '`'.$name.'`';
    };
    $tables = [];
    foreach ($rows as $row) {
        $name = $row['TABLE_NAME'];
        $table = $identifier($name);
        $tables[$name] = [
            'engine' => $row['ENGINE'],
            'rows' => (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(),
            'data_bytes' => (int) $row['DATA_LENGTH'],
            'index_bytes' => (int) $row['INDEX_LENGTH'],
        ];
    }
    $columns = $pdo->query('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, EXTRA, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION')->fetchAll(PDO::FETCH_ASSOC);
    $indexes = $pdo->query('SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX')->fetchAll(PDO::FETCH_ASSOC);
    $keys = $pdo->query('SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION')->fetchAll(PDO::FETCH_ASSOC);
    $primaryTables = (int) $pdo->query("SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME = 'PRIMARY'")->fetchColumn();
    $groups = [];
    foreach ($keys as $key) {
        $groups[$key['TABLE_NAME'].'.'.$key['CONSTRAINT_NAME']][] = $key;
    }
    $orphans = [];
    foreach ($groups as $name => $parts) {
        $child = $identifier($parts[0]['TABLE_NAME']);
        $parent = $identifier($parts[0]['REFERENCED_TABLE_NAME']);
        $on = $present = [];
        foreach ($parts as $part) {
            $column = $identifier($part['COLUMN_NAME']);
            $reference = $identifier($part['REFERENCED_COLUMN_NAME']);
            $on[] = "c.$column = p.$reference";
            $present[] = "c.$column IS NOT NULL";
        }
        $join = implode(' AND ', $on);
        $condition = implode(' AND ', $present);
        $reference = $identifier($parts[0]['REFERENCED_COLUMN_NAME']);
        $orphans[$name] = (int) $pdo->query("SELECT COUNT(*) FROM $child c LEFT JOIN $parent p ON $join WHERE $condition AND p.$reference IS NULL")->fetchColumn();
    }
    $migrations = isset($tables['migrations'])
        ? $pdo->query('SELECT migration, batch FROM migrations ORDER BY batch, migration')->fetchAll(PDO::FETCH_ASSOC)
        : [];
    $lock = json_decode(file_get_contents($root.'/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
    $laravel = null;
    foreach ($lock['packages'] ?? [] as $package) {
        if ($package['name'] === 'laravel/framework') {
            $laravel = $package['version'];
        }
    }
    $identityHash = $pdo->query('SELECT SHA2(CONCAT_WS(CHAR(0), @@hostname, @@port, @@server_id, DATABASE()), 256)')->fetchColumn();
    $objects = [];
    foreach (['views' => 'VIEWS', 'triggers' => 'TRIGGERS', 'routines' => 'ROUTINES', 'events' => 'EVENTS'] as $kind => $catalog) {
        $schemaColumn = match ($kind) {
            'triggers' => 'TRIGGER_SCHEMA', 'routines' => 'ROUTINE_SCHEMA', 'events' => 'EVENT_SCHEMA', default => 'TABLE_SCHEMA',
        };
        try {
            $objects[$kind] = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.$catalog WHERE $schemaColumn = DATABASE()")->fetchColumn();
        } catch (Throwable $error) {
            $objects[$kind] = null;
        }
    }
    $runtime = [];
    foreach (['queue.default', 'cache.default', 'session.driver', 'filesystems.default', 'app.timezone'] as $key) {
        $value = config($key);
        $runtime[$key] = is_string($value) && preg_match('/\A[a-zA-Z0-9_\/-]+\z/D', $value) ? $value : null;
    }
    $result = [
        'php_cli' => PHP_VERSION,
        'laravel_locked' => $laravel,
        'laravel_runtime' => Illuminate\Foundation\Application::VERSION,
        'database_version' => $pdo->query('SELECT VERSION()')->fetchColumn(),
        'database_timezone' => $pdo->query('SELECT @@session.time_zone')->fetchColumn(),
        'database_identity_sha256' => $identityHash,
        'visible_objects' => $objects,
        'runtime' => $runtime,
        'schema_sha256' => hash('sha256', json_encode([$columns, $indexes, $keys], JSON_THROW_ON_ERROR)),
        'tables' => $tables,
        'migrations' => $migrations,
        'foreign_key_count' => count($groups),
        'primary_key_tables' => $primaryTables,
        'orphan_counts' => $orphans,
    ];
} catch (Throwable $error) {
    // The exception may contain connection details. Never emit it.
} finally {
    if ($started && $pdo instanceof PDO) {
        try {
            $pdo->rollBack();
        } catch (Throwable $error) {
            $result = ['error' => 'inventory_rollback_failed'];
        }
    }
    ob_end_clean();
}

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
exit(isset($result['error']) ? 1 : 0);
