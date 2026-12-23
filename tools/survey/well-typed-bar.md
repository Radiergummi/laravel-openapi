# The well-typed coverage bar (#460)

A reproducible, segmented metric for the release premise *"well-typed apps → almost automatic;
less-typed apps → more attributes."* The corpus headline (~32% substantive over 11 apps,
Fractal-off) is **dragged down by architecturally dynamic apps** and understates the case the
release wants to stand on. This page defines the segmentation, states the reproducible command,
reports the measured numbers, and states the bar.

> The figure quoted in the README and `docs/what-needs-attributes.md` is the conditional one from
> section 6. Re-measure and update both when the corpus or the library moves materially.

## 1. Why a plain app-aggregate is the wrong number

The headline `substantivePercent` (`responseSchemas / apiOperations`) is **pessimistic** in two
ways that have nothing to do with how well an app is typed:

- A **correctly-empty** action (a `void`/`204`/`noContent` endpoint) has no body to document, yet
  it counts against `substantivePercent`. Lychee is the extreme case: **66.3%** substantive but
  **95.6%** complete — the gap is some sixty genuinely no-content operations scored as misses.
- A **dynamic** action (`response()->json($runtimeArray)`, a Fractal transformer, a multi/conditional
  return) produces no static shape the generator can read **by design** — Tier-2 territory the
  premise explicitly does *not* claim to cover unaided.

So the honest question is conditional: *when an app types its returns, does the generator produce a
schema?* That requires segmenting both the **apps** (which are well-typed) and the **actions**
(which return a typed payload).

## 2. Segmentation criteria (independent of the generator's output)

Each corpus app carries a `typedness` tier in `corpus.json`, assigned from **architectural source
signals** — never from substantive coverage (that would be circular):

| Tier | Criteria | Apps |
|------|----------|------|
| `well-typed` | Responses are predominantly typed: API Resources (`JsonResource`) and/or Spatie `Data` returned from controllers, or model-metadata-legible Filament resources; **not** Fractal/dynamic-json dominant. | AdvisingApp, AureusERP, Lychee, Vito |
| `mixed` | Partial convention adoption — some Resources/Data, but a large dynamic-json or reflection-opaque remainder. | Bagisto, Koel, SpeedtestTracker |
| `dynamic` | Hand-built dynamic payloads dominate (`response()->json($array)`); little/no Resource/Data usage. | BookStack, Coolify |
| `dynamic-fractal` | League Fractal transformers (`->itemResponse()`/`->listResponse()`/`transformWith`) are the response idiom — resolved only with the (default-off) Fractal plugin. | InvoiceNinja, Pelican |

Signals used (all repo-derivable, generator-independent): density of `JsonResource`/Spatie `Data`
classes used as returns; presence of `league/fractal`; volume of `response()->json(` call sites;
and the per-route return-shape distribution in `classify.json` (below).

## 3. The reproducible metric

`tools/survey/typedness.php` joins two per-app artifacts and segments by **action-return shape**:

- `generated-spec.json` — the generated document (substantive test, shared with `metrics.php`).
- `classify.json` — per-route reflected return type + shape, produced by the **#413 classifier**.
  Each route's `shape` buckets into `typed` (Resource/Data construction, `resource::` helpers,
  static Resource factories, literals), `no-content` (`void`/`noContent`, or a same-class response
  helper the library read as body-less), or `dynamic` (everything
  else: `json()` bodies, Fractal chains, multi/conditional returns, closures, reflection failures).

It emits, per app and per tier:

- `substantivePercent` — `substantive / apiOperations` (the pessimistic headline; matches `metrics.php`).
- `honestPercent` — `substantive / (apiOperations − correctlyEmpty)`; whole-app coverage with the
  correctly-empty drag removed.
- `typedReturnCoverage` — of actions returning a **typed payload**, the share given a substantive
  schema. **This is the premise's headline number.**

```bash
# One app:
php tools/survey/typedness.php "$WS/apps/Vito" --prefix=/api

# Whole corpus, rolled up by typedness tier:
php tools/survey/typedness.php --corpus "$WS"
```

`corpus.sh` writes `classify.json` for each app (`classify.php`). Run on an app directory without
one, `typedness.php` still prints `substantivePercent` and marks the action-typedness fields `null`:
it never guesses the shape, because a contentless 2xx in the spec cannot tell a void action from a
generator give-up.

## 4. Measured results

**Provenance.** Corpus run **2026-12-22** by the `survey` workflow (GitHub Actions, PHP 8.4), library
`main` at `556ed381`, all 11 pinned apps, **published default plugin set** (Fractal/QueryBuilder off:
the honest "untouched install"). Every app booted, and `openapi:generate` exited 0 on all eleven.
The figures are emitted by `typedness.php --corpus` and `metrics.php` from that run's artifacts,
under the corrected scorer (#552). This supersedes the 2026-06-26 run recorded here before, whose
figures are not comparable.

### By tier

| Tier | apiOps | substantive% | honest% | typed actions | typedReturnCoverage |
|------|-------:|-------------:|--------:|--------------:|--------------------:|
| **well-typed** | 472 | 73.1% | **88.7%** | 222 | **98.6%** |
| mixed | 219 | 30.6% | 33.0% | 54 | 79.6% |
| dynamic | 240 | 8.3% | 8.3% | 2 | 0% (n=2) |
| dynamic-fractal (Fractal off) | 680 | 11.8% | 11.9% | 2 | 50% (n=2) |
| **corpus (11)** | 1611 | 31.8% | 34.1% | 280 | **93.9%** |

The classifier's `typed` bucket includes bare array and scalar literal returns alongside Resource
and Data constructions. Restricted to Resource/Data returns alone the figures are **98.6%**
(213 of 216) for the well-typed tier and **94.8%** (256 of 270) corpus-wide, so the quoted bar
holds for either population. The public field report uses the narrower one.

(`typedReturnCoverage` for the two dynamic tiers is over a negligible `n=2` typed actions: dynamic
apps barely *have* typed returns, which is the point of the segmentation.)

### Well-typed apps, per app

| App | apiOps | substantive% | honest% | typedReturnCoverage | completeness% | Note |
|-----|-------:|-------------:|--------:|--------------------:|--------------:|------|
| Vito | 146 | 74.7% | 93.2% | 100% (93/93) | 94.5% | `JsonResource` throughout; 29 correctly-empty actions |
| AureusERP | 90 | 86.7% | 86.7% | 100% (52/52) | 86.7% | Resource-returning API |
| Lychee | 205 | 66.3% | 90.1% | 96.1% (74/77) | 95.6% | Spatie `Data` throughout; 54 correctly-empty actions |
| AdvisingApp | 31 | 71.0% | 71.0% | n/a (0 typed) | 87.1% | Invokable controllers the classifier cannot read; coverage comes from model metadata |

### Stack-enabled coverage (#443)

InvoiceNinja is the one app whose stack-implied plugin changes the picture: with the Fractal plugin
enabled, substantive responses rise from **70** to **384** of 522 API operations (13.4% → 73.6%).
The other ten apps measure the same with and without their stack-implied plugins.

## 5. Caveats (read before quoting any number)

1. **Classifier blind spot understates typed coverage.** AdvisingApp's invokable controllers defeat
   the classifier (#450), so it contributes no typed actions to the conditional figure even though
   71% of its operations get a schema. The corpus-wide `typedReturnCoverage` is a **floor**.
2. **`honest%` trusts the classifier's `no-content` count.** Where the classifier misses a void
   action, that action counts against the app.
3. **Request bodies are a separate axis.** These figures are response coverage. Vito, for example,
   validates inside action classes rather than FormRequests, and 58 of its write operations have no
   documented request body despite its 100% typed-return coverage.
4. Single run, one library commit, apps pinned to the SHAs in `corpus.json`.

## 6. The bar

Lead the premise with the **conditional, action-level** number. It is the least circular and states
the mechanism directly:

> **When a controller action returns a typed API Resource or Data object, the generator produces a
> response schema for it unaided 94% of the time across eleven real apps, and 99% of the time in the
> well-typed ones, with zero authoring attributes.**

As a whole-**app** figure, a well-typed app reaches **~89% honest response coverage** (73% of all
operations, the remainder being mostly no-content endpoints) out of the box.

- **Headline (conditional):** *type your returns, and 94 to 100% of them get a schema, unaided.*
- **Supporting (whole-app):** *a well-typed app reaches about 89% honest response coverage on the
  first run.*
- **Do not** publish a single app-aggregate % across the whole corpus; it conflates dynamic and void
  operations and invites the "but my app got 12%" rebuttal the segmentation exists to pre-empt.
