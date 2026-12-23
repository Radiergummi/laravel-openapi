<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Support\Generator;

use OpenApi\Annotations as OA;
use OpenApi\Generator;

use function array_any;
use function array_filter;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_string;
use function Radiergummi\OpenApi\is_defined;
use function Radiergummi\OpenApi\is_schema_field;
use function Radiergummi\OpenApi\is_undefined;

use const ARRAY_FILTER_USE_BOTH;

/**
 * OAS 3.1-compatible nullable schema wrapping (OAS 3.1 removed `nullable`), and the single owner
 * of that rule: {@see wrap()} is {@see applyTo()} on a copy, so the two cannot drift apart.
 *
 * - Scalar type (`string`/`integer`/`number`/`boolean`), or a type array of nothing but scalars:
 *   widened to a type array including `'null'`. A listed `enum` beside it gains a `null` member,
 *   since it would otherwise go on rejecting null. A `const`, or any other keyword that rejects
 *   null and cannot be relaxed in place, sends the schema to the split below instead.
 * - Anything else that carries constraints (structured type, mixed type array, `$ref`, composed
 *   schema): split into `oneOf: [<inner>, {type: 'null'}]`, with the constraint keywords moved to
 *   the inner schema and the documentation keywords left on the outer node. Splitting rather than
 *   widening also keeps `type: 'array'` a plain string, which swagger-php's `OA\Items` parent
 *   check requires.
 * - A schema carrying no constraints at all is left untouched: it already permits null, and a
 *   `oneOf` would in fact forbid it, since null matches both branches and exactly-one then fails.
 *   The same holds for a schema with no `type` whose only constraints are scoped to one instance
 *   type (`maxLength`, `minimum`, `minItems`, `required`): each ignores a null instance, so they
 *   move into a wrapper another keyword justifies, but never justify one themselves.
 * - An empty `type`, `allOf`, `anyOf` or `oneOf` array is illegal JSON Schema (each requires at
 *   least one member), so it is dropped before anything else is decided. It can then neither be
 *   widened into `type: ['null']`, which admits only null, nor carried into a wrapper, nor emitted.
 * - A schema that already permits null (a `'null'` type, or a `oneOf`/`anyOf` branch typed `null`)
 *   is likewise left untouched, so applying the rule twice is the same as applying it once. The
 *   one repair made there is the same `null` member on a listed `enum` beside a `'null'` type.
 *
 * @internal
 */
final class NullableSchema
{
    /**
     * Keywords that document the field as a whole rather than constrain its value. They stay on
     * the outer node when a schema is split: nested inside the `oneOf`, each would describe only
     * the non-null branch.
     */
    private const array DOCUMENTATION_KEYWORDS = [
        'default',
        'deprecated',
        'description',
        'example',
        'examples',
        'externalDocs',
        'nullable',
        'readOnly',
        'title',
        'writeOnly',
        'x',
        'xml',
    ];

    /**
     * swagger-php carriers for annotations attached to the schema. Not JSON-Schema keywords, and
     * not underscore-prefixed like the library's other internals, so they need naming explicitly.
     */
    private const array ANNOTATION_CARRIERS = ['attachables', 'encoding'];

    /** Keywords the JSON Schema meta-schema requires to hold at least one member when an array. */
    private const array NON_EMPTY_ARRAY_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'type'];

    /**
     * Keywords that constrain instances of one type only and ignore every other instance, null
     * included. A schema built from nothing else already admits null.
     *
     * Everything absent from this list is taken to be able to reject null: `type`, `enum`, `const`,
     * `not`, `$ref`, the composition keywords and the conditionals.
     */
    private const array NULL_BLIND_KEYWORDS = [
        // Numbers.
        'exclusiveMaximum',
        'exclusiveMinimum',
        'maximum',
        'minimum',
        'multipleOf',

        // Strings. Every format is defined for strings or numbers, never for null.
        'contentEncoding',
        'contentMediaType',
        'contentSchema',
        'format',
        'maxLength',
        'minLength',
        'pattern',

        // Arrays.
        'additionalItems',
        'contains',
        'items',
        'maxContains',
        'maxItems',
        'minContains',
        'minItems',
        'prefixItems',
        'unevaluatedItems',
        'uniqueItems',

        // Objects.
        'additionalProperties',
        'dependencies',
        'dependentRequired',
        'dependentSchemas',
        'discriminator',
        'maxProperties',
        'minProperties',
        'patternProperties',
        'properties',
        'propertyNames',
        'required',
        'unevaluatedProperties',
    ];

    /** @codeCoverageIgnore */
    private function __construct() {}

    /**
     * Returns a nullable copy of `$schema` using the OAS 3.1 idiom. Never mutates the input.
     */
    public static function wrap(OA\Schema $schema): OA\Schema
    {
        $copy = clone $schema;

        self::applyTo($copy);

        return $copy;
    }

    /**
     * Applies OAS 3.1 nullability to `$target` in place.
     *
     * Use when the schema is already held by reference in a collection and cannot be replaced.
     */
    public static function applyTo(OA\Schema $target): void
    {
        self::dropIllegalEmptyArrays($target);

        // Applying the rule twice would nest the wrapper, and null then matches both outer
        // branches: `oneOf` demands exactly one, so the schema would accept nothing at all.
        if (self::isAlreadyNullable($target)) {
            // A type that arrived nullable can still sit beside a list that leaves null out.
            if (self::isNullType($target->type)) {
                self::admitNullInEnum($target);
            }

            return;
        }

        // Keywords alongside a $ref are ignored in OAS 3.1, so a ref is always split, never widened.
        if (is_undefined($target->ref) && self::widenType($target)) {
            return;
        }

        self::split($target);
    }

    /**
     * Removes every keyword holding an empty array where the meta-schema demands a member.
     *
     * Whatever such a keyword was meant to say, emitting it fails spec validation, and no later
     * step can place it correctly: this rule is the last to touch the schema.
     */
    private static function dropIllegalEmptyArrays(OA\Schema $target): void
    {
        foreach (get_object_vars($target) as $field => $value) {
            if (self::isIllegalEmptyArray($field, $value)) {
                $target->{$field} = Generator::UNDEFINED;
            }
        }
    }

    private static function isIllegalEmptyArray(string $field, mixed $value): bool
    {
        return $value === [] && in_array($field, self::NON_EMPTY_ARRAY_KEYWORDS, strict: true);
    }

    /**
     * Reports whether the schema already permits null, in either form the rule produces.
     */
    private static function isAlreadyNullable(OA\Schema $target): bool
    {
        if (self::isNullType($target->type)) {
            return true;
        }

        foreach ([$target->oneOf, $target->anyOf] as $branches) {
            if (!is_defined($branches) || !is_array($branches)) {
                continue;
            }

            foreach ($branches as $branch) {
                if ($branch instanceof OA\Schema && self::isNullType($branch->type)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Reports whether a `type` member admits null, as either the bare type or a type array member.
     */
    private static function isNullType(mixed $type): bool
    {
        if (!is_defined($type)) {
            return false;
        }

        return $type === 'null' || (is_array($type) && in_array('null', $type, strict: true));
    }

    /**
     * Widens a `type` consisting of nothing but scalars to include `'null'`, in place.
     *
     * Returns false when the type is structured, mixed, or absent, or when another keyword would
     * go on rejecting null beside the widened type, meaning the schema needs the `oneOf` split
     * instead.
     */
    private static function widenType(OA\Schema $target): bool
    {
        $type = $target->type;

        if (is_defined($type) && is_string($type)) {
            $type = [$type];
        }

        if (!is_defined($type) || !is_array($type)) {
            return false;
        }

        foreach ($type as $member) {
            if (!in_array($member, ScalarSchemaTypes::NAMES, strict: true)) {
                return false;
            }
        }

        if (!self::admitsNullOnceWidened($target)) {
            return false;
        }

        $target->type = [...$type, 'null'];
        self::admitNullInEnum($target);

        return true;
    }

    /**
     * Names null in a listed `enum` beside a type that admits null.
     *
     * An enum is a closed list, so it has to name null itself: the type alone would leave null
     * rejected by the very next keyword.
     */
    private static function admitNullInEnum(OA\Schema $target): void
    {
        if (is_array($target->enum) && !in_array(null, $target->enum, strict: true)) {
            // @phpstan-ignore assign.propertyType (upstream types the list without null, which JSON Schema allows)
            $target->enum = [...$target->enum, null];
        }
    }

    /**
     * Reports whether adding `'null'` to the type, and to a listed enum, is enough to admit null.
     *
     * Any other keyword able to reject null (`const`, `not`, a composition, an enum given as a
     * class name instead of a list) cannot be relaxed in place, so it has to move into a branch.
     */
    private static function admitsNullOnceWidened(OA\Schema $target): bool
    {
        foreach (self::constraintsOf($target) as $field => $value) {
            if ($field === 'type' || ($field === 'enum' && is_array($value))) {
                continue;
            }

            if (self::canRejectNull($field, $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns the keywords that constrain the value, leaving out documentation and carriers.
     *
     * The set is derived from the annotation object itself and not enumerated, so a keyword added
     * upstream is covered without anyone maintaining a list.
     *
     * @return array<string, mixed>
     */
    private static function constraintsOf(OA\Schema $target): array
    {
        return array_filter(
            get_object_vars($target),
            static fn(mixed $value, string $field): bool => is_schema_field($field, $value)
                && !in_array($field, self::DOCUMENTATION_KEYWORDS, strict: true)
                && !in_array($field, self::ANNOTATION_CARRIERS, strict: true),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Reports whether a constraint keyword could reject a null instance, which is the only thing
     * that justifies a wrapper.
     *
     * Placement and justification are separate decisions: every constraint moves into the inner
     * branch, but a branch built from nothing except keywords that let null through would match
     * null as well, and null matching both branches is exactly what `oneOf` rejects.
     */
    private static function canRejectNull(string $field, mixed $value): bool
    {
        if (in_array($field, self::NULL_BLIND_KEYWORDS, strict: true)) {
            return false;
        }

        return match ($field) {
            'const' => $value !== null,

            // An empty enum matches nothing, so it rejects null like any other instance.
            'enum' => !is_array($value) || !in_array(null, $value, strict: true),
            default => true,
        };
    }

    /**
     * Moves every constraint keyword off `$target` into a fresh inner schema, then replaces them
     * with `oneOf: [<inner>, {type: 'null'}]`.
     */
    private static function split(OA\Schema $target): void
    {
        $constraints = self::constraintsOf($target);

        $justified = array_any(
            $constraints,
            static fn(mixed $value, string $field): bool => self::canRejectNull($field, $value),
        );

        // A schema nothing in which can reject null already permits it; wrapping it would reject
        // null instead.
        if (!$justified) {
            return;
        }

        $inner = new OA\Schema([]);

        foreach ($constraints as $field => $value) {
            $inner->{$field} = $value;
            $target->{$field} = Generator::UNDEFINED;
        }

        $target->oneOf = [
            $inner,
            new OA\Schema(['type' => 'null']),
        ];
    }
}
