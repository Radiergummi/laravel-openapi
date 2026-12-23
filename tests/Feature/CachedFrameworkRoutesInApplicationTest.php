<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Http\HealthCheck;
use Symfony\Component\Process\Process;

use function dirname;
use function json_decode;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

uses()->group('routing', 'openapi');

/*
 * Testbench does not boot through `bootstrap/app.php`. This runs a real application in its own
 * process instead: `withRouting()` registers the routes, `artisan route:cache` writes the cache,
 * and a second process boots from that cache and generates the document.
 */

beforeEach(function (): void {
    $this->files = new Filesystem();
    $this->applicationPath = tempnam(sys_get_temp_dir(), 'openapi-application');
    unlink($this->applicationPath);

    $this->files->copyDirectory(
        dirname(__DIR__) . '/Fixtures/CachedRoutes/application',
        $this->applicationPath,
    );

    foreach (['bootstrap/cache', 'storage/framework/views', 'storage/logs'] as $directory) {
        $this->files->ensureDirectoryExists("{$this->applicationPath}/{$directory}");
    }

    $this->artisan = function (string ...$arguments): string {
        $process = new Process(
            [PHP_BINARY, 'artisan', ...$arguments],
            $this->applicationPath,
            ['OPENAPI_TEST_AUTOLOADER' => dirname(__DIR__, 2) . '/vendor/autoload.php'],
        );

        $process->mustRun();

        return $process->getOutput();
    };

    $this->generatedPaths = function (): array {
        $output = "{$this->applicationPath}/openapi.json";

        ($this->artisan)('openapi:generate', "--output={$output}", '--format=json');

        return json_decode($this->files->get($output), true, flags: JSON_THROW_ON_ERROR)['paths'];
    };
});

afterEach(function (): void {
    $this->files->deleteDirectory($this->applicationPath);
});

it('leaves the framework routes it can identify out of a real application\'s document', function (): void {
    $uncached = ($this->generatedPaths)();

    ($this->artisan)('route:cache');

    $cached = ($this->generatedPaths)();

    expect($this->files->glob("{$this->applicationPath}/bootstrap/cache/routes*.php"))
        ->not->toBeEmpty()
        ->and($uncached)
        ->toHaveKeys(['/application-closure', '/channel-closure'])
        ->not->toHaveKey('/status/up')
        ->not->toHaveKey('/storage/{path}')
        ->and($cached)
        ->toHaveKeys(['/application-closure', '/channel-closure'])
        ->not->toHaveKey('/storage/{path}')
        // The health closure of this framework version cannot be told from the channels file
        // closure once cached, so it is the one route the cache adds to the document.
        ->and(array_keys(array_diff_key($cached, $uncached)))
        ->toBe(class_exists(HealthCheck::class) ? [] : ['/status/up']);
});
