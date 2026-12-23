<?php

declare(strict_types=1);

use Radiergummi\OpenApi\Contracts\Extraction\SelfDocumentingRule;
use Radiergummi\OpenApi\Lint\ArrayFindingsCollector;
use Radiergummi\OpenApi\Support\Extraction\RuleDocumentation;
use Radiergummi\OpenApi\Support\Extraction\ValidationRulesToSchema;

uses()->group('extractors', 'openapi');

final class FakeIsbnRule implements SelfDocumentingRule
{
    public function documentation(): RuleDocumentation
    {
        return new RuleDocumentation(
            description: 'ISBN-10 or ISBN-13.',
            type: 'string',
            pattern: '^(\\d{9}[\\dX]|\\d{13})$',
            minLength: 10,
            maxLength: 17,
        );
    }
}

it('applies self-documenting rule metadata to the field descriptor', function (): void {
    $collector = new ArrayFindingsCollector();
    $mapper = new ValidationRulesToSchema($collector);

    $result = $mapper->process([
        'isbn' => ['required', new FakeIsbnRule()],
    ]);

    $field = $result['fields']['isbn'];

    expect($field->required)
        ->toBeTrue()
        ->and($field->type)->toBe('string')
        ->and($field->pattern)->toBe('^(\\d{9}[\\dX]|\\d{13})$')
        ->and($field->minLength)->toBe(10)
        ->and($field->maxLength)->toBe(17)
        ->and($field->description)->toBe('ISBN-10 or ISBN-13.');

    expect($collector->all())->toBeEmpty();
});

final class FakeIntegerRule implements SelfDocumentingRule
{
    public function documentation(): RuleDocumentation
    {
        return new RuleDocumentation(type: 'integer');
    }
}

it('does not overwrite a sibling rule\'s already-set type', function (): void {
    $collector = new ArrayFindingsCollector();
    $mapper = new ValidationRulesToSchema($collector);

    $result = $mapper->process([
        'value' => ['string', new FakeIntegerRule()],
    ]);

    expect($result['fields']['value']->type)->toBe('string');
});

final class FakeDescriptionRule implements SelfDocumentingRule
{
    public function __construct(private readonly string $text) {}

    public function documentation(): RuleDocumentation
    {
        return new RuleDocumentation(description: $this->text);
    }
}

it('appends descriptions across multiple self-documenting rules', function (): void {
    $collector = new ArrayFindingsCollector();
    $mapper = new ValidationRulesToSchema($collector);

    $result = $mapper->process([
        'thing' => [new FakeDescriptionRule('First.'), new FakeDescriptionRule('Second.')],
    ]);

    expect($result['fields']['thing']->description)
        ->toContain('First.')
        ->and($result['fields']['thing']->description)
        ->toContain('Second.');
});

final class FakeExampleRule implements SelfDocumentingRule
{
    public function __construct(private readonly mixed $example) {}

    public function documentation(): RuleDocumentation
    {
        return new RuleDocumentation(example: $this->example);
    }
}

it('applies a self-documenting rule example to the field descriptor', function (): void {
    $collector = new ArrayFindingsCollector();
    $mapper = new ValidationRulesToSchema($collector);

    $result = $mapper->process([
        'code' => ['required', new FakeExampleRule('ABC-123')],
    ]);

    expect($result['fields']['code']->example)->toBe('ABC-123');
    expect($collector->all())->toBeEmpty();
});

it('does not overwrite a sibling rule\'s already-set example', function (): void {
    $collector = new ArrayFindingsCollector();
    $mapper = new ValidationRulesToSchema($collector);

    $result = $mapper->process([
        'code' => [new FakeExampleRule('first'), new FakeExampleRule('second')],
    ]);

    expect($result['fields']['code']->example)->toBe('first');
});

// region Object key constraints

final class FakeObjectShapeRule implements SelfDocumentingRule
{
    /**
     * @param null|array<array-key, mixed> $propertyNames
     */
    public function __construct(
        private readonly ?array $propertyNames = null,
        private readonly ?bool $additionalProperties = null,
        private readonly ?string $type = 'object',
    ) {}

    public function documentation(): RuleDocumentation
    {
        return new RuleDocumentation(
            type: $this->type,
            additionalProperties: $this->additionalProperties,
            // @phpstan-ignore argument.type (the tests pass what user code ignoring the type would)
            propertyNames: $this->propertyNames,
        );
    }
}

it('applies a self-documenting rule key allowlist to the field descriptor', function (): void {
    $collector = new ArrayFindingsCollector();
    $mapper = new ValidationRulesToSchema($collector);

    $field = $mapper->process([
        'meta' => [new FakeObjectShapeRule(propertyNames: ['a', 'b', 'c'])],
    ])['fields']['meta'];

    expect($field->type)
        ->toBe('object')
        ->and($field->propertyNames)->toBe(['a', 'b', 'c'])
        ->and($field->additionalProperties)->toBeNull()
        ->and($collector->all())->toBeEmpty();
});

it('applies a self-documenting rule additionalProperties flag to the field descriptor', function (
    bool $flag,
): void {
    $mapper = new ValidationRulesToSchema(new ArrayFindingsCollector());

    $field = $mapper->process([
        'meta' => [new FakeObjectShapeRule(additionalProperties: $flag)],
    ])['fields']['meta'];

    expect($field->additionalProperties)
        ->toBe($flag)
        ->and($field->propertyNames)->toBeNull();
})->with([false, true]);

it('leaves the key constraints unset for a rule that declares neither', function (): void {
    $mapper = new ValidationRulesToSchema(new ArrayFindingsCollector());

    $field = $mapper->process(['isbn' => [new FakeIsbnRule()]])['fields']['isbn'];

    expect($field->propertyNames)
        ->toBeNull()
        ->and($field->additionalProperties)->toBeNull();
});

it('does not overwrite a sibling rule\'s already-set key constraints', function (): void {
    $mapper = new ValidationRulesToSchema(new ArrayFindingsCollector());

    $field = $mapper->process([
        'meta' => [
            new FakeObjectShapeRule(propertyNames: ['first'], additionalProperties: true),
            new FakeObjectShapeRule(propertyNames: ['second'], additionalProperties: false),
        ],
    ])['fields']['meta'];

    expect($field->propertyNames)
        ->toBe(['first'])
        ->and($field->additionalProperties)->toBeTrue();
});

it('reads a key allowlist beside the array rule as an object, whatever the rule order', function (
    array $rules,
): void {
    $mapper = new ValidationRulesToSchema(new ArrayFindingsCollector());

    expect($mapper->process(['meta' => $rules])['fields']['meta']->type)->toBe('object');
})->with([
    'array rule first' => [['array', new FakeObjectShapeRule(propertyNames: ['a'])]],
    'array rule last' => [[new FakeObjectShapeRule(propertyNames: ['a']), 'array']],
    'rule declares no type' => [['array', new FakeObjectShapeRule(propertyNames: ['a'], type: null)]],
]);

it('keeps the array type when the rule closes the object without an allowlist', function (): void {
    $mapper = new ValidationRulesToSchema(new ArrayFindingsCollector());

    $field = $mapper->process([
        'meta' => ['array', new FakeObjectShapeRule(additionalProperties: false)],
    ])['fields']['meta'];

    expect($field->type)->toBe('array');
});

it('keeps a scalar sibling type beside a key allowlist', function (): void {
    $mapper = new ValidationRulesToSchema(new ArrayFindingsCollector());

    $field = $mapper->process([
        'meta' => ['string', new FakeObjectShapeRule(propertyNames: ['a'])],
    ])['fields']['meta'];

    expect($field->type)->toBe('string');
});

it('drops non-string property names and reports them', function (): void {
    $collector = new ArrayFindingsCollector();
    $mapper = new ValidationRulesToSchema($collector);

    $field = $mapper->process([
        'meta' => [new FakeObjectShapeRule(propertyNames: ['a', 1, null, ['nested'], 'b'])],
    ], sourceClass: 'App\\Http\\Requests\\StoreThing')['fields']['meta'];

    $findings = $collector->all();

    expect($field->propertyNames)
        ->toBe(['a', 'b'])
        ->and($findings)->toHaveCount(1)
        ->and($findings[0]->ruleId)->toBe('rule.invalid-property-name')
        ->and($findings[0]->context['rule_class'])->toBe(FakeObjectShapeRule::class);
});

it('emits no allowlist when every property name is invalid', function (): void {
    $collector = new ArrayFindingsCollector();
    $mapper = new ValidationRulesToSchema($collector);

    $field = $mapper->process([
        'meta' => ['array', new FakeObjectShapeRule(propertyNames: [1, 2])],
    ])['fields']['meta'];

    expect($field->propertyNames)
        ->toBeNull()
        ->and($field->type)->toBe('array')
        ->and($collector->all())->toHaveCount(1);
});

it('emits no allowlist and no finding for an empty property name list', function (): void {
    $collector = new ArrayFindingsCollector();
    $mapper = new ValidationRulesToSchema($collector);

    $field = $mapper->process([
        'meta' => [new FakeObjectShapeRule(propertyNames: [])],
    ])['fields']['meta'];

    expect($field->propertyNames)
        ->toBeNull()
        ->and($collector->all())->toBeEmpty();
});

it('lists a repeated property name once', function (): void {
    $mapper = new ValidationRulesToSchema(new ArrayFindingsCollector());

    $field = $mapper->process([
        'meta' => [new FakeObjectShapeRule(propertyNames: ['a', 'b', 'a'])],
    ])['fields']['meta'];

    expect($field->propertyNames)->toBe(['a', 'b']);
});

it('moves array size quantifiers to key counts under a key allowlist', function (
    array $rules,
    ?int $minimum,
    ?int $maximum,
): void {
    $mapper = new ValidationRulesToSchema(new ArrayFindingsCollector());

    $field = $mapper->process(['meta' => $rules])['fields']['meta'];

    expect($field->type)
        ->toBe('object')
        ->and($field->minProperties)->toBe($minimum)
        ->and($field->maxProperties)->toBe($maximum)
        ->and($field->minItems)->toBeNull()
        ->and($field->maxItems)->toBeNull();
})->with([
    'min' => [['array', 'min:1', new FakeObjectShapeRule(propertyNames: ['a', 'b'])], 1, null],
    'max' => [['array', 'max:2', new FakeObjectShapeRule(propertyNames: ['a', 'b'])], null, 2],
    'between' => [['array', 'between:1,2', new FakeObjectShapeRule(propertyNames: ['a', 'b'])], 1, 2],
    'size' => [['array', 'size:2', new FakeObjectShapeRule(propertyNames: ['a', 'b'])], 2, 2],
    'quantifier before the array rule' => [
        ['min:1', new FakeObjectShapeRule(propertyNames: ['a', 'b']), 'array'],
        1,
        null,
    ],
    'no quantifier' => [['array', new FakeObjectShapeRule(propertyNames: ['a', 'b'])], null, null],
]);

it('keeps array size quantifiers on a list', function (): void {
    $mapper = new ValidationRulesToSchema(new ArrayFindingsCollector());

    $field = $mapper->process(['meta' => ['array', 'min:1', 'max:2']])['fields']['meta'];

    expect($field->minItems)
        ->toBe(1)
        ->and($field->maxItems)->toBe(2)
        ->and($field->minProperties)->toBeNull()
        ->and($field->maxProperties)->toBeNull();
});

it('reads a wildcard rule under a key allowlist as the values of an object', function (): void {
    $mapper = new ValidationRulesToSchema(new ArrayFindingsCollector());

    $field = $mapper->process([
        'meta' => ['array', new FakeObjectShapeRule(propertyNames: ['a', 'b'])],
        'meta.*' => ['integer'],
    ])['fields']['meta'];

    expect($field->type)
        ->toBe('object')
        ->and($field->propertyNames)->toBe(['a', 'b'])
        ->and($field->items?->type)->toBe('integer');
});

it('still reads a wildcard rule as array elements without a key allowlist', function (): void {
    $mapper = new ValidationRulesToSchema(new ArrayFindingsCollector());

    $field = $mapper->process([
        'meta' => ['array', new FakeObjectShapeRule(additionalProperties: false)],
        'meta.*' => ['integer'],
    ])['fields']['meta'];

    expect($field->type)
        ->toBe('array')
        ->and($field->items?->type)->toBe('integer');
});

// `additionalProperties: false` exempts only keys named under `properties`, so beside an allowlist
// it would reject the allowlisted keys as well: the pair accepts nothing but `{}`.
it('emits the allowlist and no additionalProperties for a rule that returns both', function (): void {
    $collector = new ArrayFindingsCollector();
    $mapper = new ValidationRulesToSchema($collector);

    $field = $mapper->process([
        'meta' => [new FakeObjectShapeRule(propertyNames: ['a', 'b'], additionalProperties: false)],
    ])['fields']['meta'];

    $schema = new OpenApi\Annotations\Schema([]);
    $field->applyTo($schema);

    expect($schema->type)
        ->toBe('object')
        ->and($schema->propertyNames->enum)->toBe(['a', 'b'])
        ->and(OpenApi\Generator::isDefault($schema->additionalProperties))->toBeTrue()
        ->and($collector->all())->toBeEmpty();
});

// endregion
