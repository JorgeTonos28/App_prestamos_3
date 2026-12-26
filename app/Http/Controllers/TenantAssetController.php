<?php
namespace App\Http\Controllers;

use App\Models\Setting;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Storage;

class TenantAssetController extends Controller
{
    public function show(string $name)
    {
        abort_unless(preg_match('/^[a-zA-Z0-9._-]+$/D', $name) && $name !== '.' && $name !== '..', 404);
        // Never serve active formats such as SVG from the application origin.
        abort_unless(in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp', 'gif', 'ico'], true), 404);
        $id = app(TenantContext::class)->requireId();
        $url = route('tenant.assets.show', ['name' => $name], false);
        abort_unless(Setting::whereIn('key', ['logo_path','dark_logo_path','favicon_path'])->where('value', $url)->exists(), 404);
        $path = "tenants/{$id}/settings/{$name}";
        abort_unless(Storage::disk('local')->exists($path), 404);
        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
