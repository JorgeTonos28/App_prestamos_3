<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        $config = $app['config'];
        $driver = $config->get('database.default');
        $connection = $config->get('database.connections.'.$driver, []);

        // RefreshDatabase can drop tables. Never allow it to target a real database.
        $memory = $driver === 'sqlite' && ($connection['database'] ?? null) === ':memory:'
            && empty($connection['url']);
        $isolatedMaria = (string) env('PRESTO_ISOLATED_MARIADB') === '1'
            && $driver === 'mysql'
            && ($connection['host'] ?? null) === '127.0.0.1'
            && ($connection['database'] ?? null) === 'presto_phase1_audit_test'
            && empty($connection['url']) && empty($connection['unix_socket']);
        if (!$app->environment('testing') || (!$memory && !$isolatedMaria)) {
            throw new \RuntimeException('Tests require in-memory SQLite or the explicitly isolated MariaDB test database.');
        }

        $config->set('mail.default', 'array');
        $config->set('queue.default', 'sync');
        $config->set('cache.default', 'array');
        $config->set('session.driver', 'array');
        // Legacy fixtures predate commercial coverage. Enforcement tests opt in explicitly.
        $config->set('commercial.legacy_development_writes', true);
        $config->set('commercial.enabled', false);
        $config->set('tenancy.enabled', false);

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
    }

    protected function withTenant(\App\Models\Tenant $tenant): static
    {
        return $this->withSession(['tenant_id' => $tenant->id])
            ->withHeader('X-Presto-Tenant', $tenant->public_id);
    }
}
