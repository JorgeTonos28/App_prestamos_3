<?php
namespace App\Tenancy;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class TenantFiles
{
    public static function store(UploadedFile $file): string
    {
        if (!config('tenancy.enabled')) return Storage::url($file->store('settings', 'public'));
        $id = app(TenantContext::class)->requireId();
        $path = $file->store("tenants/{$id}/settings", 'local');
        return route('tenant.assets.show', ['name' => basename($path)], false);
    }
}
