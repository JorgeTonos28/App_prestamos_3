<?php

// Shared guards for offline clone tools. Production hosts are never valid targets.
declare(strict_types=1);

function windowsPrivateAcl(string $path): void
{
    if (DIRECTORY_SEPARATOR !== '\\') return;
    $process = proc_open(['python', '-B', __DIR__.'/windows_acl.py', $path],
        [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process) || proc_close($process) !== 0) throw new RuntimeException('guard');
}

function privateFile(string $path): string
{
    $real = realpath($path);
    if ($real === false || !is_file($real) || is_link($path)) throw new RuntimeException('guard');
    if (DIRECTORY_SEPARATOR === '/' && ((fileperms($real) & 0077) !== 0 || fileowner($real) !== posix_geteuid())) throw new RuntimeException('guard');
    windowsPrivateAcl($real);
    return $real;
}

function isolatedConnection(string $path, bool $readOnly): array
{
    $path = privateFile($path);
    $root = dirname($path);
    if (!preg_match('/\Apresto-rehearsal-[a-zA-Z0-9_-]+\z/D', basename($root)) || is_link($root)) throw new RuntimeException('guard');
    if (DIRECTORY_SEPARATOR === '/' && ((fileperms($root) & 0077) !== 0 || fileowner($root) !== posix_geteuid())) throw new RuntimeException('guard');
    windowsPrivateAcl($root);
    $config = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $marker = privateFile($root.'/.presto-isolated');
    if (empty($config['guard']) || !hash_equals(trim(file_get_contents($marker)), $config['guard'])) throw new RuntimeException('guard');
    $driver = $config['driver'] ?? '';
    if ($driver === 'sqlite' && str_starts_with(basename($root), 'presto-rehearsal-synthetic-')) {
        $file = realpath($config['database'] ?? '');
        if (!$file || !str_starts_with($file, $root.DIRECTORY_SEPARATOR) || !is_file($file)) throw new RuntimeException('guard');
        $db = new PDO('sqlite:'.$file);
        if ($readOnly) $db->exec('PRAGMA query_only = ON');
    } elseif ($driver === 'mysql') {
        if (($config['host'] ?? '') !== '127.0.0.1' || !preg_match('/\Apresto_rehearsal_[a-z0-9_]+\z/D', $config['database'] ?? '')
            || empty($config['username']) || strtolower($config['username']) === 'root' || (int) ($config['port'] ?? 0) < 1024) throw new RuntimeException('guard');
        $db = new PDO('mysql:host=127.0.0.1;port='.(int) $config['port'].';dbname='.$config['database'].';charset=utf8mb4',
            $config['username'], $config['password'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $identity = $db->query('SELECT DATABASE() AS db, @@hostname AS host, @@server_id AS sid, CURRENT_USER() AS account')->fetch(PDO::FETCH_ASSOC);
        if ($identity['db'] !== $config['database'] || $identity['host'] !== ($config['server_hostname'] ?? null)
            || (string) $identity['sid'] !== (string) ($config['server_id'] ?? '')
            || $identity['account'] !== ($config['current_user'] ?? null)) throw new RuntimeException('guard');
        if ($readOnly) $db->exec('SET TRANSACTION READ ONLY');
    } else throw new RuntimeException('guard');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
    return [$config, $root, $db, $driver];
}
