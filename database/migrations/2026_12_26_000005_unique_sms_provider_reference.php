<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const INDEX = 'sms_provider_reference_unique';

    public function up(): void
    {
        // MariaDB DDL commits implicitly. Validate first and make this single step retryable.
        if (Schema::hasIndex('sms_notifications', self::INDEX, 'unique')) return;
        $duplicate = DB::table('sms_notifications')->whereNotNull('provider_subid')
            ->groupBy('provider', 'provider_subid')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicate) {
            throw new RuntimeException('Duplicate SMS provider references require manual reconciliation.');
        }
        Schema::table('sms_notifications', fn (Blueprint $table) =>
            $table->unique(['provider', 'provider_subid'], self::INDEX));
    }

    public function down(): void
    {
        if (Schema::hasIndex('sms_notifications', self::INDEX, 'unique')) {
            Schema::table('sms_notifications', fn (Blueprint $table) => $table->dropUnique(self::INDEX));
        }
    }
};
