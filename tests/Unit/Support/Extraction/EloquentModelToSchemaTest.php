<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Unit\Support\Extraction;

use Illuminate\Database\Eloquent\Model;
use OpenApi\Annotations as OA;
use OpenApi\Generator;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Radiergummi\OpenApi\Support\Extraction\EloquentModelToSchema;
use Radiergummi\OpenApi\Support\Extraction\MigrationColumnReader;
use Radiergummi\OpenApi\Support\Extraction\ModelFactoryExampleReader;
use Radiergummi\OpenApi\Support\Generator\ComponentSchemaRegistry;
use Radiergummi\OpenApi\Support\Generator\JsonSchemaFromType;
use Radiergummi\OpenApi\Support\PhpDoc\DocBlockParser;
use Radiergummi\OpenApi\Support\Types\TypeNodeResolver;
use Radiergummi\OpenApi\Tests\Fixtures\Enums\ArticleStatus;
use Radiergummi\OpenApi\Tests\Fixtures\Models\AbstractModel;
use Radiergummi\OpenApi\Tests\Fixtures\Models\Article;
use Radiergummi\OpenApi\Tests\Fixtures\Models\AttributesDefaultArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\Author;
use Radiergummi\OpenApi\Tests\Fixtures\Models\ClassFormCastArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\ConflictedMetadataArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\CustomTimestampColumnsArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\DateCastArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\DecimalAccessorArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\DecimalCastArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\DescribedArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\EncryptedCastArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\FactoryArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\InheritedAsDecimalArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\InheritedCastAttributeArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\JsonColumnArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\NullableColumnArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\OverriddenAsDecimalArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\OverriddenCastAttributeArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\OverriddenTimestampsArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\RawValueArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\ShapedArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\SplitPropertyArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\TraitAsDecimalArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\UntimestampedArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\VisibleArticle;
use Radiergummi\OpenApi\Tests\Fixtures\Models\Widget;
use ReflectionMethod;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;

use function Radiergummi\OpenApi\is_defined;
use function Radiergummi\OpenApi\is_undefined;

uses()->group('openapi');

/**
 * Builds a reader wired to the fixture migrations directory, for tests that need the reader itself
 * (repeated lookups, log assertions) rather than a finished schema.
 */
function modelSchemaReader(
    ComponentSchemaRegistry $registry,
    bool $readMigrationColumns = true,
    ?LoggerInterface $logger = null,
): EloquentModelToSchema {
    $logger ??= new NullLogger();

    return new EloquentModelToSchema(
        registry: $registry,
        jsonSchemaFromType: new JsonSchemaFromType($logger, $registry),
        typeResolver: TypeResolver::create(),
        typeNodeResolver: TypeNodeResolver::create(),
        docBlockParser: DocBlockParser::create(),
        logger: $logger,
        factoryExampleReader: new ModelFactoryExampleReader(seed: 1234, logger: $logger),
        migrationColumnReader: new MigrationColumnReader(
            migrationsDirectory: dirname(__DIR__, 3) . '/Fixtures/Migrations',
            logger: $logger,
        ),
        readMigrationColumns: $readMigrationColumns,
    );
}

/**
 * Builds the model's schema and returns the live OA\Schema object. Assert on the object's
 * properties to see the OAS 3.1 type unions (`type: ['…', 'null']`) — swagger-php's raw
 * json_encode down-converts those to the 3.0 `nullable: true` form, so {@see readModelSchema()}
 * (the array view) is only suitable for version-agnostic assertions.
 *
 * @param class-string<Model> $modelClass
 */
function buildModelSchema(
    string $modelClass,
    bool $readMigrationColumns = true,
    ?LoggerInterface $logger = null,
): OA\Schema {
    $registry = new ComponentSchemaRegistry();
    $reader = modelSchemaReader($registry, $readMigrationColumns, $logger);

    $key = $reader->build($modelClass);

    /** @var OA\Schema $schema */
    $schema = collect($registry->all())->firstWhere('schema', $key);

    return $schema;
}

/**
 * @param class-string<Model> $modelClass
 *
 * @return array<string, mixed>
 */
function readModelSchema(string $modelClass): array
{
    return json_decode(json_encode(buildModelSchema($modelClass)), associative: true);
}

/**
 * The context of each discarded-keyword warning a recording logger captured, ignoring anything the
 * migration reader logged along the way.
 *
 * @param AbstractLogger&object{records: list<array{
 *     level: mixed, message: string, context: array<string, mixed>
 * }>} $logger
 *
 * @return array<int, array<string, mixed>>
 */
function discardedKeywordWarnings(AbstractLogger $logger): array
{
    return collect($logger->records)
        ->filter(static fn(array $record): bool => str_contains($record['message'], 'inapplicable'))
        ->map(static fn(array $record): array => $record['context'])
        ->values()
        ->all();
}

/**
 * Runs the keyword-applicability pass over a hand-built property, in place.
 *
 * Reaches past the public surface deliberately: the pass must refuse to prune a format it does not
 * recognise, and no producer feeding this class emits one, so the guarantee has no reachable input
 * to assert it through.
 */
function dropInapplicableKeywordsOn(OA\Property $property): void
{
    $reader = modelSchemaReader(new ComponentSchemaRegistry());

    (new ReflectionMethod($reader, 'dropInapplicableKeywords'))
        ->invoke($reader, ConflictedMetadataArticle::class, $property);
}

/**
 * Returns the named property object from a built model schema.
 */
function modelProperty(OA\Schema $schema, string $name): OA\Property
{
    /** @var OA\Property $property */
    $property = collect($schema->properties)->firstWhere('property', $name);

    return $property;
}

it('maps datetime casts to string/date-time', function (): void {
    $schema = readModelSchema(Article::class);

    expect($schema['type'])
        ->toBe('object')
        ->and($schema['properties']['published_at']['type'])->toBe('string')
        ->and($schema['properties']['published_at']['format'])->toBe('date-time');
});

it('documents a bare date cast as the timestamp a stock model serialises', function (): void {
    $properties = readModelSchema(DateCastArticle::class)['properties'];

    expect($properties['bare_date'])->toBe(['type' => 'string', 'format' => 'date-time'])
        ->and($properties['immutable_bare_date'])->toBe(['type' => 'string', 'format' => 'date-time']);
});

it('documents a date cast with an explicit Y-m-d format as a calendar date', function (): void {
    $properties = readModelSchema(DateCastArticle::class)['properties'];

    expect($properties['calendar_date'])->toBe(['type' => 'string', 'format' => 'date'])
        ->and($properties['immutable_calendar_date'])->toBe(['type' => 'string', 'format' => 'date']);
});

it('claims no format for a date cast with any other custom format', function (): void {
    $properties = readModelSchema(DateCastArticle::class)['properties'];

    expect($properties['custom_date'])->toBe(['type' => 'string']);
});

it('excludes $hidden fields', function (): void {
    $schema = readModelSchema(Article::class);

    expect($schema['properties'])->not->toHaveKey('internal_notes');
});

it('includes $appends names in the property set', function (): void {
    $schema = readModelSchema(Article::class);

    expect($schema['properties'])->toHaveKey('reading_time');
});

it('types scalar @property fields and expresses nullable ones via the OAS 3.1 idiom', function (): void {
    $schema = buildModelSchema(Article::class);

    // OAS 3.1 removed `nullable`; a nullable scalar widens its `type` to include 'null'. Asserted
    // on the object because swagger-php's json_encode down-converts the union to `nullable: true`.
    expect(modelProperty($schema, 'title')->type)
        ->toBe('string')
        ->and(modelProperty($schema, 'subtitle')->type)->toBe(['string', 'null']);
});

it('marks non-nullable @property fields required and omits nullable ones', function (): void {
    $schema = readModelSchema(Article::class);

    expect($schema['required'] ?? [])
        ->toContain('title')
        ->and($schema['required'] ?? [])->not
        ->toContain('subtitle')
        ->and($schema['required'] ?? [])->not->toContain('internal_notes');
});

it('marks a cast-typed field required when its @property is non-nullable', function (): void {
    $schema = readModelSchema(Article::class);

    expect($schema['required'] ?? [])->toContain('published_at');
});

it('maps an enum cast to a $ref into a shared reusable enum component', function (): void {
    $registry = new ComponentSchemaRegistry();
    $logger = new NullLogger();

    $reader = new EloquentModelToSchema(
        registry: $registry,
        jsonSchemaFromType: new JsonSchemaFromType($logger, $registry),
        typeResolver: TypeResolver::create(),
        typeNodeResolver: TypeNodeResolver::create(),
        docBlockParser: DocBlockParser::create(),
        logger: $logger,
        factoryExampleReader: new ModelFactoryExampleReader(seed: 1234, logger: $logger),
    );

    $reader->build(Article::class);

    $article = json_decode(json_encode(collect($registry->all())->firstWhere('schema', 'Article')), true);
    $component = json_decode(json_encode(collect($registry->all())->firstWhere('schema', 'ArticleStatus')), true);

    expect($article['properties']['status']['$ref'])
        ->toBe('#/components/schemas/ArticleStatus')
        ->and($component['type'])->toBe('string')
        ->and($component['enum'])->toBe(['draft', 'published']);
});

it('types an $appends accessor from its return type', function (): void {
    $schema = readModelSchema(Article::class);

    expect($schema['properties']['reading_time']['type'])->toBe('integer');
});

it('restricts the property set to $visible when the allow-list is non-empty', function (): void {
    $schema = readModelSchema(VisibleArticle::class);

    expect(array_keys($schema['properties'] ?? []))
        ->toContain('title')
        ->and(array_keys($schema['properties'] ?? []))->toContain('reading_time')
        ->and($schema['properties'] ?? [])->not->toHaveKey('secret');
});

it('emits a $ref for a @property-read model relation and registers the nested component', function (): void {
    $registry = new ComponentSchemaRegistry();
    $logger = new NullLogger();

    $reader = new EloquentModelToSchema(
        registry: $registry,
        jsonSchemaFromType: new JsonSchemaFromType($logger, $registry),
        typeResolver: TypeResolver::create(),
        typeNodeResolver: TypeNodeResolver::create(),
        docBlockParser: DocBlockParser::create(),
        logger: $logger,
        factoryExampleReader: new ModelFactoryExampleReader(seed: 1234, logger: $logger),
    );

    $reader->build(Article::class);

    $article = json_decode(json_encode(collect($registry->all())->firstWhere('schema', 'Article')), true);
    $authorRegistered = collect($registry->all())->firstWhere('schema', 'Author');

    expect($article['properties']['author']['$ref'])
        ->toBe('#/components/schemas/Author')
        ->and($authorRegistered)->not->toBeNull();
});

it('wraps a nullable relation $ref in oneOf (OAS 3.1) rather than a dropped sibling nullable', function (): void {
    $schema = readModelSchema(Article::class);

    // A bare $ref ignores sibling keywords in OAS 3.1, so nullability must be expressed as a
    // oneOf of the ref and a null type — not `{$ref, nullable: true}`.
    $editor = $schema['properties']['editor'];

    expect($editor)->not
        ->toHaveKey('$ref')
        ->and($editor)->not
        ->toHaveKey('nullable')
        ->and($editor['oneOf'])->toBe([
            ['$ref' => '#/components/schemas/Author'],
            ['type' => 'null'],
        ]);
});

it('types created_at/updated_at as nullable date-time when the model uses timestamps', function (): void {
    $schema = buildModelSchema(Article::class);

    expect(modelProperty($schema, 'created_at')->type)
        ->toBe(['string', 'null'])
        ->and(modelProperty($schema, 'created_at')->format)->toBe('date-time')
        ->and(modelProperty($schema, 'updated_at')->type)->toBe(['string', 'null'])
        ->and(modelProperty($schema, 'updated_at')->format)->toBe('date-time');
});

it('never marks default-typed timestamp columns required', function (): void {
    $schema = readModelSchema(Article::class);

    expect($schema['required'] ?? [])->not
        ->toContain('created_at')
        ->and($schema['required'] ?? [])->not->toContain('updated_at');
});

it('omits timestamp columns when $timestamps is disabled', function (): void {
    $schema = readModelSchema(UntimestampedArticle::class);

    expect($schema['properties'] ?? [])->not
        ->toHaveKey('created_at')
        ->and($schema['properties'] ?? [])->not->toHaveKey('updated_at');
});

it('respects renamed and disabled timestamp columns via the framework constants', function (): void {
    $schema = readModelSchema(CustomTimestampColumnsArticle::class);

    expect($schema['properties'])
        ->toHaveKey('creation_date')
        ->and($schema['properties']['creation_date']['format'])->toBe('date-time')
        ->and($schema['properties'])->not
        ->toHaveKey('created_at')
        ->and($schema['properties'] ?? [])->not->toHaveKey('updated_at');
});

it('lets an explicit @property tag or cast win over the timestamp default', function (): void {
    $schema = buildModelSchema(OverriddenTimestampsArticle::class);

    // `@property Carbon $created_at` is non-nullable: plain string, required.
    expect(modelProperty($schema, 'created_at')->type)
        ->toBe('string')
        ->and(modelProperty($schema, 'created_at')->format)->toBe('date-time')
        // The explicit `date:Y-m-d` cast beats the date-time default.
        ->and(modelProperty($schema, 'updated_at')->type)->toBe('string')
        ->and(modelProperty($schema, 'updated_at')->format)->toBe('date');

    $required = json_decode(json_encode($schema), associative: true)['required'] ?? [];

    expect($required)->toContain('created_at');
});

it('types array/json/collection casts as lists when the @property generic is list-shaped', function (): void {
    $schema = readModelSchema(JsonColumnArticle::class);
    $properties = $schema['properties'];

    expect($properties['aliases'])
        ->toEqual(['type' => 'array', 'items' => ['type' => 'string']])
        ->and($properties['tags'])->toEqual(['type' => 'array', 'items' => ['type' => 'string']])
        ->and($properties['flags'])->toEqual(['type' => 'array', 'items' => ['type' => 'string']])
        ->and($properties['ranks'])->toEqual(['type' => 'array', 'items' => ['type' => 'integer']]);
});

it('treats single-arg array<T>, non-empty-list<T>, and non-empty-array<T> casts as lists (#284)', function (): void {
    // Cast path must agree with the pure-tag path: single-argument array<T> is a list,
    // not an object. Before the fix, listValueType() returned null for these forms,
    // causing jsonCastDefinition() to fall back to type: object.
    $schema = readModelSchema(JsonColumnArticle::class);
    $properties = $schema['properties'];

    expect($properties['labels'])
        ->toEqual(['type' => 'array', 'items' => ['type' => 'string']])
        ->and($properties['scores'])->toEqual(['type' => 'array', 'items' => ['type' => 'integer']])
        ->and($properties['slugs'])->toEqual(['type' => 'array', 'items' => ['type' => 'string']]);
});

it('keeps map-shaped and untagged array casts as objects', function (): void {
    $schema = readModelSchema(JsonColumnArticle::class);
    $properties = $schema['properties'];

    expect($properties['options'])
        ->toEqual(['type' => 'object'])
        ->and($properties['meta'])->toEqual(['type' => 'object']);
});

it('keeps the object cast an object even when the tag is list-shaped', function (): void {
    $schema = readModelSchema(JsonColumnArticle::class);

    expect($schema['properties']['settings'])->toEqual(['type' => 'object']);
});

it('finds the list shape through a nullable @property tag', function (): void {
    $schema = readModelSchema(JsonColumnArticle::class);

    expect($schema['properties']['maybe_tags'])->toEqual(['type' => 'array', 'items' => ['type' => 'string']]);
});

it('emits an array with unconstrained items when the list element is not a scalar keyword', function (): void {
    $schema = readModelSchema(JsonColumnArticle::class);

    // The element type is unknown, but swagger-php validation requires items on every array.
    expect($schema['properties']['milestones'])->toEqual(['type' => 'array', 'items' => []]);
});

it(
    'types class-form JSON casts (AsCollection / AsArrayObject / AsEncryptedCollection) via the @property generic (#252)',
    function (): void {
        $schema = readModelSchema(ClassFormCastArticle::class);
        $properties = $schema['properties'];

        // List-shaped @property → array of the scalar element.
        expect($properties['tags'])
            ->toEqual(['type' => 'array', 'items' => ['type' => 'string']])
            ->and($properties['labels'])->toEqual(['type' => 'array', 'items' => ['type' => 'string']])
            ->and($properties['secrets'])->toEqual(['type' => 'array', 'items' => ['type' => 'string']])
            // Map-shaped @property keeps the conservative object default.
            ->and($properties['options'])->toEqual(['type' => 'object']);
    },
);

it('types the AsStringable class-form cast as a string (#252)', function (): void {
    $schema = readModelSchema(ClassFormCastArticle::class);

    expect($schema['properties']['slug'])->toEqual(['type' => 'string']);
});

it(
    'lets the @property tag type a column behind an unrecognised custom cast instead of swallowing it (#252)',
    function (): void {
        $schema = readModelSchema(ClassFormCastArticle::class);
        $properties = $schema['properties'];

        // A custom CastsAttributes is unknowable at Tier 0, but its @property tag still has a say.
        expect($properties['custom'])
            ->toEqual(['type' => 'string'])
            // No tag → genuinely untyped, the unchanged fallback for an opaque cast.
            ->and($properties['custom_untyped'])->toEqual([]);
    },
);

it('degrades to an unknown-shape schema for a non-instantiable model instead of throwing', function (): void {
    // Regression for #100: `new $modelClass()` on an abstract model throws an Error, which the
    // resolver fault boundary does not catch. The reader must guard instantiation and fall back.
    $schema = readModelSchema(AbstractModel::class);

    expect($schema['type'])
        ->toBe('object')
        ->and($schema)->not->toHaveKey('properties');
});

it('resolves array-shape @property annotations into object schemas (#127)', function (): void {
    $schema = readModelSchema(ShapedArticle::class);
    $properties = $schema['properties'];

    // Sealed shape → object with required keys.
    expect($properties['coordinates']['type'])
        ->toBe('object')
        ->and($properties['coordinates']['properties']['lat']['type'])->toBe('number')
        ->and($properties['coordinates']['required'])->toBe(['lat', 'lng']);

    // Optional key omitted from required.
    expect($properties['address']['properties'])
        ->toHaveKeys(['street', 'unit'])
        ->and($properties['address']['required'])->toBe(['street']);

    // Nested shape → nested object.
    expect($properties['envelope']['properties']['meta']['properties']['source']['type'])->toBe('string');

    // list<array{…}> → array of objects.
    expect($properties['tags']['type'])
        ->toBe('array')
        ->and($properties['tags']['items']['type'])->toBe('object')
        ->and($properties['tags']['items']['properties']['id']['type'])->toBe('integer');
});

it('resolves a non-model class @property via JsonSchemaFromType', function (): void {
    $schema = readModelSchema(ShapedArticle::class);

    // DateTimeImmutable is a class, not a Model, so it flows through JsonSchemaFromType.
    expect($schema['properties']['observed_at'])->toBe(['type' => 'string', 'format' => 'date-time']);
});

it('falls back to an empty property for an unresolvable @property type', function (): void {
    $schema = readModelSchema(ShapedArticle::class);

    // `mixed` resolves to no schema, so the property is present but untyped.
    expect($schema['properties'])
        ->toHaveKey('payload')
        ->and($schema['properties']['payload'])->toBe([]);
});

it(
    'maps encrypted:array/json/collection casts to the same schema as their non-encrypted counterparts (#283)',
    function (): void {
        $schema = readModelSchema(EncryptedCastArticle::class);
        $properties = $schema['properties'];

        // Without a list-shaped @property tag, these default to object (same as plain array/json/collection).
        expect($properties['settings'])
            ->toEqual(['type' => 'object'])
            ->and($properties['preferences'])->toEqual(['type' => 'object'])
            ->and($properties['data'])->toEqual(['type' => 'object']);
    },
);

it('maps encrypted:object cast to type: object (#283)', function (): void {
    $schema = readModelSchema(EncryptedCastArticle::class);

    expect($schema['properties']['payload'])->toEqual(['type' => 'object']);
});

it('keeps bare encrypted cast as type: string (#283)', function (): void {
    $schema = readModelSchema(EncryptedCastArticle::class);

    expect($schema['properties']['secret'])->toEqual(['type' => 'string']);
});

it('respects @property list hints for encrypted:array and encrypted:collection casts (#283)', function (): void {
    $schema = readModelSchema(EncryptedCastArticle::class);
    $properties = $schema['properties'];

    // A list-shaped @property tag disambiguates to an array, exactly as with plain array/collection.
    expect($properties['tags'])
        ->toEqual(['type' => 'array', 'items' => ['type' => 'string']])
        ->and($properties['labels'])->toEqual(['type' => 'array', 'items' => ['type' => 'string']])
        ->and($properties['options'])->toEqual(['type' => 'object']);
});

it('seeds property examples from the model factory definition', function (): void {
    $schema = buildModelSchema(FactoryArticle::class);

    expect(modelProperty($schema, 'title')->example)
        ->toBeString()
        ->and(modelProperty($schema, 'views')->example)->toBeInt();
});

it('leaves properties without an example when the model has no factory', function (): void {
    $schema = buildModelSchema(Author::class);

    // Generator::UNDEFINED marks an unset swagger-php field.
    expect(modelProperty($schema, 'name')->example)->toBe(Generator::UNDEFINED);
});

it('captures @property trailing descriptions in the schema', function (): void {
    $schema = buildModelSchema(DescribedArticle::class);

    expect(modelProperty($schema, 'email')->description)
        ->toBe('The primary contact email.')
        ->and(modelProperty($schema, 'slug')->description)->toBe('URL-safe identifier.')
        ->and(modelProperty($schema, 'published_at')->description)->toBe('When the article went live.');
});

it('emits no description for a schema @property without trailing text', function (): void {
    $schema = buildModelSchema(DescribedArticle::class);

    expect(is_undefined(modelProperty($schema, 'name')->description))->toBeTrue();
});

it('keeps the @property prose as a description sibling of a $ref enum property', function (): void {
    // schemaFor promotes the backed enum to a component $ref; OpenAPI 3.1 allows a description
    // sibling to $ref, so the tag prose is set without clobbering the component's case-list.
    $status = modelProperty(buildModelSchema(DescribedArticle::class), 'status');

    expect($status->ref)
        ->toBe('#/components/schemas/DescribedStatus')
        ->and($status->description)->toBe('A described status tag.');
});

it('keeps the @property prose as a description sibling of a $ref relation property', function (): void {
    // A relation $ref's field description exists nowhere else, so the trailing prose must survive.
    $author = modelProperty(buildModelSchema(DescribedArticle::class), 'author');

    expect($author->ref)
        ->toBe('#/components/schemas/Author')
        ->and($author->description)->toBe("The article's primary author.");
});

it('enriches an uncast string column with the migration format', function (): void {
    // last_ip has no cast; the migration's ipAddress() supplies format: ip and nullable.
    $property = modelProperty(buildModelSchema(Widget::class), 'last_ip');

    expect($property->format)->toBe('ip')
        ->and($property->type)->toBe(['string', 'null']);
});

it('reads maxLength from the migration for an uncast column', function (): void {
    $property = modelProperty(buildModelSchema(Widget::class), 'name');

    expect($property->maxLength)->toBe(120);
});

it('lets a cast win over the migration type, enriching only undefined fields', function (): void {
    // decimal:2 cast yields type: string; the decimal(8,2) migration would say number. The cast type
    // survives, and the migration's numeric multipleOf is discarded as inapplicable to a string.
    // The warning is asserted too: absent multipleOf alone would also hold if none were ever written.
    $logger = recordingLogger();
    $property = modelProperty(buildModelSchema(Widget::class, logger: $logger), 'price');

    expect($property->type)->toBe('string')
        ->and(is_undefined($property->multipleOf))->toBeTrue()
        ->and(discardedKeywordWarnings($logger))->toContain([
            'model' => Widget::class,
            'property' => 'price',
            'keyword' => 'multipleOf',
            'type' => ['string'],
        ]);
});

it('relaxes an uncast unsigned column to minimum 0', function (): void {
    $property = modelProperty(buildModelSchema(Widget::class), 'quantity');

    expect($property->minimum)->toBe(0);
});

it('reads an enum column into the property enum', function (): void {
    $property = modelProperty(buildModelSchema(Widget::class), 'size');

    expect($property->enum)->toBe(['small', 'medium', 'large']);
});

it('reads a migration comment as the property description', function (): void {
    $property = modelProperty(buildModelSchema(Widget::class), 'notes');

    expect($property->description)->toBe('Free-form operator notes.');
});

it('reads a literal migration default', function (): void {
    $property = modelProperty(buildModelSchema(Widget::class), 'label');

    expect($property->default)->toBe('unlabelled');
});

it('leaves a json-cast column untouched by the migration object type', function (): void {
    // configuration is cast to array and the migration declares json; both agree on object,
    // so the result is an object either way (cast wins on type).
    $property = modelProperty(buildModelSchema(Widget::class), 'configuration');

    expect($property->type)->toBe('object');
});

it('emits the baseline schema when migration reading is disabled', function (): void {
    $property = modelProperty(buildModelSchema(Widget::class, readMigrationColumns: false), 'last_ip');

    expect(is_undefined($property->format))->toBeTrue()
        ->and(is_undefined($property->type))->toBeTrue();
});

it('leaves an enum-cast $ref property untouched by a migration enum column', function (): void {
    // status is cast to a backed enum (a $ref); the migration's enum('status', [...]) must not
    // graft an `enum`/`type` sibling onto the $ref.
    $property = modelProperty(buildModelSchema(Widget::class), 'status');

    expect($property->ref)
        ->toBe('#/components/schemas/ArticleStatus')
        ->and(is_undefined($property->enum))->toBeTrue()
        ->and(is_undefined($property->type))->toBeTrue();
});

it('writes no migration keyword beside the oneOf of a nullable relation tag', function (): void {
    // The tag resolved to oneOf: [{$ref}, {type: 'null'}], so the outer node carries no $ref for
    // the reference guard to see, and string('author', 255) would land beside the oneOf.
    $property = modelProperty(buildModelSchema(SplitPropertyArticle::class), 'author');

    expect($property->oneOf)->toHaveCount(2)
        ->and($property->oneOf[0]->ref)->toBe('#/components/schemas/Author')
        ->and(is_undefined($property->maxLength))->toBeTrue()
        ->and(is_undefined($property->oneOf[0]->maxLength))->toBeTrue()
        ->and(is_undefined($property->type))->toBeTrue();
});

it('writes no migration type beside the oneOf of a nullable structured tag', function (): void {
    // A json() column says `object`. Beside oneOf: [{type: 'array'}, {type: 'null'}] that outer
    // type must hold as well as one branch, so the list the tag documents would match nothing.
    $schema = buildModelSchema(SplitPropertyArticle::class);
    $labels = modelProperty($schema, 'labels');
    $settings = modelProperty($schema, 'settings');

    expect(is_undefined($labels->type))->toBeTrue()
        ->and($labels->oneOf)->toHaveCount(2)
        ->and($labels->oneOf[0]->type)->toBe('array')
        ->and($labels->oneOf[1]->type)->toBe('null')
        ->and(is_undefined($settings->type))->toBeTrue()
        ->and($settings->oneOf)->toHaveCount(2)
        ->and($settings->oneOf[0]->type)->toBe('object');
});

it('writes no raw column default onto a split property', function (): void {
    // Both sources hold the stored JSON text, not the decoded value either oneOf branch describes.
    $schema = buildModelSchema(SplitPropertyArticle::class);

    expect(is_undefined(modelProperty($schema, 'labels')->default))->toBeTrue()
        ->and(is_undefined(modelProperty($schema, 'settings')->default))->toBeTrue();
});

it('still reads a migration comment as the description of a split property', function (): void {
    $property = modelProperty(buildModelSchema(SplitPropertyArticle::class), 'author');

    expect($property->description)->toBe('Who wrote it.');
});

it('admits null for a nullable enum column that nothing else types', function (): void {
    // The column contributes members but no type, so there is no type to widen, and the bare
    // enum: ['free', 'paid'] would reject the null the column allows.
    $property = modelProperty(buildModelSchema(NullableColumnArticle::class), 'tier');

    expect(is_undefined($property->enum))->toBeTrue()
        ->and(is_undefined($property->type))->toBeTrue()
        ->and($property->oneOf)->toHaveCount(2)
        ->and($property->oneOf[0]->enum)->toBe(['free', 'paid'])
        ->and(is_undefined($property->oneOf[0]->type))->toBeTrue()
        ->and($property->oneOf[1]->type)->toBe('null');
});

it('keeps the column default beside the oneOf of a nullable untyped enum column', function (): void {
    $property = modelProperty(buildModelSchema(NullableColumnArticle::class), 'plan');

    expect($property->default)->toBe('monthly')
        ->and($property->oneOf)->toHaveCount(2)
        ->and($property->oneOf[0]->enum)->toBe(['monthly', 'yearly'])
        ->and(is_undefined($property->oneOf[0]->default))->toBeTrue();
});

it('leaves a non-nullable untyped enum column as a bare enum', function (): void {
    $property = modelProperty(buildModelSchema(NullableColumnArticle::class), 'size');

    expect($property->enum)->toBe(['small', 'large'])
        ->and(is_undefined($property->oneOf))->toBeTrue();
});

it('resolves a nullable untyped enum column identically through propertyFor()', function (): void {
    $reader = modelSchemaReader(new ComponentSchemaRegistry());
    $property = $reader->propertyFor(NullableColumnArticle::class, 'tier');

    expect($property?->oneOf)->toHaveCount(2)
        ->and($property->oneOf[0]->enum)->toBe(['free', 'paid'])
        ->and($property->oneOf[1]->type)->toBe('null');
});

it('leaves a nullable untyped column carrying only a length bound unwrapped', function (): void {
    // maxLength ignores a null instance, so the property already admits null as it stands.
    $property = modelProperty(buildModelSchema(NullableColumnArticle::class), 'name');

    expect($property->maxLength)->toBe(120)
        ->and(is_undefined($property->type))->toBeTrue()
        ->and(is_undefined($property->oneOf))->toBeTrue();
});

it('widens a nullable uncast json column in place', function (): void {
    $property = modelProperty(buildModelSchema(NullableColumnArticle::class), 'payload');

    expect($property->type)->toBe(['object', 'null'])
        ->and(is_undefined($property->oneOf))->toBeTrue();
});

it('leaves no inapplicable keyword anywhere in a nullable array-cast property', function (
    string $name,
): void {
    // string($n) contributes a maxLength no array or object can carry. A check of the outer node
    // alone cannot fail: it also holds when a oneOf split has merely moved the keyword into a
    // branch, so every branch is read as well.
    $property = modelProperty(buildModelSchema(NullableColumnArticle::class), $name);
    $nodes = [$property, ...(is_undefined($property->oneOf) ? [] : $property->oneOf)];

    foreach ($nodes as $node) {
        expect(is_undefined($node->maxLength))->toBeTrue();
    }
})->with(['labels', 'tags']);

it('widens a nullable array-cast property in place', function (string $name, string $type): void {
    $property = modelProperty(buildModelSchema(NullableColumnArticle::class), $name);

    expect($property->type)->toBe([$type, 'null'])
        ->and(is_undefined($property->oneOf))->toBeTrue();
})->with([
    'a list the tag declares' => ['labels', 'array'],
    'a map with no tag' => ['tags', 'object'],
]);

it('fills the property default from the model $attributes array', function (): void {
    $schema = buildModelSchema(AttributesDefaultArticle::class);

    expect(modelProperty($schema, 'summary')->default)
        ->toBe('No summary provided.')
        ->and(modelProperty($schema, 'priority')->default)->toBe(0);
});

it('honours an explicit null $attributes default and emits it as default: null', function (): void {
    $property = modelProperty(buildModelSchema(AttributesDefaultArticle::class), 'archived_at');

    // array_key_exists, not isset: an explicit `'archived_at' => null` is a real default of null,
    // distinct from an absent entry, and must serialise as "default": null.
    expect(is_undefined($property->default))->toBeFalse()
        ->and($property->default)->toBeNull();
});

it('lets a migration ->default() outrank the $attributes entry for the same column', function (): void {
    // state has both a migration ->default('published') and an $attributes 'draft'; the migration
    // default is written first and the lower-precedence $attributes read is skipped by is_undefined.
    $property = modelProperty(buildModelSchema(AttributesDefaultArticle::class), 'state');

    expect($property->default)->toBe('published');
});

it('writes no default for a property absent from $attributes', function (): void {
    $property = modelProperty(buildModelSchema(AttributesDefaultArticle::class), 'name');

    expect(is_undefined($property->default))->toBeTrue();
});

it('never grafts an $attributes default onto a $ref property', function (): void {
    // status is an enum-cast $ref; its $attributes entry must not add a sibling default that a
    // bare $ref would ignore in OAS 3.1.
    $property = modelProperty(buildModelSchema(AttributesDefaultArticle::class), 'status');

    expect($property->ref)
        ->toBe('#/components/schemas/ArticleStatus')
        ->and(is_undefined($property->default))->toBeTrue();
});

it('fills the $attributes default with no migration column present', function (): void {
    // The common real-world case: a model declares $attributes defaults but no migration is read,
    // so the column-less path must still fill `default` (and still skip an absent entry).
    $schema = buildModelSchema(AttributesDefaultArticle::class, readMigrationColumns: false);

    expect(modelProperty($schema, 'summary')->default)
        ->toBe('No summary provided.')
        ->and(modelProperty($schema, 'state')->default)->toBe('draft')
        ->and(is_undefined(modelProperty($schema, 'name')->default))->toBeTrue();
});

it('drops a numeric keyword when the resolved type has no numeric member', function (): void {
    // The long-lived-app shape: the key migrated to a ULID (@property string) over an old
    // increments('id') column, whose minimum: 0 is inert on a string.
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'id');

    expect($property->type)->toBe('string')
        ->and(is_undefined($property->minimum))->toBeTrue();
});

it('drops a string length keyword when the resolved type has no string member', function (): void {
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'code');

    expect($property->type)->toBe('integer')
        ->and(is_undefined($property->maxLength))->toBeTrue();
});

it('drops a string pattern keyword when the resolved type has no string member', function (): void {
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'device');

    expect($property->type)->toBe('integer')
        ->and(is_undefined($property->pattern))->toBeTrue();
});

it('drops a string keyword from an array-typed property', function (): void {
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'tags');

    expect($property->type)->toBe('array')
        ->and(is_undefined($property->maxLength))->toBeTrue();
});

it('keeps a keyword the resolved type does apply to', function (): void {
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'score');

    expect($property->type)->toBe('integer')
        ->and($property->minimum)->toBe(0);
});

it('drops every inapplicable keyword on a property, not just the first', function (): void {
    // An unsignedDecimal head contributes minimum alongside the scale-derived multipleOf, so the
    // decimal:2 cast's string type leaves both inert; a prune that stopped at the first would keep
    // multipleOf.
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'rate');

    expect($property->type)->toBe('string')
        ->and(is_undefined($property->minimum))->toBeTrue()
        ->and(is_undefined($property->multipleOf))->toBeTrue();
});

it('keeps a keyword while one union member belongs to its type class', function (): void {
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'slug');

    expect($property->type)->toBe(['string', 'null'])
        ->and($property->maxLength)->toBe(20);
});

it('warns for every discarded keyword, naming the model, property and keyword', function (): void {
    $logger = recordingLogger();

    buildModelSchema(ConflictedMetadataArticle::class, logger: $logger);

    $model = ConflictedMetadataArticle::class;

    expect(discardedKeywordWarnings($logger))->toEqualCanonicalizing([
        ['model' => $model, 'property' => 'id', 'keyword' => 'minimum', 'type' => ['string']],
        ['model' => $model, 'property' => 'code', 'keyword' => 'maxLength', 'type' => ['integer']],
        ['model' => $model, 'property' => 'device', 'keyword' => 'pattern', 'type' => ['integer']],
        ['model' => $model, 'property' => 'tags', 'keyword' => 'maxLength', 'type' => ['array']],
        ['model' => $model, 'property' => 'rate', 'keyword' => 'minimum', 'type' => ['string']],
        ['model' => $model, 'property' => 'rate', 'keyword' => 'multipleOf', 'type' => ['string']],
        ['model' => $model, 'property' => 'status', 'keyword' => 'enum', 'type' => ['integer']],
        ['model' => $model, 'property' => 'published_on', 'keyword' => 'format', 'type' => ['integer']],
        ['model' => $model, 'property' => 'flags', 'keyword' => 'enum', 'type' => ['array']],
        ['model' => $model, 'property' => 'reference', 'keyword' => 'format', 'type' => ['integer']],
    ]);
});

it('reports a repeated discarded keyword only once per run', function (): void {
    // propertyFor() is not memoized, so a model reached from fifty routes would otherwise repeat
    // the same warning fifty times.
    $logger = recordingLogger();
    $reader = modelSchemaReader(new ComponentSchemaRegistry(), logger: $logger);

    $reader->propertyFor(ConflictedMetadataArticle::class, 'id');
    $second = $reader->propertyFor(ConflictedMetadataArticle::class, 'id');

    // The second lookup must still be pruned: quieting the log must not quieten the fix with it.
    expect(discardedKeywordWarnings($logger))->toHaveCount(1)
        ->and(is_undefined($second?->minimum))->toBeTrue();
});

// region Value-level keywords: enum and format against the resolved type

it('drops an enum whose members cannot match the resolved type', function (): void {
    // A migration enum() column contributes members but no type of its own, so a contradicting tag
    // leaves string members beside an integer type: an unsatisfiable schema, not merely an inert one.
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'status');

    expect($property->type)->toBe('integer')
        ->and(is_undefined($property->enum))->toBeTrue();
});

it('drops an enum whose string members cannot match an array-typed property', function (): void {
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'flags');

    expect($property->type)->toBe('array')
        ->and(is_undefined($property->enum))->toBeTrue();
});

it('drops a date format the resolved type cannot carry', function (): void {
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'published_on');

    expect($property->type)->toBe('integer')
        ->and(is_undefined($property->format))->toBeTrue();
});

it('drops a uuid format the resolved type cannot carry', function (): void {
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'reference');

    expect($property->type)->toBe('integer')
        ->and(is_undefined($property->format))->toBeTrue();
});

it('keeps an enum whose members match the resolved type', function (): void {
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'state');

    expect($property->type)->toBe('string')
        ->and($property->enum)->toBe(['on', 'off']);
});

it('keeps an enum while one union member matches its members', function (): void {
    // A nullable column reaches the pass already widened to ['string', 'null'], so an every-member
    // rule would strip the enum from every nullable enum column in an app.
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'tier');

    // The kept list also names null: the type admits it, and a closed list would reject it again.
    expect($property->type)->toBe(['string', 'null'])
        ->and($property->enum)->toBe(['free', 'paid', null]);
});

it('keeps a uuid format the resolved type does carry', function (): void {
    // The one format in the table with no other positive assertion in this suite: a typo in its row
    // would prune silently everywhere else.
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'token');

    expect($property->type)->toBe('string')
        ->and($property->format)->toBe('uuid');
});

it('keeps an enum on a property with no resolved type', function (): void {
    // An untyped property short-circuits the whole pass before either value-level check runs, so
    // this covers that early return rather than the enum rule itself.
    $property = modelProperty(buildModelSchema(ConflictedMetadataArticle::class), 'mode');

    expect(is_undefined($property->type))->toBeTrue()
        ->and($property->enum)->toBe(['auto', 'manual']);
});

it('keeps an enum when only some of its members match the resolved type', function (): void {
    // A migration enum() column contributes string members only, so a mixed set is built directly.
    // It still narrows the instance, so one matching member keeps the whole enum: members are never
    // filtered individually.
    $property = new OA\Property(['property' => 'label', 'type' => 'string', 'enum' => ['a', 5]]);

    dropInapplicableKeywordsOn($property);

    expect($property->enum)->toBe(['a', 5]);
});

it('matches an integer enum member against an integer-typed property', function (): void {
    // The numeric member row names both `integer` and `number`, because JSON Schema's `integer` is a
    // subset of `number`. Naming only `number` would read this legitimate pairing as a conflict.
    $property = new OA\Property(['property' => 'weight', 'type' => 'integer', 'enum' => [1, 2]]);

    dropInapplicableKeywordsOn($property);

    expect($property->enum)->toBe([1, 2]);
});

it('keeps a format the applicability table does not list', function (): void {
    // No migration head emits a format outside the table, so this shape is only reachable by
    // building the property directly. An unlisted format is custom or newly registered and its
    // applicable types are unknown here, so it must never be pruned. This is also the guard for a
    // future numeric row: `int64` applies to `integer` even though the OpenAPI format registry
    // spells its JSON data type `number`, so whoever adds the row must list both names.
    $property = new OA\Property(['property' => 'size', 'type' => 'integer', 'format' => 'int64']);

    dropInapplicableKeywordsOn($property);

    expect($property->type)->toBe('integer')
        ->and($property->format)->toBe('int64');
});

// endregion

// region The scale of a decimal cast, expressed as a pattern

/**
 * The named property through both entry points: the whole-model build and the single-property
 * lookup resolve a cast on separate code paths.
 *
 * @param class-string<Model> $modelClass
 *
 * @return array{OA\Property, OA\Property}
 */
function decimalCastProperties(string $modelClass, string $name, ?LoggerInterface $logger = null): array
{
    $single = modelSchemaReader(new ComponentSchemaRegistry(), logger: $logger)
        ->propertyFor($modelClass, $name);

    expect($single)->not->toBeNull();

    /** @var OA\Property $single */
    return [modelProperty(buildModelSchema($modelClass, logger: $logger), $name), $single];
}

/**
 * The distinct keywords reported as discarded from the named property. Each entry point reports
 * through its own reader, so a keyword is logged once per entry point.
 *
 * @param AbstractLogger&object{records: list<array{
 *     level: mixed, message: string, context: array<string, mixed>
 * }>} $logger
 *
 * @return list<string>
 */
function discardedKeywordsFor(AbstractLogger $logger, string $name): array
{
    return collect(discardedKeywordWarnings($logger))
        ->where('property', $name)
        ->pluck('keyword')
        ->unique()
        ->values()
        ->all();
}

/**
 * The pattern generated for a `DecimalCastArticle` attribute, delimited for `preg_match()`.
 *
 * The `D` modifier gives `$` the meaning it has in the ECMA-262 dialect JSON Schema patterns are
 * written in, where it never matches ahead of a trailing line break.
 */
function decimalCastRegularExpression(string $name): string
{
    $pattern = modelProperty(buildModelSchema(DecimalCastArticle::class), $name)->pattern;

    expect($pattern)->toBeString();

    return '/' . $pattern . '/D';
}

it('expresses the scale of a decimal cast as a string pattern', function (
    string $name,
    string $pattern,
): void {
    foreach (decimalCastProperties(DecimalCastArticle::class, $name) as $property) {
        expect($property->type)->toBe('string')
            ->and($property->pattern)->toBe($pattern)
            ->and(is_undefined($property->format))->toBeTrue();
    }
})->with([
    'two places' => ['amount', '^-?\d+\.\d{2}$'],
    'no fraction' => ['whole', '^-?\d+$'],
    'multi-digit scale' => ['precise', '^-?\d+\.\d{10}$'],
    'zero-padded scale' => ['padded', '^-?\d+\.\d{2}$'],
    'zero-padded zero scale' => ['padded_whole', '^-?\d+$'],
]);

it('generates a pattern every value Eloquent serialises under the cast matches', function (
    string $name,
    float|int|string $raw,
    string $served,
): void {
    // The expected string is asserted as well, so the pattern is pinned to the serialiser rather
    // than to a literal: a framework release formatting differently fails here first.
    $value = (new DecimalCastArticle())->setRawAttributes([$name => $raw])->toArray()[$name];

    expect($value)->toBe($served)
        ->and(preg_match(decimalCastRegularExpression($name), $value))->toBe(1);
})->with([
    'float' => ['amount', 12.3, '12.30'],
    'float rounding half up' => ['amount', -12.345, '-12.35'],
    'negative rounding to zero' => ['amount', -0.001, '0.00'],
    'exponent float' => ['amount', 1e3, '1000.00'],
    'integer zero' => ['amount', 0, '0.00'],
    'float with a half' => ['amount', 12.5, '12.50'],
    'float zero' => ['amount', 0.0, '0.00'],
    'negative float zero' => ['amount', -0.0, '0.00'],
    'float beyond integer range' => ['amount', 1.0E+25, '10000000000000000000000000.00'],
    'float below the scale' => ['amount', 1.5e-7, '0.00'],
    'string' => ['amount', '12.3', '12.30'],
    'string with a plus sign' => ['amount', '+5', '5.00'],
    'string without an integer part' => ['amount', '.5', '0.50'],
    'negative string rounding away from zero' => ['amount', '-0.005', '-0.01'],
    'negative string without an integer part' => ['amount', '-.5', '-0.50'],
    'string without a fraction part' => ['amount', '5.', '5.00'],
    'zero-padded scale' => ['padded', '12.3456', '12.35'],
    'no fraction, rounding to zero' => ['whole', '-0.4', '0'],
    'no fraction, rounding away from zero' => ['whole', '-0.5', '-1'],
    'no fraction, float' => ['whole', 12.5, '13'],
    'zero-padded zero scale' => ['padded_whole', '12.3456', '12'],
]);

it('generates a pattern that rejects what the cast never serialises', function (
    string $name,
    string $value,
): void {
    expect(preg_match(decimalCastRegularExpression($name), $value))->toBe(0);
})->with([
    'too few fraction digits' => ['amount', '12.3'],
    'no fraction' => ['amount', '12'],
    'plus sign' => ['amount', '+12.30'],
    'exponent' => ['amount', '1.2e3'],
    'no integer part' => ['amount', '.50'],
    'too many fraction digits' => ['amount', '12.300'],
    'trailing line break' => ['amount', "12.30\n"],
    'fraction under a zero scale' => ['whole', '12.0'],
    'dangling point under a zero scale' => ['whole', '12.'],
]);

it('keeps the pattern beside a decimal column whose multipleOf is discarded', function (): void {
    $logger = recordingLogger();

    foreach (decimalCastProperties(Widget::class, 'price', $logger) as $property) {
        expect($property->type)->toBe('string')
            ->and($property->pattern)->toBe('^-?\d+\.\d{2}$')
            ->and(is_undefined($property->multipleOf))->toBeTrue();
    }

    // The pattern constrains the string the cast resolves to, so only multipleOf is reported.
    expect(discardedKeywordsFor($logger, 'price'))->toBe(['multipleOf']);
});

it('takes the scale from the cast when the column declares another', function (): void {
    // decimal:2 over decimal(10, 4): the cast is what formats the value, so it serves two places.
    foreach (decimalCastProperties(DecimalCastArticle::class, 'rate') as $property) {
        expect($property->pattern)->toBe('^-?\d+\.\d{2}$')
            ->and(is_undefined($property->multipleOf))->toBeTrue();
    }
});

it('keeps the pattern as a sibling of the widened type of a nullable column', function (): void {
    foreach (decimalCastProperties(DecimalCastArticle::class, 'discount') as $property) {
        expect($property->type)->toBe(['string', 'null'])
            ->and($property->pattern)->toBe('^-?\d+\.\d{2}$')
            ->and(is_undefined($property->oneOf))->toBeTrue();
    }
});

it('keeps the pattern beside an unsigned decimal column', function (): void {
    $logger = recordingLogger();

    foreach (decimalCastProperties(ConflictedMetadataArticle::class, 'rate', $logger) as $property) {
        expect($property->type)->toBe('string')
            ->and($property->pattern)->toBe('^-?\d+\.\d{2}$')
            ->and(is_undefined($property->minimum))->toBeTrue()
            ->and(is_undefined($property->multipleOf))->toBeTrue();
    }

    expect(discardedKeywordsFor($logger, 'rate'))->toEqualCanonicalizing(['minimum', 'multipleOf']);
});

it('withholds the pattern from an attribute a get mutator serialises', function (string $name): void {
    // Eloquent skips the cast for a mutated attribute, so the mutator's return value is served.
    foreach (decimalCastProperties(DecimalAccessorArticle::class, $name) as $property) {
        expect($property->type)->toBe('string')
            ->and(is_undefined($property->pattern))->toBeTrue();
    }
})->with([
    'legacy accessor' => ['price'],
    'attribute accessor' => ['total'],
    'attribute accessor of a snake-case key' => ['unit_price'],
    'legacy accessor on a parent model' => ['parent_price'],
    'legacy accessor from a trait' => ['trait_price'],
    // Eloquent derives the method name multibyte-aware, and PHP only folds ASCII case on lookup.
    'legacy accessor of a non-ASCII key' => ['über_preis'],
    // Reflection cannot tell a set-only Attribute from one with a getter without invoking it.
    'set-only attribute' => ['stored_price'],
]);

it('keeps the pattern on an attribute no get mutator serialises', function (string $name): void {
    foreach (decimalCastProperties(DecimalAccessorArticle::class, $name) as $property) {
        expect($property->pattern)->toBe('^-?\d+\.\d{2}$');
    }
})->with([
    'no method of that name' => ['plain'],
    // Only a declared Attribute return type makes a method of the attribute's name an accessor.
    'method returning a string' => ['amount'],
    'method without a return type' => ['subtotal'],
]);

it('withholds the pattern from a model that replaces the decimal serialiser', function (): void {
    // An asDecimal() or castAttribute() override can serve a decimal cast in a shape Eloquent's own
    // formatter would not, whether the model declares it, takes it from a trait or inherits it.
    $modelClasses = [
        OverriddenAsDecimalArticle::class,
        TraitAsDecimalArticle::class,
        InheritedAsDecimalArticle::class,
        OverriddenCastAttributeArticle::class,
        InheritedCastAttributeArticle::class,
    ];

    foreach ($modelClasses as $modelClass) {
        foreach (decimalCastProperties($modelClass, 'price') as $property) {
            expect($property->type)->toBe('string', $modelClass)
                ->and(is_undefined($property->pattern))->toBeTrue($modelClass);
        }
    }
});

it('withholds the pattern from a cast not spelled exactly decimal:<digits>', function (
    string $name,
): void {
    foreach (decimalCastProperties(DecimalCastArticle::class, $name) as $property) {
        expect($property->type)->toBe('string')
            ->and(is_undefined($property->pattern))->toBeTrue();
    }
})->with([
    'no scale' => ['bare'],
    'empty scale' => ['empty'],
    'non-numeric scale' => ['worded'],
    'negative scale' => ['negative'],
    'capitalised keyword' => ['capitalised'],
    'encrypted wrapper' => ['encrypted'],
    'two arguments' => ['paired'],
    'space before the scale' => ['spaced'],
    'signed scale' => ['signed'],
    'fractional scale' => ['fractional'],
    'trailing line break' => ['trailing'],
]);

it('leaves an uncast decimal column a number with multipleOf and no pattern', function (): void {
    foreach (decimalCastProperties(DecimalCastArticle::class, 'weight') as $property) {
        expect($property->type)->toBe('number')
            ->and($property->multipleOf)->toBe(0.001)
            ->and(is_undefined($property->pattern))->toBeTrue();
    }
});

// endregion

// region An example or default the property's own schema rejects

/**
 * Runs the example-and-default check over a hand-built property, in place.
 *
 * Reaches past the public surface for the inputs no producer feeding this class emits today: a
 * pattern beside no type, a pattern PHP cannot compile, a numeric enum.
 */
function dropRejectedAnnotationsOn(OA\Property $property, ?LoggerInterface $logger = null): void
{
    $reader = modelSchemaReader(new ComponentSchemaRegistry(), logger: $logger);

    (new ReflectionMethod($reader, 'dropRejectedAnnotations'))
        ->invoke($reader, RawValueArticle::class, $property);
}

/**
 * The debug records of dropped examples and defaults a recording logger captured.
 *
 * @param AbstractLogger&object{records: list<array{
 *     level: mixed, message: string, context: array<string, mixed>
 * }>} $logger
 *
 * @return array<int, array{level: mixed, message: string, context: array<string, mixed>}>
 */
function rejectedAnnotationRecords(AbstractLogger $logger): array
{
    return collect($logger->records)
        ->filter(static fn(array $record): bool => str_contains($record['message'], 'rejects'))
        ->values()
        ->all();
}

it('drops a factory example the property schema rejects, leaving the schema as it was', function (
    string $name,
    string $type,
    ?string $format = null,
    ?string $pattern = null,
): void {
    $property = modelProperty(buildModelSchema(RawValueArticle::class), $name);

    expect(is_undefined($property->example))->toBeTrue()
        ->and($property->type)->toBe($type)
        ->and($property->format)->toBe($format ?? Generator::UNDEFINED)
        ->and($property->pattern)->toBe($pattern ?? Generator::UNDEFINED);
})->with([
    'float under a decimal cast' => ['price', 'string', null, '^-?\d+\.\d{2}$'],
    'string short of the decimal scale' => ['fee', 'string', null, '^-?\d+\.\d{2}$'],
    'non-numeric string under a decimal cast' => ['tax', 'string', null, '^-?\d+\.\d{2}$'],
    'decimal string with a trailing line break' => ['surcharge', 'string', null, '^-?\d+\.\d{2}$'],
    'integer under a boolean cast' => ['active', 'boolean'],
    'numeric string under an integer cast' => ['count', 'integer'],
    'fractional float under an integer cast' => ['half', 'integer'],
    'numeric string under a float cast' => ['ratio', 'number'],
    'integer under a string cast' => ['label', 'string'],
    'database timestamp under a datetime cast' => ['published_at', 'string', 'date-time'],
    'database timestamp under a date cast' => ['released_on', 'string', 'date'],
    'JSON text under an array cast' => ['options', 'object'],
    'null under a cast that does not admit it' => ['rank', 'integer'],
]);

it('keeps a factory example the property schema accepts', function (
    string $name,
    mixed $example,
): void {
    expect(modelProperty(buildModelSchema(RawValueArticle::class), $name)->example)->toBe($example);
})->with([
    'padded string under a decimal cast' => ['exact_price', '12.30'],
    'boolean' => ['enabled', true],
    'integer' => ['total', 42],
    'float without a fraction under an integer cast' => ['round', 2.0],
    'float' => ['score', 0.5],
    'integer under a float cast' => ['whole_score', 1],
    'string' => ['title', 'Hello'],
    'timestamp in UTC' => ['created_on', '2024-01-02T03:04:05Z'],
    'timestamp with an offset' => ['offset_at', '2024-01-02T03:04:05+02:00'],
    // The shape Eloquent serialises a date cast in by default.
    'timestamp with fractional seconds' => ['served_at', '2024-01-02T03:04:05.000000Z'],
    'calendar date' => ['day', '2024-01-02'],
    'null on a nullable column' => ['retired_at', null],
    'member of an untyped enum column' => ['tier', 'paid'],
    // Nothing describes the property, so there is nothing for the value to contradict.
    'any value on an undescribed property' => ['note', 7],
    // A value beside a $ref would have to be judged against the referenced schema.
    'any value beside an enum cast reference' => ['status', 'draft'],
]);

it('drops a default the property schema rejects', function (string $name): void {
    $single = modelSchemaReader(new ComponentSchemaRegistry())
        ->propertyFor(RawValueArticle::class, $name);

    expect(is_undefined(modelProperty(buildModelSchema(RawValueArticle::class), $name)->default))
        ->toBeTrue()
        ->and(is_undefined($single?->default))->toBeTrue();
})->with([
    'integer under a decimal cast' => ['price'],
    'integer under a boolean cast' => ['active'],
    'numeric string under an integer cast' => ['count'],
    'JSON text under an array cast' => ['options'],
    'null under a cast that does not admit it' => ['rank'],
    'list under an array cast documented as an object' => ['entries'],
    // An empty PHP array encodes as a JSON array, never as an object.
    'empty array under an array cast documented as an object' => ['blank'],
    'non-member of a string-typed enum column' => ['level'],
    'non-member of an untyped enum column' => ['plan'],
]);

it('keeps a default the property schema accepts', function (string $name, mixed $default): void {
    $single = modelSchemaReader(new ComponentSchemaRegistry())
        ->propertyFor(RawValueArticle::class, $name);

    expect(modelProperty(buildModelSchema(RawValueArticle::class), $name)->default)->toBe($default)
        ->and($single?->default)->toBe($default);
})->with([
    'padded string under a decimal cast' => ['exact_price', '0.00'],
    'boolean' => ['enabled', false],
    'integer' => ['total', 3],
    'null on a nullable column' => ['retired_at', null],
    'map under an array cast documented as an object' => ['settings', ['a' => 1]],
    'empty array under an array cast documented as a list' => ['labels', []],
    'member of a string-typed enum column' => ['mode', 'auto'],
    'member of an untyped enum column' => ['tier', 'paid'],
    // No JSON type can be named for an object, so it cannot be judged.
    'object' => ['kind', ArticleStatus::Draft],
    // Nothing describes the property, so there is nothing for the value to contradict.
    'any value on an undescribed property' => ['note', 'n/a'],
]);

it('drops the example of an untyped enum column when it is no member', function (): void {
    $property = modelProperty(buildModelSchema(RawValueArticle::class), 'plan');

    expect(is_undefined($property->example))->toBeTrue()
        ->and(is_undefined($property->type))->toBeTrue()
        ->and($property->enum)->toBe(['free', 'paid']);
});

it('lets no lower-ranked default replace a rejected migration default', function (): void {
    // quota has a migration default the integer cast rejects and an $attributes entry it accepts.
    // The check runs once every source has written, so the outranked entry stays outranked.
    foreach (decimalCastProperties(RawValueArticle::class, 'quota') as $property) {
        expect($property->type)->toBe('integer')
            ->and(is_undefined($property->default))->toBeTrue();
    }
});

it('keeps the fitting default of an uncast, untagged column', function (): void {
    expect(modelProperty(buildModelSchema(Widget::class), 'label')->default)->toBe('unlabelled');
});

it('leaves the default beside the oneOf of a composed property alone', function (): void {
    $property = modelProperty(buildModelSchema(NullableColumnArticle::class), 'plan');

    expect($property->oneOf)->toHaveCount(2)
        ->and($property->default)->toBe('monthly');
});

it('keeps the examples a factory generates for matching casts', function (): void {
    $schema = buildModelSchema(FactoryArticle::class);

    expect(modelProperty($schema, 'title')->example)->toBeString()
        ->and(modelProperty($schema, 'views')->example)->toBeInt()
        ->and(modelProperty($schema, 'published')->example)->toBeBool();
});

it('reports each dropped example and default once, at debug level', function (): void {
    $logger = recordingLogger();
    $reader = modelSchemaReader(new ComponentSchemaRegistry(), logger: $logger);

    $reader->propertyFor(RawValueArticle::class, 'price');
    $reader->propertyFor(RawValueArticle::class, 'price');
    $reader->propertyFor(RawValueArticle::class, 'level');
    $reader->build(RawValueArticle::class);

    $records = collect(rejectedAnnotationRecords($logger));
    $contexts = $records->pluck('context');

    expect($records->pluck('level')->unique()->all())->toBe(['debug'])
        ->and($contexts->where('property', 'price')->values()->all())->toBe([
            [
                'model' => RawValueArticle::class,
                'property' => 'price',
                'keyword' => 'default',
                'reason' => 'type',
                'value' => 0,
                'format' => null,
            ],
            [
                'model' => RawValueArticle::class,
                'property' => 'price',
                'keyword' => 'example',
                'reason' => 'type',
                'value' => 12.3,
                'format' => null,
            ],
        ])
        ->and($contexts->where('property', 'level')->values()->all())->toBe([
            [
                'model' => RawValueArticle::class,
                'property' => 'level',
                'keyword' => 'default',
                'reason' => 'enum',
                'value' => 'extreme',
                'format' => null,
            ],
        ])
        ->and($contexts->firstWhere('property', 'fee')['reason'] ?? null)->toBe('pattern')
        ->and($contexts->firstWhere('property', 'published_at'))->toBe([
            'model' => RawValueArticle::class,
            'property' => 'published_at',
            'keyword' => 'example',
            'reason' => 'format',
            'value' => '2024-01-02 03:04:05',
            'format' => 'date-time',
        ]);
});

it('raises no warning for a dropped example or default', function (): void {
    $logger = recordingLogger();

    buildModelSchema(RawValueArticle::class, logger: $logger);

    expect(rejectedAnnotationRecords($logger))->not->toBeEmpty()
        ->and(collect($logger->records)->where('level', 'warning')->where('context.keyword', 'example'))
        ->toBeEmpty()
        ->and(collect($logger->records)->where('level', 'warning')->where('context.keyword', 'default'))
        ->toBeEmpty();
});

it('judges a hand-built property by each rule on its own', function (
    array $definition,
    bool $kept,
): void {
    $property = new OA\Property(['property' => 'subject', ...$definition]);
    $keyword = array_key_exists('default', $definition) ? 'default' : 'example';

    dropRejectedAnnotationsOn($property);

    expect(is_defined($property->{$keyword}))->toBe($kept);
})->with([
    // The pattern and enum rules hold without a resolved type; only the type rule needs one.
    'untyped, pattern fails' => [['pattern' => '^[a-z]+$', 'example' => 'ABC'], false],
    'untyped, pattern matches' => [['pattern' => '^[a-z]+$', 'example' => 'abc'], true],
    'untyped, pattern beside a non-string' => [['pattern' => '^[a-z]+$', 'example' => 5], true],
    'untyped, enum fails' => [['enum' => ['a', 'b'], 'default' => 'c'], false],
    'untyped, enum matches' => [['enum' => ['a', 'b'], 'default' => 'a'], true],
    'untyped, date format fails' => [['format' => 'date', 'example' => '02.01.2024'], false],
    'untyped, nothing to judge by' => [['example' => 'anything'], true],

    // JSON Schema anchors `$` at the very end, where PCRE would also match ahead of a line break.
    'pattern, trailing line break' => [
        ['type' => 'string', 'pattern' => '^[a-z]+$', 'example' => "abc\n"],
        false,
    ],
    'pattern containing the usual delimiter' => [
        ['type' => 'string', 'pattern' => '^a/b$', 'example' => 'a/b'],
        true,
    ],
    'pattern containing the usual delimiter, value fails' => [
        ['type' => 'string', 'pattern' => '^a/b$', 'example' => 'a-b'],
        false,
    ],
    'pattern containing an escaped delimiter' => [
        ['type' => 'string', 'pattern' => '^a\/b$', 'example' => 'a-b'],
        false,
    ],
    // A pattern counts characters, not bytes.
    'pattern over a non-ASCII value' => [
        ['type' => 'string', 'pattern' => '^.$', 'example' => 'ü'],
        true,
    ],
    'pattern that does not compile' => [
        ['type' => 'string', 'pattern' => '^(unclosed', 'example' => 'anything'],
        true,
    ],

    'enum, integer member as a float' => [['type' => 'number', 'enum' => [1, 2], 'default' => 1.0], true],
    'enum, numeric string is no number' => [['type' => 'string', 'enum' => ['1'], 'default' => '2'], false],
    'enum, loose match is no match' => [['enum' => [0, 1], 'default' => false], false],
    'enum, empty list' => [['type' => 'string', 'enum' => [], 'default' => 'a'], true],
    'enum, null named among the members' => [
        ['type' => ['string', 'null'], 'enum' => ['a', null], 'default' => null],
        true,
    ],

    'type, union member' => [['type' => ['integer', 'string'], 'example' => 'a'], true],
    'type, outside the union' => [['type' => ['integer', 'string'], 'example' => true], false],
    'type, not-a-number float under an integer' => [['type' => 'integer', 'example' => NAN], false],

    'date-time, lowercase separators' => [
        ['type' => 'string', 'format' => 'date-time', 'example' => '2024-01-02t03:04:05z'],
        true,
    ],
    'date-time, no offset' => [
        ['type' => 'string', 'format' => 'date-time', 'example' => '2024-01-02T03:04:05'],
        false,
    ],
    'date-time, calendar date only' => [
        ['type' => 'string', 'format' => 'date-time', 'example' => '2024-01-02'],
        false,
    ],
    'date-time, trailing line break' => [
        ['type' => 'string', 'format' => 'date-time', 'example' => "2024-01-02T03:04:05Z\n"],
        false,
    ],
    'date, full timestamp' => [
        ['type' => 'string', 'format' => 'date', 'example' => '2024-01-02T03:04:05Z'],
        false,
    ],
    'date, trailing line break' => [
        ['type' => 'string', 'format' => 'date', 'example' => "2024-01-02\n"],
        false,
    ],
    'a format that is not judged' => [
        ['type' => 'string', 'format' => 'uuid', 'example' => 'not-a-uuid'],
        true,
    ],
    'a date format beside a nullable type and null' => [
        ['type' => ['string', 'null'], 'format' => 'date-time', 'default' => null],
        true,
    ],

    // Both carry a type the value fails, so only the exemption can be what keeps it.
    'reference' => [
        ['ref' => '#/components/schemas/Status', 'type' => 'string', 'example' => 5],
        true,
    ],
    'composed' => [
        ['oneOf' => [new OA\Schema(['type' => 'integer'])], 'type' => 'string', 'default' => 5],
        true,
    ],
]);

it('raises no PHP warning for a pattern that does not compile, and leaves no handler behind', function (): void {
    $property = new OA\Property([
        'property' => 'subject',
        'type' => 'string',
        'pattern' => '^(unclosed',
        'example' => 'anything',
    ]);
    $raised = [];

    // A warning that bypasses the handler below still lands here.
    error_clear_last();

    $handler = static function (int $severity, string $message) use (&$raised): bool {
        $raised[] = $message;

        return true;
    };

    set_error_handler($handler);

    try {
        dropRejectedAnnotationsOn($property);

        // Reading the handler in place means installing another for a moment.
        $handlerAfterwards = set_error_handler(null);
        restore_error_handler();
    } finally {
        restore_error_handler();
    }

    expect($raised)->toBe([])
        ->and(error_get_last())->toBeNull()
        // A handler left behind would go on swallowing every later warning of the run.
        ->and($handlerAfterwards)->toBe($handler)
        ->and($property->example)->toBe('anything');
});

// endregion
