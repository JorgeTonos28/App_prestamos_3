<?php

namespace Tests\Feature;

use App\Identity\TenantInvitations;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class IdentityConcurrencyMariaTest extends TestCase
{
    private array $users = [];
    private array $tenants = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'mysql') $this->markTestSkipped('Requires isolated MariaDB for concurrent transactions.');
        $this->assertStringContainsString('MariaDB', DB::selectOne('SELECT VERSION() AS version')->version);
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
    }

    protected function tearDown(): void
    {
        if ($this->users || $this->tenants) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            DB::table('identity_audit_events')->where(function ($q) {
                $q->whereIn('actor_user_id', $this->users)->orWhereIn('tenant_id', $this->tenants);
            })->delete();
            DB::table('tenant_invitations')->whereIn('tenant_id', $this->tenants)->delete();
            DB::table('tenant_memberships')->whereIn('tenant_id', $this->tenants)->delete();
            DB::table('tenants')->whereIn('id', $this->tenants)->delete();
            DB::table('users')->whereIn('id', $this->users)->delete();
        }
        parent::tearDown();
    }

    private function user(bool $federated = false): User
    {
        $user = User::forceCreate(['name' => 'Synthetic', 'email' => Str::uuid().'@example.test',
            'password' => $federated ? null : Hash::make('synthetic-password'),
            'caona_user_id' => $federated ? (string) Str::ulid() : null]);
        $this->users[] = $user->id;
        return $user;
    }

    private function payload(string $operation, array $extra): array
    {
        return $extra + ['operation' => $operation, 'subject' => (string) Str::ulid(), 'account' => (string) Str::ulid(),
            'email' => 'synthetic@example.test'];
    }

    /** Start two independent PHP processes while the parent holds the contested row. */
    private function race(string $table, int $id, array $payloads): array
    {
        DB::beginTransaction();
        DB::table($table)->where('id', $id)->lockForUpdate()->first();
        $processes = [];
        try {
            $env = [
                'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('x', 32)),
                'PRESTO_ISOLATED_MARIADB' => '1', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1',
                'DB_PORT' => (string) config('database.connections.mysql.port'), 'DB_DATABASE' => 'presto_phase1_audit_test',
                'DB_USERNAME' => (string) config('database.connections.mysql.username'),
                'DB_PASSWORD' => (string) config('database.connections.mysql.password'), 'DB_URL' => '', 'DB_SOCKET' => '',
                'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array',
            ];
            foreach ($payloads as $payload) {
                $process = new Process([PHP_BINARY, base_path('tests/Support/identity-race-worker.php')], base_path(), $env);
                $process->setInput(json_encode($payload, JSON_THROW_ON_ERROR));
                $process->setTimeout(30);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 15;
            foreach ($processes as $process) {
                while (!str_contains($process->getOutput(), "ready\n") && $process->isRunning() && microtime(true) < $deadline) usleep(20000);
                $this->assertStringContainsString("ready\n", $process->getOutput(), 'Worker did not start.');
            }
            usleep(250000);
            DB::commit();
            $results = [];
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), 'Synthetic worker failed.');
                $lines = explode("\n", trim($process->getOutput()));
                $results[] = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR)['result'];
            }
            return $results;
        } finally {
            if (DB::transactionLevel() > 0) DB::rollBack();
            foreach ($processes as $process) if ($process->isRunning()) $process->stop(1);
        }
    }

    public static function linkRaces(): array
    {
        return ['two identities one user' => [false], 'one identity two users' => [true]];
    }

    #[DataProvider('linkRaces')]
    public function test_concurrent_linking_has_only_one_winner(bool $sameSubject): void
    {
        $first = $this->user();
        $second = $sameSubject ? $this->user() : $first;
        $subject = (string) Str::ulid();
        $a = $this->payload('link', ['subject' => $subject, 'local_email' => $first->email]);
        $b = $this->payload('link', ['subject' => $sameSubject ? $subject : (string) Str::ulid(), 'local_email' => $second->email]);
        $results = $this->race('users', $first->id, [$a, $b]);
        $this->assertCount(1, array_filter($results, fn ($id) => $id !== null));
        $this->assertSame(1, DB::table('identity_audit_events')->whereIn('actor_user_id', $this->users)->where('event', 'identity.linked')->count());
        $this->assertSame(1, User::whereIn('id', $this->users)->whereNotNull('caona_user_id')->count());
    }

    public function test_concurrent_invitation_acceptance_is_single_use(): void
    {
        $owner = $this->user(true);
        $recipient = $this->user(true);
        $tenant = Tenant::create(['name' => 'Synthetic race']);
        $this->tenants[] = $tenant->id;
        $tenant->memberships()->create(['user_id' => $owner->id, 'role' => 'owner', 'status' => 'active']);
        $token = app(TenantInvitations::class)->create($tenant->id, $owner->id, $recipient->email, 'operator');
        $payload = $this->payload('invite', ['subject' => $recipient->caona_user_id, 'email' => $recipient->email,
            'token' => $token, 'user_id' => $recipient->id]);
        $results = $this->race('tenants', $tenant->id, [$payload, $payload]);
        $this->assertCount(1, array_filter($results, fn ($id) => $id !== null));
        $this->assertSame(1, DB::table('identity_audit_events')->where('tenant_id', $tenant->id)->where('event', 'invitation.accepted')->count());
        $this->assertSame(1, $tenant->memberships()->where('user_id', $recipient->id)->count());
    }

    public function test_concurrent_revocation_and_acceptance_have_one_terminal_result(): void
    {
        $owner = $this->user(true);
        $recipient = $this->user(true);
        $tenant = Tenant::create(['name' => 'Synthetic revocation race']);
        $this->tenants[] = $tenant->id;
        $tenant->memberships()->create(['user_id' => $owner->id, 'role' => 'owner', 'status' => 'active']);
        $token = app(TenantInvitations::class)->create($tenant->id, $owner->id, $recipient->email, 'operator');
        $invitationId = DB::table('tenant_invitations')->where('token_hash', hash('sha256', $token))->value('id');
        $accept = $this->payload('invite', ['subject' => $recipient->caona_user_id, 'email' => $recipient->email,
            'token' => $token, 'user_id' => $recipient->id]);
        $revoke = $this->payload('revoke', ['tenant_id' => $tenant->id, 'actor_id' => $owner->id, 'invitation_id' => $invitationId]);
        [$accepted, $revoked] = $this->race('tenants', $tenant->id, [$accept, $revoke]);
        $this->assertNotSame($accepted !== null, $revoked);
        $status = DB::table('tenant_invitations')->where('id', $invitationId)->value('status');
        $this->assertSame($accepted !== null ? 'accepted' : 'revoked', $status);
        $this->assertSame($accepted !== null ? 1 : 0, $tenant->memberships()->where('user_id', $recipient->id)->count());
        $this->assertSame(1, DB::table('identity_audit_events')->where('invitation_id', $invitationId)
            ->whereIn('event', ['invitation.accepted', 'invitation.revoked'])->count());
    }
}
