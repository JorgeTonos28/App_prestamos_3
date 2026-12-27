<?php

namespace Tests\Feature;

use App\Models\IdentityAuditEvent;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class CaonaIdentityMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migrations_are_reentrant_and_create_required_constraints(): void
    {
        $users = require database_path('migrations/2026_12_27_000001_add_caona_identity_to_users.php');
        $invitations = require database_path('migrations/2026_12_27_000002_create_identity_invitations_and_audit.php');
        $users->up();
        $invitations->up();
        $this->assertTrue(Schema::hasIndex('users', ['caona_user_id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('tenant_invitations', ['token_hash'], 'unique'));
        $this->assertCount(3, Schema::getForeignKeys('tenant_invitations'));
        $this->assertCount(2, Schema::getForeignKeys('identity_audit_events'));
    }

    public function test_a_global_identity_cannot_be_duplicated_or_replaced(): void
    {
        $id = (string) Str::ulid();
        $user = User::forceCreate(['name' => 'A', 'email' => 'a@example.test', 'password' => null, 'caona_user_id' => $id]);
        try {
            User::forceCreate(['name' => 'B', 'email' => 'b@example.test', 'password' => null, 'caona_user_id' => $id]);
            $this->fail('Duplicate identity accepted.');
        } catch (UniqueConstraintViolationException) {
            $this->assertDatabaseCount('users', 1);
        }
        $this->expectException(LogicException::class);
        $user->forceFill(['caona_user_id' => (string) Str::ulid()])->save();
    }

    public function test_rollback_refuses_to_discard_linked_identities(): void
    {
        User::forceCreate(['name' => 'A', 'email' => 'a@example.test', 'password' => null, 'caona_user_id' => (string) Str::ulid()]);
        $migration = require database_path('migrations/2026_12_27_000001_add_caona_identity_to_users.php');
        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function test_rollback_refuses_to_discard_audit_history(): void
    {
        IdentityAuditEvent::create(['event' => 'identity.created']);
        $migration = require database_path('migrations/2026_12_27_000002_create_identity_invitations_and_audit.php');
        $this->expectException(RuntimeException::class);
        $migration->down();
    }
}