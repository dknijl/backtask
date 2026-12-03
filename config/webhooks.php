<?php

return [
    'allowed_hosts' => array_filter(array_map('trim', explode(',', strtolower(env('WEBHOOK_ALLOWED_HOSTS', ''))))),
    'allowed_ips' => array_filter(array_map('trim', explode(',', env('WEBHOOK_ALLOWED_IPS', '')))),
];
