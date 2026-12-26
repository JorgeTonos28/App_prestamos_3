<?php
namespace App\Tenancy;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class TenantRules
{
    public static function exists(string $table): Exists
    {
        $rule = Rule::exists($table, 'id');
        return config('tenancy.enabled') ? $rule->where('tenant_id', app(TenantContext::class)->requireId()) : $rule;
    }
}
