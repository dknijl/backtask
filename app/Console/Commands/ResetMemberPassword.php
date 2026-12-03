<?php

namespace App\Console\Commands;

use App\Auth\DjangoPassword;
use App\Auth\PasswordStrength;
use App\Auth\PlaneUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ResetMemberPassword extends Command
{
    protected $signature = 'plane:reset-password {email}';
    protected $description = 'Set a member password locally and revoke their existing browser sessions';

    public function handle(): int
    {
        if (config('plane.runtime') !== 'native') {
            $this->error('Run this command in the native application.');
            return self::FAILURE;
        }
        $user = PlaneUser::where('email', mb_strtolower(trim($this->argument('email'))))->where('is_bot', false)->first();
        if (!$user) {
            $this->error('Member account not found.');
            return self::FAILURE;
        }
        $password = $this->secret('New password', fallback: false);
        $confirmation = $this->secret('Confirm new password', fallback: false);
        if (!is_string($password) || $password !== $confirmation || trim($password) === '' || !PasswordStrength::accepts($password)) {
            $this->error('Enter a strong password and repeat it exactly.');
            return self::FAILURE;
        }

        // Compare the originally selected account too. A concurrent credential or address change wins.
        $changed = DB::transaction(function () use ($user, $password): bool {
            $current = PlaneUser::whereKey($user->id)->lockForUpdate()->first();
            if (!$current || $current->is_bot || $current->email !== $user->email
                || !hash_equals($user->getAuthPassword(), $current->getAuthPassword())) {
                return false;
            }
            $current->forceFill(['password' => DjangoPassword::encode($password), 'is_password_autoset' => false])->save();
            return true;
        });
        if (!$changed) {
            $this->error('The account changed during the reset. Check the address and retry.');
            return self::FAILURE;
        }
        $this->info('User password updated successfully.');
        return self::SUCCESS;
    }
}
