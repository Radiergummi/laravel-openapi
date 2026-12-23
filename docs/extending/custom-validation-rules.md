# Custom validation rules

When you write a custom Laravel `Rule` or `ValidationRule` class, the OpenAPI generator cannot
infer any schema constraint from it. By default, the unknown rule object is silently skipped and
a `rule.unknown` lint finding is emitted.

Implement the `SelfDocumentingRule` interface to declare the schema constraint the rule
represents:

```php
use Illuminate\Contracts\Validation\ValidationRule;
use Radiergummi\OpenApi\Contracts\Extraction\SelfDocumentingRule;
use Radiergummi\OpenApi\Support\Extraction\RuleDocumentation;

final class IsbnRule implements ValidationRule, SelfDocumentingRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // … your validation logic …
    }

    public function documentation(): RuleDocumentation
    {
        return new RuleDocumentation(
            description: 'ISBN-10 or ISBN-13 with optional hyphens.',
            type: 'string',
            pattern: '^(\\d{9}[\\dX]|\\d{13})$',
        );
    }
}
```

The rule above causes the generator to set `type: string` and `pattern: …` on the corresponding
property schema, and appends the description text.

## Gap-filling semantics

Rule self-documentation **fills gaps** — it does not overwrite a constraint already set by
another rule on the same field. If a sibling rule (e.g., `'string'`) has already established
`type: string`, `SelfDocumentingRule::documentation()` returning `type: 'string'` is a no-op for
that field. The same applies to every other field (`format`, `pattern`, `enum`,
`minLength`/`maxLength`, `minimum`/`maximum`, `example`, `additionalProperties`,
`propertyNames`).

`description`, however, is always appended rather than replaced, so a rule can add extra
human-readable context alongside an already-derived description.

## Available fields

| Field | Type | Notes |
|---|---|---|
| `description` | `string\|null` | Appended to any pre-existing description. |
| `type` | `string\|null` | `string`, `integer`, `number`, `boolean`, `array`. |
| `format` | `string\|null` | e.g., `date`, `uuid`, `email`. |
| `pattern` | `string\|null` | ECMA regex pattern (no delimiter). |
| `enum` | `list<string\|int\|float>\|null` | Allowed values. |
| `minLength` | `int\|null` | Minimum string length. |
| `maxLength` | `int\|null` | Maximum string length. |
| `minimum` | `int\|float\|null` | Numeric minimum. |
| `maximum` | `int\|float\|null` | Numeric maximum. |
| `example` | `mixed` | A concrete example value (e.g., `'978-3-16-148410-0'`). Written only when no example is set yet. |
| `additionalProperties` | `bool\|null` | `false` closes an object against keys its `properties` do not name. See [Object key constraints](#object-key-constraints). |
| `propertyNames` | `list<string>\|null` | The allowed keys of an object, emitted as `propertyNames: { enum: […] }`. |

`minItems` and `maxItems` are intentionally absent: array-typed custom rules are best served by combining the built-in `array` rule with `min`/`max`/`size` rules on the array field itself, rather than embedding array-length constraints inside a custom rule object.

## Object key constraints

A rule that restricts which keys an array may carry documents them with `propertyNames`:

```php
final readonly class KeysIn implements ValidationRule, SelfDocumentingRule
{
    /** @param list<string> $keys */
    public function __construct(private array $keys) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (array_diff_key($value, array_flip($this->keys)) !== []) {
            $fail('The :attribute field contains keys that are not allowed.');
        }
    }

    public function documentation(): RuleDocumentation
    {
        return new RuleDocumentation(type: 'object', propertyNames: $this->keys);
    }
}
```

`'dimensions' => ['array', new KeysIn(['width', 'height'])]` then generates:

```yaml
dimensions:
  type: object
  propertyNames:
    enum: [width, height]
```

- **`propertyNames` closes the object by itself.** Every key has to be one of the listed names, so
  nothing else is needed to express "these keys, nothing else".
- **The field becomes an `object` even beside Laravel's `array` rule**, which accepts a keyed array
  as readily as a list: only a keyed one can satisfy a key allowlist. A sibling scalar type
  (`string`, `integer`, …) is left alone. One consequence: an empty value has to be sent as `{}`.
  Laravel also accepts the empty JSON array `[]` on a field that is not `required`, which
  `type: object` rejects.
- **Sibling rules follow the object reading.** `min`, `max`, `between` and `size` beside the `array`
  rule become `minProperties` / `maxProperties`, since Laravel counts the keys of a keyed array.
  A wildcard rule (`'dimensions.*' => ['integer']`) describes the values and is emitted as
  `additionalProperties: { type: integer }`, not as array `items`. A key that also has rules of its
  own (`dimensions.width`) is documented by those rules alone. Laravel adds the wildcard's rules
  to such a key only when the key is declared before the wildcard, so for that order the key's
  schema is looser than the validation. The wildcard's `nullable` is the exception: it is the one
  rule that widens what a key accepts, so every named key admits null when the wildcard does,
  which is looser for a key declared after the wildcard. In neither order is the schema stricter
  than the validation.
- **A bare `array` property of a Data class is read as an object too.** A property with a declared
  element type (`@var list<string>`) stays a list, and gets no key constraints. A nullable bare
  array (`?array`) is not covered either: it keeps its `array | null` schema.
- **Non-string names are dropped** and reported as `rule.invalid-property-name`; an allowlist left
  with no names is not emitted.

`additionalProperties: false` is for a different case: an object whose keys are declared by dotted
sibling rules (`dimensions.width`, `dimensions.height`), which become its `properties`. There it
rejects every key those rules do not name. This needs the parent field to be documented as an
object, which it is when it carries no type rule of its own; beside Laravel's `array` rule the
parent is currently documented as `type: array`, and the flag is not emitted.

Do not combine the two to "close" an allowlist. In JSON Schema, `additionalProperties` exempts only
the keys named under `properties`; the names admitted by `propertyNames` do not count. An object
schema carrying both, and no `properties`, accepts nothing but `{}`. The generator therefore leaves
`additionalProperties: false` out of any schema that carries a `propertyNames` allowlist. (A value
schema under `additionalProperties`, as a wildcard rule produces, is fine: it types the values
without rejecting any key.)
