<?php

namespace App\Console\Commands;

use App\Auth\CreateAccount;
use App\Auth\DjangoPassword;
use App\Auth\PasswordStrength;
use App\Auth\PlaneUser;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class CreateLegacySuperuser extends Command
{
    protected $signature = 'plane:create-superuser {email} {username}';
    protected $description = 'Create a staff/superuser account compatible with the retained Django administration tools';

    public function handle(): int
    {
        $email = mb_strtolower(trim($this->argument('email')));
        $name = trim($this->argument('username'));
        if (config('plane.runtime') !== 'native' || !filter_var($email,FILTER_VALIDATE_EMAIL) || mb_strlen($email)>255 || $name === '' || mb_strlen($name)>128) {
            $this->error('Supply a valid email and a username of up to 128 characters.');
            return self::FAILURE;
        }
        if (PlaneUser::where('email',$email)->orWhere('username',$name)->exists()) {
            $this->error('The email or username is already in use.');
            return self::FAILURE;
        }
        $password = $this->secret('New password', fallback:false);
        $confirmation = $this->secret('Confirm new password', fallback:false);
        if (!is_string($password) || $password !== $confirmation || !PasswordStrength::accepts($password)) {
            $this->error('Enter a strong password and repeat it exactly.');
            return self::FAILURE;
        }
        try {
            $verifier = DjangoPassword::encode($password);
            DB::transaction(function () use ($email,$name,$verifier) {
                $user = CreateAccount::withPassword($email,$verifier,'','','');
                $user->forceFill(['username'=>$name,'is_staff'=>true,'is_superuser'=>true])->save();
            });
        } catch (UniqueConstraintViolationException) {
            $this->error('The email or username is already in use.');
            return self::FAILURE;
        }
        $this->info('Created the Django-compatible staff account.');
        return self::SUCCESS;
    }
}
