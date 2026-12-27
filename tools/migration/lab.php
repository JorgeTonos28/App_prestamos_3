<?php

// This entry point deliberately accepts only disposable synthetic databases.
declare(strict_types=1);

function requireLab(bool $condition, string $code): void
{
    if (!$condition) throw new RuntimeException('LAB_'.$code);
}

try {
    $root = getenv('PRESTO_LAB_ROOT') ?: '';
    $stage = getenv('PRESTO_LAB_STAGE') ?: '';
    $driver = getenv('DB_CONNECTION') ?: '';
    $names = ['legacy' => 'presto_p5_legacy', 'trial_a' => 'presto_p5_trial_a', 'trial_b' => 'presto_p5_trial_b'];
    requireLab(getenv('PRESTO_MIGRATION_LAB') === '1' && getenv('APP_ENV') === 'testing', 'environment');
    requireLab(isset($names[$stage]) && realpath($root) !== false && str_starts_with(basename($root), 'presto-phase5-'), 'root');
    requireLab(realpath(dirname($root)) === realpath(sys_get_temp_dir())
        && file_get_contents($root.'/.presto-lab') === 'presto-synthetic-only', 'marker');
    $root = realpath($root);
    requireLab(!getenv('DB_URL') && !getenv('DB_SOCKET'), 'connection_override');
    if ($driver === 'sqlite') {
        $expected = $root.DIRECTORY_SEPARATOR.$stage.'.sqlite';
        requireLab(realpath($expected) === $expected && realpath(getenv('DB_DATABASE') ?: '') === $expected, 'sqlite_path');
    } elseif ($driver === 'mysql') {
        requireLab(getenv('DB_HOST') === '127.0.0.1' && getenv('DB_DATABASE') === $names[$stage]
            && getenv('DB_PORT') === getenv('PRESTO_LAB_PORT') && (int) getenv('DB_PORT') >= 1024, 'mysql_target');
    } else {
        throw new RuntimeException('LAB_driver');
    }
    // Never load a production configuration cache or make outbound calls.
    putenv('APP_CONFIG_CACHE='.$root.'/unused-config.php');
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    config(['commercial.legacy_development_writes' => false, 'commercial.enabled' => true,
        'tenancy.enabled' => true, 'caona.enabled' => true, 'mail.default' => 'array',
        'queue.default' => 'sync', 'cache.default' => 'array', 'session.driver' => 'array',
        'labsmobile.enabled' => false,
        'filesystems.disks.public.root' => $root.'/'.$stage.'/assets/public',
        'filesystems.disks.local.root' => $root.'/'.$stage.'/assets/private']);
    Illuminate\Support\Facades\Http::preventStrayRequests();
    $version = Illuminate\Support\Facades\DB::selectOne($driver === 'mysql' ? 'SELECT VERSION() AS v, DATABASE() AS d' : 'SELECT sqlite_version() AS v');
    if ($driver === 'mysql') {
        requireLab(str_contains($version->v, 'MariaDB') && str_starts_with($version->v, '11.4.') && $version->d === $names[$stage], 'server');
        $guard = $root.'/.presto-mariadb-guard';
        requireLab(is_file($guard) && hash_equals(file_get_contents($guard),
            (string) Illuminate\Support\Facades\DB::table('presto_phase5_lab_guard')->value('token')), 'server_guard');
    }
    require __DIR__.'/LegacyFixture.php';
    require __DIR__.'/MinorUnits.php';
    require __DIR__.'/MigrationLab.php';
    $lab = new MigrationLab($root, $stage, $driver);
    $result = match ($argv[1] ?? '') {
        'seed' => $lab->seed(),
        'snapshot' => $lab->snapshot(),
        'inventory' => $lab->inventory(),
        'upgrade' => $lab->upgrade(),
        default => throw new RuntimeException('LAB_action'),
    };
    if (($argv[1] ?? '') === 'seed') $result['database_version'] = $version->v;
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
} catch (Throwable $e) {
    // Never print database exceptions, SQL, row contents, environment or credentials.
    $code = $e instanceof RuntimeException && preg_match('/^LAB_[a-z0-9_]+$/D', $e->getMessage()) ? $e->getMessage() : 'LAB_unexpected';
    fwrite(STDERR, $code.' '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine().PHP_EOL);
    exit(1);
}
