<?php

$disk = env('PLANE_ASSET_DISK', 'local');
if (!in_array($disk, ['s3', 'local'], true)) {
    throw new InvalidArgumentException('PLANE_ASSET_DISK must be local or s3.');
}

// Keep restored object keys and the historical S3 configuration. Local assets live outside public/.
return [
    'disks' => [
        'assets' => $disk === 's3' ? [
            'driver' => 's3', 'key' => env('AWS_ACCESS_KEY_ID'), 'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'token' => env('AWS_SESSION_TOKEN'), 'region' => env('AWS_REGION') ?: 'us-east-1',
            'bucket' => env('AWS_S3_BUCKET_NAME'), 'endpoint' => env('AWS_S3_ENDPOINT_URL') ?: null,
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', (bool) env('AWS_S3_ENDPOINT_URL')),
            'throw' => true,
        ] : [
            'driver' => 'local',
            'root' => rtrim(env('PLANE_STORAGE_PATH', storage_path('framework/plane')), '/').'/assets',
            'visibility' => 'private',
            'directory_visibility' => 'private',
            'throw' => true,
        ],
    ],
];
