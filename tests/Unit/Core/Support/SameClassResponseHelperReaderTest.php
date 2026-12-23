<?php

declare(strict_types=1);

use Radiergummi\OpenApi\Plugins\Core\Support\InlineJsonCallReader;
use Radiergummi\OpenApi\Plugins\Core\Support\SameClassResponseHelperReader;
use Radiergummi\OpenApi\Support\MethodBody\MethodBodyScanner;
use Radiergummi\OpenApi\Tests\Fixtures\SameClassHelperController;

uses()->group('openapi');

function sameClassHelperReader(): SameClassResponseHelperReader
{
    $scanner = new MethodBodyScanner();

    return new SameClassResponseHelperReader($scanner, new InlineJsonCallReader());
}

it('reads a body-less helper on an ancestor for its default status', function (): void {
    // empty() is declared on the base controller, not the subclass under test.
    $result = sameClassHelperReader()->read(SameClassHelperController::class, 'empty', []);

    expect($result->status)->toBe(204)
        ->and($result->note)->toBeNull();
});

it('reads the per-construction body-less shapes', function (string $method): void {
    $result = sameClassHelperReader()->read(SameClassHelperController::class, $method, []);

    expect($result->status)->toBe(204)
        ->and($result->note)->toBeNull();
})->with([
    'make with empty content' => 'makeEmptyPositional',
    'new Response' => 'newResponseNoContent',
    'response()->noContent()' => 'noContentHelper',
    'new JsonResponse through a whitelisted header chain' => 'jsonResponseWithHeaders',
]);

it('reads a factory-accessor make() as its status', function (string $method): void {
    // The receiver is a same-class accessor (method or property) whose declared type reflects to a
    // Laravel ResponseFactory, so its ->make(status:) is the construction terminal.
    $result = sameClassHelperReader()->read(SameClassHelperController::class, $method, []);

    expect($result->status)->toBe(204)
        ->and($result->note)->toBeNull();
})->with([
    'accessor method receiver, header chain, param-default status' => 'emptyViaFactory',
    'typed property receiver, explicit named status' => 'emptyViaFactoryProperty',
]);

it('skips a factory-accessor make() that carries a body', function (): void {
    // content is arg 0 of make(); a populated one is body-bearing, so it silently falls through.
    $result = sameClassHelperReader()->read(SameClassHelperController::class, 'factoryMakeWithBody', []);

    expect($result->status)->toBeNull()
        ->and($result->note)->toBeNull();
});

it('skips a make() on a receiver whose declared type is not a response factory', function (): void {
    // The tight guard: an arbitrary ->make() on a non-factory object is an unrecognised terminal, so
    // it must not resolve — and, being unrecognised, it stays silent.
    $result = sameClassHelperReader()->read(SameClassHelperController::class, 'nonFactoryMake', []);

    expect($result->status)->toBeNull()
        ->and($result->note)->toBeNull();
});

it('refuses when the body is reached through a variable', function (string $method): void {
    $result = sameClassHelperReader()->read(SameClassHelperController::class, $method, []);

    expect($result->status)->toBeNull()
        ->and($result->note)->toContain('variable');
})->with([
    'assigned then mutated with setData' => 'cached',
    'assigned once, no mutation' => 'assignedNoContent',
]);

it('refuses a delegation to another same-class helper without hopping', function (): void {
    $result = sameClassHelperReader()->read(SameClassHelperController::class, 'acceptedDirect', []);

    expect($result->status)->toBeNull()
        ->and($result->note)->toContain('delegates');
});

it('refuses a body-mutating trailing chain in the helper body', function (): void {
    $result = sameClassHelperReader()->read(SameClassHelperController::class, 'bodyMutatingChain', []);

    expect($result->status)->toBeNull()
        ->and($result->note)->toContain('body');
});

it('carries the derived non-2xx status through for the caller to reject', function (): void {
    // The reader derives the status; the 2xx policy lives with the resolver, so 500 comes back.
    $result = sameClassHelperReader()->read(SameClassHelperController::class, 'serverError', []);

    expect($result->status)->toBe(500)
        ->and($result->note)->toBeNull();
});

it('skips a helper that branches (no single unconditional return)', function (): void {
    $result = sameClassHelperReader()->read(SameClassHelperController::class, 'multiStatus', []);

    expect($result->status)->toBeNull()
        ->and($result->note)->toBeNull();
});

it('skips a body-bearing helper', function (string $method): void {
    $result = sameClassHelperReader()->read(SameClassHelperController::class, $method, []);

    expect($result->status)->toBeNull()
        ->and($result->note)->toBeNull();
})->with([
    'positional make(204) documents a body' => 'positionalMake',
    'json() with a data argument' => 'ok',
]);

it('skips a helper that does not exist', function (): void {
    $result = sameClassHelperReader()->read(SameClassHelperController::class, 'noSuchHelper', []);

    expect($result->status)->toBeNull()
        ->and($result->note)->toBeNull();
});

it('skips a helper declared in a vendor class', function (): void {
    // callAction is inherited from the framework Controller, whose file lives under /vendor/.
    $result = sameClassHelperReader()->read(SameClassHelperController::class, 'callAction', []);

    expect($result->status)->toBeNull()
        ->and($result->note)->toBeNull();
});

// region The statement window

// Only the first ten statements are read, so "exactly one return" says nothing about a helper
// that goes on past them.
it('refuses a helper it would resolve when a later return could be out of sight', function (
    string $method,
): void {
    $result = sameClassHelperReader()->read(SameClassHelperController::class, $method, []);

    expect($result->status)->toBeNull()
        ->and($result->note)->toContain('longer than the 10 statements');
})->with([
    'a body-bearing return as the eleventh statement' => 'longTerminal',
    'returns nested in a block at the eleventh statement' => 'longNestedSecondReturn',
    // Comment-only statements are not counted, so the body has to be counted in full: a fixed
    // look-ahead would be spent on them before reaching the eleventh real statement.
    'a body-bearing return behind comment-only statements' => 'longBehindCommentStatements',
    'a body-less early return followed by dead statements' => 'longEarlyReturn',
    'a body-less try/finally followed by dead statements' => 'longTryFinally',
]);

it('reads a helper whose whole body is inside the window', function (string $method): void {
    $result = sameClassHelperReader()->read(SameClassHelperController::class, $method, []);

    expect($result->status)->toBe(204)
        ->and($result->note)->toBeNull();
})->with([
    'ten statements, the return last' => 'windowSizedTerminal',
    'ten statements and a trailing comment' => 'windowSizedTrailingComment',
    'a statement holding more than ten nested ones' => 'windowSizedNestedBlock',
]);

// A long method that is no status helper must not start reporting: the overflow only withdraws
// a status the reader was about to give.
it('stays silent on a helper it would not have resolved, whatever its length', function (
    string $method,
): void {
    $result = sameClassHelperReader()->read(SameClassHelperController::class, $method, []);

    expect($result->status)->toBeNull()
        ->and($result->note)->toBeNull();
})->with([
    'eleven statements, the only return last' => 'longSingleReturn',
    'eleven statements, body-bearing' => 'longBodyBearing',
    'ten statements, two returns' => 'windowSizedTwoReturns',
]);

// endregion
