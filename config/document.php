<?php

$npmCodec = base_path('scripts/document-codec.mjs');
return [
    'codec' => env('PLANE_DOCUMENT_CODEC', is_executable($npmCodec) && is_file(base_path('node_modules/yjs/package.json'))
        ? $npmCodec : base_path('bin/plane-document-codec')),
    'socket_path' => '/'.trim(env('LIVE_BASE_PATH', 'live'), '/').'/collaboration',
];
