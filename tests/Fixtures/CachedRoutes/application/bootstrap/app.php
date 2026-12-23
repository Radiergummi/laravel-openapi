<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        channels: __DIR__ . '/../routes/channels.php',
        health: '/status/up',
    )
    ->withMiddleware(static fn() => null)
    ->withExceptions(static fn() => null)
    ->create();
