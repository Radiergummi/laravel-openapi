<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature\Lint;

use Illuminate\Support\Facades\Route;
use LogicException;
use Radiergummi\OpenApi\Attributes\IgnoreLint;
use Radiergummi\OpenApi\Lint\Finding;
use Radiergummi\OpenApi\Lint\LintOptions;
use Radiergummi\OpenApi\Lint\LintRunner;
use Spatie\LaravelData\Data;

uses()->group('openapi', 'lint');

#[IgnoreLint('schema.description-missing', reason: 'self-explanatory payload')]
final class SuppressedComponentData extends Data
{
    public function __construct(
        public string $name,
    ) {}
}

final class UnsuppressedComponentData extends Data
{
    public function __construct(
        public string $name,
    ) {}
}

final class ComponentSchemaSuppressionController
{
    public function suppressed(): SuppressedComponentData
    {
        throw new LogicException('Signature-only fixture; never invoked.');
    }

    public function unsuppressed(): UnsuppressedComponentData
    {
        throw new LogicException('Signature-only fixture; never invoked.');
    }
}

/**
 * Source classes of the `schema.description-missing` findings of a lint run.
 *
 * @return list<null|string>
 */
function describedSchemaSourceClasses(bool $applySuppressions, ?string $uriGlob = null): array
{
    app()->forgetScopedInstances();

    $result = app(LintRunner::class)->run(new LintOptions(
        level: 4,
        only: ['schema.description-missing'],
        uriGlob: $uriGlob,
        applySuppressions: $applySuppressions,
    ));

    return array_map(
        static fn(Finding $finding): ?string => $finding->context[Finding::CONTEXT_SOURCE_CLASS] ?? null,
        $result->findings,
    );
}

beforeEach(function (): void {
    Route::get('component-suppression/suppressed', [ComponentSchemaSuppressionController::class, 'suppressed']);
    Route::get('component-suppression/unsuppressed', [ComponentSchemaSuppressionController::class, 'unsuppressed']);
});

it('suppresses a component schema finding with a class-level IgnoreLint on the payload class', function (): void {
    expect(describedSchemaSourceClasses(applySuppressions: false))
        ->toContain(SuppressedComponentData::class)
        ->toContain(UnsuppressedComponentData::class)
        ->and(describedSchemaSourceClasses(applySuppressions: true))
        ->not->toContain(SuppressedComponentData::class)
        ->toContain(UnsuppressedComponentData::class);
});

it('keeps a component schema finding out of a run scoped to routes that never reach the schema', function (): void {
    expect(describedSchemaSourceClasses(applySuppressions: false, uriGlob: 'component-suppression/unsuppressed'))
        ->toBe([UnsuppressedComponentData::class]);
});
