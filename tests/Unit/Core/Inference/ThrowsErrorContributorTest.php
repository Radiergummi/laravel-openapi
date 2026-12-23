<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Radiergummi\OpenApi\Contracts\Registry\ErrorResponseContributor;
use Radiergummi\OpenApi\Errors\ErrorDescriptor;
use Radiergummi\OpenApi\Lint\ArrayFindingsCollector;
use Radiergummi\OpenApi\Plugins\Core\ErrorContributors\ThrowsErrorContributor;
use Radiergummi\OpenApi\Plugins\Core\Support\SoleThrowReader;
use Radiergummi\OpenApi\Routing\ActionDescriptor;
use Radiergummi\OpenApi\Support\MethodBody\MethodBodyScanner;
use Radiergummi\OpenApi\Support\Routing\ThrowsExtractor;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\GoneFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrowFixtureController;
use Radiergummi\OpenApi\Tests\Fixtures\TeapotException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses()->group('openapi');

function throwsDescriptor(array $throws): ActionDescriptor
{
    return new ActionDescriptor(
        route: new Route(['GET'], '/test', static fn() => null),
        controller: null,
        method: null,
        summary: null,
        description: null,
        throws: $throws,
    );
}

// region Empty throws list

it('returns an empty list when throws is empty', function (): void {
    $contributor = new ThrowsErrorContributor(
        findings: new ArrayFindingsCollector(),
        throwsExtractor: ThrowsExtractor::create(),
        soleThrowReader: new SoleThrowReader(new MethodBodyScanner()),
    );

    $result = $contributor->contribute(throwsDescriptor([]));

    expect($result)->toBe([]);
});

it('emits no findings when throws is empty', function (): void {
    $collector = new ArrayFindingsCollector();
    $contributor = new ThrowsErrorContributor(
        findings: $collector,
        throwsExtractor: ThrowsExtractor::create(),
        soleThrowReader: new SoleThrowReader(new MethodBodyScanner()),
    );

    $contributor->contribute(throwsDescriptor([]));

    expect($collector->all())->toBe([]);
});

// endregion

// region Mapped via config

it('returns an ErrorDescriptor for an exception mapped in config', function (): void {
    $contributor = new ThrowsErrorContributor(
        findings: new ArrayFindingsCollector(),
        throwsExtractor: ThrowsExtractor::create(),
        soleThrowReader: new SoleThrowReader(new MethodBodyScanner()),
        exceptionMap: [
            RuntimeException::class => ['status' => 500, 'description' => 'Server error'],
        ],
    );

    $result = $contributor->contribute(throwsDescriptor([RuntimeException::class]));

    expect($result)->toHaveCount(1);
    expect($result[0]->status)->toBe(500);
    expect($result[0]->description)->toBe('Server error');
});

// endregion

// region Attribute wins over config

it('uses the #[ExceptionResponse] attribute even when config also maps the exception', function (): void {
    $contributor = new ThrowsErrorContributor(
        findings: new ArrayFindingsCollector(),
        throwsExtractor: ThrowsExtractor::create(),
        soleThrowReader: new SoleThrowReader(new MethodBodyScanner()),
        exceptionMap: [
            TeapotException::class => ['status' => 500, 'description' => 'Config description'],
        ],
    );

    $result = $contributor->contribute(throwsDescriptor([TeapotException::class]));

    expect($result)->toHaveCount(1);
    expect($result[0]->status)->toBe(418);
    expect($result[0]->description)->toBe("I'm a teapot");
});

// endregion

// region Unmapped exception

it('returns an empty list and emits a throws.unmapped finding for an unmapped exception', function (): void {
    $collector = new ArrayFindingsCollector();
    $contributor = new ThrowsErrorContributor(
        findings: $collector,
        throwsExtractor: ThrowsExtractor::create(),
        soleThrowReader: new SoleThrowReader(new MethodBodyScanner()),
        exceptionMap: [],
    );

    $result = $contributor->contribute(throwsDescriptor([RuntimeException::class]));

    expect($result)->toBe([]);
    expect($collector->all())->toHaveCount(1);
    expect($collector->all()[0]->ruleId)->toBe('throws.unmapped');
    expect($collector->all()[0]->message)->toContain(RuntimeException::class);
});

// endregion

// region exceptionClass populated for Throwable subclasses

it('populates exceptionClass when @throws is a real Throwable subclass', function (): void {
    $contributor = new ThrowsErrorContributor(
        findings: new ArrayFindingsCollector(),
        throwsExtractor: ThrowsExtractor::create(),
        soleThrowReader: new SoleThrowReader(new MethodBodyScanner()),
        exceptionMap: [
            RuntimeException::class => ['status' => 500, 'description' => 'Server error'],
        ],
    );

    $result = $contributor->contribute(throwsDescriptor([RuntimeException::class]));

    expect($result)->toHaveCount(1);
    expect($result[0]->exceptionClass)->toBe(RuntimeException::class);
});

it('populates exceptionClass when @throws references a Throwable interface', function (): void {
    $contributor = new ThrowsErrorContributor(
        findings: new ArrayFindingsCollector(),
        throwsExtractor: ThrowsExtractor::create(),
        soleThrowReader: new SoleThrowReader(new MethodBodyScanner()),
        exceptionMap: [
            'Throwable' => ['status' => 500, 'description' => 'Server error'],
        ],
    );

    $result = $contributor->contribute(throwsDescriptor([Throwable::class]));

    expect($result)->toHaveCount(1);
    expect($result[0]->exceptionClass)->toBe(Throwable::class);
});

// endregion

// region Non-loadable class string

it('resolves the descriptor but sets exceptionClass to null for a non-loadable class mapped by exact string', function (): void {
    $contributor = new ThrowsErrorContributor(
        findings: new ArrayFindingsCollector(),
        throwsExtractor: ThrowsExtractor::create(),
        soleThrowReader: new SoleThrowReader(new MethodBodyScanner()),
        exceptionMap: [
            'App\\Exceptions\\SomeUnloadableName' => ['status' => 503, 'description' => 'Unavailable'],
        ],
    );

    $result = $contributor->contribute(throwsDescriptor(['App\\Exceptions\\SomeUnloadableName']));

    expect($result)->toHaveCount(1);
    expect($result[0]->status)->toBe(503);
    expect($result[0]->description)->toBe('Unavailable');
    expect($result[0]->exceptionClass)->toBeNull();
});

// endregion

// region Implicit throw of a never action

/**
 * @param list<string> $throws
 */
function neverThrowDescriptor(string $action, array $throws = []): ActionDescriptor
{
    $method = new ReflectionMethod(NeverThrowFixtureController::class, $action);

    return new ActionDescriptor(
        route: new Route(['GET'], '/test', [NeverThrowFixtureController::class, $action]),
        controller: $method->getDeclaringClass(),
        method: $method,
        summary: null,
        description: null,
        throws: $throws,
    );
}

function fixedStatusContributor(int $status): ErrorResponseContributor
{
    return new readonly class ($status) implements ErrorResponseContributor {
        public function __construct(private int $status) {}

        public function contribute(ActionDescriptor $descriptor): array
        {
            return [new ErrorDescriptor($this->status, null, 'From elsewhere', $descriptor)];
        }
    };
}

it('keeps the description of an undeclared throw off the shared response', function (): void {
    $contributor = new ThrowsErrorContributor(
        findings: new ArrayFindingsCollector(),
        throwsExtractor: ThrowsExtractor::create(),
        soleThrowReader: new SoleThrowReader(new MethodBodyScanner()),
        otherContributors: static fn(): array => [fixedStatusContributor(404)],
    );

    $result = $contributor->contribute(neverThrowDescriptor('attributed'));

    expect($result)->toHaveCount(1)
        ->and($result[0]->status)->toBe(410)
        ->and($result[0]->shareableDescription)->toBeFalse();
});

it('adds no undeclared throw for a status another contributor supplies', function (): void {
    $contributor = new ThrowsErrorContributor(
        findings: new ArrayFindingsCollector(),
        throwsExtractor: ThrowsExtractor::create(),
        soleThrowReader: new SoleThrowReader(new MethodBodyScanner()),
        otherContributors: static fn(): array => [fixedStatusContributor(404), fixedStatusContributor(410)],
    );

    expect($contributor->contribute(neverThrowDescriptor('attributed')))->toBe([]);
});

it('adds no undeclared throw for a status a declared throw supplies', function (): void {
    $contributor = new ThrowsErrorContributor(
        findings: new ArrayFindingsCollector(),
        throwsExtractor: ThrowsExtractor::create(),
        soleThrowReader: new SoleThrowReader(new MethodBodyScanner()),
        exceptionMap: [NotFoundHttpException::class => ['status' => 404, 'description' => 'Not found']],
    );

    $result = $contributor->contribute(
        neverThrowDescriptor('declaredSameStatus', [NotFoundHttpException::class]),
    );

    expect($result)->toHaveCount(1)
        ->and($result[0]->exceptionClass)->toBe(NotFoundHttpException::class)
        ->and($result[0]->shareableDescription)->toBeTrue();
});

it('describes the lone throw of a never action with the class it throws', function (): void {
    $descriptor = neverThrowDescriptor('attributed');
    $collector = new ArrayFindingsCollector();
    $contributor = new ThrowsErrorContributor(
        findings: $collector,
        throwsExtractor: ThrowsExtractor::create(),
        soleThrowReader: new SoleThrowReader(new MethodBodyScanner()),
    );

    $result = $contributor->contribute($descriptor);

    expect($result)->toHaveCount(1)
        ->and($result[0]->status)->toBe(410)
        ->and($result[0]->description)->toBe('The resource is gone for good.')
        ->and($result[0]->exceptionClass)->toBe(GoneFixtureException::class)
        ->and($result[0]->action)->toBe($descriptor)
        ->and($collector->all())->toBe([]);
});

// endregion
