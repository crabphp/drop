<?php

declare(strict_types=1);

return [
    'address' => env('SERVER_ADDRESS', 'tcp://127.0.0.1:8080'),
    'workers' => (int) env('SERVER_WORKERS', 1),
    // Room for the ETags of 1000 parts, which complete an upload.
    'max_body' => 64 * 1024,
    'watch' => ['app', 'config', 'routes', 'resources', 'public', 'app.php'],
];
