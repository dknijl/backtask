<?php

use App\Auth\PlaneUser;

return [
    'defaults' => ['guard' => 'admin', 'passwords' => 'users'],
    'guards' => ['admin' => ['driver' => 'session', 'provider' => 'plane']],
    'providers' => ['plane' => ['driver' => 'eloquent', 'model' => PlaneUser::class]],
];
