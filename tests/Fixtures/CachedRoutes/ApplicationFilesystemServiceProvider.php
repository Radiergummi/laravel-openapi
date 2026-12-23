<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\CachedRoutes;

use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Support\Facades\Route;
use Override;

/**
 * An application's own subclass of the framework provider, declaring a route closure of its own.
 */
final class ApplicationFilesystemServiceProvider extends FilesystemServiceProvider
{
    #[Override]
    public function boot(): void
    {
        parent::boot();

        Route::get('/downloads', static fn(): array => []);
    }
}
