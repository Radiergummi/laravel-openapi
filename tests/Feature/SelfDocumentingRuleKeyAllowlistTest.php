<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Opis\JsonSchema\Validator as SchemaValidator;
use Radiergummi\OpenApi\Tests\Fixtures\KeyAllowlist\KeyAllowlistFixtureController;
use Radiergummi\OpenApi\Tests\Fixtures\KeyAllowlist\KeyAllowlistFixtureRequest;
use stdClass;

uses()->group('openapi');

/**
 * Generates the fixture route and returns the request body schema's properties.
 *
 * @return array<string, array<string, mixed>>
 */
function keyAllowlistProperties(): array
{
    Route::post('/oa-fixture/key-allowlist', [KeyAllowlistFixtureController::class, 'store']);

    $spec = generateSpec();
    $body = $spec['paths']['/oa-fixture/key-allowlist']['post']['requestBody'];
    $ref = $body['content']['application/json']['schema']['$ref'];

    return $spec['components']['schemas'][basename($ref)]['properties'];
}

/**
 * @param array<string, mixed> $schema
 */
function acceptsInstance(array $schema, mixed $instance): bool
{
    // A property with no constraints parses from YAML as an empty array, which would encode as
    // a JSON list where a schema has to be an object.
    foreach ($schema['properties'] ?? [] as $name => $property) {
        if ($property === []) {
            $schema['properties'][$name] = new stdClass();
        }
    }

    $encoded = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);

    return new SchemaValidator()->validate($instance, $encoded)->isValid();
}

it('documents a key-allowlist rule beside the array rule as an object closed by propertyNames', function (): void {
    expect(keyAllowlistProperties()['dimensions'])->toEqual([
        'type' => 'object',
        'propertyNames' => ['enum' => ['width', 'height']],
    ]);
});

it('documents a key-allowlist rule that stands alone', function (): void {
    expect(keyAllowlistProperties()['flags'])->toEqual([
        'type' => 'object',
        'propertyNames' => ['enum' => ['beta']],
    ]);
});

it('keeps the allowlist beside its type inside the non-null branch of a nullable field', function (): void {
    expect(keyAllowlistProperties()['labels'])->toEqual([
        'oneOf' => [
            ['type' => 'object', 'propertyNames' => ['enum' => ['en', 'de']]],
            ['type' => 'null'],
        ],
    ]);
});

it('emits an allowlist schema that accepts the allowed keys and rejects any other', function (): void {
    $properties = keyAllowlistProperties();

    expect(acceptsInstance($properties['dimensions'], (object) ['width' => 1, 'height' => 2]))
        ->toBeTrue()
        ->and(acceptsInstance($properties['dimensions'], (object) []))->toBeTrue()
        ->and(acceptsInstance($properties['dimensions'], (object) ['depth' => 3]))->toBeFalse()
        ->and(acceptsInstance($properties['dimensions'], [1, 2]))->toBeFalse()
        ->and(acceptsInstance($properties['labels'], null))->toBeTrue()
        ->and(acceptsInstance($properties['labels'], (object) ['en' => 'Hi']))->toBeTrue()
        ->and(acceptsInstance($properties['labels'], (object) ['fr' => 'Salut']))->toBeFalse();
});

it('documents a wildcard rule under a key allowlist as the value schema of an object', function (): void {
    expect(keyAllowlistProperties()['weights'])->toEqual([
        'type' => 'object',
        'propertyNames' => ['enum' => ['small', 'medium', 'large']],
        'additionalProperties' => ['type' => 'integer'],
        'minProperties' => 1,
        'maxProperties' => 2,
    ]);
});

it('emits an allowlist schema that enforces the value type and the key count', function (): void {
    $weights = keyAllowlistProperties()['weights'];

    expect(acceptsInstance($weights, (object) ['small' => 1, 'large' => 3]))
        ->toBeTrue()
        ->and(acceptsInstance($weights, (object) []))->toBeFalse()
        ->and(acceptsInstance($weights, (object) ['small' => 1, 'medium' => 2, 'large' => 3]))->toBeFalse()
        ->and(acceptsInstance($weights, (object) ['small' => 'one']))->toBeFalse()
        ->and(acceptsInstance($weights, (object) ['huge' => 9]))->toBeFalse()
        ->and(acceptsInstance($weights, [1, 2]))->toBeFalse();
});

it('documents a named key under a key allowlist by its own rules, beside the wildcard value schema', function (): void {
    expect(keyAllowlistProperties()['limits'])->toEqual([
        'type' => 'object',
        'required' => ['daily'],
        'properties' => [
            'daily' => [],
            'monthly' => ['type' => 'integer', 'maximum' => 500],
        ],
        'propertyNames' => ['enum' => ['daily', 'monthly']],
        'additionalProperties' => ['type' => 'integer', 'maximum' => 100],
    ]);
});

// Laravel holds a named key to the wildcard's rules only when the key is declared before the
// wildcard. The schema does not restate them, so it is exact for a key declared after and looser
// for one declared before. A wildcard's `nullable` is the exception: merged in, it widens what
// the key accepts, so the schema grants it to every named key and is looser for one declared after.
it('never rejects an instance Laravel accepts, whichever side of the wildcard a key is declared on', function (
    string $field,
    array $instance,
    bool $laravelAccepts,
    bool $schemaAccepts,
): void {
    $rules = array_filter(
        new KeyAllowlistFixtureRequest()->rules(),
        static fn(string $key): bool => $key === $field || str_starts_with($key, $field . '.'),
        ARRAY_FILTER_USE_KEY,
    );

    expect(Validator::make([$field => $instance], $rules)->passes())
        ->toBe($laravelAccepts)
        ->and(acceptsInstance(keyAllowlistProperties()[$field], (object) $instance))->toBe($schemaAccepts)
        ->and($laravelAccepts && !$schemaAccepts)->toBeFalse();
})->with([
    'after: both keys valid' => ['limits', ['daily' => 1, 'monthly' => 30], true, true],
    'after: wildcard type does not reach the key' => ['limits', ['daily' => 'one'], true, true],
    'after: wildcard bound does not reach the key' => ['limits', ['daily' => 101], true, true],
    'after: own bound replaces the wildcard bound' => [
        'limits',
        ['daily' => 1, 'monthly' => 200],
        true,
        true,
    ],
    'after: own bound exceeded' => ['limits', ['daily' => 1, 'monthly' => 501], false, false],
    'after: own type violated' => ['limits', ['daily' => 1, 'monthly' => 'many'], false, false],
    'after: required key missing' => ['limits', ['monthly' => 30], false, false],
    'after: key outside the allowlist' => ['limits', ['daily' => 1, 'yearly' => 365], false, false],
    'before: both keys valid' => ['ratings', ['taste' => 3, 'price' => 5], true, true],
    'before: wildcard bound on the other key' => ['ratings', ['taste' => 1, 'price' => 6], false, false],
    'before: required key missing' => ['ratings', ['price' => 5], false, false],
    // Looser than Laravel: the wildcard's rules reach this key only through the merge.
    'before: wildcard type reaches the key' => ['ratings', ['taste' => 'good'], false, true],
    'before: wildcard bound reaches the key' => ['ratings', ['taste' => 6], false, true],
    'nullable wildcard: both keys valid' => ['scores', ['first' => 3, 'second' => 3], true, true],
    'nullable wildcard: null on a key declared before it' => ['scores', ['first' => null], true, true],
    'nullable wildcard: null on a key with no rules of its own' => [
        'scores',
        ['first' => 1, 'third' => null],
        false,
        false,
    ],
    'nullable wildcard: own bound still holds' => ['scores', ['first' => 4], false, false],
    // Looser than Laravel: declared after the wildcard, the key never receives its `nullable`.
    'nullable wildcard: null on a key declared after it' => ['scores', ['second' => null], false, true],
]);

it('agrees with Laravel on which side of the wildcard merges', function (): void {
    $rules = new KeyAllowlistFixtureRequest()->rules();

    // Pins the premise the test above rests on, against the installed framework.
    expect(Validator::make(['limits' => ['daily' => 'one']], $rules)->errors()->has('limits.daily'))
        ->toBeFalse()
        ->and(Validator::make(['ratings' => ['taste' => 'good']], $rules)->errors()->has('ratings.taste'))
        ->toBeTrue();
});

// Pins, against the installed framework, that `nullable` is the only wildcard rule that widens
// what a key declared before it accepts. The others either restrict, or act only once the key's
// own rules have already failed.
it('finds no wildcard rule other than nullable that admits what a named key rejects', function (
    string $wildcardRule,
): void {
    $validator = Validator::make(['meta' => ['key' => 'text']], [
        'meta' => ['array'],
        'meta.key' => ['integer'],
        'meta.*' => [$wildcardRule],
    ]);

    expect($validator->getRules()['meta.key'])
        ->toBe(['integer', $wildcardRule])
        ->and($validator->fails())->toBeTrue();
})->with(['sometimes', 'present', 'bail', 'exclude', 'exclude_if:other,1', 'filled']);

it('reads a bare array property of a Data class as an object under a key allowlist', function (): void {
    Route::post('/oa-fixture/key-allowlist-data', [KeyAllowlistFixtureController::class, 'storeData']);

    $properties = generateSpec()['components']['schemas']['KeyAllowlistFixtureData']['properties'];

    expect($properties['dimensions']['type'])
        ->toBe('object')
        ->and($properties['dimensions']['propertyNames'])->toBe(['enum' => ['width', 'height']])
        ->and($properties['dimensions'])->not->toHaveKey('items')
        ->and($properties['weights']['type'])->toBe('object')
        ->and($properties['weights']['additionalProperties'])->toBe(['type' => 'integer'])
        ->and($properties['weights']['minProperties'])->toBe(1)
        ->and($properties['weights'])->not->toHaveKey('items')
        ->and($properties['weights'])->not->toHaveKey('minItems')
        ->and(acceptsInstance($properties['dimensions'], (object) ['width' => 1]))->toBeTrue()
        ->and(acceptsInstance($properties['dimensions'], (object) ['depth' => 1]))->toBeFalse();
});

it('leaves a Data class property with a declared element type a list', function (): void {
    Route::post('/oa-fixture/key-allowlist-data', [KeyAllowlistFixtureController::class, 'storeData']);

    $tags = generateSpec()['components']['schemas']['KeyAllowlistFixtureData']['properties']['tags'];

    expect($tags['type'])
        ->toBe('array')
        ->and($tags['items'])->toBe(['type' => 'string'])
        ->and($tags)->not->toHaveKey('propertyNames');
});
