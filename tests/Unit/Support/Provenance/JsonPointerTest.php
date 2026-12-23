<?php

declare(strict_types=1);

use Radiergummi\OpenApi\Support\Provenance\JsonPointer;

uses()->group('openapi');

it('escapes the two reserved characters when building a pointer', function (): void {
    expect(JsonPointer::fromTokens(['paths', '/api/users', 'get']))->toBe('/paths/~1api~1users/get')
        ->and(JsonPointer::fromTokens(['x~y']))->toBe('/x~0y')
        ->and(JsonPointer::fromTokens([]))->toBe('');
});

it('reads tokens from the plain and the fragment form alike', function (string $pointer): void {
    expect(JsonPointer::tokens($pointer))->toBe(['paths', '/api/users', 'get']);
})->with([
    'plain' => ['/paths/~1api~1users/get'],
    'fragment' => ['#/paths/~1api~1users/get'],
    'no leading slash' => ['paths/~1api~1users/get'],
]);

it('reads the document root from an empty pointer', function (string $pointer): void {
    expect(JsonPointer::tokens($pointer))->toBe([]);
})->with(['', '#', '/', '#/']);

it('percent-decodes the fragment form and leaves the plain form literal', function (): void {
    expect(JsonPointer::tokens('#/properties/first%20name/type'))->toBe(['properties', 'first name', 'type'])
        ->and(JsonPointer::tokens('/properties/first%20name/type'))->toBe(['properties', 'first%20name', 'type'])
        ->and(JsonPointer::tokens('#/a%7E1b'))->toBe(['a/b']);
});

it('unescapes ~01 as ~1, not as a slash', function (): void {
    expect(JsonPointer::tokens('/a~01b'))->toBe(['a~1b']);
});

it('resolves a path key typed with plain slashes', function (): void {
    $document = ['paths' => ['/api/users/{user}' => ['get' => ['summary' => 'Show']]]];

    expect(JsonPointer::resolve($document, ['paths', 'api', 'users', '{user}', 'get', 'summary']))
        ->toBe(['paths', '/api/users/{user}', 'get', 'summary']);
});

it('prefers the longest key, so a path is not mistaken for a shorter sibling', function (): void {
    $document = ['paths' => [
        '/api/users' => ['get' => ['summary' => 'List']],
        '/api/users/get' => ['get' => ['summary' => 'Odd']],
    ]];

    expect(JsonPointer::resolve($document, ['paths', 'api', 'users', 'get', 'get', 'summary']))
        ->toBe(['paths', '/api/users/get', 'get', 'summary'])
        ->and(JsonPointer::resolve($document, ['paths', 'api', 'users', 'get', 'summary']))
        ->toBe(['paths', '/api/users', 'get', 'summary']);
});

it('follows a correctly escaped pointer exactly, even where shorthand would pick a longer key', function (): void {
    $document = ['paths' => [
        '/api/users' => ['get' => ['summary' => 'List']],
        '/api/users/get' => ['get' => ['summary' => 'Odd']],
    ]];

    expect(JsonPointer::resolve($document, JsonPointer::tokens('/paths/~1api~1users/get')))
        ->toBe(['paths', '/api/users', 'get'])
        ->and(JsonPointer::resolve($document, JsonPointer::tokens('/paths/~1api~1users~1get/get/summary')))
        ->toBe(['paths', '/api/users/get', 'get', 'summary']);
});

it('resolves list indices and keys holding null', function (): void {
    $document = ['tags' => [['name' => 'a'], ['name' => 'b']], 'example' => null];

    expect(JsonPointer::resolve($document, ['tags', '1', 'name']))->toBe(['tags', '1', 'name'])
        ->and(JsonPointer::resolve($document, ['example']))->toBe(['example']);
});

it('returns null for a pointer the document does not have', function (): void {
    $document = ['info' => ['title' => 'API']];

    expect(JsonPointer::resolve($document, ['info', 'version']))->toBeNull()
        ->and(JsonPointer::resolve($document, ['info', 'title', 'deeper']))->toBeNull()
        ->and(JsonPointer::resolve($document, []))->toBe([]);
});
