<?php

declare(strict_types=1);

// This entry point is only for the explicitly enabled in-memory example.
if (getenv('EXECKERNEL_DEMO_BOOTSTRAP') !== '1') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo "Not Found\n";
    return;
}

$app = require __DIR__ . '/../src/Http/app_demo.php';

$app->run();
