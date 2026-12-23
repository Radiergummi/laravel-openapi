# Survey harness

Tooling for running `radiergummi/laravel-openapi` against real Laravel
applications, to measure robustness and coverage and to drive an app to a
complete spec with authoring attributes. This is the tracked, generalized seed
of the repeatable-survey effort — see the tracking issue for the full design and
the remaining generalization work.

> **Status: salvaged + generalized.** These scripts grew out of a one-off survey.
> They are app-agnostic and parameterized, but the full parameterized survey
> (report profiles, provenance manifest, CI wiring) is not built yet.

## Corpus

`corpus.json` is the committed, pinned set of 11 apps run by the survey. Each entry contains:

| Field | Meaning |
|-------|---------|
| `name` | Human-readable app name used as the workspace directory name |
| `repo` | GitHub URL of the app |
| `ref` | Tag or branch pinned |
| `sha` | Exact commit SHA — the reproducibility fixed point |
| `apiPrefix` | URL prefix used to scope `apiOperations` and `completenessPercent` |
| `php` | PHP major.minor required by the bootstrap script |
| `typedness` | Architectural segmentation tier (`well-typed`, `mixed`, `dynamic`, `dynamic-fractal`) used by `typedness.php`. See [`well-typed-bar.md`](well-typed-bar.md) for the criteria. |
| `publishedSpec` | Repo-relative path to the app's own published spec, or `null` |
| `bootstrap` | Repo-relative path to the per-app bootstrap script |
| `sourcePaths` | Optional. Extra repo-relative directories holding generation-relevant code, checked by the source-tree guard on top of `app`, `src`, `routes` and `config` (e.g. `packages` for a modular app) |
| `bootstrapWrites` | Optional. Files under those directories that the app's bootstrap writes (a tracked file its script edits, or the published config in an app with a non-standard config path), which the source-tree guard therefore ignores |

The SHA pins results to a specific tree state. Re-running any app without
changing its SHA reproduces the same baseline numbers. Bumping a SHA is
a deliberate, reviewed change that invalidates the previous baseline for that app.

Per-app `bootstrap/<name>.sh` scripts take a clean clone and leave it in a
runnable state (env file, sqlite, package linked, config published). A script
that encounters a genuine incompatibility with the current library records
`blocked-compat` as the `bootOutcome` — it does NOT hardcode a historical verdict.
The block is empirical: the script attempts the real install and only records
failure when a step actually fails. A blocked app remains in the corpus as data;
the run is never aborted.

## Workspace layout

The harness operates on an **external scratch workspace** — never inside this
repo or any app's checkout. Set `WS` to it:

```bash
export WS="$HOME/survey-workspace"   # external, your choice
```

```
$WS/
  apps/<name>/repo/          a cloned app, pinned to a ref
  apps/<name>/runbook.md      per-app live log (stamped from runbook-template.md)
  apps/<name>/generated-spec.json, generate.log, lint.json, lint.log
  results.json, manifest.json the last finished corpus run
  .run-incomplete             present while a corpus run has not finished
  SCORECARD.md                headline results table (you maintain this)
```

Everything under `$WS` is local-only and is never committed anywhere. The baseline
never modifies app code — this is black-box. (The attribute-completion phase adds
uncommitted scratch to it, which is why `corpus.sh` checks.)

## Prerequisites

- A **PHP 8.4** binary for `artisan`. PHP 8.5 leaks app-side deprecations into
  stdout and corrupts `openapi:generate --output=-`.
- This library installed in `$WS/apps/<name>/repo` via a composer `path`
  repository pointing at this checkout, then `composer require
  radiergummi/laravel-openapi:@dev`.

## Scripts

| Script | Role |
|--------|------|
| `corpus.sh [--only <name>]` | Runner + aggregator: iterates `corpus.json`, running clone → bootstrap → `run.sh` → `metrics.php` for each app. Writes `$WS/results.json` (per-app metrics) and `$WS/manifest.json` (provenance). |
| `tree-state.php <corpus.json> <ws-dir> [<name>]` | Source-tree guard: lists every cloned app whose generation-relevant paths carry uncommitted changes and exits 3 if any does. `corpus.sh` runs it before measuring and reuses it for the manifest's `sourceTree` record. Read-only; safe to `require`. |
| `snapshot.sh <dest-dir> <library-commit>` | Freezes a finished run (`results.json`, `manifest.json`, each app's specs and run records) into `<dest-dir>`. Refuses while a run is in progress or marked incomplete, and when the manifest's `libraryCommit` is not `<library-commit>`. |
| `specdiff.php <baseline-dir> <candidate-dir> [--json]` | Leaf-level diff of the generated specs in two snapshots, with the per-boot churn masked: every differing JSON pointer, a count and the number of leaves compared. Exits 1 on any difference. `--self-test` runs its positive controls. Safe to `require`. |
| `metrics.php <app-dir> [--prefix=/api] [--published=<spec>]` | Deterministic per-app metrics extractor. Reads `generated-spec.json`, `lint.json`, and `run.json` from `<app-dir>` and prints the metrics JSON. Safe to `require` in tests. |
| `setup.sh <name> <repo-url> <ref>` | Shallow-clone an app at a pinned ref into `$WS/apps/<name>/repo` and stamp a runbook. Does not bootstrap the app (that step is app-specific, manual). |
| `run.sh <name>` | Run `openapi:generate` + `openapi:lint` in the app; capture spec, logs, exit codes; print a scorecard line. A crash is captured as data, not aborted on. |
| `compare.php <generated> <published>` | Path×method coverage of our spec vs an app's published one. Accepts JSON or YAML. Defaults `LIB` to this repo; override the `LIB` env var to point elsewhere. |
| `classify.php <repo-dir> [--prefix=/api]` | Action source-shape classifier: boots the app and labels each in-prefix action's return expression, emitting the `classify.json` that `metrics.php`, `completeness.php` and `typedness.php` join against. Same-class response helpers (`return $this->accepted();`) are read with the library's own reader from the app's container; the hand-matched labels are held to the library by `tests/Tools/SurveyClassifierParityTest.php`. Safe to `require` in tests. See [`methodology.md`](methodology.md). |
| `completeness.php <generated> [--prefix=/api] [--classify=<classify.json>]` | Per-operation completeness scoreboard and a presenter over `metrics.php`: the response-axis score with its basis, the request-body bucket, and the remaining incomplete ops, under an API prefix. Reads a `classify.json` sitting beside the spec when `--classify` is not given, and prints the path it used. The gate for the attribute-completion pass. |
| `typedness.php <app-dir> [--prefix=/api]` / `typedness.php --corpus <ws>` | Segments API operations by action-return shape (typed payload / correctly-empty / dynamic) and reports unaided substantive coverage *conditioned* on that shape — the well-typed coverage bar (#460). The `--corpus` mode rolls up by each app's `typedness` tier. Consumes a per-app `classify.json` (the #413 classifier artifact); without it, emits only the spec-only substantive figure. See [`well-typed-bar.md`](well-typed-bar.md). |
| `synthesize.php <ws-dir>` | Reads `results.json` + `manifest.json` + every `apps/*/lift.json` and emits two report **candidates** into `<ws-dir>` (a public field-report candidate and an internal synthesis candidate). Deterministic; writes only to `<ws-dir>`, never the curated docs. Safe to `require` in tests. |
| `bootstrap/_lib.sh` | Shared bootstrap helpers sourced by every per-app script: `survey_link_library` (composer path repo + require, then asserts the vendor link actually resolves to `$LIB`), `survey_scaffold_env` (`.env`, sqlite, `key:generate`), `survey_publish_config` (publishes the package config), `survey_blocked` (records `blocked-compat` as data without aborting). |
| `bootstrap/<name>.sh` | Per-app clean-clone → runnable. Sources `_lib.sh`, calls the shared scaffold functions, then applies any app-specific deltas (database driver, queue config, extra composer packages, etc.). |
| `runbook-template.md` | Stamped per app by `setup.sh`. |

## Running the corpus

```bash
export WS="$HOME/survey-workspace"     # external scratch, never inside this repo
export LIB="/path/to/laravel-openapi"  # the library checkout under test
export PATH="/opt/homebrew/opt/php@8.4/bin:$PATH"  # a PHP 8.4 binary (8.5 corrupts --output=-)
tools/survey/corpus.sh                 # whole corpus
tools/survey/corpus.sh --only BookStack
```

`corpus.sh` reads `corpus.json`, clones each app at its pinned SHA (via
`setup.sh`), resets any stale composer state the previous run left behind (so the
library always relinks to the current `$LIB`), runs the per-app bootstrap, runs
`run.sh`, and calls `metrics.php`. After iterating, it writes two files to `$WS`:

- **`results.json`** — array of `{name, metrics}` objects, one per app. A full
  run rewrites every entry; `--only <name>` **merges** — it replaces just that
  app's entry and preserves the rest, so it is a safe backfill.
- **`manifest.json`** — provenance record: per-app pinned SHA + actual on-disk
  HEAD SHA + the library commit actually installed into that app's vendor + the
  app's `sourceTree` state (see below), the library commit under test, whether
  the run was allowed onto modified trees (`allowDirty`), and a run timestamp.
  The manifest covers the full corpus regardless of `--only`.

### Modified app trees are refused

The baseline is defined on **unmodified** source, but the annotation scratch a lift
leaves in an app tree stays there until someone resets it. Before measuring
anything, `corpus.sh` therefore checks every app it is about to run (just the one
with `--only`) and **aborts** if any has modified, deleted or untracked files under
`app/`, `src/`, `routes/`, `config/` or the app's `sourcePaths`, naming each app
with its file count:

```
  Vito: 50 modified or untracked file(s) under app, src, routes, config
error: the app trees listed above carry uncommitted source changes (annotation scratch?) — aborting, nothing was measured
```

It never resets the tree itself: the scratch is the product of an expensive lift,
so throwing it away has to be a deliberate act. Pick one:

- `survey-reset <app>` (from the survey skill) to discard the scratch and measure
  the baseline. It restores tracked files; delete untracked ones by hand.
- `SURVEY_ALLOW_DIRTY=1 tools/survey/corpus.sh …` to measure the modified trees on
  purpose. The figures are then **not** baseline figures.

Only those paths are inspected, so `.env`, sqlite files, caches and build output
never trip the guard, and neither do the files the harness writes itself (the
published `config/openapi.php`, plus each app's `bootstrapWrites`). If a bootstrap
script starts editing another tracked source file, declare it in `bootstrapWrites`
rather than reaching for `SURVEY_ALLOW_DIRTY`. The same goes for an app that moves
its config directory: BookStack's is `app/Config`, so the published config lands at
`app/Config/openapi.php` and is declared there.

Whether or not the opt-in was used, each manifest app entry records
`sourceTree: {dirtyFiles, fingerprint}` (`null` when the app is not cloned).
`fingerprint` is a SHA-256 over the dirty paths, their status and their content,
`null` for a clean tree. `dirtyFiles: 0` everywhere is what makes a results file a
baseline; two runs are a valid candidate-vs-baseline pair only when each app's
fingerprint is the same in both. The state is read when the manifest is written.

While a run is in flight `$WS/.run-incomplete` holds a line for it: its scope
(`full`, or the `--only` app) and the library commit it intends to measure. The
line is removed only after both files are written, so **while the marker exists,
the aggregate is not from a finished run** — a run that was killed changes neither
file, and leaves that app's artifacts half-written. The run's last line is
`wrote …/results.json and …/manifest.json`; a background task that ended without
printing it did not finish.

The marker tracks every scope that is outstanding. A successful `--only A` removes
only A's line, so an interrupted `--only B` keeps the marker in place until B (or
the whole corpus) runs to the end. A whole-corpus run clears everything; an
`--only` run never clears an interrupted whole-corpus run. The manifest's `scope`
says whether the last finished run was `full` or a single app.

A run holds an exclusive lock on `$WS` (`$WS/.survey.lock`): a second `corpus.sh`
against the same workspace fails fast rather than racing on the shared aggregate
and flipping each app's vendor link mid-generation. `snapshot.sh` takes the same
lock. A stale lock left by a killed run is reclaimed automatically.

## Comparing two runs

`results.json` counts **fields** — paths, operations, schemas, findings. A change
that adds, edits or removes a keyword *inside* an existing schema moves none of
them, so two runs can have identical metrics and different specs. Comparing a
candidate against a baseline therefore always takes both instruments, and the
spec diff is not optional:

```bash
# with LIB on the baseline commit
tools/survey/corpus.sh
tools/survey/snapshot.sh "$WS/snapshots/baseline" <baseline-sha>

# with LIB on the candidate commit
tools/survey/corpus.sh
tools/survey/snapshot.sh "$WS/snapshots/candidate" <candidate-sha>

php tools/survey/specdiff.php "$WS/snapshots/baseline" "$WS/snapshots/candidate"
```

Always go through `snapshot.sh` instead of copying `$WS` by hand. It is the step
that proves the aggregate belongs to the commit under test: it copies nothing
while a run is in progress, while `.run-incomplete` exists, or when
`manifest.json` names another `libraryCommit`. It holds the workspace lock from
its first check to the end of the copy, so a `corpus.sh` started meanwhile fails
fast instead of rewriting artifacts under it. Without it, a candidate run that
was killed leaves the baseline's files in place, the "candidate" is the baseline,
and the comparison is a perfect, meaningless pass.

`specdiff.php` flattens every `generated-spec.json` and `generated-spec.stack.json`
to JSON-pointer → leaf and lists each pointer whose leaf differs:

```
Koel  generated-spec.json  /components/schemas/AlbumResource/properties/id/minimum
    - 0
    + (absent)
…
masked livewire-hash: 24 in baseline, 24 in candidate
documents compared: 22, not compared: 0
differing leaves: 6 of 134210
```

Reading it:

- **The denominator matters.** `0 of 134210` is a flat result; `0 of 0`, or a
  document listed as `NOT COMPARED` (missing or not JSON on both sides, as for an
  app that is `blocked-compat` in both runs), is no result for that document.
  With nothing comparable at all it exits 2, never 0.
- **Empty containers are leaves** (`{}` / `[]`), so `absent` → `type: []` shows up,
  and scalars keep their JSON type (`1`, `1.0` and `"1"` differ). A list that
  turned into an object with the same members (`["a","b"]` → `{"0":"a","1":"b"}`,
  PHP's numeric-key serialisation hazard) is reported at the container's pointer
  as `[…]` against `{…}`.
- **Two kinds of per-boot churn are masked**, and the report counts how often each
  mask fired: the Livewire endpoint hash (`livewire-<hex>` / `livewire_<hex>`, in
  path keys, string values and the operationId derived from the path) and the
  random suffix of an unnamed route's generated name (`generated_<16 chars>` /
  `generated::<16 chars>`, in `operationId` values only). Anything else in the
  same string is still compared. A token the masks do not recognise is reported as
  a difference, so new churn shows up as noise to investigate, never as silence.
- It refuses two snapshots of the **same run** (same `libraryCommit` and
  `generatedAt`), warns when both measured the same commit, and warns per app when
  the recorded `sourceTree` fingerprints differ, since then a difference may come
  from the app code.
- Arrays are compared by position, so an element inserted at the front of a list
  reports every later element too.

`php tools/survey/specdiff.php --self-test` checks that each mask hides only its
own churn and that each of these shapes is detected. Run it after touching the
masks.

CI exposure is a manually-dispatched `survey` workflow
(`.github/workflows/survey.yml`), milestone-gated. It is never triggered per-PR.

## Naming & permission

The corpus apps are named in this tracked tooling because they are public OSS
projects and these scripts only encode public setup steps (clone, composer install,
env scaffold). Tooling-level naming is fine.

Naming apps — or publishing before/after numbers — in the **field report** (the
published artifact discussed in issue #159) is a separate question, gated by
maintainer permission or anonymization. Keep the distinction: names in `corpus.json`
and bootstrap scripts are uncontroversial; names in a published write-up require
explicit permission or anonymization per that issue.

## The two phases

1. **Baseline (these scripts).** Generate + lint on **unmodified** source; record
   robustness and coverage. Deterministic — the numbers come from here.
   `corpus.sh` enforces "unmodified" (see *Modified app trees are refused*).
2. **Attribute-completion (judgment).** Add the library's authoring attributes to
   the app's code (kept as uncommitted scratch) to close inference gaps, and
   measure the lift. See [`methodology.md`](methodology.md).

## Synthesis (candidates)

After a corpus run (and any lift runs), `synthesize.php "$WS"` merges the
artifacts into two report **candidates** written to `$WS`:

- `field-report.candidate.md` — public: corpus table, robustness rollup,
  response-spectrum classification, provenance. No published-spec/coverage
  numbers; carries the issue #159 publication-gate banner.
- `internal-synthesis.candidate.md` — maintainer-only: coverage vs each app's own
  published spec (self-comparison), the recurring-lint rollup, the deduped Layer B1
  gap inventory, and the per-app annotation-lift breakdown.

Synthesis is deterministic — timestamps come from `manifest.json`, so the same
inputs reproduce byte-identical Markdown. The emitter writes **only** to `$WS`; it
never touches the curated `docs/field-report.md` or `docs/internal/**` and never
commits. Folding a candidate into the published report (app-naming per #159, final
narrative, any third-party-number decision) is a human editorial step.

## Reproducibility

`corpus.json` pins every app to a ref + SHA. Results are point-in-time: they
reflect a specific app commit and a specific library commit. The `manifest.json`
written by `corpus.sh` records both, making any run fully traceable. Re-running
requires re-cloning at the pinned SHA.
