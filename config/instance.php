<?php

return [
    'session_epoch' => env('PLANE_USER_SESSION_EPOCH', ''),
    'oauth_origin' => env('WEB_URL') ?: (env('APP_BASE_URL') ?: env('APP_URL', 'http://127.0.0.1:8000')),
    'flags' => [
        'ENABLE_SIGNUP' => env('ENABLE_SIGNUP', '0'),
        'DISABLE_WORKSPACE_CREATION' => env('DISABLE_WORKSPACE_CREATION', '0'),
        'IS_GOOGLE_ENABLED' => env('IS_GOOGLE_ENABLED', '0'),
        'IS_GITHUB_ENABLED' => env('IS_GITHUB_ENABLED', '0'),
        'IS_GITLAB_ENABLED' => env('IS_GITLAB_ENABLED', '0'),
        'IS_GITEA_ENABLED' => env('IS_GITEA_ENABLED', '0'),
        'GITHUB_APP_NAME' => env('GITHUB_APP_NAME', ''),
        'ENABLE_MAGIC_LINK_LOGIN' => env('ENABLE_MAGIC_LINK_LOGIN', '1'),
        'ENABLE_EMAIL_PASSWORD' => env('ENABLE_EMAIL_PASSWORD', '1'),
        'SLACK_CLIENT_ID' => env('SLACK_CLIENT_ID'),
        'UNSPLASH_ACCESS_KEY' => env('UNSPLASH_ACCESS_KEY'),
        'LLM_API_KEY' => env('LLM_API_KEY'),
        'EMAIL_HOST' => env('EMAIL_HOST', ''),
    ],
    'file_size_limit' => (float) env('FILE_SIZE_LIMIT', 5242880),
    'changelog_url' => env('INSTANCE_CHANGELOG_URL', ''),
];
