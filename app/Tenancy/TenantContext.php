<?php

namespace App\Tenancy;

use Closure;
use LogicException;

class TenantContext
{
    private ?int $id = null;

    public function id(): ?int
    {
        return $this->id;
    }

    public function requireId(): int
    {
        return $this->id ?? throw new LogicException('Tenant context is required.');
    }

    public function run(int $id, Closure $callback): mixed
    {
        if ($id < 1) {
            throw new LogicException('Invalid tenant.');
        }
        $previous = $this->id;
        $this->id = $id;
        try {
            return $callback();
        } finally {
            $this->id = $previous;
        }
    }

    public function cacheKey(string $key): string
    {
        return config('tenancy.enabled') ? 'tenant:'.$this->requireId().':'.$key : $key;
    }
}
