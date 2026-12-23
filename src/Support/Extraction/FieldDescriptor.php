<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Support\Extraction;

use OpenApi\Annotations as OA;
use OpenApi\Generator;
use Radiergummi\OpenApi\Support\Generator\NullableSchema;

use function get_object_vars;
use function Radiergummi\OpenApi\copy_schema_fields;
use function Radiergummi\OpenApi\is_defined;
use function Radiergummi\OpenApi\is_schema_field;
use function Radiergummi\OpenApi\is_unconstrained_schema;
use function Radiergummi\OpenApi\is_undefined;

/**
 * Mutable accumulator for JSON Schema fields derived from a single validation field's rule list.
 * Null means "not set"; the corresponding OpenAPI annotation field stays at `Generator::UNDEFINED`.
 *
 * @internal
 */
final class FieldDescriptor
{
    /** JSON Schema `type`: string|integer|number|boolean|array|null */
    public ?string $type = null;

    /** JSON Schema `format`: email|uri|uuid|binary|date|date-time|ip|ipv4|ipv6|null */
    public ?string $format = null;

    /** Whether the `nullable` rule was present. */
    public bool $nullable = false;

    /**
     * Rules-derived required state: `null` = rules silent (don't change structural state),
     * `true` = required/present, `false` = sometimes.
     */
    public ?bool $required = null;

    /** Whether the field represents a file upload (`file` or `image` rule). */
    public bool $isFile = false;

    /**
     * @var null|list<float|int|string> Enum values from `in:a,b,c`, `Rule::in()`, or `Rule::enum()`.
     */
    public ?array $enum = null;

    /**
     * A `$ref` pointer to a shared enum component (promoted from `Rule::enum()`).
     * When set, takes precedence over inline type/enum in {@see applyTo()}.
     */
    public ?string $ref = null;

    /** Minimum string length / array minItems. */
    public ?int $minLength = null;

    /** Maximum string length / array maxItems. */
    public ?int $maxLength = null;

    public int|float|null $minimum = null;

    public int|float|null $maximum = null;

    /** From the `multiple_of:N` rule. */
    public int|float|null $multipleOf = null;

    /** Minimum items (array type). */
    public ?int $minItems = null;

    /** Maximum items (array type). */
    public ?int $maxItems = null;

    /** Minimum key count of an object carrying a key allowlist. */
    public ?int $minProperties = null;

    /** Maximum key count of an object carrying a key allowlist. */
    public ?int $maxProperties = null;

    /** ECMA regex pattern from the `regex:` rule (delimiters stripped). */
    public ?string $pattern = null;

    /**
     * Description for constraints with no direct JSON Schema equivalent
     * (e.g., Password character-class requirements).
     */
    public ?string $description = null;

    /** Example value supplied by a self-documenting custom rule; `null` means not set. */
    public mixed $example = null;

    /**
     * Nested object properties from dotted validation keys (`address.city`).
     * Non-null marks this descriptor as `object`.
     *
     * @var null|array<string, FieldDescriptor>
     */
    public ?array $properties = null;

    /**
     * Nested array element descriptor from wildcard validation keys (`items.*`).
     * Non-null marks this descriptor as `array`, or, beside {@see $propertyNames}, describes the
     * values of an `object`.
     */
    public ?FieldDescriptor $items = null;

    /** Whether keys beyond the declared `properties` are allowed, from a self-documenting rule. */
    public ?bool $additionalProperties = null;

    /**
     * Key allowlist of an object, from a self-documenting rule.
     *
     * @var null|list<string>
     */
    public ?array $propertyNames = null;

    /**
     * Copies set descriptor fields onto `$target`.
     *
     * `$overwrite = true`: always write non-null/non-false values.
     * `$overwrite = false`: only fill fields still at `Generator::UNDEFINED`.
     * Constraint fields are always written when non-null.
     * `required` is not touched; that is a list-level concern owned by the caller.
     */
    public function applyTo(OA\Schema $target, bool $overwrite = true): void
    {
        // A $ref replaces inline type/enum. Nullable refs widen to oneOf via NullableSchema
        // because OAS 3.1 ignores keywords alongside a $ref.
        if ($this->ref !== null && ($overwrite || is_undefined($target->ref))) {
            if ($this->nullable) {
                // Indexing the result is safe only because a bare $ref always splits: wrap()
                // leaves oneOf undefined for schemas it finds nothing to move out of.
                $target->oneOf = NullableSchema::wrap(new OA\Schema(['ref' => $this->ref]))->oneOf;
            } else {
                $target->ref = $this->ref;
            }

            return;
        }

        // In merge mode, skip type/nullable when the target is already composed; those schemas
        // were laid down by the type-resolution pass and must not be clobbered.
        $alreadyComposed = !$overwrite
            && (is_defined($target->oneOf)
                || is_defined($target->allOf)
                || is_defined($target->anyOf));

        // A bare PHP `array` is typed as a list only for want of evidence, and a key allowlist is
        // evidence that it is keyed. A declared element type is left to stand.
        if (
            $this->propertyNames !== null
            && $target->type === 'array'
            && (is_undefined($target->items) || is_unconstrained_schema($target->items))
        ) {
            $target->type = 'object';
            // @phpstan-ignore assign.propertyType (upstream types the field without its unset sentinel)
            $target->items = Generator::UNDEFINED;
        }

        if (!$alreadyComposed && $this->type !== null && ($overwrite || is_undefined($target->type))) {
            $target->type = $this->type;

            // swagger-php requires items on every array schema; inject an empty fallback if none was set.
            if ($this->type === 'array' && $this->items === null && is_undefined($target->items)) {
                $target->items = new OA\Items([]);
            }
        }

        if ($this->format !== null && ($overwrite || is_undefined($target->format))) {
            $target->format = $this->format;
        }

        if ($this->enum !== null && ($overwrite || is_undefined($target->enum))) {
            $target->enum = $this->enum;
        }

        if ($this->pattern !== null && ($overwrite || is_undefined($target->pattern))) {
            $target->pattern = $this->pattern;
        }

        if ($this->description !== null && ($overwrite || is_undefined($target->description))) {
            $target->description = $this->description;
        }

        if ($this->example !== null && ($overwrite || is_undefined($target->example))) {
            $target->example = $this->example;
        }

        // Constraint fields: always write when non-null.
        if ($this->minLength !== null) {
            $target->minLength = $this->minLength;
        }

        if ($this->maxLength !== null) {
            $target->maxLength = $this->maxLength;
        }

        if ($this->minimum !== null) {
            $target->minimum = $this->minimum;
        }

        if ($this->maximum !== null) {
            $target->maximum = $this->maximum;
        }

        if ($this->multipleOf !== null) {
            $target->multipleOf = $this->multipleOf;
        }

        if ($this->minItems !== null) {
            $target->minItems = $this->minItems;
        }

        if ($this->maxItems !== null) {
            $target->maxItems = $this->maxItems;
        }

        if ($this->minProperties !== null) {
            $target->minProperties = $this->minProperties;
        }

        if ($this->maxProperties !== null) {
            $target->maxProperties = $this->maxProperties;
        }

        // A wildcard under a key allowlist describes the values of a keyed array, not elements.
        $itemsAreValues = $this->propertyNames !== null && $target->type === 'object';

        // Nested object properties. Emitted before the nullable block so they migrate into the
        // oneOf inner schema. In merge mode, only fill a bare placeholder.
        $canFillProperties = $overwrite
            || (is_undefined($target->properties) && !$alreadyComposed && is_undefined($target->ref));

        if ($this->properties !== null && $canFillProperties) {
            $childProperties = [];
            $requiredChildren = [];

            foreach ($this->properties as $name => $childDescriptor) {
                $childProperty = new OA\Property(['property' => $name]);

                // `additionalProperties` passes over a named key, so the wildcard has to be
                // restated on it.
                if ($itemsAreValues && $this->items !== null) {
                    self::applyBoth($this->items, $childDescriptor, $childProperty);
                } else {
                    $childDescriptor->applyTo($childProperty);
                }

                $childProperties[] = $childProperty;

                if ($childDescriptor->required === true) {
                    $requiredChildren[] = $name;
                }
            }

            $target->properties = $childProperties;

            if ($requiredChildren !== [] && is_undefined($target->required)) {
                $target->required = $requiredChildren;
            }
        }

        $targetIsMap = $target->type === 'object' && is_defined($target->additionalProperties);

        if ($this->items !== null && !$targetIsMap && !$itemsAreValues) {
            if ($overwrite || is_undefined($target->items)) {
                $childItems = new OA\Items([]);
                $this->items->applyTo($childItems);
                $target->items = $childItems;
            } elseif ($target->items instanceof OA\Items && is_undefined($target->items->ref)) {
                // Fill the empty placeholder without clobbering an existing $ref.
                $this->items->applyTo($target->items, overwrite: false);
            }
        }

        // Written after the map check above, which reads `additionalProperties` as the mark of a
        // typed map and must not mistake a closed object for one.
        $this->applyKeyConstraints(
            $target,
            $overwrite,
            $alreadyComposed,
            $itemsAreValues ? $this->items : null,
        );

        // Skip when already composed: nullable wrapping was applied upstream.
        if ($this->nullable && !$alreadyComposed) {
            NullableSchema::applyTo($target);
        }
    }

    /**
     * Writes onto `$target` a schema that holds a value to both descriptors, as Laravel holds a
     * key to its own rules and to the wildcard's.
     */
    private static function applyBoth(
        FieldDescriptor $wildcard,
        FieldDescriptor $own,
        OA\Schema $target,
    ): void {
        // Laravel merges the two rule lists into one, and `nullable` anywhere in it admits null:
        // the one thing either side grants rather than demands, so it is settled for the pair.
        $shared = self::schemaWithoutNullability($wildcard);
        $specific = self::schemaWithoutNullability($own);

        if (self::disagree($shared, $specific)) {
            $target->allOf = [$shared, $specific];
        } else {
            copy_schema_fields($shared, $target);
            copy_schema_fields($specific, $target);
        }

        if ($wildcard->nullable || $own->nullable) {
            NullableSchema::applyTo($target);
        }
    }

    private static function schemaWithoutNullability(FieldDescriptor $descriptor): OA\Schema
    {
        $required = clone $descriptor;
        $required->nullable = false;

        $schema = new OA\Schema([]);
        $required->applyTo($schema);

        return $schema;
    }

    /**
     * Reports whether both schemas set one keyword, each to its own value. Short of that they can
     * share a schema, whose keywords are a conjunction already.
     */
    private static function disagree(OA\Schema $first, OA\Schema $second): bool
    {
        foreach (get_object_vars($second) as $field => $value) {
            $other = $first->{$field};

            if (is_schema_field($field, $value) && is_defined($other) && $other !== $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Writes the object key constraints, onto an object schema only: no other type has keys. In
     * merge mode a `$ref` or a composition is left alone as well, since beside either they would
     * apply to members declared elsewhere.
     */
    private function applyKeyConstraints(
        OA\Schema $target,
        bool $overwrite,
        bool $alreadyComposed,
        ?FieldDescriptor $values,
    ): void {
        if (!$overwrite && ($alreadyComposed || is_defined($target->ref))) {
            return;
        }

        if (is_defined($target->type) && $target->type !== 'object') {
            return;
        }

        $hasAllowlist = is_defined($target->propertyNames);

        if ($this->propertyNames !== null && ($overwrite || !$hasAllowlist)) {
            // An annotation object and not a nested array, which swagger-php 5.8 rejects.
            $target->propertyNames = new OA\Schema(['enum' => $this->propertyNames]);
            $hasAllowlist = true;
        }

        // Every key `properties` does not name is an additional one, so this types their values.
        if ($values !== null && ($overwrite || is_undefined($target->additionalProperties))) {
            $valueSchema = new OA\AdditionalProperties([]);
            $values->applyTo($valueSchema);
            $target->additionalProperties = $valueSchema;

            return;
        }

        // `additionalProperties` exempts only keys named by `properties`, never those admitted by
        // `propertyNames`: `false` beside an allowlist would reject the allowlisted keys too.
        if (
            $this->additionalProperties !== null
            && !($hasAllowlist && $this->additionalProperties === false)
            && ($overwrite || is_undefined($target->additionalProperties))
        ) {
            $target->additionalProperties = $this->additionalProperties;
        }
    }
}
