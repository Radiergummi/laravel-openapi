<?php

declare(strict_types=1);

use OpenApi\Annotations as OA;
use OpenApi\Generator;
use Radiergummi\OpenApi\Support\Extraction\FieldDescriptor;

function isUndefined(mixed $value): bool
{
    return Generator::isDefault($value);
}

/**
 * @param array<OA\Schema> $branches
 */
function nonNullBranch(array $branches): OA\Schema
{
    foreach ($branches as $branch) {
        if ($branch->type !== 'null') {
            return $branch;
        }
    }

    throw new RuntimeException('expected a non-null oneOf branch');
}

/**
 * @param array<OA\Schema> $branches
 */
function nullBranch(array $branches): OA\Schema
{
    foreach ($branches as $branch) {
        if ($branch->type === 'null') {
            return $branch;
        }
    }

    throw new RuntimeException('expected a null oneOf branch');
}

uses()->group('openapi');

// region Bug 6: nullable object — properties/additionalProperties/required migration

it('wraps a nullable object with properties into oneOf, migrating properties (Bug 6)', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->nullable = true;

    $property = new OA\Property(['property' => 'name', 'type' => 'string']);
    $target = new OA\Schema([]);
    $target->type = 'object';
    $target->properties = [$property];

    $descriptor->applyTo($target);

    // Outer schema must use oneOf, not type
    expect($target->type)
        ->toBe(Generator::UNDEFINED)
        ->and($target->oneOf)->toBeArray()->toHaveCount(2);

    $inner = nonNullBranch($target->oneOf);
    $null = nullBranch($target->oneOf);

    expect($inner->type)
        ->toBe('object')
        ->and($inner->properties)->toBe([$property])
        ->and(isUndefined($target->properties))->toBeTrue()
        ->and($null->type)->toBe('null');
});

it('wraps a nullable object with required into oneOf, migrating required (Bug 6)', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->nullable = true;

    $target = new OA\Schema([]);
    $target->type = 'object';
    $target->required = ['name', 'email'];

    $descriptor->applyTo($target);

    expect($target->type)
        ->toBe(Generator::UNDEFINED)
        ->and($target->oneOf)->toBeArray()->toHaveCount(2);

    $inner = nonNullBranch($target->oneOf);

    expect($inner->required)
        ->toBe(['name', 'email'])
        ->and(isUndefined($target->required))->toBeTrue();
});

it(
    'wraps a nullable object with additionalProperties into oneOf, migrating additionalProperties (Bug 6)',
    function (): void {
        $descriptor = new FieldDescriptor();
        $descriptor->type = 'object';
        $descriptor->nullable = true;

        $additionalProps = new OA\AdditionalProperties(['type' => 'string']);
        $target = new OA\Schema([]);
        $target->type = 'object';
        $target->additionalProperties = $additionalProps;

        $descriptor->applyTo($target);

        expect($target->type)
            ->toBe(Generator::UNDEFINED)
            ->and($target->oneOf)->toBeArray()->toHaveCount(2);

        $inner = nonNullBranch($target->oneOf);

        expect($inner->additionalProperties)
            ->toBe($additionalProps)
            ->and(isUndefined($target->additionalProperties))->toBeTrue();
    },
);

it('nullable array still migrates items into the inner oneOf schema', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'array';
    $descriptor->nullable = true;

    $items = new OA\Items(['type' => 'string']);
    $target = new OA\Schema([]);
    $target->type = 'array';
    $target->items = $items;

    $descriptor->applyTo($target);

    expect($target->type)
        ->toBe(Generator::UNDEFINED)
        ->and($target->oneOf)->toBeArray()->toHaveCount(2);

    $inner = nonNullBranch($target->oneOf);

    expect($inner->type)
        ->toBe('array')
        ->and($inner->items)->toBe($items)
        ->and(isUndefined($target->items))->toBeTrue();
});

it('nullable scalar widens type array without oneOf wrapping', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'string';
    $descriptor->nullable = true;

    $target = new OA\Schema([]);
    $target->type = 'string';

    $descriptor->applyTo($target);

    expect($target->type)
        ->toBe(['string', 'null'])
        ->and($target->oneOf)->toBe(Generator::UNDEFINED);
});

// endregion

// region nullable array/object — constraint migration into the oneOf inner branch

it('migrates minItems and maxItems into the inner branch of a nullable array', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'array';
    $descriptor->nullable = true;
    $descriptor->minItems = 1;
    $descriptor->maxItems = 10;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->oneOf)->toBeArray()->toHaveCount(2);

    $inner = nonNullBranch($target->oneOf);

    expect($inner->type)
        ->toBe('array')
        ->and($inner->minItems)->toBe(1)
        ->and($inner->maxItems)->toBe(10)
        ->and(isUndefined($target->minItems))->toBeTrue()
        ->and(isUndefined($target->maxItems))->toBeTrue();
});

it('migrates minimum and maximum into the inner branch of a nullable object', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->nullable = true;
    $descriptor->minimum = 0;
    $descriptor->maximum = 100;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->oneOf)->toBeArray()->toHaveCount(2);

    $inner = nonNullBranch($target->oneOf);

    expect($inner->minimum)
        ->toBe(0)
        ->and($inner->maximum)->toBe(100)
        ->and(isUndefined($target->minimum))->toBeTrue()
        ->and(isUndefined($target->maximum))->toBeTrue();
});

it('migrates minLength, maxLength, and pattern into the inner branch of a nullable array', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'array';
    $descriptor->nullable = true;
    $descriptor->minLength = 2;
    $descriptor->maxLength = 8;
    $descriptor->pattern = '^[a-z]+$';

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->oneOf)->toBeArray()->toHaveCount(2);

    $inner = nonNullBranch($target->oneOf);

    expect($inner->minLength)
        ->toBe(2)
        ->and($inner->maxLength)->toBe(8)
        ->and($inner->pattern)->toBe('^[a-z]+$')
        ->and(isUndefined($target->minLength))->toBeTrue()
        ->and(isUndefined($target->maxLength))->toBeTrue()
        ->and(isUndefined($target->pattern))->toBeTrue();
});

it('migrates format and enum into the inner branch of a nullable array', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'array';
    $descriptor->nullable = true;
    $descriptor->format = 'date';
    $descriptor->enum = ['a', 'b'];

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->oneOf)->toBeArray()->toHaveCount(2);

    $inner = nonNullBranch($target->oneOf);

    expect($inner->format)
        ->toBe('date')
        ->and($inner->enum)->toBe(['a', 'b'])
        ->and(isUndefined($target->format))->toBeTrue()
        ->and(isUndefined($target->enum))->toBeTrue();
});

it('migrates multipleOf into the inner branch of a nullable object', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->nullable = true;
    $descriptor->multipleOf = 5;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->oneOf)->toBeArray()->toHaveCount(2);

    $inner = nonNullBranch($target->oneOf);

    expect($inner->multipleOf)
        ->toBe(5)
        ->and(isUndefined($target->multipleOf))->toBeTrue();
});

it('keeps description and example on the outer schema of a nullable array', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'array';
    $descriptor->nullable = true;
    $descriptor->description = 'A list of items';
    $descriptor->example = ['foo'];

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->oneOf)->toBeArray()->toHaveCount(2);

    // Description and example are field-level metadata — they stay on the outer schema.
    expect($target->description)
        ->toBe('A list of items')
        ->and($target->example)->toBe(['foo']);
});

// endregion

// region multipleOf wiring (#83)

it('writes a non-null multipleOf onto the target schema', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'integer';
    $descriptor->multipleOf = 5;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->multipleOf)->toBe(5);
});

it('leaves multipleOf undefined when the descriptor does not set it', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'integer';

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect(isUndefined($target->multipleOf))->toBeTrue();
});

// endregion

// region example wiring (#41)

it('writes a non-null example onto the target schema', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'string';
    $descriptor->example = 'ABC-123';

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->example)->toBe('ABC-123');
});

it('leaves example undefined when the descriptor does not set it', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'string';

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect(isUndefined($target->example))->toBeTrue();
});

it('does not clobber an existing target example when merging', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->example = 'from-rule';

    $target = new OA\Schema([]);
    $target->example = 'from-type-pass';

    $descriptor->applyTo($target, overwrite: false);

    expect($target->example)->toBe('from-type-pass');
});

// endregion

// region nested properties / items (#28)

it('emits nested object properties with a required list', function (): void {
    $city = new FieldDescriptor();
    $city->type = 'string';
    $city->required = true;

    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->properties = ['city' => $city];

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->type)
        ->toBe('object')
        ->and($target->properties)->toBeArray()->toHaveCount(1)
        ->and($target->properties[0]->property)->toBe('city')
        ->and($target->properties[0]->type)->toBe('string')
        ->and($target->required)->toBe(['city']);
});

it('emits array items from a nested items descriptor', function (): void {
    $element = new FieldDescriptor();
    $element->type = 'string';

    $descriptor = new FieldDescriptor();
    $descriptor->type = 'array';
    $descriptor->items = $element;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->type)
        ->toBe('array')
        ->and($target->items)->toBeInstanceOf(OA\Items::class)
        ->and($target->items->type)->toBe('string');
});

it('emits a deep array-of-object with a nested object property', function (): void {
    $cityField = new FieldDescriptor();
    $cityField->type = 'string';

    $addressField = new FieldDescriptor();
    $addressField->type = 'object';
    $addressField->properties = ['city' => $cityField];

    $element = new FieldDescriptor();
    $element->type = 'object';
    $element->properties = ['address' => $addressField];

    $descriptor = new FieldDescriptor();
    $descriptor->type = 'array';
    $descriptor->items = $element;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->type)
        ->toBe('array')
        ->and($target->items->type)->toBe('object')
        ->and($target->items->properties[0]->property)->toBe('address')
        ->and($target->items->properties[0]->properties[0]->property)->toBe('city');
});

// endregion

// region $ref to a shared component (#35)

it('applies a $ref, replacing inline schema keywords', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->ref = '#/components/schemas/Status';

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->ref)
        ->toBe('#/components/schemas/Status')
        ->and(isUndefined($target->type))->toBeTrue();
});

it('wraps a nullable $ref in oneOf: [{$ref}, {null}] per OAS 3.1', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->ref = '#/components/schemas/Status';
    $descriptor->nullable = true;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect(isUndefined($target->ref))
        ->toBeTrue()
        ->and($target->oneOf[0]->ref)->toBe('#/components/schemas/Status')
        ->and($target->oneOf[1]->type)->toBe('null');
});

// endregion

// region object key constraints

it('emits a key allowlist as a propertyNames schema annotation', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->propertyNames = ['a', 'b'];

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    // An annotation object: swagger-php 5.8 refuses a nested array in this position.
    expect($target->propertyNames)
        ->toBeInstanceOf(OA\Schema::class)
        ->and($target->propertyNames->enum)->toBe(['a', 'b'])
        ->and($target->type)->toBe('object');
});

it('emits additionalProperties as declared', function (bool $flag): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->additionalProperties = $flag;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->additionalProperties)
        ->toBe($flag)
        ->and(isUndefined($target->propertyNames))->toBeTrue();
})->with([false, true]);

it('emits neither key constraint when the descriptor sets none', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect(isUndefined($target->propertyNames))
        ->toBeTrue()
        ->and(isUndefined($target->additionalProperties))->toBeTrue();
});

// `additionalProperties: false` exempts only the keys `properties` names, so beside an allowlist
// it would reject every allowlisted key: the pair accepts nothing but the empty object.
it('leaves additionalProperties false out beside a key allowlist', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->propertyNames = ['a', 'b'];
    $descriptor->additionalProperties = false;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect(isUndefined($target->additionalProperties))
        ->toBeTrue()
        ->and($target->propertyNames->enum)->toBe(['a', 'b']);
});

it('leaves additionalProperties false out beside an allowlist the target already carries', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->additionalProperties = false;

    $target = new OA\Schema([]);
    $target->type = 'object';
    $target->propertyNames = new OA\Schema(['enum' => ['kept']]);

    $descriptor->applyTo($target, overwrite: false);

    expect(isUndefined($target->additionalProperties))->toBeTrue();
});

it('keeps additionalProperties true beside a key allowlist', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->propertyNames = ['a'];
    $descriptor->additionalProperties = true;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->additionalProperties)->toBeTrue();
});

it('closes an object whose keys come from nested properties', function (): void {
    $child = new FieldDescriptor();
    $child->type = 'integer';

    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->properties = ['width' => $child];
    $descriptor->additionalProperties = false;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect(json_decode($target->toJson(), associative: true))->toEqual([
        'properties' => ['width' => ['type' => 'integer']],
        'type' => 'object',
        'additionalProperties' => false,
    ]);
});

// The map check reads a defined `additionalProperties` on an object as "typed map" and then
// withholds `items`. A closed object written by the same call must not trip it.
it('does not treat a closed object as a map', function (): void {
    $element = new FieldDescriptor();
    $element->type = 'string';

    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->items = $element;
    $descriptor->additionalProperties = false;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->items)
        ->toBeInstanceOf(OA\Items::class)
        ->and($target->items->type)->toBe('string')
        ->and($target->type)->toBe('object')
        ->and($target->additionalProperties)->toBeFalse();
});

it('emits a closed allowlist object without items or a coerced type', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->propertyNames = ['a'];
    $descriptor->additionalProperties = false;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->type)
        ->toBe('object')
        ->and(isUndefined($target->items))->toBeTrue()
        ->and(isUndefined($target->properties))->toBeTrue();
});

it('does not overwrite key constraints already on the target in merge mode', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->propertyNames = ['ignored'];
    $descriptor->additionalProperties = false;

    $existingNames = new OA\Schema(['enum' => ['kept']]);
    $target = new OA\Schema([]);
    $target->type = 'object';
    $target->propertyNames = $existingNames;
    $target->additionalProperties = true;

    $descriptor->applyTo($target, overwrite: false);

    expect($target->propertyNames)
        ->toBe($existingNames)
        ->and($target->additionalProperties)->toBeTrue();
});

it('fills key constraints the target lacks in merge mode', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->propertyNames = ['a'];

    $target = new OA\Schema([]);
    $target->type = 'object';

    $descriptor->applyTo($target, overwrite: false);

    expect($target->propertyNames->enum)->toBe(['a']);
});

it('overwrites key constraints on the target in overwrite mode', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->propertyNames = ['new'];

    $target = new OA\Schema([]);
    $target->type = 'object';
    $target->propertyNames = new OA\Schema(['enum' => ['old']]);

    $descriptor->applyTo($target);

    expect($target->propertyNames->enum)->toBe(['new']);
});

it('writes no key constraints beside a composition or a ref in merge mode', function (
    OA\Schema $target,
): void {
    $descriptor = new FieldDescriptor();
    $descriptor->propertyNames = ['a'];
    $descriptor->additionalProperties = false;

    $descriptor->applyTo($target, overwrite: false);

    expect(isUndefined($target->propertyNames))
        ->toBeTrue()
        ->and(isUndefined($target->additionalProperties))->toBeTrue();
})->with([
    'oneOf' => [fn() => new OA\Schema(['oneOf' => [new OA\Schema(['type' => 'object'])]])],
    'allOf' => [fn() => new OA\Schema(['allOf' => [new OA\Schema(['type' => 'object'])]])],
    'anyOf' => [fn() => new OA\Schema(['anyOf' => [new OA\Schema(['type' => 'object'])]])],
    'ref' => [fn() => new OA\Schema(['ref' => '#/components/schemas/Thing'])],
]);

it('moves a key allowlist into the non-null branch of a nullable object', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->nullable = true;
    $descriptor->propertyNames = ['a', 'b'];

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect(isUndefined($target->propertyNames))
        ->toBeTrue()
        ->and(isUndefined($target->type))->toBeTrue()
        ->and($target->oneOf)->toHaveCount(2);

    $inner = nonNullBranch($target->oneOf);

    expect($inner->type)
        ->toBe('object')
        ->and($inner->propertyNames->enum)->toBe(['a', 'b']);
});

it('moves a closed object\'s additionalProperties into the non-null branch', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->nullable = true;
    $descriptor->additionalProperties = false;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect(isUndefined($target->additionalProperties))
        ->toBeTrue()
        ->and(nonNullBranch($target->oneOf)->additionalProperties)->toBeFalse();
});

// Every keyword of a typeless allowlist ignores null, so a wrapper would make null match both
// branches and be rejected.
it('leaves a typeless nullable key allowlist unwrapped', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->nullable = true;
    $descriptor->propertyNames = ['a'];

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect(isUndefined($target->oneOf))
        ->toBeTrue()
        ->and($target->propertyNames->enum)->toBe(['a']);
});

it('emits the wildcard descriptor of an allowlist object as its value schema', function (): void {
    $values = new FieldDescriptor();
    $values->type = 'integer';

    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->propertyNames = ['a', 'b'];
    $descriptor->items = $values;
    // Would reject the allowlisted keys; the value schema takes the keyword instead.
    $descriptor->additionalProperties = false;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->type)
        ->toBe('object')
        ->and(isUndefined($target->items))->toBeTrue()
        ->and($target->additionalProperties)->toBeInstanceOf(OA\AdditionalProperties::class)
        ->and($target->additionalProperties->type)->toBe('integer')
        ->and($target->propertyNames->enum)->toBe(['a', 'b']);
});

it('keeps a typed map already on the target over the wildcard value schema in merge mode', function (): void {
    $values = new FieldDescriptor();
    $values->type = 'integer';

    $descriptor = new FieldDescriptor();
    $descriptor->propertyNames = ['a'];
    $descriptor->items = $values;

    $existing = new OA\AdditionalProperties(['type' => 'string']);
    $target = new OA\Schema([]);
    $target->type = 'object';
    $target->additionalProperties = $existing;

    $descriptor->applyTo($target, overwrite: false);

    expect($target->additionalProperties)
        ->toBe($existing)
        ->and(isUndefined($target->items))->toBeTrue()
        ->and($target->propertyNames->enum)->toBe(['a']);
});

it('leaves a list with a declared element type alone in merge mode', function (): void {
    $element = new FieldDescriptor();
    $element->maxLength = 10;

    $descriptor = new FieldDescriptor();
    $descriptor->propertyNames = ['a'];
    $descriptor->additionalProperties = true;
    $descriptor->items = $element;

    $target = new OA\Schema([]);
    $target->type = 'array';
    $target->items = new OA\Items(['type' => 'string']);

    $descriptor->applyTo($target, overwrite: false);

    expect($target->type)
        ->toBe('array')
        ->and($target->items->type)->toBe('string')
        ->and($target->items->maxLength)->toBe(10)
        ->and(isUndefined($target->propertyNames))->toBeTrue()
        ->and(isUndefined($target->additionalProperties))->toBeTrue();
});

// The type pass documents a bare PHP `array` as a list with a placeholder element schema.
it('reads a bare array target as an object under a key allowlist', function (bool $overwrite): void {
    $values = new FieldDescriptor();
    $values->type = 'integer';

    $descriptor = new FieldDescriptor();
    $descriptor->propertyNames = ['a', 'b'];
    $descriptor->items = $values;
    $descriptor->minProperties = 1;

    $target = new OA\Schema([]);
    $target->type = 'array';
    $target->items = new OA\Items([]);

    $descriptor->applyTo($target, $overwrite);

    expect($target->type)
        ->toBe('object')
        ->and(isUndefined($target->items))->toBeTrue()
        ->and($target->propertyNames->enum)->toBe(['a', 'b'])
        ->and($target->additionalProperties->type)->toBe('integer')
        ->and($target->minProperties)->toBe(1);
})->with([true, false]);

it('keeps a bare array target a list without a key allowlist', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->additionalProperties = false;

    $target = new OA\Schema([]);
    $target->type = 'array';
    $target->items = new OA\Items([]);

    $descriptor->applyTo($target, overwrite: false);

    expect($target->type)
        ->toBe('array')
        ->and($target->items)->toBeInstanceOf(OA\Items::class)
        ->and(isUndefined($target->additionalProperties))->toBeTrue();
});

it('writes no key constraints onto a schema of another type', function (bool $overwrite): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'string';
    $descriptor->propertyNames = ['a'];
    $descriptor->additionalProperties = false;

    $target = new OA\Schema([]);
    $target->type = 'string';

    $descriptor->applyTo($target, $overwrite);

    expect(isUndefined($target->propertyNames))
        ->toBeTrue()
        ->and(isUndefined($target->additionalProperties))->toBeTrue();
})->with([true, false]);

it('emits key counts', function (): void {
    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->minProperties = 1;
    $descriptor->maxProperties = 2;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect($target->minProperties)
        ->toBe(1)
        ->and($target->maxProperties)->toBe(2);
});

it('moves the value schema and key counts into the non-null branch of a nullable object', function (): void {
    $values = new FieldDescriptor();
    $values->type = 'integer';

    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->nullable = true;
    $descriptor->propertyNames = ['a'];
    $descriptor->items = $values;
    $descriptor->minProperties = 1;

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    $inner = nonNullBranch($target->oneOf);

    expect($inner->additionalProperties->type)
        ->toBe('integer')
        ->and($inner->minProperties)->toBe(1)
        ->and($inner->propertyNames->enum)->toBe(['a'])
        ->and(isUndefined($target->additionalProperties))->toBeTrue()
        ->and(isUndefined($target->minProperties))->toBeTrue();
});

// `additionalProperties` does not reach a key that `properties` names, so a named key would
// otherwise escape the wildcard rule Laravel applies to every value.
it('restates the wildcard descriptor of an allowlist object on its named properties', function (): void {
    $values = new FieldDescriptor();
    $values->type = 'integer';
    $values->maximum = 10;

    $inheriting = new FieldDescriptor();
    $inheriting->required = true;

    $adding = new FieldDescriptor();
    $adding->type = 'integer';
    $adding->minimum = 1;

    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->propertyNames = ['a', 'b', 'c'];
    $descriptor->items = $values;
    $descriptor->properties = ['a' => $inheriting, 'b' => $adding];

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    [$first, $second] = $target->properties;

    expect($first->type)
        ->toBe('integer')
        ->and($first->maximum)->toBe(10)
        ->and($first->property)->toBe('a')
        ->and($second->type)->toBe('integer')
        ->and($second->minimum)->toBe(1)
        ->and($second->maximum)->toBe(10)
        ->and(isUndefined($second->allOf))->toBeTrue()
        ->and($target->required)->toBe(['a'])
        ->and($target->additionalProperties->type)->toBe('integer');
});

// Laravel applies both rule lists to the key, so neither bound may replace the other.
it('holds a named property to both schemas where it disagrees with the wildcard', function (): void {
    $values = new FieldDescriptor();
    $values->type = 'integer';
    $values->maximum = 5;

    $own = new FieldDescriptor();
    $own->type = 'integer';
    $own->maximum = 10;

    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->propertyNames = ['a'];
    $descriptor->items = $values;
    $descriptor->properties = ['a' => $own];

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    $property = $target->properties[0];

    expect($property->property)
        ->toBe('a')
        ->and(isUndefined($property->type))->toBeTrue()
        ->and($property->allOf)->toHaveCount(2)
        ->and($property->allOf[0]->maximum)->toBe(5)
        ->and($property->allOf[1]->maximum)->toBe(10);
});

// Laravel merges the wildcard's rules into the key's own list, where `nullable` on either side
// admits null for the key.
it('admits null on a named property when either its own rules or the wildcard do', function (
    bool $wildcardNullable,
    bool $ownNullable,
): void {
    $values = new FieldDescriptor();
    $values->type = 'integer';
    $values->nullable = $wildcardNullable;

    $own = new FieldDescriptor();
    $own->type = 'integer';
    $own->maximum = 10;
    $own->nullable = $ownNullable;

    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->propertyNames = ['a'];
    $descriptor->items = $values;
    $descriptor->properties = ['a' => $own];

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    $property = $target->properties[0];

    expect($property->type)
        ->toBe(['integer', 'null'])
        ->and($property->maximum)->toBe(10)
        ->and(isUndefined($property->allOf))->toBeTrue();
})->with([
    'wildcard only' => [true, false],
    'own rules only' => [false, true],
    'both' => [true, true],
]);

it('admits null beside the allOf of a named property that disagrees with a nullable wildcard', function (): void {
    $values = new FieldDescriptor();
    $values->type = 'integer';
    $values->maximum = 5;
    $values->nullable = true;

    $own = new FieldDescriptor();
    $own->type = 'integer';
    $own->maximum = 10;

    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->propertyNames = ['a'];
    $descriptor->items = $values;
    $descriptor->properties = ['a' => $own];

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    $property = $target->properties[0];
    $inner = nonNullBranch($property->oneOf);

    expect($property->oneOf)
        ->toHaveCount(2)
        ->and($inner->allOf)->toHaveCount(2)
        ->and($inner->allOf[0]->type)->toBe('integer')
        ->and($inner->allOf[0]->maximum)->toBe(5)
        ->and($inner->allOf[1]->maximum)->toBe(10)
        // The wildcard still admits null for the keys that have no rules of their own.
        ->and($target->additionalProperties->type)->toBe(['integer', 'null']);
});

it('does not apply array element rules to the named properties of a plain object', function (): void {
    $element = new FieldDescriptor();
    $element->type = 'integer';

    $descriptor = new FieldDescriptor();
    $descriptor->type = 'object';
    $descriptor->items = $element;
    $descriptor->properties = ['a' => new FieldDescriptor()];

    $target = new OA\Schema([]);
    $descriptor->applyTo($target);

    expect(isUndefined($target->properties[0]->type))->toBeTrue();
});

// endregion
