<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Opis\JsonSchema\Validator;
use Radiergummi\OpenApi\Tests\Fixtures\KeyAllowlist\KeyAllowlistFixtureController;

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
    $encoded = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);

    return new Validator()->validate($instance, $encoded)->isValid();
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

it('applies a wildcard rule under a key allowlist to a key with rules of its own', function (): void {
    $limits = keyAllowlistProperties()['limits'];

    expect($limits)->toEqual([
        'type' => 'object',
        'required' => ['daily'],
        'properties' => ['daily' => ['type' => 'integer']],
        'propertyNames' => ['enum' => ['daily', 'monthly']],
        'additionalProperties' => ['type' => 'integer'],
    ]);

    expect(acceptsInstance($limits, (object) ['daily' => 1, 'monthly' => 30]))
        ->toBeTrue()
        ->and(acceptsInstance($limits, (object) ['daily' => 'one']))->toBeFalse()
        ->and(acceptsInstance($limits, (object) ['daily' => 1, 'monthly' => 'thirty']))->toBeFalse()
        ->and(acceptsInstance($limits, (object) ['monthly' => 30]))->toBeFalse()
        ->and(acceptsInstance($limits, (object) ['daily' => 1, 'yearly' => 365]))->toBeFalse();
});
