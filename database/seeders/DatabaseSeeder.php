<?php

namespace Database\Seeders;

use App\Instance\Settings;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(static function (): void {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('LOCK TABLE instances IN SHARE ROW EXCLUSIVE MODE');
            }
            $now = now();
            $existing = DB::table('instance_configurations')->pluck('key')->flip();
            foreach (config('instance_defaults') as $key => $setting) {
                if ($existing->has($key)) {
                    continue;
                }
                $value = $setting['value'];
                DB::table('instance_configurations')->insert([
                    'id' => (string) Str::uuid(), 'created_at' => $now, 'updated_at' => $now,
                    'key' => $key, 'category' => $setting['category'], 'is_encrypted' => $setting['encrypted'],
                    'value' => $setting['encrypted'] && $value !== null && $value !== '' ? Settings::encrypt((string) $value) : $value,
                ]);
            }
            if (DB::table('instances')->exists()) {
                return;
            }
            DB::table('instances')->insert([
                'id' => (string) Str::uuid(), 'instance_id' => bin2hex(random_bytes(12)),
                'instance_name' => 'Backtask Community Edition', 'edition' => 'PLANE_COMMUNITY',
                'current_version' => config('plane.version'), 'latest_version' => config('plane.version'),
                'created_at' => $now, 'updated_at' => $now, 'last_checked_at' => $now,
                'domain' => '', 'is_telemetry_enabled' => false, 'is_support_required' => true,
                'is_setup_done' => false, 'is_signup_screen_visited' => false, 'is_verified' => false,
                'is_test' => false, 'is_current_version_deprecated' => false,
            ]);
        });
    }
}
