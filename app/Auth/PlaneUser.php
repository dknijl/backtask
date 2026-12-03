<?php

namespace App\Auth;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;

final class PlaneUser extends Authenticatable
{
    protected $table = 'users';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $rememberTokenName = null;
    protected $hidden = ['password', 'token'];
    protected $casts = ['is_active' => 'boolean', 'is_bot' => 'boolean', 'is_password_autoset' => 'boolean'];

    public function bridgeCredentialTag(): string
    {
        return hash_hmac('sha256', $this->email."\0".$this->getAuthPassword(), config('plane.bridge_token'));
    }

    public static function currentInstance(): ?string
    {
        return DB::table('instances')->whereNull('deleted_at')->latest('created_at')->value('id');
    }

    public function mayAdminister(?string $instance): bool
    {
        return $instance !== null && $this->is_active && !$this->is_bot
            && DB::table('instance_admins')->where('instance_id', $instance)
                ->where('user_id', $this->getKey())->whereNull('deleted_at')->where('role', '>=', 15)->exists();
    }
}
