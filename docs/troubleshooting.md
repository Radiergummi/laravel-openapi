# Troubleshooting

Indexed by symptom. Each entry names the cause and the smallest change that
fixes it.

## First step: read the generation log

`openapi:generate` writes warnings to the Laravel log for anything it
couldn't introspect. Skim them first:

- `[OpenAPI] Response schema introspection failed for …`: the return type
  couldn't be resolved. Add `#[ResponseResource(YourResource::class)]` or type
  the return.
- `[OpenAPI] Schema introspection failed for FormRequest …`: the request's
  `rules()` threw (often because it calls `auth()->user()` or another
  container-only helper at boot). The body schema falls back to a bare object.
- `[OpenAPI] Skipping validation rule extraction for …Data: …`: same, for a
  Data class. The endpoint still appears with a type-only schema (no
  rule-derived constraints).
- `[OpenAPI] … reflection failure …`: a plugin response resolver hit a
  missing class. Check the FQCN names a real class.

## My endpoint doesn't appear in the generated spec

Check, in order:

1. `php artisan route:list` lists the route. If not, it isn't registered.
2. The controller is a real class with a real method. Closure routes are
   supported but carry only what a closure can declare (no `@throws`, often
   no return type).
3. No configured `RouteFilter` excludes it. Bundled filters skip Nova,
   Telescope, Ignition, Horizon, Pulse, and (when installed) Laravel Passport,
   Cashier, and the broadcasting channel-auth routes. Inspect
   `config/openapi.filters`.
4. The action carries no applicable `#[OpenApi\Hide]`. If
   `openapi.visibility.default = 'hidden'`, it must carry an applicable
   `#[OpenApi\Expose]`.
5. Run `php artisan openapi:clear`, then regenerate. A stale cache can mask
   new routes.

## One route shows up as six near-identical operations

The route is registered for **all HTTP verbs** — `Route::any(...)` or Spatie's
`#[Any(...)]`. Such a route genuinely matches every method, so the generator
emits one operation per verb: GET, POST, PUT, PATCH, DELETE, and OPTIONS (HEAD
is dropped — it's implicit for GET). All six share the one built operation
(same summary, body, responses) and differ only by `operationId`
(`{route-name}.{method}`). This is correct: the document reflects what the
route actually accepts.

If the action only handles one verb (the common case for a webhook receiver
`any`-routed by habit), narrow the route to match — this is also better routing
hygiene:

```php
Route::post('api/git-hooks', GitHookController::class);   // not Route::any(...)
// or, with Spatie route attributes:
#[Post('api/git-hooks')]                                  // not #[Any(...)]
```

There is no per-verb suppression — the generator documents the route as
registered. If a catch-all route should not appear at all, hide the whole route
with `#[OpenApi\Hide]` (see [the visibility note above](#my-endpoint-doesnt-appear-in-the-generated-spec)).

## Request body is empty (`request.empty` lint finding)

The action does not type-hint a request DTO the generator recognises. Either:

- Type-hint a Spatie `Data` subclass (or a `FormRequest`) directly on the
  action signature, or
- Type-hint an indirection object (e.g., a Domain Action) and list its base
  class in `config/openapi.request_payload_indirection` so the generator
  descends into it. See
  [Request bodies → Indirect request payloads](request-bodies.md#indirect-request-payloads).

## Why doesn't my inline `$request->validate(...)` produce a request body?

Inline `validate()` calls **are** read (a bounded body scan over the first 10
statements — see [Auto-derivation](auto-derivation.md)), so first check the
generation log: a note names the action and the reason whenever the scan
degrades. Common causes:

- **The rules are built dynamically** (merged arrays, method calls, conditionals).
  Only a literal rules array — or a literal `$rules` property / zero-argument
  `rules()` method — is read; anything else degrades with a note.
- **The call sits inside a conditional** (`if`, closure) or beyond the first 10
  statements — conditional validation is not the canonical request shape.
- **The route is GET/HEAD** — recovered keys become query parameters, not a
  request body; on DELETE they are skipped by design.

Fixes, in preference order:

- Move the rules into a `FormRequest` and type-hint it.
- Move them into a `Data` class and type-hint it.
- Declare the body with `#[OpenApi\RequestBody]` and an explicit schema.

The same applies to `response()->json([...])` literals (response side) and
`$request->query(...)` reads (query parameters): straight-line literal shapes
are inferred; dynamic shapes degrade with a generation-log note and an
attribute escape hatch (`#[Response]`, `#[QueryParam]`).

## Response is a bare `200 OK` with no schema

In order of likelihood:

- **No return type on the action.** Add one. A typed `JsonResource`,
  `ResourceCollection`, `Data`, `DataCollection<…>`, or paginator is
  documented automatically.
- **The response is built by hand and isn't a straight-line literal.** A
  `return response()->json([...])` with a literal array is inferred; a variable
  body, a non-literal status, or a `json()` that only runs conditionally
  degrades with a generation-log note — `#[Response]` is the escape hatch.
- **Paginator without an item type.** `LengthAwarePaginator`, `Paginator`,
  and `CursorPaginator` don't carry the item generic in PHP. Add a
  `@return LengthAwarePaginator<FlightData>` PHPDoc tag. This is the one
  PHPDoc generic the generator reads.
- **`#[ResponseResource]` names a class that isn't a resolvable resource.**
  The generator logs a warning. The named class must be a `JsonResource`
  subclass, a `Data` subclass, or a resource recognised by an enabled plugin.

## Why is this status / summary / tag what it is?

When a derived field surprises you — *"why is this `201`?"*, *"where did this
`List Flights` summary come from?"*, *"why did my `#[Summary]` not win?"* — ask
the tool instead of reading the package source:

```bash
php artisan openapi:why flights.store --fields
```

It builds the operation and prints the source and reason behind every derived
field it produced — `summary`, `description`, success `status`, `tags`,
`deprecated`, `operationId`, `externalDocs`, and `security` — with an authoring
attribute shown winning over the convention it superseded. See
[Explaining derived fields with `--fields`](multi-spec.md#explaining-derived-fields-with---fields).

## Where does this value in the spec come from?

`openapi:why` starts from a route. When you start from the document instead, a
value you are looking at in the YAML or in the playground, ask for it by its
JSON Pointer:

```bash
php artisan openapi:explain /paths/api/flights/{flight}/get/summary
php artisan openapi:explain '#/components/schemas/FlightData/properties/status'
php artisan openapi:explain /info --spec=public --json
```

Path keys may be typed with plain slashes, as above; the escaped form
(`/paths/~1api~1flights~1{flight}/get`) and the `#/` fragment form work too.
The command generates the spec once with attribution switched on and reports,
from coarse to fine:

- **The pipeline stage that last wrote the value**, and any earlier stage it
  passed through. A summary rewritten by `config('openapi.overrides')` shows
  `OverridesStage`, with `PathsStage` as the earlier writer; a value changed by
  a registered transformer shows `TransformersStage`.
- **For anything inside an operation**, the controller action it was built
  from, with file and line, and the route name.
- **For a derived operation field** (`summary`, `description`, `tags`,
  `operationId`, `deprecated`, `externalDocs`, `security`, and the primary
  response's status), the source that won and the candidates it superseded,
  the same record `openapi:why --fields` prints. If a later stage or one of
  your operation transformers rewrote the field, the record is labelled as
  describing the value *as built*, and names what changed it.
- **For anything inside a component schema**, the builder that produced the
  schema, the class it was built from, and whether the build was degraded.

Pointing at an object or a list summarises the values below it by stage. A
pointer the document does not have exits non-zero and names the nearest node
that does exist, plus the stage that removed the value if an earlier stage had
written it. When the pointer runs through a `$ref`, the output names the
target to explain next.

Two limits are worth knowing. Stage attribution means *the last stage that
changed the value at that pointer*, so a stage that reorders a list is
reported as the writer of every element whose position moved. And below the
operation fields listed above, the finest answer is the stage and the action:
a single request-body property or parameter is not yet traced to the
validation rule or type that produced it.

Attribution is recorded only when asked for. An ordinary `openapi:generate`,
the served spec, and an ordinary `openapi:lint` run do not pay for it.

To get the same answer for every lint finding at once, run
`php artisan openapi:lint --explain`: each finding then cites the action, the
winning source of the derived field it is about, or the component builder,
taken from the same source map. The limits above apply there too: a finding on
a request-body property, a response-body field or a parameter cites the
operation only, and a finding about a field that is missing has no value to
trace. See [Finding origins](linting.md#finding-origins---explain).

### The source map as a file

For a tool that has only files (an editor plugin, a review bot, a script), write
the whole map next to the document:

```bash
php artisan openapi:generate --source-map
```

Every document written by the run gets a map at `<document path>.map.json`:
`openapi.yaml` gets `openapi.yaml.map.json`, a document written with
`--format=json --output=build/api.json` gets `build/api.json.map.json`. In a
multi-spec run each spec gets its own. The document itself is the same, byte
for byte, with and without the flag.

```json
{
    "version": 1,
    "spec": "default",
    "document": "openapi.yaml",
    "stages": [
        "Radiergummi\\OpenApi\\Support\\Generator\\Stages\\RootStage",
        "Radiergummi\\OpenApi\\Support\\Generator\\Stages\\PathsStage"
    ],
    "values": {
        "/info/title": 0,
        "/paths/~1api~1flights/get/summary": 1
    },
    "operations": {
        "/paths/~1api~1flights/get": {
            "action": "App\\Http\\Controllers\\FlightController::index",
            "file": "app/Http/Controllers/FlightController.php",
            "line": 21,
            "route": "flights.index",
            "fields": [
                {
                    "field": "summary",
                    "value": "List Flights",
                    "source": "convention",
                    "reason": "index",
                    "supersededBy": [],
                    "changedBy": null
                }
            ]
        }
    },
    "components": {
        "FlightData": {
            "key": "FlightData",
            "class": "App\\Data\\FlightData",
            "producer": "Radiergummi\\OpenApi\\Plugins\\SpatieData\\Support\\SchemaFromDataClass",
            "degraded": false,
            "reason": null,
            "supersededBy": []
        }
    }
}
```

| Member | Meaning |
|---|---|
| `version` | Format version, `1`. |
| `spec` | Name of the spec the document was generated for. |
| `document` | File name of the document the map describes. The two sit in the same directory. |
| `stages` | The pipeline stages that wrote at least one value of the document. |
| `values` | Every value of the document, keyed by its JSON Pointer ([RFC 6901](https://www.rfc-editor.org/rfc/rfc6901)) in document order, mapped to an index into `stages`: the stage that *last* wrote it. A value is a scalar or an empty object or list. |
| `operations` | Keyed by the operation's pointer. `action` is `Controller::method`, or `null` for a closure route. `file` and `line` are where the action is declared. `route` is the route's name, or `null` when it has none. `fields` holds one record per derived operation field (`summary`, `description`, `tags`, `operationId`, `deprecated`, `externalDocs`, `security`, and `status` for the primary response): the source that won, the candidates it superseded, and in `changedBy` what rewrote or removed the field after it was built, if anything did. A record with a `changedBy` describes the value as built, not the one in the document. |
| `components` | Keyed by schema name, one entry per schema under `components.schemas`: the class it was built from, the builder that produced it, and whether the build was degraded. Members are `null` for a schema nothing was recorded about. |

The member names inside `operations` and `components` are the ones
`openapi:explain --json` and `openapi:lint --explain --format=json` print.

**What is stable.** `version` changes only when an existing member changes
meaning or is removed. New top-level members and new members inside a record
can appear without a change of version, so ignore what you do not know. The
contract is the structure: the member names, the pointer keys, `values` as an
index into `stages`, `file` and `line`. The strings that name parts of this
package are *diagnostic text*: the stage and producer class names, `source`,
`changedBy` (a class name or a phrase such as `an operation transformer`) and
`reason`. Show them, and compare them for equality within one file, but do not
match them against fixed names: they can change in any release without a
change of `version`.

**Paths.** `file` is relative to the project root (`base_path()`) and always
uses forward slashes. A file outside the project root keeps its absolute path,
because it has no relative form that is the same on every machine. The file
holds no timestamp and no name Laravel generated for an unnamed route, so two
runs on the same code write the same bytes.

**Limits.**

- `--source-map` needs a file to write beside. If any document of the run goes
  to standard output (`--output=-`, or a spec whose `output_path` is `-`), the
  command fails before generating anything.
- The map is written after its document. If the map cannot be written, the
  command exits non-zero, but the document, and in a multi-spec run the files
  of the specs before it, are already on disk.
- A run *without* `--source-map` leaves an existing map file alone. After such
  a run the map describes an older document, and nothing in it says so.
  Regenerate with the flag whenever you rely on the map, or delete the map.
- A map of a JSON document ends in `.json` as well (`openapi.json.map.json`),
  so a `*.json` glob over the output directory picks it up.
- It costs time: the generator serialises the whole document after every
  pipeline stage to see what each one wrote. For the same reason a run with
  the flag fails where an ordinary one does not if the document cannot be
  serialised after a stage.
- Like `openapi:explain`, the map goes no finer than the stage and the action
  below the derived operation fields: a single request-body property or
  parameter is not traced to the rule or type behind it. The earlier stages a
  value passed through and the values a stage removed are not in the file;
  `openapi:explain` answers those.

## I changed a Data/FormRequest and the spec still shows the old shape

Run `php artisan openapi:clear` to drop the cached spec. Until you regenerate
or clear, the playground serves the cached YAML.

## Lint reports a finding I don't understand

Every rule has a description. Print the live catalog with descriptions:

```bash
php artisan openapi:lint --list
```

Filter to a single rule:

```bash
php artisan openapi:lint --only=field.attribute-wrong-scope
```

To silence a rule on one symbol after deciding the finding is acceptable, use
`#[OpenApi\IgnoreLint('rule.id', reason: '...')]`. See
[Linting → Suppress a finding](linting.md#suppress-a-finding). The meta-rule
`meta.no-suppression-reason` enforces the `reason:` argument.

## A custom `Rule` object yields no constraint (`rule.unknown` finding)

Built-in Laravel rule classes (`Password`, `File`, `ImageFile`, `Dimensions`,
`In`, `Enum`) are recognised. Anything else, including project-local `Rule`
implementations, is dropped, and the field falls back to type-only. Inject
the missing constraint via the
[schema transformer hook](extensions.md#schema-transformer).

## `#[RequestField]` is on a URI param (or `#[PathParam]` on a Data property)

`field.attribute-wrong-scope` (level 1) catches this. The four
`FieldAttribute` subclasses are scoped. Pick the matching one:

- `#[RequestField]` for request-body fields (Data property or `FormRequest`
  `PARAM_*` constant).
- `#[ResponseField]` for response fields (response class constant or
  property).
- `#[PathParam]` for a controller action parameter representing a URI
  segment.
- `#[QueryParam]` for ad-hoc query parameters (class or method).

## Two component schemas with the same basename collide

The generator disambiguates by prepending parent namespace segments (skipping
generic ones like `Http`, `Data`, `V0`). A compound key like
`Projects.CreateProjectData` in `components.schemas` is the resolved name.
That's expected. `component.name-naming-inconsistent` (level 3) flags the
result if it violates the configured `component_name_case`.

> [!NOTE]
> There is no authoring attribute to force a component name. Rename the class
> (or move it to a less ambiguous namespace) if the auto-derived key is wrong.

## `#[Security(['scope'])]` isn't using my custom scheme

Scope-only `#[Security]` defaults to the Passport-derived `oauth2` /
`oauth2ClientCredentials` pair when Passport is installed. To use a different
scheme:

- Declare it under `openapi.security_schemes`. See
  [Recipes → Declare custom security schemes](recipes.md#declare-custom-security-schemes).
- Pass `scheme: 'name'` on every `#[Security]`, or set
  `openapi.security_default_scheme` once to apply it project-wide.

Resolution order: attribute `scheme:` → `security_default_scheme` → Passport
pair → first declared scheme → empty.

## A scope is rejected by `security.invalid-scope`

The scope appears on `#[Security]` (or is derived from `scope:*` middleware)
but isn't listed under the scheme's `flows.*.scopes` map in
`openapi.security_schemes`. Add it there, or target a scheme that declares it.

## Octane / concurrent generation runs produce mixed output

The pipeline is bound as scoped singletons. Octane resets scoped bindings
between requests; each concurrent run gets fresh state.

> [!WARNING]
> If you see mixed output, confirm no host service provider has downgraded a
> package binding to a regular `singleton()`. That shares mutable per-run
> state across requests.

## Generation succeeds but the playground shows nothing

- `GET /api/openapi.yaml` returns the raw spec. If it's empty or stale,
  regenerate with `openapi:generate`.
- The playground is registered only when
  `openapi.routes.playground.enabled` is true. The default is `APP_ENV ===
  'local'`; in other environments the spec route stays but the playground
  does not.

## The spec is valid but `openapi:lint` reports findings I want to defer

Three options:

1. Pass `--level=N` to raise the threshold (`--level=0` = broken only).
2. Add the rule ID to `openapi.lint.disabled_rules` to switch it off
   project-wide.
3. Use `#[OpenApi\IgnoreLint]` per-symbol with a `reason`. Stale suppressions
   are flagged by `meta.suppression-stale`.
