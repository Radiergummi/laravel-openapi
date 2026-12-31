<?php

declare(strict_types=1);

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Dimensions;
use Illuminate\Validation\Rules\Email;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\NotIn;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Rules\Unique;
use Psr\Log\NullLogger;
use Radiergummi\OpenApi\Support\Extraction\FieldDescriptor;
use Radiergummi\OpenApi\Support\Extraction\ValidationRulesToSchema;
use Radiergummi\OpenApi\Support\Generator\ComponentSchemaRegistry;
use Radiergummi\OpenApi\Support\Generator\JsonSchemaFromType;

uses()->group('openapi');

/**
 * Inline fixture enums for the Rule::enum() coverage. Kept local — only this test file consumes
 * them, and they're trivial enough to avoid a separate fixture file.
 */
enum IntBackedFixtureEnum: int
{
    case First  = 1;
    case Second = 2;
    case Third  = 3;
}

enum StringBackedFixtureEnum: string
{
    case Draft     = 'draft';
    case Published = 'published';
    case Archived  = 'archived';
}

enum UnitFixtureEnum
{
    case Alpha;
    case Beta;
}

/**
 * A custom, non-introspectable rule object — stands in for app rules like Invoice Ninja's
 * `ValidCompanyQuantity`, used as a bare field value (`'field' => new BareFixtureRule()`).
 */
final class BareFixtureRule implements Illuminate\Contracts\Validation\ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void {}
}

beforeEach(function (): void {
    $this->mapper = new ValidationRulesToSchema();
});

/**
 * Helper: process a single-field rules array and return its FieldDescriptor.
 *
 * @param array<int, mixed>|string $rules
 */
function field(ValidationRulesToSchema $mapper, string|array $rules): FieldDescriptor
{
    $result = $mapper->process(['field' => $rules]);

    return $result['fields']['field'];
}

// region required / optional

it('sets required=true for the bare required rule', function (): void {
    $d = field($this->mapper, 'required');

    expect($d->required)->toBeTrue();
});

it('leaves required=null for required_with (conditional, no signal either way)', function (): void {
    $d = field($this->mapper, 'required_with:other');

    expect($d->required)->toBeNull();
});

it('leaves required=null for required_without', function (): void {
    $d = field($this->mapper, 'required_without:other');

    expect($d->required)->toBeNull();
});

it('leaves required=null for required_if', function (): void {
    $d = field($this->mapper, 'required_if:status,active');

    expect($d->required)->toBeNull();
});

it('sets nullable=true but does NOT touch required for nullable rule (OAPI-003)', function (): void {
    $d = field($this->mapper, 'nullable');

    expect($d->nullable)->toBeTrue()
        ->and($d->required)->toBeNull();
});

it('keeps required=true when nullable follows required (OAPI-003)', function (): void {
    $d = field($this->mapper, ['required', 'nullable']);

    expect($d->required)->toBeTrue()
        ->and($d->nullable)->toBeTrue();
});

it('keeps required=true when required follows nullable (OAPI-003, rule order)', function (): void {
    $d = field($this->mapper, ['nullable', 'required']);

    expect($d->required)->toBeTrue()
        ->and($d->nullable)->toBeTrue();
});

it('sets required=false for sometimes rule', function (): void {
    $d = field($this->mapper, 'sometimes');

    expect($d->required)->toBeFalse();
});

it('is not required when a conditional rule admits an absent key', function (array $rules): void {
    expect(field($this->mapper, $rules)->required)->toBeFalse();
})->with([
    'sometimes after required' => [['required', Rule::when(true, ['sometimes']), 'integer']],
    'sometimes before required' => [[Rule::when(true, ['sometimes']), 'required', 'integer']],
    'sometimes in the default rules' => [['required', Rule::when(false, [], 'sometimes')]],
    'sometimes in Rule::unless()' => [['required', Rule::unless(false, ['sometimes'])]],
    'sometimes in array form' => [['required', Rule::when(true, [['sometimes']])]],
    'exclude before required' => [[Rule::when(true, ['exclude']), 'required', 'integer']],
    'exclude before present' => [[Rule::when(true, 'exclude'), 'present']],
]);

it('stays required when a conditional rule does not admit an absent key', function (array $rules): void {
    expect(field($this->mapper, $rules)->required)->toBeTrue();
})->with([
    'exclude after required' => [['required', Rule::when(true, ['exclude'])]],
    'exclude after required in the same branch' => [[Rule::when(true, ['required', 'exclude']), 'required']],
    'an unrelated conditional rule' => [['required', Rule::when(true, ['max:5'])]],
    'sometimes as an argument' => [['required', Rule::when(true, [['in', 'sometimes']])]],
]);

it('evaluates neither the condition nor closure rules to decide presence', function (): void {
    $throw = static fn(): never => throw new RuntimeException('must not evaluate');

    expect(field($this->mapper, ['required', Rule::when($throw, ['sometimes'])])->required)->toBeFalse()
        ->and(field($this->mapper, ['required', Rule::when(true, $throw)])->required)->toBeTrue();
});

it('sets required=true but NOT nullable for present rule (OAPI-007)', function (): void {
    $d = field($this->mapper, 'present');

    expect($d->required)->toBeTrue()
        ->and($d->nullable)->toBeFalse();
});

// endregion

// region Type mapping

it('maps the rule to the expected type', function (string $rule, string $type): void {
    expect(field($this->mapper, $rule)->type)->toBe($type);
})->with([
    'string'    => ['string', 'string'],
    'integer'   => ['integer', 'integer'],
    'int'       => ['int', 'integer'],
    'numeric'   => ['numeric', 'number'],
    'decimal'   => ['decimal:2', 'number'],
    'boolean'   => ['boolean', 'boolean'],
    'bool'      => ['bool', 'boolean'],
    'array'     => ['array', 'array'],
]);

// endregion

// region Format mapping

it('maps email rule to format=email', function (): void {
    $d = field($this->mapper, 'email');

    expect($d->type)->toBe('string')
        ->and($d->format)->toBe('email');
});

it('maps url rule to format=uri', function (): void {
    $d = field($this->mapper, 'url');

    expect($d->type)->toBe('string')
        ->and($d->format)->toBe('uri');
});

it('maps url:http,https rule to format=uri (ignores protocol list)', function (): void {
    $d = field($this->mapper, 'url:http,https');

    expect($d->format)->toBe('uri');
});

it('maps uuid rule to format=uuid', function (): void {
    $d = field($this->mapper, 'uuid');

    expect($d->type)->toBe('string')
        ->and($d->format)->toBe('uuid');
});

it('maps ip rule to format=ip', function (): void {
    $d = field($this->mapper, 'ip');

    expect($d->format)->toBe('ip');
});

it('maps ipv4 rule to format=ipv4', function (): void {
    $d = field($this->mapper, 'ipv4');

    expect($d->format)->toBe('ipv4');
});

it('maps ipv6 rule to format=ipv6', function (): void {
    $d = field($this->mapper, 'ipv6');

    expect($d->format)->toBe('ipv6');
});

it('maps date rule to format=date (OAPI-006)', function (): void {
    $d = field($this->mapper, 'date');

    expect($d->type)->toBe('string')
        ->and($d->format)->toBe('date');
});

it('maps date_format:Y-m-d to format=date (OAPI-006)', function (): void {
    $d = field($this->mapper, 'date_format:Y-m-d');

    expect($d->format)->toBe('date');
});

it('maps date_format:H:i:s to format=time (OAPI-006)', function (): void {
    $d = field($this->mapper, 'date_format:H:i:s');

    expect($d->format)->toBe('time');
});

it('maps date_format:Y-m-d H:i:s (datetime) to format=date-time (OAPI-006)', function (): void {
    $d = field($this->mapper, 'date_format:Y-m-d H:i:s');

    expect($d->format)->toBe('date-time');
});

it('maps ISO-8601 date_format to format=date-time (OAPI-006)', function (): void {
    $d = field($this->mapper, 'date_format:Y-m-d\TH:i:sP');

    expect($d->format)->toBe('date-time');
});

// endregion

// region File rules

it('maps file rule to type=string, format=binary, isFile=true', function (): void {
    $d = field($this->mapper, 'file');

    expect($d->type)->toBe('string')
        ->and($d->format)->toBe('binary')
        ->and($d->isFile)->toBeTrue();
});

it('maps image rule to type=string, format=binary, isFile=true', function (): void {
    $d = field($this->mapper, 'image');

    expect($d->type)->toBe('string')
        ->and($d->format)->toBe('binary')
        ->and($d->isFile)->toBeTrue();
});

// endregion

// region min / max — string context (default)

it('maps max:N on string type to maxLength', function (): void {
    $d = field($this->mapper, 'string|max:250');

    expect($d->maxLength)->toBe(250)
        ->and($d->maximum)->toBeNull();
});

it('maps min:N on string type to minLength', function (): void {
    $d = field($this->mapper, 'string|min:3');

    expect($d->minLength)->toBe(3);
});

it('maps max:N on integer type to maximum', function (): void {
    $d = field($this->mapper, 'integer|max:100');

    expect($d->maximum)->toBe(100)
        ->and($d->maxLength)->toBeNull();
});

it('maps min:N on numeric type to minimum', function (): void {
    $d = field($this->mapper, 'numeric|min:0');

    expect($d->minimum)->toBe(0);
});

it('maps min/max on array type to minItems/maxItems', function (): void {
    $d = field($this->mapper, 'array|min:1|max:5');

    expect($d->minItems)->toBe(1)
        ->and($d->maxItems)->toBe(5);
});

// endregion

// region between / size

it('maps between:a,b to min and max', function (): void {
    $d = field($this->mapper, 'string|between:5,20');

    expect($d->minLength)->toBe(5)
        ->and($d->maxLength)->toBe(20);
});

it('maps size:N to minLength=maxLength=N for strings', function (): void {
    $d = field($this->mapper, 'string|size:10');

    expect($d->minLength)->toBe(10)
        ->and($d->maxLength)->toBe(10);
});

// endregion

// region digits / digits_between

it('maps digits:N to type=string and pattern (Bug 4: digits allows leading zeros)', function (): void {
    $d = field($this->mapper, 'digits:6');

    expect($d->type)->toBe('string')
        ->and($d->pattern)->toBe('^\\d{6}$');
});

it('maps digits_between:a,b to type=string and pattern (Bug 4: digits allows leading zeros)', function (): void {
    $d = field($this->mapper, 'digits_between:4,8');

    expect($d->type)->toBe('string')
        ->and($d->pattern)->toBe('^\\d{4,8}$');
});

// endregion

// region regex

it('strips slash delimiters from regex rule', function (): void {
    $d = field($this->mapper, 'regex:/^[a-z]+$/i');

    expect($d->pattern)->toBe('^[a-z]+$');
});

it('strips brace delimiters from regex rule', function (): void {
    $d = field($this->mapper, 'regex:{^foo}');

    expect($d->pattern)->toBe('^foo');
});

it('silently drops an unparseable regex', function (): void {
    $d = field($this->mapper, 'regex:');

    expect($d->pattern)->toBeNull();
});

it('silently drops a bare regex rule with no colon (bug: strpos false cast to 0 caused substr corruption)', function (): void {
    // Rule string "regex" (no colon, no arg) makes strpos() return false. (int) false === 0,
    // so substr($raw, 0 + 1) = "egex" was used as the pattern body instead of short-circuiting,
    // emitting a garbage pattern.
    $d = field($this->mapper, 'regex');

    expect($d->pattern)->toBeNull();
});

// endregion

// region in

it('maps in:a,b,c to enum', function (): void {
    $d = field($this->mapper, 'in:draft,published,archived');

    expect($d->enum)->toBe(['draft', 'published', 'archived']);
});

it('maps Rule::in() object to enum', function (): void {
    $d = field($this->mapper, [new In(['foo', 'bar'])]);

    expect($d->enum)->toBe(['foo', 'bar']);
});

it('preserves comma-containing values in Rule::in() without splitting them (OAPI-009)', function (): void {
    $d = field($this->mapper, [new In(['a,b', 'c'])]);

    expect($d->enum)->toBe(['a,b', 'c']);
});

it('coerces numeric string values in in: rule to integers', function (): void {
    $d = field($this->mapper, 'in:20,50');

    expect($d->enum)->toBe([20, 50]);
});

it('keeps non-numeric string values in in: rule as strings', function (): void {
    $d = field($this->mapper, 'in:20,foo,50');

    expect($d->enum)->toBe([20, 'foo', 50]);
});

it('preserves integer values in Rule::in() object', function (): void {
    $d = field($this->mapper, [new In([20, 50])]);

    expect($d->enum)->toBe([20, 50]);
});

it('preserves float values in Rule::in() object', function (): void {
    $d = field($this->mapper, [new In([1.5, 2.5])]);

    expect($d->enum)->toBe([1.5, 2.5]);
});

it('preserves mixed int and string values in Rule::in() object', function (): void {
    $d = field($this->mapper, [new In([1, 'two', 3])]);

    expect($d->enum)->toBe([1, 'two', 3]);
});

it('coerces float values in the in: rule to floats', function (): void {
    $d = field($this->mapper, 'in:1.5,2.5');

    expect($d->enum)->toBe([1.5, 2.5]);
});

it('preserves comma- and quote-containing values from a Rule::in() object', function (): void {
    // In::__toString() emits RFC-4180 quoted CSV; str_getcsv must round-trip embedded separators
    // and escaped quotes without reflecting into internals.
    $d = field($this->mapper, [new In(['a,b', 'say "hi"', 'c'])]);

    expect($d->enum)->toBe(['a,b', 'say "hi"', 'c']);
});

// endregion

// region bare rule object as a field value (not wrapped in an array)

it('treats a bare Rule object field value identically to a single-element array', function (): void {
    // Laravel allows `'field' => new SomeRule`, not only `'field' => [new SomeRule]`.
    // Regression: process() type-erred on the bare object (InvoiceNinja StoreCompanyRequest).
    $bare    = $this->mapper->process(['field' => new In(['foo', 'bar'])]);
    $wrapped = $this->mapper->process(['field' => [new In(['foo', 'bar'])]]);

    expect($bare['fields']['field']->enum)
        ->toBe(['foo', 'bar'])
        ->and($bare['fields']['field']->enum)->toBe($wrapped['fields']['field']->enum);
});

it('does not throw on a bare custom ValidationRule object field value', function (): void {
    // The InvoiceNinja crash: `$rules['name'] = new ValidCompanyQuantity()`.
    $result = $this->mapper->process(['name' => new BareFixtureRule()]);

    expect($result['fields'])->toHaveKey('name');
});

it('handles a bare Rule object on a dotted foo.* key (no throw, nests into array items)', function (): void {
    $result = $this->mapper->process(['tags.*' => new BareFixtureRule()]);

    expect($result['fields'])->toHaveKey('tags')
        ->and($result['fields']['tags']->type)->toBe('array')
        ->and($result['fields']['tags']->items)->not->toBeNull();
});

// endregion

// region Type inference from in: / Rule::in() / Rule::enum() value sets

it('infers type=integer from an all-integer in: value set', function (): void {
    expect(field($this->mapper, 'in:20,50')->type)->toBe('integer');
});

it('infers type=number from a mixed int/float in: value set', function (): void {
    expect(field($this->mapper, 'in:1,2.5')->type)->toBe('number');
});

it('infers type=string from an all-string in: value set', function (): void {
    expect(field($this->mapper, 'in:draft,published')->type)->toBe('string');
});

it('leaves type unset for a mixed-type in: value set', function (): void {
    expect(field($this->mapper, 'in:20,foo')->type)->toBeNull();
});

it('does not override an explicit type rule with in: type inference', function (): void {
    expect(field($this->mapper, 'string|in:1,2,3')->type)->toBe('string');
});

// endregion

// region Rule::enum() — OAPI-002 / OAPI-005

it('maps Rule::enum() of a string-backed enum to type=string + enum values', function (): void {
    $d = field($this->mapper, [new Enum(StringBackedFixtureEnum::class)]);

    expect($d->type)->toBe('string')
        ->and($d->enum)->toBe(['draft', 'published', 'archived']);
});

it('maps Rule::enum() of an int-backed enum to type=integer + integer enum values (OAPI-005)', function (): void {
    $d = field($this->mapper, [new Enum(IntBackedFixtureEnum::class)]);

    expect($d->type)->toBe('integer')
        ->and($d->enum)->toBe([1, 2, 3]);
});

it('maps Rule::enum() of a plain UnitEnum to case names', function (): void {
    $d = field($this->mapper, [new Enum(UnitFixtureEnum::class)]);

    expect($d->type)->toBe('string')
        ->and($d->enum)->toBe(['Alpha', 'Beta']);
});

it('honors only() on Rule::enum()', function (): void {
    $rule = Rule::enum(StringBackedFixtureEnum::class)->only([StringBackedFixtureEnum::Draft]);
    $d    = field($this->mapper, [$rule]);

    expect($d->enum)->toBe(['draft']);
});

it('honors except() on Rule::enum()', function (): void {
    $rule = Rule::enum(StringBackedFixtureEnum::class)->except([StringBackedFixtureEnum::Archived]);
    $d    = field($this->mapper, [$rule]);

    expect($d->enum)->toBe(['draft', 'published']);
});

// endregion

// region Rule::enum() → shared reusable component ($ref) — #35

/** Builds a mapper wired to a registry so full-set backed enums are promoted to components. */
function wiredMapper(ComponentSchemaRegistry $registry): ValidationRulesToSchema
{
    return new ValidationRulesToSchema(
        schemaFromType: new JsonSchemaFromType(new NullLogger(), $registry),
    );
}

it('promotes a full-set Rule::enum() to a shared component $ref when wired (#35)', function (): void {
    $registry = new ComponentSchemaRegistry();
    $d        = field(wiredMapper($registry), [new Enum(StringBackedFixtureEnum::class)]);

    $component = json_decode(
        json_encode(collect($registry->all())->firstWhere('schema', 'StringBackedFixtureEnum')),
        true,
    );

    expect($d->ref)->toBe('#/components/schemas/StringBackedFixtureEnum')
        ->and($d->enum)->toBeNull()
        ->and($component['type'])->toBe('string')
        ->and($component['enum'])->toBe(['draft', 'published', 'archived']);
});

it('keeps an only() subset inline rather than referencing the full component (#35)', function (): void {
    $registry = new ComponentSchemaRegistry();
    $rule     = Rule::enum(StringBackedFixtureEnum::class)->only([StringBackedFixtureEnum::Draft]);
    $d        = field(wiredMapper($registry), [$rule]);

    expect($d->ref)->toBeNull()
        ->and($d->enum)->toBe(['draft'])
        ->and($registry->all())->toBe([]);
});

it('keeps an except() subset inline rather than referencing the full component (#35)', function (): void {
    $registry = new ComponentSchemaRegistry();
    $rule     = Rule::enum(StringBackedFixtureEnum::class)->except([StringBackedFixtureEnum::Archived]);
    $d        = field(wiredMapper($registry), [$rule]);

    expect($d->ref)->toBeNull()
        ->and($d->enum)->toBe(['draft', 'published'])
        ->and($registry->all())->toBe([]);
});

it('keeps a unit enum inline — only backed enums become components (#35)', function (): void {
    $registry = new ComponentSchemaRegistry();
    $d        = field(wiredMapper($registry), [new Enum(UnitFixtureEnum::class)]);

    expect($d->ref)->toBeNull()
        ->and($d->enum)->toBe(['Alpha', 'Beta'])
        ->and($registry->all())->toBe([]);
});

// endregion

// region Rule-order independence — OAPI-004

it('routes min/max to minItems/maxItems when array is declared AFTER (OAPI-004)', function (): void {
    $d = field($this->mapper, ['min:1', 'max:5', 'array']);

    expect($d->minItems)->toBe(1)
        ->and($d->maxItems)->toBe(5)
        ->and($d->minLength)->toBeNull()
        ->and($d->maxLength)->toBeNull();
});

it('routes min/max to minimum/maximum when integer is declared AFTER (OAPI-004)', function (): void {
    $d = field($this->mapper, ['min:0', 'max:100', 'integer']);

    expect($d->minimum)->toBe(0)
        ->and($d->maximum)->toBe(100)
        ->and($d->minLength)->toBeNull()
        ->and($d->maxLength)->toBeNull();
});

it('routes between to minItems/maxItems regardless of order', function (): void {
    $d = field($this->mapper, ['between:1,5', 'array']);

    expect($d->minItems)->toBe(1)
        ->and($d->maxItems)->toBe(5);
});

it('routes size to minItems=maxItems regardless of order', function (): void {
    $d = field($this->mapper, ['size:3', 'array']);

    expect($d->minItems)->toBe(3)
        ->and($d->maxItems)->toBe(3);
});

it('maps size:N on integer type to minimum=maximum=N (bug: was emitting minLength/maxLength)', function (): void {
    $d = field($this->mapper, 'integer|size:5');

    expect($d->minimum)->toBe(5)
        ->and($d->maximum)->toBe(5)
        ->and($d->minLength)->toBeNull()
        ->and($d->maxLength)->toBeNull();
});

it('maps size:N on numeric type to minimum=maximum=N (bug: was emitting minLength/maxLength)', function (): void {
    $d = field($this->mapper, 'numeric|size:10');

    expect($d->minimum)->toBe(10)
        ->and($d->maximum)->toBe(10)
        ->and($d->minLength)->toBeNull()
        ->and($d->maxLength)->toBeNull();
});

// endregion

// region String vs array form

it('accepts pipe-separated string form', function (): void {
    $d = field($this->mapper, 'required|string|max:100');

    expect($d->required)->toBeTrue()
        ->and($d->type)->toBe('string')
        ->and($d->maxLength)->toBe(100);
});

it('accepts array form with same results', function (): void {
    $d = field($this->mapper, ['required', 'string', 'max:100']);

    expect($d->required)->toBeTrue()
        ->and($d->type)->toBe('string')
        ->and($d->maxLength)->toBe(100);
});

// endregion

// region Dotted keys

it('nests a dotted object key into the parent object properties', function (): void {
    $result = $this->mapper->process([
        'name'         => 'required|string',
        'address.city' => 'required|string',
    ]);

    $address = $result['fields']['address'];

    expect($result['fields'])->toHaveKey('name')
        ->and($result['fields'])->not->toHaveKey('address.city')
        ->and($address->type)->toBe('object')
        ->and($address->properties)->toHaveKey('city')
        ->and($address->properties['city']->type)->toBe('string')
        ->and($address->properties['city']->required)->toBeTrue();
});

it('nests a wildcard key into array-of-object items', function (): void {
    $result = $this->mapper->process([
        'items.*.price' => 'numeric',
    ]);

    $items = $result['fields']['items'];

    expect($items->type)->toBe('array')
        ->and($items->items)->not->toBeNull()
        ->and($items->items->type)->toBe('object')
        ->and($items->items->properties)->toHaveKey('price')
        ->and($items->items->properties['price']->type)->toBe('number');
});

it('composes a deep mixed path (items.*.address.city) into array-of-object with a nested object', function (): void {
    $result = $this->mapper->process([
        'items.*.address.city' => 'string',
    ]);

    $items   = $result['fields']['items'];
    $element = $items->items;
    $address = $element->properties['address'];

    expect($items->type)->toBe('array')
        ->and($element->type)->toBe('object')
        ->and($address->type)->toBe('object')
        ->and($address->properties)->toHaveKey('city')
        ->and($address->properties['city']->type)->toBe('string');
});

it('lets a wildcard key win the type over a conflicting scalar rule on the parent', function (): void {
    // `a => 'string'` and `a.*.b => 'integer'` conflict: in Laravel `a.*` means `a` is a list, so
    // the wildcard's array shape wins over the parent's scalar `string` rule (#271). The parent
    // must not emit `type: string` with `items` grafted on.
    $result = $this->mapper->process([
        'a'       => 'string',
        'a.*.b'   => 'integer',
    ]);

    $a = $result['fields']['a'];

    expect($a->type)->toBe('array')
        ->and($a->items)->not->toBeNull()
        ->and($a->items->type)->toBe('object')
        ->and($a->items->properties)->toHaveKey('b')
        ->and($a->items->properties['b']->type)->toBe('integer');
});

it('merges a parent rule with its nested children on one descriptor', function (): void {
    $result = $this->mapper->process([
        'address'      => 'required',
        'address.city' => 'string',
    ]);

    $address = $result['fields']['address'];

    expect($address->required)->toBeTrue()
        ->and($address->properties)->toHaveKey('city');
});

// endregion

// region Unknown rules are ignored silently

it('ignores unknown rules without throwing', function (): void {
    $d = field($this->mapper, 'string|custom_rule|another_unknown:arg');

    expect($d->type)->toBe('string');
});

// These rules are declined in #83 — `lowercase`/`uppercase` only map to a lossy ASCII pattern
// (accepts multibyte uppercase), and `current_password` is a server-side auth check with no
// schema shape. This pins their silent-ignore contract so any future change is visible.
it('currently drops rules that have no constraint mapping (declined in #83)', function (string $rule): void {
    $d = field($this->mapper, "string|{$rule}");

    expect($d->type)->toBe('string')
        ->and($d->format)->toBeNull()
        ->and($d->pattern)->toBeNull()
        ->and($d->minimum)->toBeNull()
        ->and($d->maximum)->toBeNull()
        ->and($d->minLength)->toBeNull()
        ->and($d->maxLength)->toBeNull();
})->with([
    'lowercase',
    'uppercase',
    'current_password',
]);

// endregion

// region multiple_of / active_url / mac_address / hex_color — newly mapped in #83

it('maps multiple_of:N (integer arg) to an integer multipleOf', function (): void {
    $d = field($this->mapper, 'integer|multiple_of:5');

    expect($d->multipleOf)->toBe(5);
});

it('maps multiple_of:N (decimal arg) to a float multipleOf', function (): void {
    $d = field($this->mapper, 'numeric|multiple_of:0.5');

    expect($d->multipleOf)->toBe(0.5);
});

it('maps active_url to format=uri (consistent with url)', function (): void {
    $d = field($this->mapper, 'active_url');

    expect($d->type)->toBe('string')
        ->and($d->format)->toBe('uri');
});

it('maps mac_address to a MAC-address pattern', function (): void {
    $d = field($this->mapper, 'mac_address');

    expect($d->type)->toBe('string')
        ->and($d->pattern)->toBe('^([0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}$');
});

it('maps hex_color to a hex-color pattern', function (): void {
    $d = field($this->mapper, 'hex_color');

    expect($d->type)->toBe('string')
        ->and($d->pattern)->toBe('^#?[0-9a-fA-F]{6}$');
});

// endregion

// region normaliseIndexedPaths

it('normalises a single numeric segment to *', function (): void {
    $result = $this->mapper->normaliseIndexedPaths(['tags.0' => ['string']]);

    expect($result)->toHaveKey('tags.*')
        ->and($result)->not->toHaveKey('tags.0');
});

it('normalises a numeric segment in the middle of a path', function (): void {
    $result = $this->mapper->normaliseIndexedPaths(['items.0.price' => ['numeric']]);

    expect($result)->toHaveKey('items.*.price')
        ->and($result)->not->toHaveKey('items.0.price');
});

it('leaves non-numeric dotted paths unchanged', function (): void {
    $result = $this->mapper->normaliseIndexedPaths(['address.street' => ['string']]);

    expect($result)->toHaveKey('address.street');
});

it('leaves top-level keys unchanged', function (): void {
    $result = $this->mapper->normaliseIndexedPaths(['name' => ['required', 'string']]);

    expect($result)->toHaveKey('name');
});

it('merges colliding paths after normalisation', function (): void {
    // Two numeric indices normalise to the same wildcard path — rules are merged.
    $result = $this->mapper->normaliseIndexedPaths([
        'tags.0' => ['string'],
        'tags.1' => ['string', 'max:50'],
    ]);

    expect($result)->toHaveKey('tags.*')
        ->and($result['tags.*'])->toContain('string')
        ->and($result['tags.*'])->toContain('max:50');
});

it('is idempotent on already-wildcarded paths', function (): void {
    $input  = ['tags.*' => ['string', 'max:50']];
    $result = $this->mapper->normaliseIndexedPaths($input);

    expect($result)->toBe($input);
});

it('does not throw when a colliding path carries a Closure rule', function (): void {
    // A Closure is a valid Laravel rule form. Two numeric indices normalize to the same wildcard
    // — the merge must not throw a TypeError when $incoming is a Closure.
    $closure = static fn($attribute, $value, $fail) => null;

    $result = $this->mapper->normaliseIndexedPaths([
        'tags.0' => ['string'],
        'tags.1' => $closure,
    ]);

    expect($result)->toHaveKey('tags.*');
});

// endregion

// region Password rule object (OAPI-030)

it('maps Password::min(8) to type=string, format=password, minLength=8', function (): void {
    $d = field($this->mapper, [Password::min(8)]);

    expect($d->type)->toBe('string')
        ->and($d->format)->toBe('password')
        ->and($d->minLength)->toBe(8)
        ->and($d->maxLength)->toBeNull();
});

it('maps Password::min(8)->max(64) to minLength=8 and maxLength=64', function (): void {
    $d = field($this->mapper, [Password::min(8)->max(64)]);

    expect($d->minLength)->toBe(8)
        ->and($d->maxLength)->toBe(64);
});

it('maps Password with letters() and numbers() to a description mentioning both', function (): void {
    $d = field($this->mapper, [Password::min(8)->letters()->numbers()]);

    expect($d->description)->toContain('letters')
        ->and($d->description)->toContain('numbers');
});

it('maps Password with mixedCase() to a description mentioning mixed case', function (): void {
    $d = field($this->mapper, [Password::min(8)->mixedCase()]);

    expect($d->description)->toContain('mixed case');
});

it('maps Password with symbols() to a description mentioning symbols', function (): void {
    $d = field($this->mapper, [Password::min(8)->symbols()]);

    expect($d->description)->toContain('symbols');
});

it('maps Password with uncompromised() to a description mentioning data breaches', function (): void {
    $d = field($this->mapper, [Password::min(8)->uncompromised()]);

    expect($d->description)->toContain('data breaches');
});

it('emits no description when Password has no character-class requirements', function (): void {
    $d = field($this->mapper, [Password::min(8)]);

    expect($d->description)->toBeNull();
});

// endregion

// region File / ImageFile rule object

// File and ImageFile expose no public accessor and no __toString(); their mimetype/size/dimension
// constraints live in protected state. Extraction consumes only the public `instanceof` marker
// (the field is a binary upload) and deliberately does NOT reflect into framework internals — so
// no description is produced for File-level constraints.

it('maps File::types([pdf,docx]) to type=string, format=binary, isFile=true', function (): void {
    $d = field($this->mapper, [File::types(['pdf', 'docx'])]);

    expect($d->type)->toBe('string')
        ->and($d->format)->toBe('binary')
        ->and($d->isFile)->toBeTrue();
});

it('does not extract a description from a File rule (no public accessor)', function (): void {
    $d = field($this->mapper, [File::types(['pdf', 'docx'])->max(1024)]);

    expect($d->description)->toBeNull();
});

it('maps a bare File rule to type=string, format=binary, isFile=true with no description', function (): void {
    $d = field($this->mapper, [new File()]);

    expect($d->type)->toBe('string')
        ->and($d->format)->toBe('binary')
        ->and($d->isFile)->toBeTrue()
        ->and($d->description)->toBeNull();
});

it('maps File::image() to type=string, format=binary, isFile=true', function (): void {
    $d = field($this->mapper, [File::image()]);

    expect($d->type)->toBe('string')
        ->and($d->format)->toBe('binary')
        ->and($d->isFile)->toBeTrue();
});

it('does not extract a description from an ImageFile rule with embedded dimensions', function (): void {
    $dims = new Dimensions()->width(800)->height(600);
    $d    = field($this->mapper, [File::image()->dimensions($dims)]);

    expect($d->description)->toBeNull();
});

// endregion

// region Dimensions rule object standalone (OAPI-030)

it('maps standalone Dimensions rule to type=string, format=binary, isFile=true', function (): void {
    $d = field($this->mapper, [new Dimensions()->width(100)->height(100)]);

    expect($d->type)->toBe('string')
        ->and($d->format)->toBe('binary')
        ->and($d->isFile)->toBeTrue();
});

it('maps standalone Dimensions rule to a description with dimension constraints', function (): void {
    $d = field($this->mapper, [new Dimensions()->minWidth(200)->maxWidth(800)]);

    expect($d->description)->toContain('min width=200')
        ->and($d->description)->toContain('max width=800');
});

it('maps Dimensions::ratio() to a description mentioning aspect ratio', function (): void {
    $d = field($this->mapper, [new Dimensions()->ratio(1.777)]);

    expect($d->description)->toContain('aspect ratio');
});

// endregion

// region Stock Laravel Rule\* factory objects (dogfooding 2026-05-29 p1-stock-laravel-rule-classes-unhandled)

it('maps a bare Email rule object to type=string, format=email', function (): void {
    $d = field($this->mapper, [new Email()]);

    expect($d->type)->toBe('string')
        ->and($d->format)->toBe('email');
});

it('notes Email::validateMxRecord() in the description', function (): void {
    $d = field($this->mapper, [new Email()->validateMxRecord()]);

    expect($d->format)->toBe('email')
        ->and($d->description)->toContain('MX');
});

it('maps an Exists rule object to a description referencing the constrained table.column', function (): void {
    $d = field($this->mapper, [new Exists('users', 'id')]);

    expect($d->description)->toContain('exist')
        ->and($d->description)->toContain('users')
        ->and($d->description)->toContain('id');
});

it('maps a Unique rule object to a description referencing the constrained table.column', function (): void {
    $d = field($this->mapper, [new Unique('users', 'email')]);

    expect($d->description)->toContain('unique')
        ->and($d->description)->toContain('users')
        ->and($d->description)->toContain('email');
});

it('maps a NotIn rule object to a description listing the disallowed values', function (): void {
    $d = field($this->mapper, [new NotIn(['admin', 'root'])]);

    expect($d->description)->toContain('admin')
        ->and($d->description)->toContain('root');
});

// endregion

// region Wildcard rule keys (dogfooding 2026-05-29 p1-wildcard-rule-key-emits-asterisk-property)

it('treats a bare "*" rule key as additionalProperties, not as a property named "*"', function (): void {
    $result = $this->mapper->process(['*' => ['required', 'uuid']]);

    expect($result['fields'])->not->toHaveKey('*')
        ->and($result['additionalPropertiesField'])->not->toBeNull()
        ->and($result['additionalPropertiesField']->type)->toBe('string')
        ->and($result['additionalPropertiesField']->format)->toBe('uuid');
});

it('does not set additionalPropertiesField when no bare "*" key is present', function (): void {
    $result = $this->mapper->process(['name' => ['required', 'string']]);

    expect($result['additionalPropertiesField'])->toBeNull();
});

it('nests foo.* into array items even when the parent foo is not separately declared', function (): void {
    $result = $this->mapper->process(['attachments.*' => 'file']);

    expect($result['fields'])->toHaveKey('attachments')
        ->and($result['fields']['attachments']->type)->toBe('array')
        ->and($result['fields']['attachments']->items)->not->toBeNull()
        ->and($result['fields']['attachments']->items->isFile)->toBeTrue();
});

// endregion
