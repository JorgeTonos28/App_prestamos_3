<?php
namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class StageTenantAssets extends Command
{
    protected $signature = 'tenants:stage-assets {--tenant= : Verified legacy tenant public ID} {--apply : Copy verified assets and update their settings}';
    protected $description = 'Stage legacy branding assets in private tenant storage';

    public function handle(): int
    {
        $tenant = Tenant::where('public_id', $this->option('tenant'))->first();
        if (!$tenant) { $this->error('Verified tenant required.'); return self::FAILURE; }
        $rows = DB::table('settings')->where('tenant_id', $tenant->id)
            ->whereIn('key', ['logo_path','dark_logo_path','favicon_path'])->get();
        $changes = [];
        foreach ($rows as $row) {
            if (!$row->value || str_starts_with($row->value, '/cartera/archivos/')) continue;
            if (!preg_match('~^/storage/(settings/[a-zA-Z0-9._-]+)$~D', $row->value, $match)) {
                $this->error('Unrecognized asset path; review manually.'); return self::FAILURE;
            }
            $source = $match[1];
            $public = Storage::disk('public');
            $private = Storage::disk('local');
            if (!$public->exists($source) || $public->size($source) > 10485760) {
                $this->error('Missing or oversized asset; review manually.'); return self::FAILURE;
            }
            $name = basename($source);
            if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp', 'gif', 'ico'], true)) {
                $this->error('Active or unsupported asset format; review manually.');
                return self::FAILURE;
            }
            $target = 'tenants/'.$tenant->id.'/settings/'.$name;
            $bytes = $public->get($source);
            if ($private->exists($target) && hash('sha256', $private->get($target)) !== hash('sha256', $bytes)) {
                $this->error('Conflicting private asset; review manually.'); return self::FAILURE;
            }
            $changes[] = [$row->id, $target, $name, $bytes];
        }
        $this->info(count($changes).' assets eligible.');
        if (!$this->option('apply')) return self::SUCCESS;
        foreach ($changes as [, $target, , $bytes]) {
            $disk = Storage::disk('local');
            if (!$disk->exists($target) && !$disk->put($target, $bytes)) return self::FAILURE;
            if (hash('sha256', $disk->get($target)) !== hash('sha256', $bytes)) return self::FAILURE;
        }
        DB::transaction(function () use ($changes, $tenant) {
            foreach ($changes as [$id, , $name]) {
                DB::table('settings')->where('id', $id)->where('tenant_id', $tenant->id)
                    ->update(['value' => route('tenant.assets.show', ['name' => $name], false)]);
            }
        });
        return self::SUCCESS;
    }
}
