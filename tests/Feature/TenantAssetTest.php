<?php
namespace Tests\Feature;

use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TenantAssetTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_assets_are_staged_privately_and_only_served_to_their_tenant(): void
    {
        config(['tenancy.enabled' => true]);
        Storage::fake('public');
        Storage::fake('local');
        Storage::disk('public')->put('settings/logo.png', 'synthetic-logo');
        $a = Tenant::create(['name' => 'A']);
        $b = Tenant::create(['name' => 'B']);
        $user = User::factory()->create();
        $a->memberships()->create(['user_id' => $user->id, 'role' => 'owner']);
        $ctx = app(TenantContext::class);
        $setting = $ctx->run($a->id, fn () => Setting::create(['key' => 'logo_path', 'value' => '/storage/settings/logo.png']));
        $args = ['--tenant' => $a->public_id];
        $this->assertSame(0, Artisan::call('tenants:stage-assets', $args));
        Storage::disk('local')->assertMissing('tenants/'.$a->id.'/settings/logo.png');
        $this->assertSame(0, Artisan::call('tenants:stage-assets', [...$args, '--apply' => true]));
        $this->assertSame(0, Artisan::call('tenants:stage-assets', [...$args, '--apply' => true]));
        $this->assertSame('/cartera/archivos/logo.png', $ctx->run($a->id, fn () => $setting->fresh()->value));
        $this->actingAs($user)->withSession(['tenant_id' => $a->id])
            ->get('/cartera/archivos/logo.png')->assertOk();
        $this->withSession(['tenant_id' => $b->id])->get('/cartera/archivos/logo.png')->assertRedirect(route('tenants.index'));
    }
}
