<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Radiergummi\OpenApi\Plugins\Core\Support\SoleThrowReader;
use Radiergummi\OpenApi\Support\MethodBody\MethodBodyScanner;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\FixedStatusFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\GoneFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\ShortNameFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\TeapotFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrowFixtureController;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses()->group('openapi');

/**
 * @param list<string> $declaredThrows
 *
 * @return array{class: ?string, notes: list<string>}
 */
function readSoleThrow(string $action, array $declaredThrows = []): array
{
    $logger = recordingLogger();
    $reader = new SoleThrowReader(new MethodBodyScanner(), $logger);
    $class = $reader->thrownClass(
        new ReflectionMethod(NeverThrowFixtureController::class, $action),
        $declaredThrows,
    );

    return ['class' => $class, 'notes' => array_column($logger->records, 'message')];
}

it('reads the class a never action throws as its whole body', function (string $action, string $class): void {
    expect(readSoleThrow($action))->toBe(['class' => $class, 'notes' => []]);
})->with([
    ['mapped', NotFoundHttpException::class],
    ['parenthesised', ConflictHttpException::class],
    ['attributed', GoneFixtureException::class],
    ['fixedStatus', FixedStatusFixtureException::class],
    ['aliased', NotFoundHttpException::class],
    ['namespaceRelative', GoneFixtureException::class],
    ['trailingComment', NotFoundHttpException::class],
    ['trailingCommentLine', NotFoundHttpException::class],
    ['leadingComment', NotFoundHttpException::class],
    ['validationWithValidator', ValidationException::class],
    ['fromTrait', ConflictHttpException::class],
    // Whether a class has a mapping is not the reader's question.
    ['unmappedSubclass', TeapotFixtureException::class],
    ['shortNameConfigured', ShortNameFixtureException::class],
]);

it('refuses a lone throw with one note naming the action and the reason', function (
    string $action,
    string $reason,
): void {
    $result = readSoleThrow($action);

    expect($result['class'])->toBeNull()
        ->and($result['notes'])->toHaveCount(1)
        ->and($result['notes'][0])
        ->toStartWith(NeverThrowFixtureController::class . "::{$action}() never returns and only throws, but")
        ->toContain($reason);
})->with([
    ['variable', 'not `new` of a named class'],
    ['factory', 'not `new` of a named class'],
    ['staticFactory', 'not `new` of a named class'],
    ['fluent', 'not `new` of a named class'],
    ['coalesce', 'not `new` of a named class'],
    ['ternary', 'not `new` of a named class'],
    ['dynamicClass', 'not `new` of a named class'],
    ['anonymous', 'not `new` of a named class'],
    ['newSelf', 'not `new` of a named class'],
    ['newStatic', 'not `new` of a named class'],
    ['newParent', 'not `new` of a named class'],
    ['notThrowable', 'JsonResponse is not an exception class'],
    ['bareHttpException', 'HttpException takes its status as a constructor argument'],
    ['statusArgument', 'StatusArgumentFixtureException takes its status as a constructor argument'],
    ['validationWithResponse', 'ValidationException can be given a response of its own'],
    ['validationSubclassWithResponse', 'ValidationFixtureException can be given a response of its own'],
    ['validationNamedArgument', 'ValidationException can be given a response of its own'],
    ['validationUnpacked', 'ValidationException can be given a response of its own'],
]);

it('reads nothing and logs nothing where the body is not a lone throw', function (string $action): void {
    expect(readSoleThrow($action))->toBe(['class' => null, 'notes' => []]);
})->with([
    'thenStatement',
    'precededByCall',
    'commentThrowStatement',
    'throwCommentStatement',
    'throwEmptyStatementStatement',
    'throwManyEmptyStatementsStatement',
    'emptyStatementThrowStatement',
    'statementCommentThrow',
    'conditional',
    'insideTry',
    'block',
    'declareThenThrow',
    'abortOnly',
    'notNever',
    'docblockNever',
]);

it('stays silent about a class the action declares, mappable by class or not', function (
    string $action,
    string $declared,
): void {
    expect(readSoleThrow($action, [$declared]))->toBe(['class' => null, 'notes' => []]);
})->with([
    'declared as written' => ['mapped', NotFoundHttpException::class],
    'declared with a leading backslash' => ['mapped', '\\' . NotFoundHttpException::class],
    'a refused class, declared' => ['bareHttpException', 'Symfony\Component\HttpKernel\Exception\HttpException'],
]);

it('still reads a class when the action declares another one', function (): void {
    expect(readSoleThrow('mapped', [ConflictHttpException::class])['class'])
        ->toBe(NotFoundHttpException::class);
});

it('notes an unmapped class in the same words as a refusal', function (): void {
    $logger = recordingLogger();
    $method = new ReflectionMethod(NeverThrowFixtureController::class, 'unmappedSubclass');

    new SoleThrowReader(new MethodBodyScanner(), $logger)->noteUnmapped($method, TeapotFixtureException::class);

    expect(array_column($logger->records, 'message'))->toBe([
        NeverThrowFixtureController::class . '::unmappedSubclass() never returns and only throws, but its '
        . 'error response was not derived from the throw: ' . TeapotFixtureException::class . ' has no '
        . "#[ExceptionResponse] and no config('openapi.exception_responses') entry under its full class "
        . 'name. Declare the exception with @throws and map it with #[ExceptionResponse] or '
        . "config('openapi.exception_responses'), or document the response with #[Response].",
    ])->and($logger->records[0]['level'])->toBe('notice');
});
