# Field report: laravel-openapi against real-world APIs

Feature lists are easy to write. The harder question, and the one worth answering before you
adopt a generator, is *what happens when you point it at a large, messy, real codebase you
didn't write?*

So we did. We ran `openapi:generate` and `openapi:lint` against eleven popular open-source
Laravel applications, black-box: **no app code was modified, and no app-specific plugins were
written.** Whatever the generator could derive on first contact is what you see here,
including what it couldn't.

The applications are described by category rather than by name. The numbers say something about
how each codebase is written, and that is not ours to publish on someone else's behalf.

## The corpus

Eleven applications, together more than 3,400 routes, of which about 1,600 are API operations:

| Application | Laravel | Routes | API operations | Response style |
|---|---|---:|---:|---|
| Server-management panel A | 12 | 458 | 146 | API Resources |
| Photo manager | 12 | 271 | 205 | Spatie Data |
| Plugin-based ERP | 13 | 150 | 90 | API Resources |
| Multi-tenant CRM | 12 | 541 | 31 | Invokable controllers, model returns |
| Music streamer | 13 | 239 | 170 | Mixed: Resources and hand-built JSON |
| E-commerce platform | 12 | 493 | 41 | Mixed |
| Speed-test dashboard | 13 | 43 | 8 | Mixed |
| Documentation wiki | 12 | 336 | 86 | Hand-built JSON |
| Server-management panel B | 12 | n/a | 154 | Hand-built JSON |
| Invoicing platform | 12 | 653 | 522 | Fractal transformers |
| Game-server panel | 13 | 257 | 158 | Fractal transformers |

Measured on 22 December 2026 against the default plugin set, with each application pinned to a
fixed commit.

## Robustness: it doesn't fall over

**All eleven installed, booted, and generated to completion.** `openapi:generate` exited
cleanly on every one, including the invoicing platform's 522 API operations and the ERP's
plugin-registered routes, and `openapi:lint` ran to the end on every generated document.

If your application is modern Laravel, the realistic expectation is: it installs, it runs, and
it produces a document.

## Responses: as good as your return types

Response fidelity tracks one thing above all: **whether the controller action returns something
with a statically readable shape.** We classified every API action by what it returns, then asked
how often the generator produced a response schema for it with no attributes at all.

| When the action returns… | Actions | Got a schema unaided |
|---|---:|---:|
| A typed API Resource or Data object, in a well-typed app | 216 | **98.6%** |
| A typed API Resource or Data object, anywhere in the corpus | 270 | **94.8%** |

Per application, the picture splits cleanly along how the app is written:

| Application | Typed returns covered | Operations with a response schema | Operations fully accounted for¹ |
|---|---:|---:|---:|
| Server-management panel A | 100% (93 of 93) | 74.7% | 94.5% |
| Photo manager | 95.8% (68 of 71) | 66.3% | 95.6% |
| Plugin-based ERP | 100% (52 of 52) | 86.7% | 86.7% |
| Multi-tenant CRM | n/a² | 71.0% | 87.1% |
| Music streamer | 100% (34 of 34) | 32.9% | 51.8% |
| E-commerce platform | 45% (9 of 20) | 24.4% | 24.4% |
| Invoicing platform | none typed | 13.4% | 17.4% |
| Server-management panel B | none typed | 10.4% | 11.0% |
| Game-server panel | none typed | 6.3% | 36.1% |
| Speed-test dashboard | none typed | 12.5% | 12.5% |
| Documentation wiki | none typed | 4.7% | 5.8% |

¹ A response schema where there is a body, and correctly none where the action returns no
content. An action that returns `204` has nothing to document, so counting it as a miss would
understate the result.

² Its invokable controllers return models directly. The schemas come from model metadata
(`@property` tags, `$casts`, migrations), not from a resource class.

Three things stand out.

1. **Typed returns are covered almost completely.** In the four well-typed applications, three
   typed actions out of 216 came back without a schema.
2. **The remainder in a well-typed app is mostly correct emptiness.** The photo manager shows a
   schema on 66% of its operations and is 96% accounted for, because some sixty of its endpoints
   return no content.
3. **Hand-built responses give the generator little to read.** An action that assembles an array
   at runtime and passes it to `response()->json()` has no shape in its source. The generator
   documents the operation, its parameters, and its status codes, and leaves the body to an
   [authoring attribute](attributes.md).

### Transformer-based apps need their plugin

Two applications build responses with Fractal transformers. The Fractal plugin ships with the
package but is off by default, and these figures are for the default install. With the plugin
enabled, the invoicing platform goes from 70 to **384** documented responses out of 522 (13% to
74%).

## Request bodies: strong where the code declares them

Where an application validates through `FormRequest` classes or typed `Data` objects, request
bodies come out consistently:

- The **photo manager** documents 92 request bodies; two write operations are left without one.
- The **invoicing platform** documents 255, the largest with 22 typed properties and their
  validation constraints.
- The **ERP** documents 37 from its FormRequests.

Where validation lives somewhere the generator does not look, it recovers less.
Server-management panel A validates outside its controllers and FormRequests, and 58 of its
write operations have no documented request body, despite its complete response coverage. Inline
`$request->validate([...])` in the controller body *is* read; validation delegated to another
class is not.

## A note on accuracy

One pattern cuts against intuition. In more than one application, the generated document matched
the **live route table** more closely than a hand-maintained spec that had drifted away from the
code: routes renamed, or annotations describing endpoints that no longer existed. A spec derived
from the code can't drift from it.

## How to read this

- **Black-box.** No application's code was changed and no app-specific plugins were written.
  These are first-contact results, not best-case ones.
- **Point-in-time.** Each result reflects one commit of each application and of this package.
  Both move; your numbers will differ.
- **Response coverage and request coverage are separate.** An application can score well on one
  and poorly on the other, as the server-management panel shows.
- **Scored mechanically.** Every figure comes from a scripted run over pinned commits, not
  from hand-counting.

## What this means for your app

If your controllers return typed resources or data objects and you validate through
`FormRequest` or `Data`, expect the first run to carry most of the document. If they don't,
expect the linter to show you where the gaps are, and add a return type or an
[authoring attribute](attributes.md) to close each one. Either way, you start from a document
that already tracks your real routes.
