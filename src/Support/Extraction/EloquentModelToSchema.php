<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Support\Extraction;

use BackedEnum;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Casts\AsStringable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use OpenApi\Annotations as OA;
use OpenApi\Generator;
use PHPStan\PhpDocParser\Ast\PhpDoc\PropertyTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use Psr\Log\LoggerInterface;
use Radiergummi\OpenApi\Support\Generator\ComponentSchemaRegistry;
use Radiergummi\OpenApi\Support\Generator\JsonSchemaFromType;
use Radiergummi\OpenApi\Support\Generator\NullableSchema;
use Radiergummi\OpenApi\Support\PhpDoc\DocBlockParser;
use Radiergummi\OpenApi\Support\Provenance\SchemaProvenance;
use Radiergummi\OpenApi\Support\Types\TypeNodeResolver;
use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;
use Symfony\Component\TypeInfo\Exception\UnsupportedException;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;

use function array_any;
use function array_diff;
use function array_filter;
use function array_intersect;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function array_unique;
use function array_values;
use function class_exists;
use function enum_exists;
use function explode;
use function floor;
use function in_array;
use function is_a;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function ltrim;
use function preg_match;
use function Radiergummi\OpenApi\copy_schema_fields;
use function Radiergummi\OpenApi\is_defined;
use function Radiergummi\OpenApi\is_undefined;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;
use function str_starts_with;
use function strtok;
use function strtolower;
use function substr;
use function trim;

/**
 * Builds an OpenAPI schema for an Eloquent model from its metadata: cast keys, fillable fields,
 * appends, and docblock at-property names.
 *
 * @internal
 */
#[Scoped]
final class EloquentModelToSchema
{
    /**
     * Keywords that constrain a single JSON Schema type class, mapped to the type members they can
     * apply to. A keyword outside its class is inert, so it is dropped rather than emitted.
     *
     * @var array<string, list<string>>
     */
    private const array TYPE_SCOPED_KEYWORDS = [
        'minimum' => ['integer', 'number'],
        'maximum' => ['integer', 'number'],
        'exclusiveMinimum' => ['integer', 'number'],
        'exclusiveMaximum' => ['integer', 'number'],
        'multipleOf' => ['integer', 'number'],
        'minLength' => ['string'],
        'maxLength' => ['string'],
        'pattern' => ['string'],
        'minItems' => ['array'],
        'maxItems' => ['array'],
        'uniqueItems' => ['array'],
    ];

    /**
     * A cast Eloquent serialises through its own decimal formatter, capturing the scale. Eloquent
     * matches the cast string case-sensitively, so no other spelling qualifies.
     */
    private const string DECIMAL_CAST_EXPRESSION = '/^decimal:(\d+)$/D';

    /**
     * What Eloquent's decimal cast serialises for a scale above zero: plain notation, an optional
     * minus sign, and exactly as many fraction digits as the scale.
     */
    private const string DECIMAL_PATTERN = '^-?\d+\.\d{%d}$';

    /**
     * What Eloquent's decimal cast serialises for a scale of zero.
     */
    private const string INTEGRAL_DECIMAL_PATTERN = '^-?\d+$';

    /**
     * The formats this class can emit, mapped to the type members each is defined for. Unlike the
     * keywords above, `format` is scoped per format rather than per type class, so it needs its own
     * table.
     *
     * A format absent from this table is kept, never pruned: it is a custom or newly registered
     * format whose applicable types are unknown here, and pruning on unrecognised would delete
     * authored information. A new `format` producer therefore adds its row here.
     *
     * Every row is string-only today. Should a numeric format ever be added, it must list
     * `['integer', 'number']` rather than the `number` the OpenAPI format registry spells: JSON
     * Schema's `integer` is a subset of `number` but a distinct type name, so a literal
     * transcription would prune the legitimate `{type: integer, format: int64}`.
     *
     * @var array<string, list<string>>
     */
    private const array FORMAT_TYPES = [
        'uuid' => ['string'],
        'ip' => ['string'],
        'date' => ['string'],
        'date-time' => ['string'],
    ];

    /**
     * The RFC 3339 shapes of the two date formats an example or default is checked against. Shape
     * only, so the fractional seconds Eloquent serialises by default are admitted.
     *
     * @var array<string, string>
     */
    private const array DATE_FORMAT_EXPRESSIONS = [
        'date' => '/^\d{4}-\d{2}-\d{2}$/D',
        'date-time' => '/^\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}:\d{2}(\.\d+)?([Zz]|[+-]\d{2}:\d{2})$/D',
    ];

    /**
     * Delimits a schema `pattern` for PCRE. A control character, so that no pattern has to be
     * escaped to fit between its delimiters.
     */
    private const string PATTERN_DELIMITER = "\x01";

    /**
     * Discarded keywords already reported, keyed `Model::property.keyword`. propertyFor() is not
     * memoized, so a model reached from many routes would otherwise repeat the same record.
     *
     * @var array<string, true>
     */
    private array $reportedKeywordConflicts = [];

    /**
     * Per-model metadata memo; null marks a non-instantiable model (warned once).
     *
     * @var array<class-string<Model>, null|array{
     *     reflection: ReflectionClass<Model>,
     *     casts: array<string, string>,
     *     propertyTags: array<string, PropertyTagValueNode>,
     *     appends: list<string>,
     *     fillable: list<string>,
     *     hidden: list<string>,
     *     visible: list<string>,
     *     timestamps: list<string>,
     *     attributes: array<string, mixed>,
     *     primaryKey: string,
     *     softDeleteColumn: null|string,
     *     table: string,
     * }>
     */
    private array $metadataCache = [];

    public function __construct(
        private readonly ComponentSchemaRegistry $registry,
        private readonly JsonSchemaFromType $jsonSchemaFromType,
        private readonly TypeResolver $typeResolver,
        private readonly TypeNodeResolver $typeNodeResolver,
        private readonly DocBlockParser $docBlockParser,
        private readonly LoggerInterface $logger,
        private readonly ModelFactoryExampleReader $factoryExampleReader,
        private readonly ?MigrationColumnReader $migrationColumnReader = null,
        private readonly bool $readMigrationColumns = true,
    ) {}

    /**
     * Schema for one model property by name (from `$casts`, `@property`/`@property-read`, or
     * appended accessor), or null when the model carries no metadata under that name.
     *
     * No `$hidden`/`$visible` filtering: those govern the model's own serialization, while a
     * caller resolving a name it found elsewhere has already decided the property is output.
     *
     * @param class-string<Model> $modelClass
     *
     * @throws ReflectionException
     */
    public function propertyFor(string $modelClass, string $propertyName): ?OA\Property
    {
        $metadata = $this->metadataFor($modelClass);

        if ($metadata === null) {
            return null;
        }

        $property = $this->buildPropertyFor($metadata, $propertyName);

        if ($property === null) {
            return null;
        }

        $tag = $metadata['propertyTags'][$propertyName] ?? null;
        $this->applyTagDescription($property, $tag);
        $this->applyMigrationColumn(
            $property,
            $this->migrationColumnsFor($metadata['table'])[$propertyName] ?? null,
            $metadata['attributes'],
        );
        $this->dropInapplicableKeywords($modelClass, $property);
        $this->dropRejectedAnnotations($modelClass, $property);

        return $property;
    }

    /**
     * Builds the property for a name without decorating it; the caller applies the docblock
     * description once to the single result, so every branch (cast, enum, timestamp, untyped
     * fallback) is covered by one chokepoint.
     *
     * @param array{
     *     reflection: ReflectionClass<Model>,
     *     casts: array<string, string>,
     *     propertyTags: array<string, PropertyTagValueNode>,
     *     appends: list<string>,
     *     fillable: list<string>,
     *     hidden: list<string>,
     *     visible: list<string>,
     *     timestamps: list<string>,
     *     attributes: array<string, mixed>,
     *     primaryKey: string,
     *     softDeleteColumn: null|string,
     *     table: string,
     * } $metadata
     *
     * @throws ReflectionException
     */
    private function buildPropertyFor(array $metadata, string $propertyName): ?OA\Property
    {
        $castString = $metadata['casts'][$propertyName] ?? null;
        $tag = $metadata['propertyTags'][$propertyName] ?? null;

        if ($castString !== null) {
            if (enum_exists($castString) && is_a($castString, BackedEnum::class, allow_string: true)) {
                return $this->propertyFromSchema(
                    $propertyName,
                    $this->jsonSchemaFromType->fromBackedEnumClass($castString),
                );
            }

            $property = $this->castToProperty($propertyName, $castString, $tag?->type);
            $this->applyDecimalCastPattern($property, $metadata['reflection'], $castString);

            if ($property !== null) {
                return $property;
            }

            // Unrecognised cast (custom CastsAttributes): defer to the `@property` tag, or fall
            // back to an untyped property.
            if ($tag !== null) {
                $property = $this->propertyFromTag($propertyName, $tag->type, $metadata['reflection']);

                if ($property !== null) {
                    return $property;
                }
            }

            return new OA\Property(['property' => $propertyName]);
        }

        if ($tag !== null) {
            $property = $this->propertyFromTag($propertyName, $tag->type, $metadata['reflection']);

            if ($property !== null) {
                return $property;
            }
        }

        if (in_array($propertyName, $metadata['appends'], strict: true)) {
            $property = $this->propertyFromAccessor($metadata['reflection'], $propertyName);

            if ($property !== null) {
                return $property;
            }
        }

        // Timestamp columns carry no explicit metadata; type below cast/tag, above untyped fallback.
        if (in_array($propertyName, $metadata['timestamps'], strict: true)) {
            return $this->timestampProperty($propertyName);
        }

        // Name is known but type is not derivable: emit an untyped property.
        if (
            $tag !== null
            || in_array($propertyName, $metadata['appends'], strict: true)
            || in_array($propertyName, $metadata['fillable'], strict: true)
        ) {
            return new OA\Property(['property' => $propertyName]);
        }

        return null;
    }

    /**
     * Sets a `@property`/`@property-read` tag's trailing prose as the property description, unless
     * one is already present or the tag carries none. A description sibling to `$ref` is valid in
     * OpenAPI 3.1, so a relation `@property-read Author $author The author.` keeps its prose. Lets
     * an authored attribute or an inline documented-enum case list pre-empt the free prose.
     */
    private function applyTagDescription(
        OA\Property $property,
        ?PropertyTagValueNode $tag,
    ): OA\Property {
        if ($tag === null) {
            return $property;
        }

        $description = trim($tag->description);

        if ($description !== '' && is_undefined($property->description)) {
            $property->description = $description;
        }

        return $property;
    }

    /**
     * Gathers (and memoises) reflection-level metadata for a model class, or null when
     * the model is not instantiable. Non-instantiable models (abstract, etc.) would throw
     * from `new $modelClass()`; returning null lets callers degrade without aborting the run.
     *
     * @param class-string<Model> $modelClass
     *
     * @return null|array{
     *     reflection: ReflectionClass<Model>,
     *     casts: array<string, string>,
     *     propertyTags: array<string, PropertyTagValueNode>,
     *     appends: list<string>,
     *     fillable: list<string>,
     *     hidden: list<string>,
     *     visible: list<string>,
     *     timestamps: list<string>,
     *     attributes: array<string, mixed>,
     *     primaryKey: string,
     *     softDeleteColumn: null|string,
     *     table: string,
     * }
     *
     * @throws ReflectionException
     */
    private function metadataFor(string $modelClass): ?array
    {
        if (array_key_exists($modelClass, $this->metadataCache)) {
            return $this->metadataCache[$modelClass];
        }

        $reflection = new ReflectionClass($modelClass);

        if (!$reflection->isInstantiable()) {
            $this->logger->warning('EloquentModelToSchema: model is not instantiable, using empty fallback', [
                'model' => $modelClass,
            ]);

            return $this->metadataCache[$modelClass] = null;
        }

        $model = new $modelClass();

        $docComment = $reflection->getDocComment();

        /** @var array<string, PropertyTagValueNode> $propertyTags */
        $propertyTags = [];

        if ($docComment !== false) {
            $parsed = $this->docBlockParser->parse($docComment);

            foreach ($parsed->tagValues('@property') as $tag) {
                if ($tag instanceof PropertyTagValueNode) {
                    $propertyTags[ltrim($tag->propertyName, '$')] = $tag;
                }
            }

            foreach ($parsed->tagValues('@property-read') as $tag) {
                if ($tag instanceof PropertyTagValueNode) {
                    $propertyTags[ltrim($tag->propertyName, '$')] = $tag;
                }
            }
        }

        $timestamps = [];

        if ($model->usesTimestamps()) {
            foreach ([$model->getCreatedAtColumn(), $model->getUpdatedAtColumn()] as $column) {
                if ($column !== null) {
                    $timestamps[] = $column;
                }
            }
        }

        return $this->metadataCache[$modelClass] = [
            'reflection' => $reflection,
            'casts' => $model->getCasts(),
            'propertyTags' => $propertyTags,
            'appends' => array_values($model->getAppends()),
            'fillable' => array_values($model->getFillable()),
            'hidden' => array_values($model->getHidden()),
            'visible' => array_values($model->getVisible()),
            'timestamps' => $timestamps,
            // A model's static $attributes declares per-column defaults; getAttributes() on a fresh
            // instance returns them verbatim (raw, uncast), the lowest-precedence default source.
            'attributes' => $model->getAttributes(),
            'primaryKey' => $model->getKeyName(),
            // The SoftDeletes trait adds getDeletedAtColumn(); guard rather than checking the trait
            // so a custom trait exposing the same contract is also recognised.
            'softDeleteColumn' => method_exists($model, 'getDeletedAtColumn')
                ? $model->getDeletedAtColumn()
                : null,
            'table' => $model->getTable(),
        ];
    }

    /**
     * Documents a `date` / `immutable_date` cast by what a stock model puts on the wire.
     *
     * Both serialise through `serializeDate()`, which emits a full timestamp by default, so the
     * bare cast is a `date-time`. Only an explicit `:Y-m-d` format is a calendar date; any other
     * format is an authored string shape no standard format describes.
     *
     * @return array{type: 'string', format?: 'date'|'date-time'}
     */
    private function dateCastDefinition(string $cast): array
    {
        $format = explode(':', $cast, limit: 2)[1] ?? null;

        return match ($format) {
            null => ['type' => 'string', 'format' => 'date-time'],
            'Y-m-d' => ['type' => 'string', 'format' => 'date'],
            default => ['type' => 'string'],
        };
    }

    /**
     * Adds the pattern of a `decimal:<scale>` cast to the property that cast produced.
     *
     * The pattern is exact, so it is written only when Eloquent's own decimal cast is certain to
     * format the served value: the cast string is judged as declared (an `encrypted:decimal:2` or
     * `Decimal:2` cast is no decimal cast to Eloquent), and a get mutator or a replaced serialiser
     * leaves the property a bare string.
     *
     * @param ReflectionClass<Model> $reflection
     *
     * @throws ReflectionException
     */
    private function applyDecimalCastPattern(
        ?OA\Property $property,
        ReflectionClass $reflection,
        string $cast,
    ): void {
        if ($property === null || preg_match(self::DECIMAL_CAST_EXPRESSION, $cast, $matches) !== 1) {
            return;
        }

        if (
            $this->hasGetMutator($reflection, $property->property)
            || $this->replacesDecimalSerialiser($reflection)
        ) {
            return;
        }

        $scale = (int) $matches[1];

        $property->pattern = $scale === 0
            ? self::INTEGRAL_DECIMAL_PATTERN
            : sprintf(self::DECIMAL_PATTERN, $scale);
    }

    /**
     * Whether the model may serialise the attribute through a get mutator instead of its cast.
     *
     * Decided by signature alone, so an `Attribute` that only defines a setter counts as well.
     *
     * @param ReflectionClass<Model> $reflection
     *
     * @throws ReflectionException
     */
    private function hasGetMutator(ReflectionClass $reflection, string $name): bool
    {
        [$attributeMethod, $legacyMethod] = $this->accessorMethodNames($name);

        if ($reflection->hasMethod($legacyMethod)) {
            return true;
        }

        if (!$reflection->hasMethod($attributeMethod)) {
            return false;
        }

        $returnType = $reflection->getMethod($attributeMethod)->getReturnType();

        return $returnType instanceof ReflectionNamedType && $returnType->getName() === Attribute::class;
    }

    /**
     * Whether the model declares its own `asDecimal()` or `castAttribute()`, either of which can
     * serve a decimal cast in a shape Eloquent's would not.
     *
     * @param ReflectionClass<Model> $reflection
     *
     * @throws ReflectionException
     */
    private function replacesDecimalSerialiser(ReflectionClass $reflection): bool
    {
        foreach (['asDecimal', 'castAttribute'] as $methodName) {
            if ($reflection->getMethod($methodName)->getDeclaringClass()->getName() !== Model::class) {
                return true;
            }
        }

        return false;
    }

    /**
     * The method names Eloquent resolves an accessor for the attribute from: the `Attribute`-returning
     * form first, then the legacy `get…Attribute` form.
     *
     * Derived with Eloquent's own helpers, which are multibyte-aware: PHP folds only ASCII case
     * when it looks a method up, so any other derivation misses `getÜberAttribute()`.
     *
     * @return array{string, string}
     */
    private function accessorMethodNames(string $name): array
    {
        return [Str::camel($name), 'get' . Str::studly($name) . 'Attribute'];
    }

    /**
     * Converts an OA\Schema into a named OA\Property by copying every defined JSON-Schema field.
     */
    private function propertyFromSchema(string $name, OA\Schema $schema): OA\Property
    {
        return copy_schema_fields(
            $schema,
            new OA\Property(['property' => $name]),
        );
    }

    /**
     * Maps an Eloquent cast string to an OA\Property, or null when the cast type is not
     * recognised. The model's `@property` tag disambiguates list from map for JSON casts.
     */
    private function castToProperty(string $name, string $cast, ?TypeNode $declaredType = null): ?OA\Property
    {
        // The part before `:` is the bare keyword or class-string; `?: $cast` guards against an
        // empty token when strtok returns false.
        $castHead = strtok($cast, ':') ?: $cast;

        // Modern `casts()` style spells JSON casts as class-strings; getCasts() returns the FQCN,
        // which the keyword match below would never recognise.
        $classFormDefinition = $this->classFormCastDefinition($castHead, $declaredType);

        if ($classFormDefinition !== null) {
            return new OA\Property(['property' => $name, ...$classFormDefinition]);
        }

        // Normalise to lowercase keyword (e.g. `decimal:2` → `decimal`).
        $normalised = strtolower($castHead);

        // `encrypted:<type>` decrypts to the inner type; bare `encrypted` is just a string.
        if ($normalised === 'encrypted' && str_starts_with($cast, 'encrypted:')) {
            $inner = substr($cast, strlen('encrypted:'));

            return $this->castToProperty($name, $inner, $declaredType);
        }

        // Scalar keywords resolve via the common map; cast-only keywords are handled here.
        $definition = $this->scalarKeywordToDefinition($normalised) ?? match ($normalised) {
            'real' => ['type' => 'number'],
            'decimal',
            'hashed',
            'encrypted' => ['type' => 'string'],
            'date',
            'immutable_date' => $this->dateCastDefinition($cast),
            'datetime',
            'immutable_datetime',
            'timestamp',
            'custom_datetime' => ['type' => 'string', 'format' => 'date-time'],
            'array',
            'json',
            'collection' => $this->jsonCastDefinition($declaredType),
            'object' => ['type' => 'object'],
            default => null,
        };

        if ($definition === null) {
            return null;
        }

        return new OA\Property(['property' => $name, ...$definition]);
    }

    /**
     * Schema definition for a class-form object cast (modern `casts()` style using class-strings).
     * Returns null for unknown castables; the caller falls back to the `@property` tag.
     *
     * @return null|array<string, mixed>
     */
    private function classFormCastDefinition(string $castClass, ?TypeNode $declaredType): ?array
    {
        if (!class_exists($castClass)) {
            return null;
        }

        return match (true) {
            is_a($castClass, AsCollection::class, allow_string: true),
            is_a($castClass, AsEncryptedCollection::class, allow_string: true),
            is_a($castClass, AsArrayObject::class, allow_string: true),
            is_a($castClass, AsEncryptedArrayObject::class, allow_string: true) => $this->jsonCastDefinition(
                $declaredType,
            ),
            is_a($castClass, AsStringable::class, allow_string: true) => ['type' => 'string'],
            default => null,
        };
    }

    /**
     * Schema definition for an `array`/`json`/`collection` cast: a list when the `@property`
     * tag is list-shaped, otherwise `object`. Items typed only for scalar element keywords.
     *
     * @return array<string, mixed>
     */
    private function jsonCastDefinition(?TypeNode $declaredType): array
    {
        $elementNode = $declaredType === null
            ? null
            : $this->typeNodeResolver->listValueType($declaredType);

        if ($elementNode === null) {
            return ['type' => 'object'];
        }

        // swagger-php rejects an items-less array; provide an empty OA\Items for non-scalar elements.
        $definition = ['type' => 'array', 'items' => new OA\Items([])];

        if ($elementNode instanceof IdentifierTypeNode) {
            $itemDefinition = $this->scalarKeywordToDefinition($elementNode->name);

            if ($itemDefinition !== null) {
                $definition['items'] = new OA\Items($itemDefinition);
            }
        }

        return $definition;
    }

    /**
     * Maps a scalar PHPDoc/cast keyword to an OpenAPI type definition, or null for non-scalars.
     *
     * @return null|array<string, string>
     */
    private function scalarKeywordToDefinition(string $keyword): ?array
    {
        return match (strtolower($keyword)) {
            'int', 'integer' => ['type' => 'integer'],
            'float', 'double' => ['type' => 'number'],
            'string' => ['type' => 'string'],
            'bool', 'boolean',
            'true', 'false' => ['type' => 'boolean'],
            default => null,
        };
    }

    /**
     * Builds a named OA\Property from a docblock type node, or null when unresolvable.
     *
     * @param ReflectionClass<Model> $reflection
     *
     * @throws ReflectionException
     */
    private function propertyFromTag(
        string $name,
        TypeNode $node,
        ReflectionClass $reflection,
    ): ?OA\Property {
        // The unified engine handles array shapes, list/map forms, and scalars; classTagSchema (the
        // leaf-class callback) handles model $refs and non-model classes. Nullability is applied by
        // the engine. The boundary returns null for an unresolvable type string, so we degrade.
        $type = $this->typeNodeResolver->toType($node, $reflection);

        if ($type === null) {
            $this->logger->warning('EloquentModelToSchema: unresolvable @property type, using empty fallback', [
                'model' => $reflection->getName(),
                'property' => $name,
                'type' => (string) $node,
            ]);

            return null;
        }

        return $this->propertyFromSchema(
            $name,
            $this->jsonSchemaFromType->fromType($type, $this->classTagSchema(...)),
        );
    }

    /**
     * Resolves an accessor's return type to an OA\Property, checking both the studly-cased and
     * legacy `get…Attribute` forms. Returns null when no typed accessor exists, or when the
     * return type is `Attribute` (new-style `Attribute::get()`; value type is not reflectable).
     *
     * @param ReflectionClass<Model> $reflection
     *
     * @throws ReflectionException
     */
    private function propertyFromAccessor(ReflectionClass $reflection, string $name): ?OA\Property
    {
        foreach ($this->accessorMethodNames($name) as $methodName) {
            if (!$reflection->hasMethod($methodName)) {
                continue;
            }

            $returnType = $reflection->getMethod($methodName)->getReturnType();

            if (!$returnType instanceof ReflectionNamedType) {
                continue;
            }

            // New-style Attribute::get() accessors don't expose the value type.
            if ($returnType->getName() === Attribute::class) {
                continue;
            }

            try {
                $type = $this->typeResolver->resolve($returnType);
            } catch (UnsupportedException) {
                continue;
            }

            return $this->propertyFromSchema($name, $this->jsonSchemaFromType->fromType($type));
        }

        return null;
    }

    /**
     * Nullable date-time property for a timestamp column (unsaved models and NULL columns carry no value).
     */
    private function timestampProperty(string $name): OA\Property
    {
        return new OA\Property(['property' => $name, 'type' => ['string', 'null'], 'format' => 'date-time']);
    }

    /**
     * Migration-declared column metadata for a table, keyed by column. Empty when migration reading
     * is disabled or no reader is wired.
     *
     * @return array<string, ColumnMetadata>
     */
    private function migrationColumnsFor(string $table): array
    {
        if (!$this->readMigrationColumns || $this->migrationColumnReader === null) {
            return [];
        }

        return $this->migrationColumnReader->columnsForTable($table);
    }

    /**
     * Enriches a property with migration-declared signals, but only where the cast / `@property` /
     * attribute left the field undefined. The migration is authored and never-wrong, yet ranks below
     * those richer sources, so every write is guarded by `is_undefined`. Nullability only makes the
     * property admit `null`; it never touches the `required` derivation.
     *
     * The model's static `$attributes` is the lowest-precedence `default` source: it fills only where
     * the cast / `@property` / attribute and the migration `->default()` all left `default` undefined.
     *
     * @param array<string, mixed> $attributes The model's static `$attributes`, keyed by column name.
     */
    private function applyMigrationColumn(OA\Property $property, ?ColumnMetadata $column, array $attributes): void
    {
        // A `$ref` property (a relation or enum cast) takes only a description sibling in OAS 3.1;
        // type-shaping keywords next to a `$ref` would be ignored or invalid, so apply none of them.
        // A `default` sibling is likewise dropped, so the $attributes fill is skipped here too.
        //
        // A composed property gets the same treatment. Its constraints live in the branches (a
        // nullable `$ref` or structured tag arrives already split into a `oneOf`), so a keyword
        // written here would have to hold in addition to a branch: a json column's `object` type
        // beside a list branch matches nothing. The raw column default describes no branch either.
        if (is_defined($property->ref) || $this->isComposed($property)) {
            if ($column?->description !== null && is_undefined($property->description)) {
                $property->description = $column->description;
            }

            return;
        }

        if ($column !== null) {
            if ($column->type !== null && is_undefined($property->type)) {
                $property->type = $column->type;
            }

            if ($column->format !== null && is_undefined($property->format)) {
                $property->format = $column->format;
            }

            if ($column->pattern !== null && is_undefined($property->pattern)) {
                $property->pattern = $column->pattern;
            }

            if ($column->maxLength !== null && is_undefined($property->maxLength)) {
                $property->maxLength = $column->maxLength;
            }

            if ($column->minimum !== null && is_undefined($property->minimum)) {
                $property->minimum = $column->minimum;
            }

            if ($column->multipleOf !== null && is_undefined($property->multipleOf)) {
                $property->multipleOf = $column->multipleOf;
            }

            if ($column->enum !== null && is_undefined($property->enum)) {
                $property->enum = $column->enum;
            }

            if ($column->hasDefault && is_undefined($property->default)) {
                $property->default = $column->default;
            }

            if ($column->description !== null && is_undefined($property->description)) {
                $property->description = $column->description;
            }

            if ($column->nullable) {
                $this->relaxToNullable($property);
            }
        }

        // Lowest-precedence default: runs after the migration default write above, so a migration
        // (or any earlier) default wins by leaving `default` already defined.
        $this->applyAttributeDefault($property, $attributes);
    }

    /**
     * Reports whether a property is expressed through `oneOf`, `anyOf` or `allOf` branches.
     */
    private function isComposed(OA\Property $property): bool
    {
        return is_defined($property->oneOf)
            || is_defined($property->anyOf)
            || is_defined($property->allOf);
    }

    /**
     * Fills a property's `default` from the model's static `$attributes` entry for its column, but
     * only when no higher-precedence source already set it. `array_key_exists` (not `isset`) honours
     * an explicit `'column' => null` default, distinguishing it from an absent entry.
     *
     * @param array<string, mixed> $attributes
     */
    private function applyAttributeDefault(OA\Property $property, array $attributes): void
    {
        $name = $property->property;

        if (is_string($name) && is_undefined($property->default) && array_key_exists($name, $attributes)) {
            $property->default = $attributes[$name];
        }
    }

    /**
     * Makes a property admit null, the OAS 3.1 way. A resolved type is widened in place (`string` →
     * `['string', 'null']`), and an already-nullable union is left alone.
     *
     * A property with no resolved type goes through the shared nullability rule instead. That
     * leaves it untouched unless it carries a keyword that rejects null, which for a migration
     * column means the members of an `enum()`: those are split into a `oneOf` beside a null branch.
     */
    private function relaxToNullable(OA\Property $property): void
    {
        $type = $property->type;

        // The undefined sentinel is itself a string, so guard it first.
        if (is_undefined($type)) {
            NullableSchema::applyTo($property);

            return;
        }

        if (is_string($type)) {
            if ($type !== 'null') {
                $property->type = [$type, 'null'];
            }

            return;
        }

        if (is_array($type) && !in_array('null', $type, strict: true)) {
            $property->type = [...$type, 'null'];
        }
    }

    /**
     * Removes keywords the resolved type cannot apply to, once every source has contributed. A cast
     * or `@property` tag that disagrees with the migration otherwise leaves an inert pairing behind,
     * such as an `increments()` column's `minimum: 0` on a property a tag typed as a string.
     *
     * A union keeps a keyword as long as one member of that keyword's class remains, so
     * `['string', 'null']` keeps `maxLength` and `['integer', 'string']` keeps both families.
     *
     * `format` and `enum` are checked separately afterwards. Neither is scoped to a type class:
     * `format` is defined per format, and `enum` is a value-level constraint whose applicability
     * depends on its members' own types.
     *
     * Only the outer node is read, which is complete solely because a typed property is split
     * before the migration writes, and those skip a property that is already split: no migration
     * keyword ever sits inside a typed branch. Move that split downstream of them and a split
     * property would carry an inapplicable keyword inside its branch, where this pass cannot see
     * it. The one split that does run after the writes is a nullable column with no resolved
     * type, and a branch without a type has no keyword that is inapplicable to it.
     *
     * @param class-string<Model> $modelClass
     */
    private function dropInapplicableKeywords(string $modelClass, OA\Property $property): void
    {
        $type = $property->type;

        // Without a resolved type every keyword still constrains whatever instance arrives, so none
        // is inert (the undefined sentinel is itself a string, so guard it first).
        if (is_undefined($type)) {
            return;
        }

        $members = array_values(is_array($type) ? $type : [$type]);

        foreach (self::TYPE_SCOPED_KEYWORDS as $keyword => $applicableTypes) {
            if (
                is_undefined($property->{$keyword})
                || array_intersect($applicableTypes, $members) !== []
            ) {
                continue;
            }

            $this->discardKeyword($modelClass, $property, $keyword, $members);
        }

        $this->dropInapplicableFormat($modelClass, $property, $members);
        $this->dropInapplicableEnum($modelClass, $property, $members);
        $this->admitNullInEnum($property, $members);
    }

    /**
     * Names null in an `enum` kept beside a type that admits null.
     *
     * The type and the members come from different sources (a tag or a nullable column on one
     * side, the column's `enum()` list on the other), and the list is closed: left as it is, it
     * would go on rejecting the null the type has just allowed.
     *
     * @param list<string> $members
     */
    private function admitNullInEnum(OA\Property $property, array $members): void
    {
        // On a type that already admits null the shared rule does nothing except this repair.
        if (in_array('null', $members, strict: true)) {
            NullableSchema::applyTo($property);
        }
    }

    /**
     * Removes a `format` none of the resolved type members is defined for.
     *
     * A mismatched `format` is inert to validators (JSON Schema leaves an out-of-set instance type
     * to pass) but client generators do read it, so an integer property left carrying `date` makes
     * them emit a date accessor over an integer.
     *
     * @param class-string<Model> $modelClass
     * @param list<string>        $members
     */
    private function dropInapplicableFormat(string $modelClass, OA\Property $property, array $members): void
    {
        $format = $property->format;

        if (is_undefined($format) || !is_string($format)) {
            return;
        }

        $applicableTypes = self::FORMAT_TYPES[$format] ?? null;

        if ($applicableTypes === null || array_intersect($applicableTypes, $members) !== []) {
            return;
        }

        $this->discardKeyword($modelClass, $property, 'format', $members);
    }

    /**
     * Removes an `enum` no member of which could ever match the resolved type.
     *
     * The serious half of the disagreement: `enum` is checked against the instance value whatever
     * the `type` says, so `{type: integer, enum: ['draft', 'published']}` matches nothing at all,
     * an integer failing the `enum` and a string failing the `type`.
     *
     * One compatible member is enough to keep the whole `enum`, since it still narrows the instance
     * meaningfully. Filtering individual members out of a mixed set is deliberately not done here.
     *
     * @param class-string<Model> $modelClass
     * @param list<string>        $members
     */
    private function dropInapplicableEnum(string $modelClass, OA\Property $property, array $members): void
    {
        $enum = $property->enum;

        // An empty enum (a caseless backed enum cast produces one) carries no member that could
        // contradict the type, so pruning it here would report a model/migration disagreement that
        // does not exist. Whether such a schema should be emitted at all is the producer's question.
        if (is_undefined($enum) || !is_array($enum) || $enum === []) {
            return;
        }

        $matches = fn(mixed $member): bool => $this->enumMemberMatches($member, $members);

        if (!array_any($enum, $matches)) {
            $this->discardKeyword($modelClass, $property, 'enum', $members);
        }
    }

    /**
     * Reports whether one `enum` member's own JSON Schema type is among the resolved type members.
     *
     * An integer member names `number` too, and a float names `integer` too: JSON Schema's
     * `integer` is a subset of `number`, and it counts a zero-fraction `1.0` as an integer instance.
     *
     * @param list<string> $types
     */
    private function enumMemberMatches(mixed $member, array $types): bool
    {
        $memberTypes = match (true) {
            is_string($member) => ['string'],
            is_bool($member) => ['boolean'],
            is_int($member), is_float($member) => ['integer', 'number'],
            $member === null => ['null'],
            is_array($member) => array_is_list($member) ? ['array'] : ['object'],

            // A member type the mapping does not name cannot be judged, so it counts as matching.
            default => [],
        };

        return $memberTypes === [] || array_intersect($memberTypes, $types) !== [];
    }

    /**
     * Removes an `example` or `default` the property's own schema rejects.
     *
     * Both arrive raw: a factory value, a migration default and a static `$attributes` entry are
     * what is stored, while the schema describes what a cast serialises. Nothing is converted, so
     * a value either already is what the schema describes or is not emitted.
     *
     * A `$ref` or composed property is left alone, since its constraints live in a schema this
     * pass does not read.
     *
     * @param class-string<Model> $modelClass
     */
    private function dropRejectedAnnotations(string $modelClass, OA\Property $property): void
    {
        if (is_defined($property->ref) || $this->isComposed($property)) {
            return;
        }

        foreach (['example', 'default'] as $keyword) {
            $value = $property->{$keyword};

            // The undefined sentinel is itself a string, so guard it before any rule reads it.
            if (is_undefined($value)) {
                continue;
            }

            $reason = $this->rejectionOf($property, $value);

            if ($reason !== null) {
                $this->discardRejectedAnnotation($modelClass, $property, $keyword, $reason);
            }
        }
    }

    /**
     * Names the keyword of the property a value fails (`type`, `enum`, `pattern` or `format`), or
     * null when the value fits or cannot be judged.
     *
     * Only the type rule needs a resolved type: an `enum()` column with no cast and no tag carries
     * members but no type, and they reject a non-member all the same. Numeric and length bounds
     * are not checked, since a value outside them is the factory and the migration disagreeing
     * about the data rather than a stored value serialised differently.
     */
    private function rejectionOf(OA\Property $property, mixed $value): ?string
    {
        $valueTypes = $this->jsonTypesOf($value);

        // A value no JSON type can be named for (an object) cannot be judged by any rule.
        if ($valueTypes === []) {
            return null;
        }

        $type = $property->type;

        if (is_defined($type) && array_intersect($valueTypes, is_array($type) ? $type : [$type]) === []) {
            return 'type';
        }

        $enum = $property->enum;

        if (is_array($enum) && $enum !== [] && !$this->enumAdmits($enum, $value)) {
            return 'enum';
        }

        if (!is_string($value)) {
            return null;
        }

        if (is_string($property->pattern) && is_defined($property->pattern)) {
            if ($this->matchesPattern($property->pattern, $value) === false) {
                return 'pattern';
            }
        }

        $expression = is_string($property->format)
            ? self::DATE_FORMAT_EXPRESSIONS[$property->format] ?? null
            : null;

        return $expression !== null && preg_match($expression, $value) !== 1 ? 'format' : null;
    }

    /**
     * Whether a string matches a schema `pattern`, or null when PCRE cannot compile the pattern
     * and the question has no answer.
     *
     * The `D` modifier keeps `$` from matching ahead of a trailing line break, which it never does
     * in the ECMA-262 dialect patterns are written in. Unicode mode lets `\d` match more digits
     * than that dialect does, which can only keep a value, never drop one.
     */
    private function matchesPattern(string $pattern, string $value): ?bool
    {
        // A compilation failure is reported as a PHP warning, which Laravel would turn into an
        // exception that aborts the run over an annotation.
        set_error_handler(static fn(): bool => true);

        try {
            $matched = preg_match(
                self::PATTERN_DELIMITER . $pattern . self::PATTERN_DELIMITER . 'uD',
                $value,
            );
        } finally {
            restore_error_handler();
        }

        return $matched === false ? null : $matched === 1;
    }

    /**
     * The JSON Schema types a PHP value is an instance of, or an empty list when none can be named.
     *
     * Stricter than {@see enumMemberMatches()} for floats: only one without a fraction is an
     * `integer`, where an enum member merely has to belong to a numeric type at all.
     *
     * @return list<string>
     */
    private function jsonTypesOf(mixed $value): array
    {
        return match (true) {
            is_string($value) => ['string'],
            is_bool($value) => ['boolean'],
            is_int($value) => ['integer', 'number'],
            is_float($value) => floor($value) === $value ? ['integer', 'number'] : ['number'],
            $value === null => ['null'],

            // An empty PHP array encodes as `[]`, so it is an array here as well.
            is_array($value) => array_is_list($value) ? ['array'] : ['object'],
            default => [],
        };
    }

    /**
     * Whether a value equals one of the `enum` members, as JSON Schema compares them: by type and
     * value, except that `1` and `1.0` are the same number.
     *
     * @param array<array-key, mixed> $members
     */
    private function enumAdmits(array $members, mixed $value): bool
    {
        $isNumber = static fn(mixed $candidate): bool => is_int($candidate) || is_float($candidate);

        return array_any(
            $members,
            static fn(mixed $member): bool => $member === $value
                || ($isNumber($member) && $isNumber($value) && (float) $member === (float) $value),
        );
    }

    /**
     * Resets a rejected `example` or `default` to the undefined sentinel, recording it once per run.
     *
     * At debug level, unlike a discarded keyword: a `randomFloat()` factory value on a `decimal:2`
     * column is ordinary Laravel, not a disagreement the user should hear about on every run.
     *
     * @param class-string<Model> $modelClass
     */
    private function discardRejectedAnnotation(
        string $modelClass,
        OA\Property $property,
        string $keyword,
        string $reason,
    ): void {
        $value = $property->{$keyword};
        $property->{$keyword} = Generator::UNDEFINED;

        $key = "{$modelClass}::{$property->property}.{$keyword}";

        if (array_key_exists($key, $this->reportedKeywordConflicts)) {
            return;
        }

        $this->reportedKeywordConflicts[$key] = true;

        $this->logger->debug(
            'EloquentModelToSchema: dropped an example or default the schema of its own property '
            . 'rejects',
            [
                'model' => $modelClass,
                'property' => $property->property,
                'keyword' => $keyword,
                'reason' => $reason,
                'value' => $value,
                'format' => is_string($property->format) && is_defined($property->format)
                    ? $property->format
                    : null,
            ],
        );
    }

    /**
     * Resets one keyword to the undefined sentinel, warning about it once per run. A discard means
     * the model and its migration genuinely disagree about a column, which the user should hear
     * rather than have papered over.
     *
     * @param class-string<Model> $modelClass
     * @param list<string>        $members
     */
    private function discardKeyword(
        string $modelClass,
        OA\Property $property,
        string $keyword,
        array $members,
    ): void {
        $property->{$keyword} = Generator::UNDEFINED;

        $key = "{$modelClass}::{$property->property}.{$keyword}";

        if (array_key_exists($key, $this->reportedKeywordConflicts)) {
            return;
        }

        $this->reportedKeywordConflicts[$key] = true;

        $this->logger->warning(
            'EloquentModelToSchema: dropped a keyword inapplicable to the resolved type; the model '
            . 'and its migration disagree on this column',
            [
                'model' => $modelClass,
                'property' => $property->property,
                'keyword' => $keyword,
                'type' => $members,
            ],
        );
    }

    /**
     * Related models become a pooled `$ref`; other classes are shaped by JsonSchemaFromType.
     * Supplied as the leaf-class callback to JsonSchemaFromType.
     *
     * @param class-string $className
     *
     * @throws ReflectionException
     */
    private function classTagSchema(string $className): OA\Schema
    {
        if (is_a($className, Model::class, allow_string: true)) {
            /** @var class-string<Model> $className */
            return new OA\Schema([
                'ref' => $this->registry->qualifyKey($this->build($className)),
            ]);
        }

        return $this->jsonSchemaFromType->fromType(Type::object($className));
    }

    /**
     * @param class-string<Model> $modelClass
     *
     * @throws ReflectionException
     */
    public function build(string $modelClass): string
    {
        return $this->registry->buildOnce(
            $modelClass,
            fn(): OA\Schema => $this->schemaFor($modelClass),
            new SchemaProvenance(self::class),
        );
    }

    /**
     * @param class-string<Model> $modelClass
     *
     * @throws ReflectionException
     */
    private function schemaFor(string $modelClass): OA\Schema
    {
        $metadata = $this->metadataFor($modelClass);

        if ($metadata === null) {
            return new OA\Schema(['type' => 'object']);
        }

        $reflection = $metadata['reflection'];
        $casts = $metadata['casts'];
        $hidden = $metadata['hidden'];
        $visible = $metadata['visible'];
        $fillable = $metadata['fillable'];
        $appends = $metadata['appends'];
        $propertyTags = $metadata['propertyTags'];
        $timestamps = $metadata['timestamps'];

        $allNames = array_unique(
            array_merge(
                array_keys($casts),
                $fillable,
                $appends,
                array_keys($propertyTags),
                $timestamps,
            ),
        );

        if ($visible !== []) {
            $allNames = array_values(
                array_filter(
                    $allNames,
                    static fn(string $name): bool => in_array($name, $visible, strict: true),
                ),
            );
        }

        $names = array_values(array_diff($allNames, $hidden));
        $examples = $this->factoryExampleReader->examplesFor($modelClass);
        $properties = [];

        foreach ($names as $name) {
            $castString = $casts[$name] ?? null;
            $tag = $propertyTags[$name] ?? null;

            if ($castString !== null) {
                /** @noinspection NotOptimalIfConditionsInspection */
                if (
                    enum_exists($castString)
                    && is_a($castString, BackedEnum::class, allow_string: true)
                ) {
                    $properties[] = $this->propertyFromSchema(
                        $name,
                        $this->jsonSchemaFromType->fromBackedEnumComponent($castString),
                    );

                    continue;
                }

                $property = $this->castToProperty($name, $castString, $tag?->type);
                $this->applyDecimalCastPattern($property, $reflection, $castString);

                // Unrecognised cast: defer to the `@property` tag, or fall back to untyped.
                if ($property === null && $tag !== null) {
                    $property = $this->propertyFromTag($name, $tag->type, $reflection);
                }

                $properties[] = $property ?? new OA\Property(['property' => $name]);

                continue;
            }

            if ($tag !== null) {
                $property = $this->propertyFromTag($name, $tag->type, $reflection);

                if ($property !== null) {
                    $properties[] = $property;

                    continue;
                }
            }

            if (in_array($name, $appends, strict: true)) {
                $property = $this->propertyFromAccessor($reflection, $name);

                if ($property !== null) {
                    $properties[] = $property;

                    continue;
                }
            }

            // Timestamp columns carry no explicit metadata; type below cast/tag, above untyped.
            if (in_array($name, $timestamps, strict: true)) {
                $properties[] = $this->timestampProperty($name);

                continue;
            }

            $properties[] = new OA\Property(['property' => $name]);
        }

        if ($examples !== []) {
            foreach ($properties as $property) {
                if (array_key_exists($property->property, $examples)) {
                    $property->example = $examples[$property->property];
                }
            }
        }

        foreach ($properties as $property) {
            $this->applyTagDescription($property, $propertyTags[$property->property] ?? null);
        }

        $migrationColumns = $this->migrationColumnsFor($metadata['table']);

        foreach ($properties as $property) {
            $this->applyMigrationColumn(
                $property,
                $migrationColumns[$property->property] ?? null,
                $metadata['attributes'],
            );
            $this->dropInapplicableKeywords($modelClass, $property);
            $this->dropRejectedAnnotations($modelClass, $property);
        }

        // Server-managed columns (primary key, timestamps, soft-delete) must never be sent by a
        // client; mark them readOnly. is_undefined guards against clobbering an authored value.
        $readOnlyNames = $this->readOnlyNames($metadata);

        foreach ($properties as $property) {
            if (in_array($property->property, $readOnlyNames, strict: true) && is_undefined($property->readOnly)) {
                $property->readOnly = true;
            }
        }

        // Non-nullable @property tags mark the property required, regardless of the cast type.
        $required = [];

        foreach ($names as $name) {
            $tag = $propertyTags[$name] ?? null;

            if ($tag !== null && !$this->typeNodeResolver->isNullable($tag->type)) {
                $required[] = $name;
            }
        }

        $schemaArgs = ['type' => 'object', 'properties' => $properties];

        if ($required !== []) {
            $schemaArgs['required'] = $required;
        }

        return new OA\Schema($schemaArgs);
    }

    /**
     * The server-managed column names that should be marked readOnly: the primary key, the timestamp
     * columns, and the soft-delete column (when the model soft-deletes).
     *
     * @param array{
     *     reflection: ReflectionClass<Model>,
     *     casts: array<string, string>,
     *     propertyTags: array<string, PropertyTagValueNode>,
     *     appends: list<string>,
     *     fillable: list<string>,
     *     hidden: list<string>,
     *     visible: list<string>,
     *     timestamps: list<string>,
     *     attributes: array<string, mixed>,
     *     primaryKey: string,
     *     softDeleteColumn: null|string,
     *     table: string,
     * } $metadata
     *
     * @return list<string>
     */
    private function readOnlyNames(array $metadata): array
    {
        $names = [$metadata['primaryKey'], ...$metadata['timestamps']];

        if ($metadata['softDeleteColumn'] !== null) {
            $names[] = $metadata['softDeleteColumn'];
        }

        return $names;
    }
}
