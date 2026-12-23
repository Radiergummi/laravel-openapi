<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Lint;

use Illuminate\Support\Str;
use Radiergummi\OpenApi\Support\Provenance\JsonPointer;
use Radiergummi\OpenApi\Support\Provenance\OperationOrigin;
use Radiergummi\OpenApi\Support\Provenance\SourceMap;
use Radiergummi\OpenApi\Support\Provenance\SourceMapEntry;

/**
 * Matches a finding to the {@see SourceMap} entry of the value it reports on.
 *
 * The finding's own pointer comes first, then the operation its route names. A lookup that does
 * not land on exactly the pointer asked for is a miss: citing less is fine, citing another
 * node's origin is not.
 *
 * @internal
 */
final readonly class FindingOriginResolver
{
    /**
     * The operation member each rule reports on, for the rules that carry no pointer.
     *
     * Exact rule IDs only. A rule that is not listed cites its action and nothing finer, so a
     * new or renamed rule can lose precision here but never gain a wrong origin.
     *
     * @var array<string, string>
     */
    public const array OPERATION_MEMBERS = [
        'summary.missing' => 'summary',
        'operation.summary-equals-description' => 'summary',
        'operation.description-missing' => 'description',
        'operation.id-missing' => 'operationId',
        'operation.id-invalid-chars' => 'operationId',
        'operation.id-naming-inconsistent' => 'operationId',
        'operation.id-duplicate' => 'operationId',
        'operation.tag-missing' => 'tags',
        'operation.security-missing' => 'security',
        'security.invalid-scope' => 'security',
        'security.scheme-undefined' => 'security',
        'deprecated.no-replacement' => 'deprecated',
        'deprecated.no-sunset-date' => 'deprecated',
    ];

    public function resolve(Finding $finding, SourceMap $map): ?FindingOrigin
    {
        $location = $finding->location;

        if ($location->jsonPointer !== null) {
            $entry = self::exact($map, JsonPointer::tokens($location->jsonPointer));
            $origin = $entry === null ? null : FindingOrigin::fromEntry($entry);

            if ($origin !== null) {
                return $origin;
            }
        }

        if ($location->routeMethod === null || $location->routeUri === null) {
            return null;
        }

        // The key the paths stage files the operation under, whichever form the URI was given in.
        $operation = ['paths', Str::start($location->routeUri, '/'), $location->routeMethod->value];
        $entry = self::exact($map, $operation);

        if ($entry?->operation === null || self::declaredElsewhere($location, $entry->operation)) {
            return null;
        }

        $member = $location->jsonPointer === null
            ? self::OPERATION_MEMBERS[$finding->ruleId] ?? null
            : null;

        $memberEntry = $member === null ? null : self::exact($map, [...$operation, $member]);

        // A member the document does not have has no value to trace: the action is all there is.
        return $memberEntry?->exists === true
            ? FindingOrigin::fromEntry($memberEntry)
            : FindingOrigin::fromEntry($entry, operationOnly: true);
    }

    /**
     * Resolves a finding that names no spec, against the maps of every spec the run built.
     *
     * Such a finding comes from a rule that reads the routes before any spec is built. It is about
     * an action, which no spec, one, or several may hold, so there is no map that is its own. An
     * origin is cited only when the route and the action prove the match: the finding must name a
     * file and a line, which {@see self::resolve()} then requires to be those of the action the
     * operation was built from, and the operation must have been built from the finding's own
     * route. Every map that passes cites the same thing, so the first one is taken. A pointer says
     * nothing without the document it points into, so a finding carrying one is not placed.
     *
     * @param iterable<SourceMap> $maps
     */
    public function resolveWithoutSpec(Finding $finding, iterable $maps): ?FindingOrigin
    {
        $location = $finding->location;

        if ($location->jsonPointer !== null || $location->file === null || $location->line === null) {
            return null;
        }

        foreach ($maps as $map) {
            $origin = $this->resolve($finding, $map);

            // These locations are built from the route itself, so a missing name is an unnamed
            // route and not a name left out: it only matches an operation built from one.
            if ($origin !== null && $origin->routeName() === $location->routeName) {
                return $origin;
            }
        }

        return null;
    }

    /**
     * Whether the finding names a route or a source location other than the one the operation was
     * built from.
     *
     * Routes that differ only in what the document does not key on (their domain) share one
     * operation, built from one of them. A finding raised for the other is not about that route,
     * even where both run the same action, and the origin would name a route that is not its own.
     */
    private static function declaredElsewhere(FindingLocation $location, OperationOrigin $operation): bool
    {
        if ($location->routeName !== null && $location->routeName !== $operation->routeName) {
            return true;
        }

        if ($location->file === null || $location->line === null) {
            return false;
        }

        return $location->file !== $operation->file || $location->line !== $operation->line;
    }

    /**
     * Looks the tokens up, accepting the entry only when it is for that very pointer.
     *
     * The map also reads its input as shorthand (`/paths/users/get` for `/paths/~1users/get`),
     * which is made for a pointer typed by hand and can land on a different node.
     *
     * @param list<string> $tokens
     */
    private static function exact(SourceMap $map, array $tokens): ?SourceMapEntry
    {
        $pointer = JsonPointer::fromTokens($tokens);
        $entry = $map->explain($pointer);

        return $entry->pointer === $pointer ? $entry : null;
    }
}
