<?php

namespace App\Console\Commands;

use App\Auth\DjangoPassword;
use App\Auth\PlaneUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CredentialInventory extends Command
{
    protected $signature = 'plane:auth-preflight {--admin-only : Inspect only current eligible instance administrators}';
    protected $description = 'Count compatible and unsupported credential formats before changing auth drivers';

    public function handle(): int
    {
        $tables = $this->option('admin-only') ? ['users', 'instances', 'instance_admins'] : ['users'];
        foreach ($tables as $table) {
            if (!Schema::hasTable($table)) {
                $this->error('Run the Plane API database migrations before checking credentials.');
                return self::FAILURE;
            }
        }
        $users = DB::table('users')->where('is_bot', false);
        if ($this->option('admin-only')) {
            $users->where('is_active', true)->whereIn('id', DB::table('instance_admins')->select('user_id')
                ->where('instance_id', PlaneUser::currentInstance())->whereNull('deleted_at')->where('role', '>=', 15));
        }
        $counts = [];
        $unsupported = false;
        foreach ($users->select(['id', 'password'])->lazyById(500) as $user) {
            [$label, $ok] = DjangoPassword::inventory($user->password);
            $counts[$label] = ($counts[$label] ?? 0) + 1;
            $unsupported = $unsupported || !$ok;
        }
        if ($counts === []) {
            $this->info('No eligible accounts to inspect.');
            return self::SUCCESS;
        }
        ksort($counts);
        $this->table(['Credential format', 'Accounts'], collect($counts)->map(fn ($n, $label) => [$label, $n])->values());
        if ($unsupported) {
            $this->error('Keep the previous driver until unsupported accounts have a rehearsed recovery path.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
