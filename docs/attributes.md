# Attribute catalog

Authoring attributes live in `Radiergummi\OpenApi\Attributes`. Import
once and reference via the namespace alias:

```php
use Radiergummi\OpenApi\Attributes as OpenApi;

#[OpenApi\Operation(summary: 'Create a flight.')]
public function store(FlightData $data): FlightData { … }
```

Use them when convention can't derive what you need. Runnable examples live
in [Recipes](recipes.md).

## Operation-level attributes

Attach to controller classes or methods.

| Attribute | Target | Repeatable | Purpose |
|---|---|---|---|
| `Operation` | class, method | no | Override `summary`, `description`, `operationId`, or the auto-derived tag set. `replace: true` discards auto-derived tags; the default merges. `streaming: true` advertises `text/event-stream` as the response content type. |
| `Summary` | class, method | no | On a controller/operation: set the operation summary. Standalone alternative to `#[Operation(summary: …)]`. Precedence: method `#[Summary]` → method `#[Operation(summary)]` → method docblock → class `#[Summary]` → class `#[Operation(summary)]`. Class-level placement is for `__invoke` controllers. On a Spatie `Data` class or Eloquent `JsonResource` class: sets the component schema's `title`. |
| `Description` | class, method | no | Same as `#[Summary]` but for the long-form description. On a Data / JsonResource class it sets the component schema's `description`. |
| `Tag` | class, method | yes | Add a tag to the already-derived set (merge, not replace). |
| `QueryParam` | class, method | yes | Document an ad-hoc query string parameter, or override an inferred `$request->query()` read of the same name. Each instance defines one parameter. |
| `RequestBody` | method | no | Override the request-body `description`, `required`, or `mediaType` (a `Radiergummi\OpenApi\Enums\MediaType` case, e.g., `MediaType::MultipartFormData`). Pass `mediaTypes:` a list of `MediaType` cases to offer the same body under several content types (one entry per type, same schema); `mediaTypes` wins over `mediaType`. Set `discriminator:` to a property name to switch the body to a `oneOf` + `discriminator` built from `#[RequestVariant]` branches. |
| `RequestVariant` | method | yes | Declare one branch of a discriminated request body. Requires `#[RequestBody(discriminator: '…')]` on the same method. See [Discriminated request bodies](#discriminated-request-bodies). |
| `ResponseResource` | class, method | no | Explicit response-resource class, for a return type too loose to name one. `collection: true/false` overrides envelope detection; `null` auto-detects. The attribute names the class and cardinality, not the status: the resource is documented under the status a `response()->json(<resource>, <status>)` wrapper authors when that is statically readable, and otherwise under the route's conventional success status (`200`, or `201` on a resourceful `store()`). A non-2xx status makes the response yield entirely; a `204` or a `205`, which may carry no body, is documented under that status without one. |
| `Response` | method | yes | Add an extra response by status code, with optional `ref` (a resolver-resolved class), inline `schema`, and `mediaType`. Pass `mediaTypes:` a list of `MediaType` cases to emit the same response under several content types (one entry per type, same schema); `mediaTypes` wins over `mediaType`. A `ref` or `schema` on a status that forbids content (`204`, `205`, `304`) is left out of the document, and the `response.contentless-status-has-body` lint rule reports it (as does the `openapi.response.contentlessStatusHasBody` PHPStan rule, at edit time). |
| `Example` | method | yes | Named example payload for the request body. |
| `ResponseExample` | method | yes | Named example for a specific response status. |
| `ResponseExampleFile` | method | yes | Attach a JSON file's contents as the example for a response (primary by default; `status:` targets a specific one). Path is relative to the project root and must be valid JSON. |
| `Header` | class, method | yes | Document a custom request header parameter on the operation, or override an inferred `$request->header('…')` read of the same name. Header names are matched case-insensitively (RFC 9110), so a case-differing attribute and inferred read collapse to one parameter; cookie names stay case-sensitive. |
| `CookieParam` | class, method | yes | Document a cookie parameter, or override an inferred `$request->cookie('…')` read of the same name. Each instance defines one `in: cookie` parameter; the schema type defaults to `string`. A bare `$request->cookie('…')` read is already inferred (`string`, optional) — reach for this attribute to add a type, description, `required`, enum, or other constraints. |
| `ResponseHeader` | class, method | yes | Document a custom response header. Set `status:` to scope to a specific response status (defaults to the primary 2xx). |
| `Security` | class, method | yes | Override the auto-derived scopes. Pass an empty list for "token required, no specific scope". `scheme:` targets a specific scheme name from `openapi.security_schemes` (or one of the Passport-derived defaults); omit for the project default. Stack multiple instances to advertise OR-alternatives (any one set of credentials satisfies the operation). See [Declare custom security schemes](recipes.md#declare-custom-security-schemes). |
| `PublicEndpoint` | class, method | no | Mark as public (no auth advertised) even if middleware would imply otherwise. |
| `Hide` | class, method | no | Exclude from the spec. `only: ['production']` hides only in those environments; `except: ['local']` hides everywhere except. Pass no argument to hide unconditionally. The two arguments are mutually exclusive. |
| `Expose` | class, method | no | Include in the spec when `config('openapi.visibility.default')` is `'hidden'`. Same `only` / `except` semantics as `Hide`. No-op in public-default mode (flagged by `visibility.attribute-no-op`). |
| `ExternalDocs` | class, method | no | Add an "external documentation" link to the operation. |
| `Link` | method | yes | Declare an OpenAPI Link on the primary 2xx response. `operationId` (preferred) or `operationRef` must be provided. See [Link to another operation from a response](recipes.md#link-to-another-operation-from-a-response). |
| `Discriminator` | class | no | Mark a polymorphic base class (a `Data` class or a response-resource class). Schema becomes `oneOf` + `discriminator`. See [Document a polymorphic response with a discriminator](recipes.md#document-a-polymorphic-response-with-a-discriminator). |
| `Webhook` | method | no | Divert the route from `paths` into the OpenAPI 3.1 top-level `webhooks` block. `name` is the map key. |
| `Spec` | class, method | yes | Pin the route to one or more named specs explicitly, bypassing the partition's `match` config. `#[Spec]` (no argument) means "only the `default` spec". Method-level declarations replace class-level ones. See [Multi-spec](multi-spec.md). |
| `IgnoreLint` | class, method, property | yes | Suppress one `openapi:lint` rule for the annotated symbol. See [Suppress a finding](linting.md#suppress-a-finding). |
| `#[\Deprecated]` (PHP native) | class, method | no | Marks the operation `deprecated: true` and appends the message to the description. |
| `@deprecated` (PHPDoc tag) | method | no | Convention alternative to the attribute: marks the operation `deprecated: true` and appends the tag's trailing text to the description. Lowest precedence — a `#[\Deprecated]` / `#[Deprecated]` attribute (method, then class) wins. |

## Field-enrichment attributes

`FieldAttribute` has five scoped subclasses. Pick the one matching the
target. The wrong scope is caught by `field.attribute-wrong-scope`.

| Attribute | Target | Scope | Notes |
|---|---|---|---|
| `RequestField` | property, parameter, class-constant | Request-body input fields | Place on a Spatie Data class property / promoted constructor parameter, or on a `FormRequest` field constant. Supports `writeOnly` and `default`. No `readOnly` (a request field is never read-only). |
| `ResponseField` | class-constant, property | Response output fields | Place on a response class field constant or property. Supports `readOnly` and `conditional`. `conditional: true` keeps the field in `properties` but removes it from `required`. Use for conditionally-present fields. |
| `PathParam` | parameter | URI path parameters | Place on a controller action parameter for a route-bound model or scalar segment. Only `description`, `example`, `format`, `pattern`, `x`, and `additionalProperties` apply (type is inferred from the binding). |
| `QueryParam` | class, method | Ad-hoc query parameters | See operation-level table above. |
| `CookieParam` | class, method | Cookie parameters | See operation-level table above. |

All five subclasses share the same JSON Schema field surface inherited from
`FieldAttribute`:

`title`, `description`, `example`, `type`, `format`, `items` (array element
type), `default`, `nullable`, `enum`, `minimum` / `maximum`,
`exclusiveMinimum` / `exclusiveMaximum`, `multipleOf`, `minLength` /
`maxLength`, `pattern`, `minItems` / `maxItems`, `uniqueItems`, `readOnly`,
`writeOnly`, `x`, `additionalProperties` (where applicable to the scope — e.g.
`RequestField` has no `readOnly`, `PathParam` only `description` / `example` /
`format` / `pattern` / `x` / `additionalProperties`).

`nullable: true` never emits the OpenAPI 3.0 `nullable` keyword; it applies the
3.1 shape the rest of the document uses, and is a no-op when the field is
already nullable. See [Auto-derivation → Nullable
schemas](auto-derivation.md#nullable-schemas).

### Vendor extensions (`x-*`)

The `x:` argument attaches OpenAPI [specification extensions](https://spec.openapis.org/oas/v3.1.0#specification-extensions)
(`x-*` keys) to the field's schema. Pass an array keyed by the **`x-`-prefixed**
name; values may be scalars or nested arrays:

```php
#[ResponseField('id', x: ['x-internal-id' => 'sys-42'])]
#[QueryParam('sort', type: 'string', x: ['x-ui-control' => 'dropdown'])]
```

emits `x-internal-id: sys-42` on the `id` property and `x-ui-control: dropdown`
on the `sort` parameter's schema. (Keys are passed with the `x-` prefix — the
same author-facing contract as `openapi.overrides` — so the two escape hatches
read alike.)

This is the field-level analogue of the `openapi.overrides` config key: use the
attribute when the extension is **co-located with the field and should travel
with refactors**; use `openapi.overrides` for **document-level** `x-*` targeted
at code you can't or won't annotate (third-party routes, generated controllers).

### `additionalProperties` override

The `additionalProperties:` argument overrides the schema's open/closed map
behaviour. Pass a bool, or a type string wrapped into a nested value schema
(mirroring `items:`):

```php
#[ResponseField(additionalProperties: false)]    // forbid extra keys
#[ResponseField(additionalProperties: 'string')] // values are strings → {type: string}
```

It **wins over inference**: a property typed `array<string, Foo>` is otherwise
inferred to `additionalProperties: {$ref: Foo}` (the [map inference](auto-derivation.md)),
and the attribute — applied last — replaces that inferred value. Leave the
argument off (`null`) to keep the inferred map untouched; `additionalProperties:
false` is distinct from unset and emits a closed map.

A free-form `schema:` knob is intentionally **not** offered: every keyword
`OA\Schema` models as a scalar is already an individually-overridable field
argument, and composition keywords (`oneOf`/`allOf`/…) belong to the class-level
schema-body escape hatch, not a field knob.

### Enum from a backed-enum class-string

`enum:` accepts a backed-enum class-string in place of a literal value list — the generator
resolves it to the enum's cases and infers the scalar `type` (`string` or `integer`) from the
backing type:

```php
#[ResourceField('status', enum: ServerStatus::class)]
```

This is equivalent to hand-listing `enum: ['ready', 'installing', …]` plus `type: 'string'`, but
stays in sync with the enum automatically — useful for status-like fields whose values come from
a backed enum the resource exposes as a string. An explicit `type:` still wins over the inferred
one, and the literal-array form keeps working as an override.

### Inline description directives

The `description` argument of `#[RequestField]`, `#[QueryParam]`, `#[CookieParam]`,
`#[ResponseField]`, and `#[PathParam]` accepts three keyword directives, each on its own line. The `@` prefix is required —
it keeps directives visibly distinct from prose so a sentence like `Enum: see docs at /enums` is
not silently parsed as a directive.

- `@example <value>` — declare the field's example without a separate attribute. The value is
  coerced by lexical shape (`42` → int, `3.14` → float, `true`/`false` → bool, anything else → string).
- `@no-example` — suppress example generation for this field. Wins against any `@example` directive
  (whether earlier or later in the description).
- `@enum a, b, c` — declare the field's enum domain. Tokens are coerced by the same lexical rules
  as `@example`, so `@enum 200, 404, 500` yields ints, not strings.

Explicit attribute arguments (`example:`, `enum:`) always beat directives — including when the
explicit value is `null`, which is the conventional way to suppress directive-derived values from
a single field. Directive lines are stripped from the rendered description; when multiple
`@example` / `@enum` directives appear, the last one wins.

### Discriminated request bodies

When an action validates a plain `Request` and the body shape depends on a discriminator field
(e.g., `provider` or `type`), use `#[RequestBody(discriminator: '…')]` together with one
repeatable `#[RequestVariant]` per branch to emit a `oneOf` + `discriminator` body:

```php
#[RequestBody(discriminator: 'provider')]
#[RequestVariant('aws', fields: [new RequestField('region', required: true)])]
#[RequestVariant('hetzner', fields: [new RequestField('api_token', required: true)])]
#[RequestVariant('custom', schema: CustomProviderData::class)]
public function store(Request $request) { … }
```

Each `#[RequestVariant]` supplies exactly one of:

- **`fields: [new RequestField(…), …]`** — inline fields describing the branch's shape (array form, not variadic).
- **`schema: SomeClass::class`** — a class-string the ref-resolver chain can build (a Spatie Data
  class or API Resource; not a FormRequest).

**Inline branches** — the discriminator property (`provider` above) is auto-injected into each
inline branch as a required `string` whose `enum` is restricted to that branch's value. To
override (e.g., to attach a description), declare a `#[RequestField]` with the same name in that
branch — the explicit field wins.

**Class-string branches** — the variant emits an opaque `$ref` to the resolved component schema.
The class must already declare the discriminator property; a missing discriminator property is
reported by the `discriminator.invalid-mapping` lint rule.

Malformed usage (a `discriminator:` with no `#[RequestVariant]` at all, a variant with neither or
both of `schema`/`fields`, a duplicate `value`, an unresolvable class-string, or a colliding
sanitised key) is reported as `request.discriminator-malformed`.

## Component schema attributes

Attach to a class that becomes a reusable component schema (a Spatie `Data` class, an API
Resource, a `FormRequest`, an Eloquent model).

| Attribute | Target | Purpose |
|---|---|---|
| `SchemaName` | class | Override the component key the class maps to in `#/components/schemas/{key}`. |
| `RawSchema` | class | Replace the inferred component body with a literal JSON Schema. Skips all convention inference and field attributes on the class. |

By default the key is derived from the class basename (disambiguated with namespace segments, or a
short hash as a last resort). That key is a public, consumer-facing contract — it becomes the type
name in generated clients — yet it tracks the PHP class name and location, so a rename or move
silently changes it. Use `#[SchemaName]` as a scoped escape hatch: pin a name against refactors, or
replace an ugly derived name.

```php
use Radiergummi\OpenApi\Attributes as OpenApi;

#[OpenApi\SchemaName('CustomerProfile')]
final class UserResource extends JsonResource { … }
// → #/components/schemas/CustomerProfile, regardless of the class name
```

It is an override, not a thing to put on every class — naming a class the same as its basename only
restates what derivation already produces. The name still goes through the `component_name_case`
lint rule, so keep it consistent with the rest of the document (PascalCase by default). Two distinct
classes declaring the same name is an unresolvable conflict: generation throws
`DuplicateSchemaNameException`.

### Replace a component body with a literal schema (`#[RawSchema]`)

When the shape a class produces genuinely cannot be derived — a hand-tuned composition, a body the
runtime assembles dynamically — `#[RawSchema]` lets you supply the component body verbatim. The
array becomes the component schema; the generator does not read the class's properties, `rules()`,
`toArray()`, or any field-level attribute on it.

```php
use Radiergummi\OpenApi\Attributes as OpenApi;

#[OpenApi\RawSchema([
    'type' => 'object',
    'required' => ['kind'],
    'properties' => [
        'kind' => ['type' => 'string', 'enum' => ['circle', 'square']],
        'shape' => ['oneOf' => [
            ['$ref' => '#/components/schemas/Circle'],
            ['$ref' => '#/components/schemas/Square'],
        ]],
    ],
])]
final class ShapeData extends Data { … }
```

**Class-level wins.** Because the literal body replaces inference outright, any `#[ResponseField]`,
`#[RequestField]`, etc. on the same class are ignored — there is no merge.

**Bounded keyword set.** Keywords are limited to what swagger-php can serialise: `type`, `enum`,
`const`, `not`, `oneOf`/`anyOf`/`allOf`, `properties`, `required`, `additionalProperties`,
`patternProperties`, `propertyNames`, `contains`, `items`, the numeric/string/array constraints,
`default`, `title`, `description`, `format`, plus any `x-*` extension. Unsupported keywords —
`if`/`then`/`else`, `dependentRequired`/`dependentSchemas`, and the draft-07 `dependencies` (OpenAPI
3.1 splits it into the two `dependent*` keywords; accepting only the deprecated spelling would be
dialect-inconsistent) — are **dropped from the output and logged**, and the
`schema.raw-keyword-unsupported` lint rule flags them so the loss is never silent.

**Boundaries.** `#[RawSchema]` is co-located with the class and travels with it through refactors;
use `openapi.overrides` instead for **document-level, operation-targeted** edits (it cannot address a
component body). It is also distinct from the SwaggerPhp plugin's harvester, which ingests
hand-authored `#[OA\Schema]` annotations wholesale — `#[RawSchema]` is a terse first-party knob
scoped to the validated keyword set.

## Exception-level attribute

Attach to an exception class to map it to a status code wherever the
exception appears in a `@throws` tag.

| Attribute | Target | Purpose |
|---|---|---|
| `ExceptionResponse` | exception class | Declare the HTTP status and description that this exception produces. Checked before `config/openapi.exception_responses`. |

```php
#[OpenApi\ExceptionResponse(status: 418, description: "I'm a teapot")]
class TeapotException extends RuntimeException {}
```

## Plugin attributes

Bundled plugins ship their own attributes under
`Radiergummi\OpenApi\Plugins\<plugin>\Attributes`. See [Plugins](plugins.md)
for full details.

- **ApiResources**: `#[ResourceField]`
- **QueryBuilder**: `#[AllowedFilter]`, `#[AllowedSort]`, `#[AllowedInclude]`
- **Fractal**: `#[FractalResponse]`, `#[TransformerField]`, `#[TransformerInclude]`
