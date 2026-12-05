<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DB-backed typed settings (see App\Services\Settings\SettingsService). Replaces runtime edits of .env.
 *
 * Upgrade path: an install that already has enrolled devices starts in the time-boxed `compat` device-auth mode so
 * agents that have not registered a signing key keep working; a fresh install has no row and defaults to `required`.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('platform_settings')) {
            Schema::create('platform_settings', function (Blueprint $table) {
                $table->string('key', 120)->primary();
                $table->longText('value')->nullable();
                $table->boolean('is_secret')->default(false);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('devices') && DB::table('devices')->exists()) {
            $now = now();
            $rows = [
                'device_auth.mode' => 'compat',
                'device_auth.compat_until' => $now->copy()->addDays(60)->toIso8601String(),
            ];
            foreach ($rows as $key => $value) {
                if (! DB::table('platform_settings')->where('key', $key)->exists()) {
                    DB::table('platform_settings')->insert([
                        'key' => $key,
                        'value' => json_encode($value),
                        'is_secret' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_settings');
    }
};
