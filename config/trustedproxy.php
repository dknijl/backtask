<?php

return ['proxies' => array_filter(array_map('trim', explode(',', (env('PLANE_RUNTIME') === 'pilot' ? env('TRUSTED_PROXIES', '') : env('LARAVEL_TRUSTED_PROXIES', '')))))];
