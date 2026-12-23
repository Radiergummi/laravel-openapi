# Auto-derivation

Every operation is built from the controller's signature, PHPDoc, and route
middleware. The table below maps each part of the OpenAPI operation to its
source.

| Aspect | Source |
|---|---|
| Tag | The controller's short class name with a trailing `Controller` stripped and the remainder pluralised (`PostController` → `Posts`). For closure/controllerless routes, the StudlyCased last segment of the route-group prefix (`prefix('webhooks')` → `Webhooks`); failing that, `General`. |
| Summary | First paragraph of the method's PHPDoc, or `#[Summary]` / `#[Operation(summary: …)]`. |
| Description | Remaining paragraphs of the method's PHPDoc (markdown permitted), or `#[Description]` / `#[Operation(description: …)]`. |
| `operationId` | Route name (sanitised to a codegen-safe identifier — `:`/`{}` and other disallowed characters become `_`, while `.`/`-`/`_` are kept), or `{method}_{sanitized_path}`. |
| Path parameters | Action signature. Type hints, `Route::whereUuid()` / `whereNumber()` / `where(...)` constraints, and route-model-binding heuristics drive type and format. A custom-key binding (`/posts/{post:slug}`, including scoped-nested `{parent}/{child:field}`) emits the standard `{post}` template segment and notes the bound field in the description (`Bound by slug of Post.`). An action `@param $name <description>` supplies the parameter description as a lowest-precedence fallback. |
| Query parameters | Request-accessor reads in the method body — `$request->query('sort')` / `input('q')` → `string`, `string('name')` / `integer('page')` / `boolean('active')` → their named type (bounded scan; see [Request parameters from the method body](#request-parameters-from-the-method-body)). On GET/HEAD routes, inline `validate()` keys — and the `rules()` of a `FormRequest` type-hinted on the action — become query parameters (name, schema, `required` from the rules) instead of a request body. With the QueryBuilder plugin enabled, a literal `QueryBuilder::for(...)` chain's `allowedFilters` / `allowedSorts` / `allowedIncludes` become `filter[…]` / `sort` / `include` parameters (see [Plugins → QueryBuilder](plugins.md#querybuilder)). `#[QueryParam]` attributes win for their name; other names compose. An action `@param $name <description>` supplies the parameter description as a lowest-precedence fallback (attribute and inline-`validate()` comment descriptions win). |
| Header & cookie parameters | Request-accessor reads in the method body — `$request->cookie('session')` → a `cookie` parameter, `$request->header('X-Api-Key')` → a `header` parameter (both `string`, optional; bounded scan on every verb; see [Request parameters from the method body](#request-parameters-from-the-method-body)). Names are kept as literal tokens (never bracketed). `#[CookieParam]` / `#[Header]` attributes win for their name; other names compose. |
| Request body | Spatie Data class on the action (or on a configured payload-indirection object); `FormRequest` is supported natively. Schema is built from PHP types and validation rules. Without a typed payload parameter, inline `validate()` calls and a controller-declared `$rules` property / `rules()` method are read from the method body (bounded scan; see [Request bodies → Inline validation in the controller](request-bodies.md#inline-validation-in-the-controller)). |
| Response body | Spatie Data class or `DataCollection<…>` return type → component `$ref`. `JsonResource` subclass → component schema: fields are inferred from a single-`return [...]` `toArray()` literal (or a variable assigned one such literal once, unconditionally) (`$this->field` typed from the wrapped `@mixin`/`@extends` model or value object, `->format(…)` on a date receiver typed from either source, nested resources as `$ref`s, `when*`/`unless` wrappers optional) composed with declared `#[ResourceField]` attributes, which win per field; a passthrough or dynamic `toArray()` falls back to the wrapped model's schema (see [Plugins → ApiResources](plugins.md#apiresources)). A **base** resource return type (`JsonResource`, bare `ResourceCollection`, `AnonymousResourceCollection`) — or a **loose response wrapper** too generic to name a payload (`JsonResponse`, `Response`, and their Symfony parents) — resolves the concrete resource from the method's return expression — `X::collection(…)` / `X::make(…)` / `new X(…)`, `->toResource(…)`, a resource wrapped in a direct `response()->json(<resource>, <status>)` (whose statically-readable **body-bearing 2xx** status — literal or class constant, positional or named — becomes the response status and wins over the resourceful-route convention; a `204` is claimed by the inline-JSON resolver as a body-less response instead — except on an action carrying `#[ResponseResource]`, which that resolver skips, so the route convention supplies the status there — and any status that may carry no content — a **non-2xx**, a `204`, or a `205` — makes the resource path yield entirely, leaving the authored error status to the error subsystem. The wrapper status is read on the `#[ResponseResource]` path too: the attribute names the resource class and cardinality, not the status), or a `@return …Collection<X>` generic, or multiple returns that all resolve to the same resource (bare `return;` / `return null;` guards ignored); a collection only claims the paginated envelope when its source visibly ends in a `paginate()`-family call, looking through paginator-preserving links like `withQueryString()` (bounded scan; see [Plugins → ApiResources → Resolving the resource from the return expression](plugins.md#resolving-the-resource-from-the-return-expression)). Eloquent `Model` subclass → component schema built from `$casts`, `@property`/`@property-read` annotations, typed `$appends` accessors, and `$hidden`/`$visible`; the same schema is recovered from a directly-returned `Model::find()`/`findOrFail()`/`firstOrFail()` call on an untyped action (bounded scan). See [Eloquent model response schemas](#eloquent-model-response-schemas). Without a schema-bearing return type, a literal `response()->json([...])` or `new JsonResponse([...], status)` construction in the method body is read instead (bounded scan; see [Inline JSON responses](#inline-json-responses)). A non-paginator return type whose body unconditionally calls `paginate()`/`simplePaginate()`/`cursorPaginate()` gets the matching paginated envelope when an item class is declared (`#[ResponseResource(Model::class)]` or a `@return Paginator<Item>` generic); this defers to API Resources / Spatie Data whenever the return type or a resource-naming `#[ResponseResource]` is one of theirs. With the Fractal plugin enabled, a transformer's schema is inferred from its single-`return [...]` `transform()` literal (or a variable assigned one such literal once, unconditionally) (`$model->field` typed from the typed parameter, casts by their JSON type) composed with `#[TransformerField]` attributes, which win per field; the `$entity_transformer` + `itemResponse()`/`listResponse()` base-controller convention binds it without an attribute (see [Plugins → Fractal](plugins.md#fractal)). |
| Response headers | A `201` response → a `Location` header (`string`, `uri-reference`), the URL of the created resource — skipped when the body is positively scalar (every declared media type carries a `string`/`integer`/`number`/`boolean` schema, as a streamed download does), since nothing addressable was created. A nullable scalar counts as scalar in either spelling, so `?string` (`type: ['string', 'null']`) is skipped too; a type array with a non-`null` member that is not scalar (`['object', 'null']`) keeps the header, as do a content-less `201`, a media type with no schema, and a schema declaring no readable type. `throttle` middleware (route-declared or controller-applied, see [Controller middleware](#controller-middleware)) → `X-RateLimit-Limit` and `X-RateLimit-Remaining` (`integer`) on the success response. An authored `#[ResponseHeader]` of the same name on the same status always wins. |
| Security | `auth:*` / `scope:*` / `scopes:*` (and Sanctum's `abilities:*` / `ability:*`) middleware — route-declared or controller-applied, including constructor `$this->middleware(...)` and the static `HasMiddleware` form (see [Controller middleware](#controller-middleware)) — → a per-operation `security` requirement against the derived scheme(s): Passport's OAuth2 flows, a `sanctum` http/bearer scheme when any route uses `auth:sanctum`, or `openapi.security_schemes`. Sanctum's all-of `abilities:a,b` lists both as scopes on one requirement; its any-of `ability:a,b` emits one OR-alternative requirement per ability. Map project-specific guard middleware to a declared scheme via `openapi.security_middleware_map`. When the route is authed but no scheme is derivable, `security` is omitted (not `[]`, which means *public*) and `operation.security-missing` flags it. |
| Error responses | `@throws ExceptionClass` → status codes; a lone `throw new ExceptionClass(…)` as the whole body of a `never` action adds the status that class is mapped to where nothing else documents it (see [`never`](#framework-http-response-return-types)); `abort(403)` / `abort_if(…, 404, 'msg')` / `abort_unless(…, 403, 'msg')` in the method body → that status, with a literal message as the response description (bounded scan of the first 10 statements; class-constant statuses such as `abort(Response::HTTP_FORBIDDEN, …)` resolve too, named `code:` / `message:` arguments resolve like positional ones, a genuinely non-literal status is skipped with a generation-log note); a route-model-bound parameter (`show(Post $post)`) or a `findOrFail()` / `firstOrFail()` lookup in the method body → 404 (deduped to one response); a `FormRequest` parameter → 422; a non-2xx `response()->json([...], <4xx/5xx>)` literal in the method body → that status, carrying the literal body as the response schema (inlined per operation, winning over the configured error envelope); a non-literal body degrades to a status-only response the envelope then fills, a non-literal status is skipped with a note, and a 3xx redirect literal is silently out of scope; `auth`/`scope`/`can`/`throttle` middleware (route-declared or controller-applied, see [Controller middleware](#controller-middleware)) → 401 / 403 / 403 / 429. An explicit `#[Response]` for the same status always wins. |
| Validation constraints | `Data::rules()` and Spatie validation attributes → `maxLength`, `minLength`, `pattern`, `enum`, `format`, `minimum`/`maximum`, `minItems`/`maxItems`. |

Use an authoring attribute when convention can't produce what you need. See
the [escape-hatch table](#what-if-convention-isnt-enough) below.

## A worked endpoint

This route definition:

```php
Route::middleware(['auth:api', 'scope:flights:read'])
    ->get('/flights/{flight}', [FlightController::class, 'show'])
    ->name('flights.show');
```

```php
namespace App\Http\Controllers\Api\V0\Flights;

#[Tag('Flights')]
final class FlightController
{
    /**
     * Show a single flight.
     *
     * Returns the full flight envelope including aircraft and crew.
     *
     * @throws ModelNotFoundException
     */
    public function show(Flight $flight): FlightData
    {
        return FlightData::from($flight);
    }
}
```

produces an operation with:

- `tags: [Flights]` from the `FlightController` class name (the explicit `#[Tag('Flights')]` here is redundant with the derived tag and dedupes away).
- `summary: Show a single flight.` from the first docblock paragraph.
- `description: Returns the full flight envelope including aircraft and crew.` from the remaining paragraphs.
- `operationId: flights.show` from the route name.
- A `flight` path parameter with type and format inferred from the `Flight` model binding.
- A 200 response with `$ref: '#/components/schemas/FlightData'`.
- A 404 response from `@throws ModelNotFoundException`.
- A 401 response from `auth:api`.
- A 403 response from `scope:flights:read`.
- A security requirement for the `flights:read` scope.

`#[Tag]` is optional if the controller-derived tag is acceptable; no other
attributes are required here.

## Path parameter types

A route-model-bound segment is typed from the key Laravel resolves it against,
so `/flights/{flight}` on `show(Flight $flight)` emits a typed parameter rather
than a bare `string`. The type and format are resolved in this order:

1. **An explicit route constraint wins.** `->whereNumber('flight')` →
   `type: integer`; `->whereUuid('flight')` → `string` + `format: uuid`;
   `->whereIn(...)` → an `enum` (only on a string-typed parameter, since the
   alternatives are strings; an int-typed param keeps `type: integer` with no
   enum); any other `->where(...)` regex → `pattern`. These are the author's
   stated intent.
2. **Otherwise the bound model's key.** With no route constraint, the key type
   is read by reflection from the model: an integer key (`getKeyType()`) →
   `type: integer`; a `HasUuids` model → `string` + `format: uuid`; a `HasUlids`
   model → `string` (ULID has no standard OpenAPI format); any other string key →
   `string`.
3. **Otherwise a bare `string`** — the default for an unbound `{segment}` or a
   non-Eloquent `UrlRoutable`.

Every URI placeholder emits a path parameter (`in: path, required: true`), even
when it is not a typed action argument — invokable controllers, `Request`-only
actions, and the parent of a scoped/nested binding (`{team}` in
`/teams/{team}/members/{member}` where only `$member` is type-hinted). Such a
placeholder defaults to `type: string` and is still enriched from any `where*`
constraint on the route (uuid/integer/enum/pattern). Recovering the bound model's
key type, however, requires a type-hinted signature parameter: an unsignatured
bind stays a bare `string`.

The model-key step applies only when the route binds via that model's primary
key. A custom-key binding (`/posts/{post:slug}`) or an overridden
`getRouteKeyName()` resolves against a different column whose type the model's
key metadata does not describe, so those stay `string` (and the bound field is
still named in the description — `Bound by slug of Post.`). A `#[PathParam]`
attribute is the escape hatch for anything reflection cannot reach.

The action method's `@param $name <description>` PHPDoc text supplies the
**description** for the matching path or query parameter, as the lowest-precedence
fallback: a `#[PathParam]` / `#[QueryParam]` description and an inline-`validate()`
trailing comment still win, and the synthetic model-binding text (`Bound by slug of
Post.`) is used only when no `@param` is present. The `@param` *type* is never read —
the signature, route constraint, and binding already determine type and format.

A segment type-hinted as a backed enum (implicit enum binding — `show(Status
$status)`) references a shared enum component — `schema: {$ref:
'#/components/schemas/Status'}` — whose definition carries the enum's cases as
its allowed values, with the backing type following the enum: a string-backed
enum → `type: string` with the case strings, an int-backed enum → `type:
integer` with the case integers. No route constraint is needed; the cases are
the segment's complete valid set. The component is shared — every reference to
the same backed enum (cast, Data property, parameter, validation rule) points at
one definition rather than re-inlining it. See [Shared enum
components](#shared-enum-components).

## Shared enum components

A PHP `BackedEnum` is documented **once** as a reusable component under
`#/components/schemas/{EnumName}` and referenced with a `$ref` everywhere it
appears, rather than inlined per occurrence. The component carries `type`
(`string` or `integer`, from the enum's backing type), the `enum` case list, and
a Markdown description synthesised from per-case PHPDoc when present. The
component name is the enum's class basename (subject to the usual
disambiguation / `#[SchemaName]` rules).

Every Tier-0 site that resolves a backed enum participates: an Eloquent `$casts`
entry, a Spatie `Data` property, a typed path/query parameter, and a
`Rule::enum(Status::class)` validation rule. A nullable enum becomes
`oneOf: [{$ref}, {type: 'null'}]` rather than a widened type, since keywords
alongside a `$ref` are ignored in OpenAPI 3.1; a `description` on the reference
stays on the outer schema. See [Nullable schemas](#nullable-schemas).

The validation-rule form references the component only when it constrains the
field to the enum's **full** case set. A `->only(...)` / `->except(...)` subset,
or a unit (non-backed) enum, is not the canonical component, so it keeps an
inline value list instead.

## Nullable schemas

OpenAPI 3.1 removed the `nullable` keyword: nullability is part of a schema's
type, not a flag beside it. One rule shapes the nullable schemas that come from
a `?Dto` return type, a nullable Spatie `Data` property, an Eloquent `?T`
`@property` tag, an API-resource field, a path or query parameter, a `nullable`
validation rule, an explicit `nullable: true` on a field attribute, and a
nullable migration column that no cast or tag types:

| The schema being made nullable | Result |
|---|---|
| a scalar `type` (`string`, `integer`, `number`, `boolean`), or a non-empty type array of nothing but scalars | the type widens to include `'null'` — `type: [string, 'null']`. A listed `enum` beside it gains a `null` member (`enum: [free, paid, null]`), because the list is closed and would otherwise still reject null |
| anything else carrying constraints: a structured type (`object` / `array`), a mixed type array, a `$ref`, a composed schema, a schema with no type that carries an `enum`, `const` or `not`, or a scalar type beside a `const`, a `not` or a composition | it splits — `oneOf: [<the constraints>, {type: 'null'}]` |
| a schema with no `type` whose constraints all apply to one instance type only (`maxLength`, `pattern`, `format`, `minimum`, `minItems`, `required`, `properties`, …), or one carrying no constraints at all | unchanged: none of those keywords looks at a null value, so the schema already permits null |
| a schema that already permits null | unchanged |

An empty `type`, `allOf`, `anyOf` or `oneOf` array is not valid JSON Schema (each
needs at least one member), so it is dropped before the rule above is applied
and never reaches the document. An empty `enum` is valid and matches nothing, so
it splits like any other constraint: the nullable schema then admits only null.

### Documentation keywords stay outside the `oneOf`

When a schema splits, its **constraint** keywords move into the first `oneOf`
branch: `type`, `format`, `pattern`, `enum`, `const`, `items`, `properties`,
`required`, `additionalProperties`, the numeric and length bounds, `$ref`, and
the composition keywords. Its **documentation** keywords stay on the outer
schema — `title`, `description`, `example`, `examples`, `default`,
`deprecated`, `readOnly`, `writeOnly`, `externalDocs`, `xml`, and `x-*`
extensions — because they describe the field, not its non-null alternative:

```yaml
avatar:
  description: The user's profile picture.    # describes the field
  oneOf:
    - type: object
      properties:
        url:   { type: string, format: uri }
        width: { type: integer }
      required: [url]
    - type: 'null'
```

The split is derived from the schema object rather than a hand-kept list, so
every constraint lands inside the wrapper; none is stranded on the outer node,
where it would apply to the null alternative too.

### Nullable without a type

A field can be nullable with nothing establishing its type — `['nullable',
'min:1']` in a `FormRequest`, a `#[ResponseField(nullable: true)]` carrying
only a length bound, or a nullable migration column no cast or `@property` tag
types. What happens depends on whether anything in the schema could reject
null.

Most keywords constrain one instance type and ignore every other: `minLength`
says nothing about a value that is not a string, null included. A schema made
only of such keywords already accepts null, so it is left exactly as it is:

```yaml
bio:
  minLength: 1
```

Wrapping it would be worse than nothing: null would match the `{minLength: 1}`
branch as well as the `{type: 'null'}` branch, and `oneOf` demands exactly one.
The same goes for no constraints at all (`'bio' => ['nullable']`), which
produces an empty schema.

Only a keyword that judges every value can reject null without a `type`:
`enum`, `const`, `not`, a `$ref`, and the composition keywords. One of those
does split, and any type-scoped keyword beside it moves into the branch with
it:

```yaml
tier:
  oneOf:
    - { enum: [free, paid] }
    - { type: 'null' }
```

An `enum` that already lists `null` is left alone for the same reason as the
length bound: it accepts null as it stands.

### Applying nullability twice

Making a schema nullable that already permits null is a no-op. A `type`
containing `'null'`, or a `oneOf` / `anyOf` that already carries a
`{type: 'null'}` branch, is left as it is — so a redundant `nullable: true` on
a property whose PHP type is already `?Foo` documents one level of `oneOf`,
not two nested ones.

## Typed return response schemas

Type your returns to get response schemas. When an action's return type (or its
`@return` PHPDoc) describes a concrete shape, the generator emits a `200
application/json` response for it at the language level, without any convention
package:

- a **plain DTO** — a class whose public and constructor-promoted properties are
  typed — becomes a component schema built from those properties (nested DTOs
  become their own pooled `$ref`, and self- or mutually-referential classes are
  cycle-safe). A property typed `array` / `list<T>` / `array<string, T>` /
  `array{…}`, or refined by a `@var` tag on the property, types as the matching
  array / map / object schema; the `@var` type wins only when it maps, so a
  property typed today never loses its schema to an unmappable refinement;
- a documented **`@return array{id: int, name: string}`** shape becomes an object
  schema;
- a **scalar**, a **backed enum** (a reusable `$ref`), a **string-keyed map**
  (`@return array<string, int>` → `additionalProperties`), and a **typed
  collection** (`@return list<Dto>` → an array of the element schema) each map
  directly.

A property is `required` unless its type is nullable. Nullability and unions on
the return itself are honoured (`?Dto` takes the OpenAPI 3.1 nullable shape, see
[Nullable schemas](#nullable-schemas); `Foo|Bar` becomes `oneOf`).

Nothing is invented. A return that cannot be typed without guessing degrades to a
bare `200 OK` with no body: an untyped / `mixed` / `void` return, a service object
with no usable public properties, or a collection/resource wrapper whose element
type is undeclared. A class carrying an authored `#[OA\Schema]` is left to that
authored schema (surfaced by the SwaggerPhp plugin), never re-derived.

This baseline runs **after** every convention plugin, so Spatie Data, Eloquent
models, API Resources, Fractal transformers, and paginators keep the richer
schemas documented below; the typed-return baseline fires only when none of them
claims the action (including when the Core plugin is disabled).

### Framework HTTP response return types

Three framework return types carry their whole response contract in the declared
type alone (Tier-0, no body parsing). App subclasses of each are matched too:

- **`never`** — the action cannot complete successfully (it always throws), so it
  has **no** success response: the synthetic `200` is suppressed entirely rather
  than documented as an empty body. In its place the operation documents the
  catch-all `default` response ("The action never returns a successful
  response."), which keeps the operation a valid OpenAPI 3.1 document and tells
  the `response.no-success` lint rule the missing 2xx is deliberate. Inferred
  error responses (from `@throws`, auth middleware, route-model binding) are
  still documented alongside it. (This suppression is language-level, so it
  works with the Core plugin disabled.)

  **A lone throw is read like `@throws`.** When the whole body of a native-`never`
  action is one `throw new X(…)`, the Core plugin maps `X` as it would for
  `@throws X` and documents that status, so the tag need not repeat the code:

  ```php
  public function show(): never
  {
      throw new NotFoundHttpException('gone'); // documents 404
  }
  ```

  The status comes from the mapping alone: `#[ExceptionResponse]` on `X`, or an
  `exception_responses` entry under `X`'s full class name. It is never read
  from a constructor argument, and a config key written as a short name is not
  used here (it is for `@throws`, where you wrote the name). Comments around
  the throw do not matter; any other statement does.

  The throw only fills a gap. It adds its status when nothing else documents
  that status for the operation, and changes nothing that is already there: a
  `#[Response]`, a declared `@throws`, `abort()`, a `FormRequest`'s 422, a
  route binding's 404 and the middleware responses all keep their own
  description and schema (the form request answers 422 with its `errors`
  before the throw is reached). Because you declared nothing, the response is
  written on the operation itself; it never becomes, or changes, the shared
  `components.responses` entry other operations reference for the status.

  Everything else is left exactly as before, because the documented status
  must be one the action is certain to answer with:

  - a body with another statement, or a throw inside `if`, `try` or a block;
  - `throw $e`, a factory or static call, a call on the new instance
    (`(new X)->withStatus(404)`), `??`, a ternary, `new $class`, `new self`
    / `static` / `parent`, an anonymous class;
  - a class with no mapping of its own (a subclass of a mapped exception is
    not mapped by inheritance);
  - a class built by `HttpException`'s own constructor, whose first argument is
    the status (`new HttpException(503)`, or a subclass without a constructor),
    whatever it is mapped to;
  - an HTTP exception with a constructor of your own that is given a possible
    status. Exactly: `X` implements Symfony's `HttpExceptionInterface`, its
    constructor is declared outside the `Symfony\` and `Illuminate\` namespaces
    (in `X` or a parent; PHP's own exception constructor does not count), and
    an argument of the `new` reaches a parameter of it that accepts an integer:
    one with no type, or typed `int` or `mixed`, alone or in a union. A
    positional argument reaches the parameter at its position, a named one
    the parameter of that name, either of them a variadic parameter when there
    is no other, and an unpacked argument (`...$arguments`) every parameter. So
    with `__construct(string $message = '', int $status = 400)`,
    `new X('unavailable', 503)` is refused whatever `X` is mapped to, while
    `new X()` and `new X(__('messages.bad'))` document the mapped status;
  - a `ValidationException` given more than its validator, since a further
    argument can be the response;
  - a closure route, and a `never` that exists only in the docblock.

  When the body is a lone throw and is refused, a `notice` in the generation
  log names the action and the reason, once per action however many verbs and
  routes lead to it. Add `@throws` with a mapping, or
  `#[Response]`, to document such an action. A refused throw raises no lint
  finding: `throws.unmapped` stays about what you declared.

  Limits shared with `@throws`: the mapping is taken at its word. A class
  mapped to one status whose own `render()` method serves another is
  documented as mapped, and so is an exception whose response an exception
  handler registered in the application rewrites. The constructor rule above
  reads parameter types only: a status carried by an argument of another type
  (an enum case, an object, a numeric string) is not seen. And an argument
  that itself never returns (`new X(abort(403))`) makes the documented status
  unreachable.
- **`RedirectResponse`** — a `302 Found` with a `Location` response header
  (`type: string, format: uri`) and no body. The type constrains the status to a
  redirect status (Symfony rejects anything outside
  `{201, 301, 302, 303, 307, 308}`), so the conventional `200`/`204` cannot be
  right: this status is treated as read from the action, and
  `store()`/`update()`/`destroy()` actions keep the `302` and its `Location`
  instead of being rewritten to `201`/`200`/`204`. `302` is what `redirect()`
  produces; an action that redirects with a different status should say so with
  `#[Response]`, which wins as always. (The one case this trades away is a
  `store()` returning `new RedirectResponse($url, 201)`, which the convention
  previously got right by accident.)
- **`StreamedResponse` / `BinaryFileResponse`** — a binary `200`
  (`application/octet-stream`, `{type: string, format: binary}`). Only the media
  type is derived from the return here; the status is unconstrained (a streamed
  response accepts any), so the route convention may still promote it
  (`store()` → `201`). A `destroy()` keeps the binary `200` rather than the
  conventional `204`, which forbids a body.

A union return that includes any of these carries more than one contract, so it
is refused and degrades to the prior behaviour (a bare `200`). An explicit
`#[Response]` on the action always wins over each of these reads.

## Eloquent model response schemas

When a controller action's return type is an Eloquent `Model` subclass, the
generator builds a component schema from the model's class-level metadata and
emits a `200 application/json` response pointing to it. The same applies when
the return type is `Illuminate\Support\Collection` or
`Illuminate\Database\Eloquent\Collection` annotated with a `@return
Collection<MyModel>` generic — the response schema becomes
`{type: array, items: {$ref: '#/components/schemas/MyModel'}}`.

Everything is derived from the class by reflection; no database connection or
query is required.

### Property sources and precedence

The property set is the union of `$casts` keys, `$fillable`, `$appends`,
`@property`/`@property-read` names in the class docblock, and — when the model
uses timestamps — the `created_at`/`updated_at` columns (respecting `CREATED_AT`
/ `UPDATED_AT` renames; a `null` constant disables that column), filtered
through `$hidden` (excluded) and `$visible` (when non-empty, acts as an
allow-list).

For each property, the type is resolved in this order:

1. **`$casts`** — the cast value drives the schema type. `datetime` / `date` (and their `immutable_` forms) → `string` with format `date-time`, because a stock model serialises both as a full timestamp; `date:Y-m-d` → format `date`, and a date cast with any other custom format → a plain `string`; `decimal:N` → `string` with a `pattern` for the cast's scale (see [Decimal casts](#decimal-casts)); a backed-enum class-string → a `$ref` to the [shared enum component](#shared-enum-components). The JSON casts `array` / `json` / `collection` document as a list (`type: array`, with typed `items` when the element is a scalar) when the column's `@property` tag is list-shaped — `list<T>`, `non-empty-list<T>`, `array<T>`, `non-empty-array<T>`, `array<int, T>`, or `T[]`, one level deep — and as an object otherwise (map-shaped generics like `array<string, T>`, no tag); the `object` cast is always an object. The class-form casts of the modern `casts()` method are recognised equivalently — `AsCollection::class` / `AsEncryptedCollection::class` / `AsArrayObject::class` / `AsEncryptedArrayObject::class` behave like the JSON casts above (same `@property` disambiguation), and `AsStringable::class` → `string`. A custom `CastsAttributes` cast is unknowable here and defers to the `@property` tag below rather than forcing the column untyped.
2. **`@property` / `@property-read` docblock** — scalar types (`int`, `bool`, `float`, `string`) are mapped directly; `?T` marks the property as nullable. A class type that is itself a `Model` subclass becomes a `$ref` to that model's component schema (built recursively; cycles are guarded). An **array-shape** type — `array{lat: float, lng: float}`, a nested `array{meta: array{…}}`, an optional key (`array{unit?: string}`, omitted from `required`), the list forms `list<array{…}>` / `array{…}[]`, or a string-keyed map `array<string, T>` (→ `additionalProperties`) — is resolved into the corresponding object/array schema rather than dropped to a bare `array`. Collection generics (`Collection<string, T>`, and likewise `EloquentCollection` / `LazyCollection` / `Enumerable`) are treated identically to `array<…>`: a string key yields a map (`additionalProperties`), an int key (or a single type argument) yields a list. A `mixed` map value yields a permissive `additionalProperties: true`. The tag's **trailing text** (any prose after the property name) becomes the property `description`; it is skipped when empty or when a description is already present (so an authored attribute or a documented backed-enum case list wins). OpenAPI 3.1 permits a `description` sibling to `$ref`, so a relation property (`@property-read Author $author The post's author.`) keeps its prose.
3. **`$appends` accessor return type** — a legacy-style accessor (`getReadingTimeAttribute(): int`) contributes its return type for an appended attribute.
4. **Timestamp default** — a framework-managed timestamp column with no explicit cast or tag is typed `string` / format `date-time`, nullable (matching runtime: unsaved models and `NULL` columns carry no value).
5. **Migration columns** — the model's `database/migrations/*.php` are read statically (Tier-1 bounded AST over `Schema::create()` / `Schema::table()` `Blueprint` chains, keyed by `getTable()`) to enrich the property with signals the cast/tag did not supply: a column `format` (`uuid`/`foreignUuid` → `uuid`, `ipAddress` → `ip`, `date` → `date`, `dateTime`/`dateTimeTz`/`timestamp`/`timestampTz` → `date-time`; a `ulid` column stays a bare string, matching the `HasUlids` convention — there is no standard OpenAPI ULID format), `macAddress` → a `pattern`, `string($n)`/`char($n)` → `maxLength`, the `unsigned*`/`increments` families → `minimum: 0`, `decimal($p,$s)` → `type: number` + `multipleOf` from the scale, `json`/`jsonb` → object, `year` → integer, `enum`/`set` → `enum` members, `->nullable()` widens the type to include `null` (a nullable column that nothing types is left as it is, since its length or numeric bound already admits null, except an `enum`/`set` column, whose members would reject null and are [split](#nullable-schemas) into `oneOf: [{enum: […]}, {type: 'null'}]`), `->default(<literal>)` → `default`, and `->comment('…')` → `description`. Every field is filled **only when the cast / `@property` / attribute left it undefined**, so those richer sources always win. A property that is a `$ref`, or that is already composed of `oneOf` / `anyOf` / `allOf` branches (a nullable relation or structured `@property` tag arrives [split](#nullable-schemas)), takes only the `description`: its constraints live in the referenced schema or the branches, and a keyword beside them would have to hold in addition to a branch. The reader degrades silently (a debug log) on a dynamic table or column name, a `->change()` alter chain (Tier-2), an off-whitelist macro, a non-literal `enum` member, a `DB::raw(...)` default, or an unparseable file, and contributes nothing when no migration declares the table. Disable it with `openapi.read_migration_columns`. A `->default()` the property's own schema rejects is not emitted (see [Examples and defaults the schema rejects](#examples-and-defaults-the-schema-rejects)).
6. **`$attributes` default** — the model's static `$attributes` array (read via `getAttributes()` on a fresh instance — Tier-0 reflection, no body parsing) supplies a property `default`. It is the **lowest-precedence** default source: it fills `default` only when the cast / `@property` / attribute **and** a migration `->default()` all left it undefined, so a migration default always wins. An explicit `'column' => null` entry is honoured as `default: null` (distinct from an absent entry), and a `$ref` or composed property (relation, enum cast, or a nullable structured tag split into a `oneOf`) never takes a `default` sibling. A nullable untyped `enum` column is the exception: it is split only once its own keywords are written, so its `default` stays beside the `oneOf`, where it describes the property as a whole. An entry the property's own schema rejects is not emitted either, and a rejected migration default is not replaced by the `$attributes` entry it outranks (see [Examples and defaults the schema rejects](#examples-and-defaults-the-schema-rejects)).
7. **Unknown** — if none of the above supply a type, an unconstrained schema with no `type` is emitted.
8. **Keyword applicability** — once every source above has contributed, a keyword that constrains only one JSON Schema type class is dropped when the resolved type retains no member of that class: numeric bounds (`minimum`, `maximum`, `exclusiveMinimum`, `exclusiveMaximum`, `multipleOf`) off a non-numeric type, string bounds (`minLength`, `maxLength`, `pattern`) off a non-string type, and array bounds (`minItems`, `maxItems`, `uniqueItems`) off a non-array type. A union keeps a keyword as long as one member of its class remains (`['string', 'null']` keeps `maxLength`; `['integer', 'string']` keeps both families), and an untyped property (step 7) keeps all of them, since it constrains whatever instance arrives. Each discarded keyword is reported in the generation log as a warning, because it means the model and its migration disagree about that column: a model that migrated its key to a ULID (`@property string $id`) over an old `increments('id')` migration would otherwise document `{"type": "string", "minimum": 0}`. A decimal column's `multipleOf` is dropped this way under a `decimal:N` cast, which resolves to a string; the cast's `pattern` is what carries the scale there.

   Two keywords are checked the same way but on their own terms, since neither is scoped to a single type class. **`format`** is defined per format, so it is dropped when the resolved type has no member the format applies to — `@property int $published_on` over a `date('published_on')` column documents a plain `integer` rather than `{"type": "integer", "format": "date"}`, which validators ignore but client generators read as a date. A format the generator does not itself emit (a custom or newly registered one) is always kept, never pruned. **`enum`** is checked against its members' own types: it is dropped only when *no* member could match the resolved type, so `@property int $status` over an `enum('status', ['draft', 'published'])` column loses the members it could never satisfy. This is the more serious of the two, because `enum` applies whatever the `type` says: `{"type": "integer", "enum": ["draft", "published"]}` matches nothing at all, failing every integer on the `enum` and every string on the `type`. One matching member keeps the whole `enum` (a nullable column's `['string', 'null']` keeps its string members), and individual members are never filtered out. When the resolved type admits null, a kept `enum` also lists `null`, so the members cannot reject the value the type allows.

### Decimal casts

Eloquent serialises a `decimal:N` cast as a string in plain notation with
exactly `N` fraction digits, rounding half up: `12.3` is served as `"12.30"`
under `decimal:2` and `12.5` as `"13"` under `decimal:0`. The schema states
that shape as a `pattern`:

| Cast | Schema |
|---|---|
| `decimal:2` | `{"type": "string", "pattern": "^-?\\d+\\.\\d{2}$"}` |
| `decimal:0` | `{"type": "string", "pattern": "^-?\\d+$"}` |

The scale is the cast's own, not the migration column's: a `decimal:2` cast over
a `decimal(10, 4)` column serves two places, with or without a readable
migration. The column's precision is not expressed, because the database
enforces it and the serialiser does not. No `format` is emitted.

The pattern is exact, so it is withheld, leaving a plain `string`, whenever
Eloquent's own decimal cast may not be what formats the served value:

- **The attribute has a get mutator**, `getPriceAttribute()` or a
  `price(): Attribute` method, declared on the model, a parent or a trait.
  Eloquent serialises the mutator's return value and skips the cast. The method
  is not invoked to find out, so an `Attribute` that defines only a setter is
  treated the same way.
- **The model declares its own `asDecimal()` or `castAttribute()`**, directly or
  through a trait, since either can format the value differently.
- **The cast is not spelled exactly `decimal:<digits>`.** Only that spelling is
  certain to serve the scale the generator reads. Eloquent matches the cast
  case-sensitively, so `Decimal:2` gets no decimal formatting, and neither does
  `encrypted:decimal:2`. Looser spellings Eloquent still accepts or rejects at
  runtime (`decimal: 2`, `decimal:2,3`, a bare `decimal`) are withheld out of
  caution.

One case is beyond reflection: casts swapped at runtime with `mergeCasts()` or
`withCasts()`. They are invisible to the generator and invalidate every
cast-derived type, the decimal pattern included.

### `required`

A property appears in `required` only when it has a non-nullable
`@property` or `@property-read` annotation. Properties known only from
`$casts`, `$fillable`, or `$appends` are never required — they may be absent
at runtime and the generator has no way to prove otherwise.

### `readOnly`

Server-managed columns are marked `readOnly: true`: the primary key
(`getKeyName()`, so a custom `$primaryKey` is honoured, not a hard-coded `id`),
the timestamp columns (`created_at` / `updated_at`, respecting renames), and the
soft-delete column (`deleted_at`, when the model uses `SoftDeletes`). A client
never sets these, so the response schema marks them read-only. Nothing else gains
the keyword, and an authored `readOnly` (e.g. via `#[ResponseField]`) is never
overwritten. Request-side `writeOnly` remains attribute-driven
(`#[RequestField(writeOnly: true)]`).

### Example

```php
/**
 * @property-read int          $id
 * @property      string       $name
 * @property      string|null  $bio
 * @property-read Carbon       $created_at
 * @property-read Category     $category   Eager-loaded relation.
 */
class Article extends Model
{
    protected $casts = [
        'name'       => 'string',
        'published'  => 'boolean',
    ];

    protected $hidden = ['password'];

    public function getReadingTimeAttribute(): int
    {
        return (int) ceil(str_word_count($this->body) / 200);
    }

    protected $appends = ['reading_time'];
}
```

```php
class ArticleController extends Controller
{
    public function show(Article $article): Article
    {
        return $article;
    }
}
```

The generator emits a `200 application/json` response with
`$ref: '#/components/schemas/Article'` and a component schema along these lines:

```yaml
Article:
  type: object
  required: [id, name, created_at, category]   # every non-nullable @property / @property-read
  properties:
    id:           { type: integer }
    name:         { type: string }
    bio:          { type: [string, 'null'] }   # OAS 3.1 nullable idiom (the `nullable` keyword is gone)
    published:    { type: boolean }            # from $casts
    created_at:   { type: string, format: date-time }
    updated_at:   { type: [string, 'null'], format: date-time }  # timestamp default — no tag or cast needed
    category:     { $ref: '#/components/schemas/Category' }  # Model relation, built recursively
    reading_time: { type: integer }            # from typed legacy accessor
```

`password` is absent because it is in `$hidden`. `bio` and `updated_at` show the
scalar form of the nullable rule; a nullable relation (`@property-read ?Category
$category`) takes the `oneOf` form instead, since keywords alongside a `$ref`
are ignored (see [Nullable schemas](#nullable-schemas)).

### Examples from model factories

When a model exposes a Laravel factory (the `HasFactory` trait), the generator
invokes the factory's `definition()` and uses its **scalar** values as the
per-property `example` in the model's schema. A factory definition is a
hand-curated, app-maintained realistic payload, so reusing it raises example
quality at no extra authoring cost. Only scalar (and `null`) values are taken;
nested arrays, relationship closures, and factory references are skipped.

Factory `definition()` typically calls `fake()`, so the values are reseeded
deterministically from `openapi.examples.faker_seed` (mixed with the model
class) before each read — reads are order-independent and stable across runs.
This path follows the same switches as the rest of example synthesis: it is
disabled when `openapi.examples.synthesise` is `false` or `faker_seed` is `null`
(see [Configuration](config.md)).

### Examples and defaults the schema rejects

A factory value, a migration `->default()` and a static `$attributes` entry are
what is *stored*, while the property's schema describes what is *served*. Under a
cast the two differ: `decimal:2` serves `12.3` as `"12.30"`, `boolean` serves `1`
as `true`, `datetime` serves `2024-01-02 03:04:05` as an ISO 8601 timestamp. The
generator does not convert the stored value. It checks the `example` and the
`default` against the property they sit on, once every source has contributed,
and omits one that fails any of:

- **`type`**: the value's JSON type is not a member of the resolved type. An
  integer fits `number`, a float without a fraction fits `integer`, and `null`
  fits only a type that admits it. A PHP list (the empty array included) is an
  `array`, a string-keyed array an `object`.
- **`enum`**: the value is not one of the members.
- **`pattern`**: a string that does not match.
- **`format`**: a string beside `date-time` or `date` that does not have the
  RFC 3339 shape (`2024-01-02T03:04:05Z`, fractional seconds and offsets
  allowed, or `2024-01-02`). Other formats are not checked.

| Property | Stored value | Emitted |
|---|---|---|
| `decimal:2` cast | factory `12.3` or `'7.5'` | no `example` |
| `decimal:2` cast | factory `'12.30'` | `example: "12.30"` |
| `boolean` cast | `$attributes` `1` | no `default` |
| `integer` cast | factory `'42'` | no `example` |
| `datetime` cast | factory `'2024-01-02 03:04:05'` | no `example` |
| `@property string` over `enum('level', ['low', 'high'])->default('extreme')` | | no `default` |

The `type` rule needs a resolved type; the other three apply without one, so an
uncast, untagged `enum()` column still loses a default outside its members. A
property nothing describes keeps whatever it was given, as does a `$ref` or
composed property, whose constraints live in a schema this check does not read.
Numeric and length bounds (`minimum`, `maxLength`, …) are not checked. A value
that cannot be judged (a pattern PHP cannot compile, an object) is kept.

Each omission is written to the generation log at debug level with the model,
property, keyword, the rule it failed and the value. To document a value the
cast would serve, write it in the served form (`'12.30'`, `true`,
`'2024-01-02T03:04:05Z'`).

### Documenting computed fields

A field in `$appends` without a typed legacy accessor falls back to an
unconstrained schema. Document it with `@property-read` or use a typed
legacy accessor:

```php
/** @property-read string $slug  URL-safe slug derived from the title. */
class Post extends Model
{
    protected $appends = ['slug'];

    // typed legacy accessor — return type also works without the docblock:
    public function getSlugAttribute(): string
    {
        return Str::slug($this->title);
    }
}
```

> [!NOTE]
> New-style `Attribute::get()` accessors (`public function slug(): Attribute`)
> do not expose their value type via reflection. An `$appends` entry backed only
> by a new-style accessor falls back to an unconstrained schema — use a typed
> legacy accessor or `@property-read` to include the type.

### From a returned `find()` / `findOrFail()` / `firstOrFail()`

An action that doesn't type its return still gets the model schema when it
**directly returns** a `Model::find()` / `findOrFail()` / `firstOrFail()` static
call (Tier-1 scan of the method body, bounded only by a 100-statement backstop
against pathological input):

```php
public function show(string $id)             // untyped return
{
    return Flight::findOrFail($id);          // → 200 with a Flight $ref
}
```

The class must be statically resolvable (`Flight::find()`, not `$class::find()`)
and the lookup must be the returned expression itself. A wrapped result
(`return new FlightResource(Flight::find($id))`,
`return response()->json(Flight::find($id))`), a lookup assigned to a variable
and returned indirectly, or one only inside an `if`/ternary is **not** read —
those degrade with a generation-log note (`#[Response]` /
`#[ResponseField]` are the escape hatch). A method with **more than one**
directly-returned lookup (e.g. a different model on a legacy branch) is refused
as ambiguous rather than emitting the first; a single lookup coexisting with
non-lookup returns (a cache/fast-path guard) still resolves. A
`findOrFail()`/`firstOrFail()` return also contributes a `404` response,
composed onto the same operation. A typed `Model` return is handled by the
reflection path above, not this scan.

### Known limitations

- **A `JsonResource` whose `toArray()` cannot be read** falls back to the wrapped
  model's schema (the passthrough base case); `$this->field` references inside a
  readable `toArray()` resolve against the model's metadata. See
  [Plugins → ApiResources](plugins.md#apiresources).

## Inline JSON responses

Controllers that build their response by hand — `return response()->json([...])`
with a return type of `JsonResponse` (or none at all) — still get a response
schema. The generator scans the **first 10 top-level statements** of the action
for a `response()->json(...)` call on the global helper and reads its literal
arguments. The object-construction form, `new JsonResponse([...], <status>)`
(imported or fully-qualified `\Illuminate\Http\JsonResponse`, including app
subclasses), is read with the **same rules** — its `data` / `status` positions
and named arguments line up exactly with the helper:

```php
public function show(): JsonResponse
{
    return response()->json([
        'status' => 'operational',   // → { type: string }
        'read_only' => false,        // → { type: boolean }
        'incidents' => 0,            // → { type: integer }
    ]);
}
```

Nested literal arrays recurse into nested object schemas, a literal list
becomes an array schema with its item type taken from the first element
(explicit sequential integer keys — `[0 => 'a', 1 => 'b']` — count as a list,
exactly as `json_encode` treats them), and a literal (or class-constant)
`status` argument — positional or named, `response()->json($data, 201)` /
`response()->json(data: [...], status: 201)` — becomes the response status.
A status you wrote in the call wins over the resource-action
[convention](#resource-action-conventions): a `store` returning
`response()->json([...], 200)` documents `200`, not the convention's `201`.
With no status argument the response documents as `200` and the convention
still applies, so a conventional `store` with no explicit status is promoted to
`201`. A literal `204` documents as `204 No Content` without a body schema — the
runtime strips the body — as does a bare `response()->noContent()`. A literal
`205` likewise documents as `205 Reset Content` without a body schema, for a
different reason: RFC 9110 §15.3.6 forbids content on a `205`, so a body written
in the call cannot be represented and is dropped with a generation-log note.
Unlike a `204`, the runtime strips nothing here (Symfony treats only `204` and
`304` as empty), so the application still sends that body — the note is the only
place that disagreement surfaces. The same holds where the scan cannot read the
body at all (an empty literal, a resource argument, a variable): the status is
certain whatever the body is, so it is documented as a body-less `205` with the
same note, rather than degrading to a conventional status the action never
returns. A
`response()->noContent($status)` is read at its status argument
(`noContent(202)` / `noContent(status: 202)` documents `202`, still body-less);
a non-literal or non-2xx status degrades. A **same-class status helper** the
action returns directly — `return $this->empty();`, where a base or trait method
`empty(int $status = Response::HTTP_NO_CONTENT)` returns a body-less construction
(`response()->noContent()`, `response()->make(status: …)`, `new Response(status:
…)`, or `new JsonResponse(status: …)`) — is read one hop for its status, documenting
a contentless `204` (or `205`). The factory may also be reached through a same-class
accessor — `$this->getResponseFactory()->make(status: …)` (a method) or
`$this->responseFactory->make(status: …)` (a property) — recognised when the
accessor's **declared return/property type** is a Laravel `ResponseFactory`
(reflection only, no value tracing); a `->make()` on any other receiver type is not
read. The status comes from an explicit call-site
argument first (`$this->empty(Response::HTTP_RESET_CONTENT)` /
`$this->empty(status: …)`), else the helper's `status` parameter default. The read
stays deliberately narrow: only a **directly-returned body-less construction** in
the helper is trusted — a construction assigned to a variable first, a body-bearing
one, a helper that delegates to another method, or one chained into a
body-mutating call all degrade with a note rather than risk documenting a body-less
response that actually carries a body. So does a helper **longer than 10 top-level
statements** (nested statements and comments are not counted): only the first 10 are
read, so a return further down could send something else. A comment standing where a
statement would (a trailing comment, or `/* … */;`) no longer uses up one of the 10,
so a helper containing such comments is read further than it was. That withdraws the status
even from a long helper that really is body-less, such as an early `return` followed
by more statements; annotate the action with `#[Response]` there. A chained
`->setStatusCode(<literal>)` — `response()->json([...])->setStatusCode(201)`,
class constants such as `Response::HTTP_CREATED` included — overrides the status
and likewise wins over the convention. When several calls match, a **returned**
`json()` beats one only assigned to a variable; among returned calls, the first
wins.

Boundaries, by design (no dataflow analysis):

- The zero-argument `response()` **helper** and a `new JsonResponse(...)`
  construction are matched; the `Response` facade is not. A direct
  `new \Symfony\Component\HttpFoundation\JsonResponse(...)` (the framework base
  class, not Illuminate's) is also out of scope.
- A returned **same-class status helper** (`$this->empty()`) is read one hop for a
  body-less status only, never for a body. A helper that **delegates** to a further
  same-class helper (`accepted()` calling `$this->empty(status: 202)`) is not
  followed — that hop degrades to the bare success response, pending a later
  measure. A helper declared in a **vendor** class, one with more than one return,
  or one whose response is reached through a variable is likewise not read.
- A **dynamic value under a literal key** keeps its property with an
  unconstrained schema — the key is a fact worth documenting even when the
  value's type isn't statically known. A **dynamic key** (or a spread entry)
  degrades the whole call: the operation keeps its bare `200` and the
  generation log notes the action.
- A **non-literal first argument** — a `$data` variable, a model expression, a
  `compact()` call — is never guessed at; same degradation. Document the shape
  with `#[Response]` instead.
- A **non-literal status argument** also degrades the whole call: the body must
  not be documented under a guessed status.
- Only a **2xx literal status** may claim the success response. A straight-line
  non-2xx literal — the pervasive *guarded success + terminal error fallback*
  idiom, `return response()->json(['message' => 'Unauthorized'], 403)` after a
  conditional success — degrades with a log note instead of evicting the
  operation's success response. (Routing such literals into the error-response
  machinery, like `abort()` calls, is a tracked follow-up.)
- A chained **literal** `->setStatusCode(...)` is read as a status override (see
  above); a non-literal `->setStatusCode(...)` or a body-mutating
  `->setData(...)` degrades the call rather than documenting the body under the
  wrong status. Header and cookie chains (`->header(...)`, `->withHeaders(...)`,
  `->cookie(...)`) are harmless and stay matched.
- A `response()->json()` call that only runs **conditionally** — inside an `if`
  branch, a ternary or `match` arm, a short-circuit operand, or a closure
  body — is not treated as the canonical success response, nor is one past the
  first 10 statements.
- A **schema-bearing return type** (a Model, Data class, Resource, or
  paginator) always wins over the scan, and so does an explicit
  `#[Response]` attribute with a 2xx status. An action carrying a
  primary-response **authoring attribute** — `#[ResponseResource]`,
  `#[FractalResponse]` — is never scanned **for a literal body**, even though the
  resolver consuming the attribute runs later: explicit authoring always wins.
  `#[ResponseResource]` does have a read of its own, for the wrapper's *status*
  only (see [Plugins → ApiResources](plugins.md#resolving-the-resource-from-the-return-expression));
  `#[FractalResponse]` reads neither.

## Request parameters from the method body

Filter, sort, and search parameters — and the cookies and headers an action
reads — are rarely declared in a typed request; they are pulled straight off the
request inside the action. The generator scans the **first 10 top-level
statements** of the method for the accessor shapes below and documents each read
as a parameter typed by the accessor. `query`/`input`/`string`/`integer`/`boolean`
become **query** parameters; `cookie` and `header` become **cookie** / **header**
parameters:

```php
public function index(Request $request): JsonResponse
{
    $sort = $request->query('sort');          // → sort: string  (query)
    $term = $request->input('q');             // → q: string     (query)
    $name = $request->string('name');         // → name: string  (query)
    $page = $request->integer('page');        // → page: integer (query)
    $active = $request->boolean('active');    // → active: boolean (query)
    $session = $request->cookie('session');   // → session: string   (cookie)
    $apiKey = $request->header('X-Api-Key');  // → X-Api-Key: string (header)
    // …
}
```

The receiver must be the method's `Illuminate\Http\Request`(-subclass)-typed
parameter or a zero-argument `request()` helper call — any other object with a
same-named method (an Eloquent builder's `query()`, say) never matches. The
parameter name is the first string-literal argument, positional or named
(`key:`); a dotted **query** key is documented in wire notation
(`input('filter.name')` → `filter[name]`), while a cookie/header name is kept as
its literal token (`header('X-Api-Key')` → `X-Api-Key`, never bracketed). A
literal default (`integer('per_page', 25)`) becomes the
schema `default` when its type matches the accessor's. Unlike the body and
response scans, a read inside an `if` branch or a `->when(…)` closure still
counts — a read claims nothing beyond "this parameter is consumed". A closure
or arrow function whose own parameter list re-declares the receiver name
(`->each(function (Request $request) { … })`) shadows it: reads inside that
subtree are on a different request and never match.

On **GET/HEAD** routes, inline `validate()` keys (see [Request bodies → Inline
validation in the controller](request-bodies.md#inline-validation-in-the-controller))
describe query parameters rather than a request body: each key becomes a
parameter with its rule-derived schema, `required` from the rules, and a
trailing `//` comment as its description. Nested keys map to the query-string
wire format — `filter.name` → `filter[name]`, a scalar list (`ids` + `ids.*`)
→ a repeatable `ids[]` with an array schema, emitted with `style: form` and
`explode: true` (PHP's `name[]` repeated-pair wire format). An array of *objects*
(`rows.*.price`) or a bare `*` rule has no honest parameter-name
representation; those keys are dropped with a generation-log note.

A `FormRequest` type-hinted on a **GET/HEAD** action is treated the same way: its
`rules()` describe query parameters (in the same wire notation) rather than a
request body, since a GET request body is discouraged by the OpenAPI spec. The
same `FormRequest` on a `POST`/`PUT`/`PATCH` action keeps its request body. When
`rules()` cannot be read at spec-time (it throws), the parameters degrade to none
with a generation-log note, consistent with the inline `validate()` path. A
`FormRequest` on a `DELETE` action is left unchanged (no body, no query params).

Boundaries, by design (no dataflow analysis):

- Only the seven accessors above are matched. `get()`, `has()`, `filled()`,
  `date()`, `enum()`, `float()` and friends are not — use `#[QueryParam]`,
  `#[CookieParam]`, or `#[Header]` where the idiom isn't covered.
- `query()` is matched on **every verb** — it can only read the query string.
  `input()` / `string()` / `integer()` / `boolean()` read the merged
  body-plus-query input, so they count as query parameters only on GET/HEAD
  routes; on body-carrying verbs they overwhelmingly mean body fields (which
  the inline-validation scan already documents). `cookie()` and `header()` are
  verb-independent, so they are matched on **every verb**.
- A `header()` read of a **reserved / protocol** name is not surfaced as a
  parameter — `Authorization`, the `Content-*` representation headers, `Accept*`
  negotiation, the conditionals (`If-*`), `Host`, `Cookie`, `User-Agent`, and the
  rest of the RFC 9110 control/transport set. These are protocol plumbing, not an
  API contract (`Authorization` is documented via the security requirement). The
  match is case-insensitive; **no `X-*` header is reserved**, so every app-custom
  header (`X-Api-Key`, `Stripe-Signature`, `X-Forwarded-For`) still surfaces. Only
  the inferred read is filtered: an explicit `#[Header('Authorization')]` is
  authoritative and always documented. The denylist is header-only — a `cookie()`
  of the same name is untouched.
- A non-literal parameter name (`$request->query($key)`, `$request->cookie($key)`)
  is never guessed at; the read is skipped and the generation log notes the
  action, naming the matching authoring attribute for that location
  (`#[QueryParam]` / `#[CookieParam]` / `#[Header]`). The query note obeys the
  same verb discipline as the read itself — a non-literal `integer($key)` on a
  POST route is a body read, not an undocumented query parameter — while cookie
  and header notes fire on every verb.
- Inline `validate()` on a **DELETE** route produces neither a request body
  nor query parameters — DELETE may legitimately carry either, and the
  generator refuses to guess. The generation log notes the action;
  `#[QueryParam]` / `#[RequestBody]` are the explicit hatches.
- When the same name is read twice, a typed accessor (`integer('page')`) beats
  an untyped one (`query('page')`). On a GET route, `validate()` rules beat an
  accessor read of the same name — they know `required` and the constraints.
- An explicit `#[QueryParam]` wins **entirely** for its name (no merging);
  parameters from different sources with different names compose. An inferred
  cookie/header read yields the same way to a `#[CookieParam]` / `#[Header]` of
  the same name. A query `x`, a cookie `x`, and a header `x` are distinct
  parameters and all coexist.

### Pagination parameters

The same bounded scan recognises a `paginate()`-family call in the first 10
top-level statements and documents the pagination knob it implies:

```php
public function index(): LengthAwarePaginator    // → page, per_page
{
    return Article::query()->paginate();
}

public function feed(): CursorPaginator          // → cursor
{
    return Article::query()->cursorPaginate();
}
```

- `paginate()` and `simplePaginate()` (offset pagination) emit `page` and
  `per_page` — both optional `integer`, `minimum: 1`. `per_page` is the common
  `?per_page=` idiom rather than a framework default; it is documented for the
  offset case.
- `cursorPaginate()` emits an optional `string` `cursor` parameter.
- The first unconditional `paginate()`-family call is matched, looking through
  chains like `->paginate()->withQueryString()`. A call behind an `if`/ternary
  is not treated as the operation's shape.
- These compose with the accessor/validation parameters above, and an explicit
  `#[QueryParam('page')]` wins entirely for its name — annotate it when the page
  knob needs a description or different constraints.

## Controller middleware

Everywhere the generator reads a route's middleware — security requirements,
the implicit 401/403/429 responses, multi-spec `match.middleware`, and
`openapi:why` — it sees **controller-applied middleware too**, not just what
the route declares. Both controller idioms count:

```php
// Laravel 11+ static form — resolved without instantiating the controller.
class ReportController implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('auth:sanctum', only: ['index'])];
    }
}

// Classic constructor form, common in long-lived apps.
class ExportController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:sanctum');
        $this->middleware('verified')->only(['index']);
        $this->middleware('throttle:exports', ['except' => ['index']]);
    }
}
```

For instantiable controllers Laravel resolves both forms itself, `only` /
`except` included. The interesting case is a controller the container *cannot*
build at generation time — an unbound constructor dependency, a constructor
that throws outside a real request. Previously that crashed the run; now the
generator logs a notice and falls back to a **bounded static scan** of the
constructor (the first 10 top-level statements): literal
`$this->middleware(...)` names with literal `->only(...)` / `->except(...)` or
options-array scoping are merged into the route's middleware list,
deduplicated, and matched against the action method. Inherited constructors
work — the scan reads the declaring (base) class.

Boundaries, by design (no dataflow analysis):

- Only literal strings (and class constants) are read. A dynamic name
  (`$this->middleware($this->guard())`) or non-literal scoping is skipped with
  a generation-log note.
- A registration inside an `if` is **not** documented — conditional middleware
  presented as unconditional would overstate the contract. The generation log
  notes it; annotate the affected actions with `#[Security]` to document the
  requirement explicitly.
- `#[Security]` and `#[PublicEndpoint]` always win over middleware-derived
  security, exactly as for route-declared middleware. `#[PublicEndpoint]` clears
  `security` *and* suppresses the responses that mirror it — the auth-derived 401
  and the scope-derived 403 — so a declared-public operation never documents an
  Unauthenticated response. The `can`-derived 403 and the `throttle`-derived 429
  are independent of authentication and stay.
- `throttle` middleware also adds `X-RateLimit-Limit` and `X-RateLimit-Remaining`
  (`integer`) to the operation's **success response** — where Laravel emits them
  on a passing request — not to the 429, which carries `Retry-After` instead. An
  authored `#[ResponseHeader]` of the same name wins.

## Resource action conventions

Resourceful controller actions have entirely predictable semantics, so the
generator derives their success status code and a default summary from the
action name and route verb alone — no body parsing.

An action method named `index`, `show`, `store`, `update`, or `destroy`, reached
by its conventional verb, maps to its idiomatic success code and summary:

| Action | Verb | Status | Summary |
|---|---|---|---|
| `index` | `GET` | `200` | `List {Plural}` |
| `show` | `GET` | `200` | `Show {Singular}` |
| `store` | `POST` | `201 Created` | `Create {Singular}` |
| `update` | `PUT`/`PATCH` | `200` | `Update {Singular}` |
| `destroy` | `DELETE` | `204 No Content` (body-less) | `Delete {Singular}` |

The resource noun is taken from the controller's short name (`PostController` →
`Post`), the same source as the derived tag, and pluralised for `index`. Detection is action-name-plus-verb, so it covers
hand-written resourceful routes — `Route::post('/flights', [FlightController::class,
'store'])` — not only `Route::apiResource(...)`.

The status **layers on top of** whatever body a response resolver produced: a
`store` returning a model keeps its schema, just at `201`. The verb gate means a
method named `store` reached by `GET` is left untouched.

This sits at the lowest precedence — an explicit `#[Response]` (2xx),
`#[Summary]` / `#[Operation]` attribute, or a DocComment summary always wins over
the convention. The convention's **status** likewise defers to a status read
from an inline [`response()->json([...], <status>)`](#inline-json-responses)
call — a status the author actually wrote is honoured over the conventional one.

The `destroy` convention's `204 No Content` additionally defers to a
**content-bearing** body: a `destroy` returning
`response()->json(['message' => '...'])` (a body with no explicit status) keeps
its `200` and the body's schema rather than being relabelled to a bodyless `204`.
The conventional `204` applies only when the action is genuinely body-less
(`noContent()`, a bare `new JsonResponse()`, or an empty `response()->json([])`).

## What if convention isn't enough?

Authoring attributes live in `Radiergummi\OpenApi\Attributes`. Pick the
one matching the override you need:

| Goal | Attribute |
|---|---|
| Override summary, description, `operationId`, or tags | [`#[Operation]`](attributes.md#operation-level-attributes) |
| Document an ad-hoc query parameter | [`#[QueryParam]`](recipes.md#document-an-ad-hoc-query-parameter) |
| Add an error response not in `@throws` | [`#[Response]`](recipes.md#add-an-error-response-that-isnt-in-throws) |
| Enrich a request- or response-body field | [`#[RequestField]` / `#[ResponseField]`](recipes.md#enrich-a-request-body-field) |
| Document a computed / virtual Eloquent model field | `@property-read` docblock annotation or a typed legacy accessor (`getXAttribute(): T`) |
| Force a response resource the generator can't infer | [`#[ResponseResource]`](recipes.md#force-the-response-resource) |
| Hide an endpoint from production docs | [`#[Hide]`](recipes.md#hide-an-endpoint-from-production-docs) |
| Document a polymorphic response | [`#[Discriminator]`](recipes.md#document-a-polymorphic-response-with-a-discriminator) |
| Document an inbound webhook | [`#[Webhook]`](recipes.md#document-an-inbound-webhook) |
| Suppress a lint finding | [`#[IgnoreLint]`](linting.md#suppress-a-finding) |

Full reference: [Attributes](attributes.md). Runnable snippets: [Recipes](recipes.md).

## Conventions for new endpoints

1. Write a one-paragraph PHPDoc summary above the action.
2. Type-hint the request body as a `Data` class or `FormRequest`; declare
   `rules()` for constraints.
3. Type-hint the route-bound model parameter. Chain `->whereUuid(...)` or
   `->whereNumber(...)` on the route for regex constraints.
4. Apply `auth:api` and `scope:foo` middleware as usual.
5. Return a typed resource, or annotate with `#[ResponseResource]`.
6. Add `@throws` for every exception that maps to an HTTP error.
