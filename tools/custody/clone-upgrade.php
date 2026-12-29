<?php

// Explicitly opt in to writes on an isolated restored clone. Never point at production.
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '0');
require __DIR__.'/isolated.php';

try {
    if ($argc !== 3 || $argv[2] !== '--apply-isolated') throw new RuntimeException('guard');
    [$config, $root, $probe, $driver] = isolatedConnection($argv[1], false);
    if (($config['network_isolated'] ?? false) !== true || !isset($config['legacy_owner_id'], $config['tenant_public_id'])
        || !is_int($config['legacy_owner_id']) || $config['legacy_owner_id'] < 1
        || !preg_match('/\A[0-7][0-9A-HJKMNP-TV-Z]{25}\z/D', $config['tenant_public_id'])
        || !is_array($config['approved_pending_migrations'] ?? null) || !is_array($config['discard_setting_keys'] ?? null)) {
        throw new RuntimeException('guard');
    }
    $project = dirname(__DIR__, 2);
    if (file_exists($root.'/presto-no-env') || file_exists($root.'/presto-no-env.testing') || file_exists($root.'/unused-config.php')) {
        throw new RuntimeException('guard');
    }
    $environment = [
        'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        'APP_CONFIG_CACHE' => $root.'/unused-config.php', 'LOG_CHANNEL' => 'null',
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
        'PRESTO_CAONA_ENABLED' => 'false', 'PRESTO_COMMERCIAL_ENABLED' => 'false',
        'PRESTO_LIVE_STATUS_ENABLED' => 'false', 'PRESTO_LIVE_ACTIONS_ENABLED' => 'false', 'LABSMOBILE_ENABLED' => 'false',
        'DB_URL' => '', 'DB_SOCKET' => '', 'DB_CONNECTION' => $driver,
        'DB_DATABASE' => $config['database'], 'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) ($config['port'] ?? ''),
        'DB_USERNAME' => $config['username'] ?? '', 'DB_PASSWORD' => $config['password'] ?? '',
    ];
    foreach ($environment as $name => $value) {
        putenv($name.'='.$value);
        $_ENV[$name] = $_SERVER[$name] = $value;
    }
    if (!is_dir($root.'/storage') && !mkdir($root.'/storage', 0700)) throw new RuntimeException('guard');
    require $project.'/vendor/autoload.php';
    $app = require $project.'/bootstrap/app.php';
    $app->useEnvironmentPath($root)->loadEnvironmentFrom('presto-no-env');
    $app->useStoragePath($root.'/storage');
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    config(['database.default' => $driver, 'commercial.enabled' => false, 'caona.enabled' => false,
        'tenancy.enabled' => true, 'labsmobile.enabled' => false, 'mail.default' => 'array',
        'queue.default' => 'sync', 'session.driver' => 'array', 'cache.default' => 'array',
        'filesystems.disks.public.root' => $root.'/restored-assets/storage/app/public',
        'filesystems.disks.local.root' => $root.'/restored-assets/storage/app/private']);
    Illuminate\Support\Facades\Http::preventStrayRequests();
    $db = Illuminate\Support\Facades\DB::connection();
    if ($driver === 'mysql') {
        $actual = $db->selectOne('SELECT DATABASE() AS db, @@hostname AS host, @@server_id AS sid, CURRENT_USER() AS account');
        if ($actual->db !== $config['database'] || $actual->host !== $config['server_hostname']
            || (string) $actual->sid !== (string) $config['server_id'] || $actual->account !== $config['current_user']) {
            throw new RuntimeException('guard');
        }
    } elseif (realpath($db->getDatabaseName()) !== realpath($config['database'])) throw new RuntimeException('guard');
    $migrator = $app->make('migrator');
    $ran = $migrator->getRepository()->repositoryExists() ? $migrator->getRepository()->getRan() : [];
    $pending = array_values(array_diff(array_keys($migrator->getMigrationFiles($project.'/database/migrations')), $ran));
    if (array_diff($pending, $config['approved_pending_migrations'])) throw new RuntimeException('unapproved_migration');
    if (!$db->table('users')->where('id', $config['legacy_owner_id'])->exists()) throw new RuntimeException('owner');
    foreach ($config['discard_setting_keys'] as $key) {
        if (!is_string($key) || App\Tenancy\TenantSettings::permits($key)) throw new RuntimeException('setting_classification');
    }
    foreach ($db->table('settings')->select('key')->cursor() as $setting) {
        if (!App\Tenancy\TenantSettings::permits($setting->key) && !in_array($setting->key, $config['discard_setting_keys'], true)) {
            throw new RuntimeException('unclassified_setting');
        }
    }
    foreach (['jobs', 'failed_jobs', 'job_batches'] as $table) {
        if (Illuminate\Support\Facades\Schema::hasTable($table) && $db->table($table)->exists()) {
            throw new RuntimeException('pending_background_work');
        }
    }
    $command = static function (string $name, array $options = []): void {
        if (Illuminate\Support\Facades\Artisan::call($name, $options) !== 0) throw new RuntimeException('command');
    };
    $command('migrate', ['--force' => true]);
    $publicId = $config['tenant_public_id'];
    $tenant = App\Models\Tenant::where('public_id', $publicId)->first();
    if (!$tenant) {
        if (App\Models\Tenant::exists()) throw new RuntimeException('tenant');
        $tenant = new App\Models\Tenant(['name' => 'Cartera de ensayo', 'status' => 'active']);
        $tenant->public_id = $publicId;
        $tenant->save();
    } elseif (App\Models\Tenant::where('public_id', '!=', $publicId)->exists()) throw new RuntimeException('tenant');
    $options = ['--tenant' => $publicId];
    $command('tenants:backfill-legacy', $options);
    $command('tenants:backfill-legacy', $options + ['--apply' => true]);
    $command('tenants:stage-assets', $options);
    $command('tenants:stage-assets', $options + ['--apply' => true]);
    $db->transaction(function () use ($db, $config, $tenant) {
        $db->table('settings')->whereIn('key', $config['discard_setting_keys'])->delete();
        $db->table('sessions')->delete();
        $db->table('password_reset_tokens')->delete();
        $db->table('users')->update(['password' => null, 'remember_token' => null]);
        if ($db->table('users')->whereNotNull('caona_user_id')->exists()) throw new RuntimeException('identity');
        $membership = $db->table('tenant_memberships')->where('tenant_id', $tenant->id)->where('user_id', $config['legacy_owner_id'])->first();
        if (!$membership) $db->table('tenant_memberships')->insert(['tenant_id' => $tenant->id,
            'user_id' => $config['legacy_owner_id'], 'role' => 'owner', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        elseif ($membership->role !== 'owner' || $membership->status !== 'active') throw new RuntimeException('membership');
    });
    $command('migrate', ['--path' => 'database/tenancy-migrations', '--force' => true]);
    echo "Isolated clone upgrade complete.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Isolated clone upgrade stopped; inspect privately before retrying.\n");
    exit(1);
}
