<?php

return ['proxies' => array_filter(array_map('trim', explode(',', env('LARAVEL_TRUSTED_PROXIES', ''))))];
