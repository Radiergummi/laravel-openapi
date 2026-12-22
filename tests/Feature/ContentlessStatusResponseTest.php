<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use OpenApi\Annotations as OA;
use Radiergummi\OpenApi\Enums\MediaType;
use Radiergummi\OpenApi\Extensions\OpenApiExtensions;
use Radiergummi\OpenApi\Lint\Finding;
use Radiergummi\OpenApi\Lint\LintOptions;
use Radiergummi\OpenApi\Lint\LintRunner;
use Radiergummi\OpenApi\Tests\Fixtures\ContentlessStatusResponseController;

uses()->group('openapi');

afterEach(function (): void {
    OpenApiExtensions::flush();
});

/**
 * @return list<Finding>
 */
function contentlessStatusFindings(string $uriGlob): array
{
    app()->forgetScopedInstances();

    return app(LintRunner::class)->run(new LintOptions(
        only: ['response.contentless-status-has-body'],
        uriGlob: $uriGlob,
    ))->findings;
}

it('leaves an authored #[Response] body off a status that forbids content, and reports it', function (
    string $action,
    string $status,
): void {
    Route::get('/contentless-authored', [ContentlessStatusResponseController::class, $action]);

    $spec = generateSpec();
    $responses = $spec['paths']['/contentless-authored']['get']['responses'];

    expect($responses)->toHaveKey($status)
        ->and($responses[$status])->not->toHaveKey('content')
        // The description is still the author's: only the body is dropped.
        ->and($responses[$status]['description'])->toContain('authored')
        ->and($spec['components']['schemas'] ?? [])->not->toHaveKey('AddressFixtureData');

    $findings = contentlessStatusFindings('contentless-authored');

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->message)->toContain($status)
        ->and($findings[0]->message)->toContain('emitted without it');
})->with([
    '204 with a schema' => ['noContentWithSchema', '204'],
    '205 with a schema' => ['resetContentWithSchema', '205'],
    '304 with a schema' => ['notModifiedWithSchema', '304'],
    '204 with a ref' => ['noContentWithRef', '204'],
]);

it('leaves an authored #[Response] alone when nothing about it is illegal', function (
    string $action,
    string $status,
    bool $hasContent,
): void {
    Route::get('/contentless-untouched', [ContentlessStatusResponseController::class, $action]);

    $responses = generateSpec()['paths']['/contentless-untouched']['get']['responses'];

    expect(isset($responses[$status]['content']))->toBe($hasContent)
        ->and(contentlessStatusFindings('contentless-untouched'))->toBe([]);
})->with([
    'a body on a status that may carry one' => ['acceptedWithSchema', '202', true],
    'a contentless status with no body' => ['resetContentWithoutBody', '205', false],
]);

it('reports content that reaches a contentless status from outside the attribute', function (): void {
    Route::get('/contentless-transformed', [ContentlessStatusResponseController::class, 'resetContentWithoutBody']);

    OpenApiExtensions::transformOperation(static function (OA\Operation $operation): void {
        foreach ($operation->responses as $response) {
            if ($response->response === '205') {
                $response->content = [MediaType::Json->schema(new OA\Schema(['type' => 'object']))];
            }
        }
    });

    $findings = contentlessStatusFindings('contentless-transformed');

    // The generator cannot stop user code from writing the body, so the document is checked too.
    expect($findings)->toHaveCount(1)
        ->and($findings[0]->message)->toContain('Response 205 on GET')
        ->and($findings[0]->message)->toContain('contentless-transformed');
});
