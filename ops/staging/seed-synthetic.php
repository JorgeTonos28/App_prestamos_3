<?php

// CLI-only staging helper. Mount read-only into the authorized Presto staging container.
if (PHP_SAPI !== 'cli' || ! is_file(getcwd().'/artisan') || ! is_file(getcwd().'/vendor/autoload.php')) {
    exit(1);
}

use App\Commercial\CommercialAudit;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

try {
    ini_set('display_errors', '0');
    require getcwd().'/vendor/autoload.php';
    $app = require getcwd().'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $connection = config('database.connections.mysql');
    if (! $app->environment('staging') || config('app.url') !== 'https://presto-staging.caonalabs.com'
        || config('app.debug') || config('database.default') !== 'mysql'
        || ($connection['host'] ?? null) !== 'presto-db' || ($connection['database'] ?? null) !== 'presto_staging'
        || ! empty($connection['url']) || ! empty($connection['unix_socket'])
        || ! config('caona.enabled') || ! config('commercial.enabled') || config('tenancy.local_provisioning')) {
        throw new RuntimeException('Unsafe environment');
    }
    $arguments = array_slice($argv, 1);
    $apply = $arguments === ['--apply', '--confirm=PRESTO_STAGING_SYNTHETIC'];
    if ($arguments !== [] && ! $apply) {
        throw new RuntimeException('Invalid confirmation');
    }
    if (DB::selectOne('select database() as name')->name !== 'presto_staging') {
        throw new RuntimeException('Unexpected database');
    }
    $result = DB::transaction(function () use ($apply) {
        // The email selects a previously linked synthetic account. It never links identities.
        $user = User::where('email', 'presto.owner.staging@example.test')->lockForUpdate()->sole();
        if (! is_string($user->caona_user_id) || ! Str::isUlid($user->caona_user_id)
            || ! $user->email_verified_at || ! $user->identity_linked_at || $user->password !== null) {
            throw new RuntimeException('Verified federated user required');
        }
        $names = ['Presto Staging A', 'Presto Staging B'];
        $existing = Tenant::whereIn('name', $names)->lockForUpdate()->get()->groupBy('name');
        foreach ($names as $name) {
            $matches = $existing->get($name, collect());
            if ($matches->count() > 1) throw new RuntimeException('Ambiguous tenant');
            if ($matches->isNotEmpty()) {
                $tenant = $matches->first();
                $members = TenantMembership::where('tenant_id', $tenant->id)->get();
                if ($tenant->status !== 'active' || $members->count() !== 1
                    || (int) $members->first()->user_id !== (int) $user->id
                    || $members->first()->role !== 'owner' || $members->first()->status !== 'active') {
                    throw new RuntimeException('Existing tenant does not match');
                }
            }
        }
        $missing = 0;
        foreach ($names as $name) {
            if ($existing->has($name)) continue;
            $missing++;
            if (! $apply) continue;
            $tenant = Tenant::create(['name' => $name, 'status' => 'active']);
            $tenant->memberships()->create(['user_id' => $user->id, 'role' => 'owner', 'status' => 'active']);
            app(CommercialAudit::class)->record('staging.synthetic_tenant_created', $tenant->id, $user->id);
        }
        return $missing;
    }, 3);
    echo $apply ? "Synthetic tenants ready. Created: {$result}.\n" : "Dry run. Tenants to create: {$result}.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Synthetic staging setup refused. Check environment and the explicitly linked test identity.\n");
    exit(1);
}
