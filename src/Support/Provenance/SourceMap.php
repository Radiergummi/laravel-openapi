<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Support\Provenance;

use Radiergummi\OpenApi\Contracts\Generator\SpecStage;
use Radiergummi\OpenApi\Support\Generator\Stages\PathsStage;

use function array_filter;
use function array_find;
use function array_key_exists;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_slice;
use function array_sum;
use function array_values;
use function arsort;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function str_starts_with;
use function strval;
use function trim;

/**
 * Maps the JSON Pointers of one generated document back to what produced them.
 *
 * Three layers are joined, from coarse to fine. Every value has the pipeline stage that last wrote
 * it. A value inside an operation also has the route action the operation was built from, and for
 * the derived operation fields the source that won and the candidates it beat. A value inside a
 * component schema has the builder that produced the schema and the class it was built from.
 *
 * @internal
 */
final readonly class SourceMap
{
    /** Named as the changer of a field that one of the operation's own transformers rewrote. */
    public const string OPERATION_TRANSFORMER = 'an operation transformer';

    /** Operation members whose value one {@see FieldProvenance} record explains. */
    private const array DERIVED_OPERATION_FIELDS = [
        'deprecated',
        'description',
        'externalDocs',
        'operationId',
        'security',
        'summary',
        'tags',
    ];

    /**
     * @param array<array-key, mixed>                                $document
     * @param array<string, mixed>                                   $leaves
     * @param array<string, non-empty-list<class-string<SpecStage>>> $writers
     * @param array<string, class-string<SpecStage>>                 $removals
     * @param array<string, OperationOrigin>                         $operations
     * @param array<string, SchemaProvenance>                        $componentProvenance
     * @param array<string, class-string>                            $componentClasses
     */
    public function __construct(
        private array $document,
        private array $leaves,
        private array $writers,
        private array $removals,
        private array $operations,
        private array $componentProvenance,
        private array $componentClasses,
    ) {}

    /**
     * Explains one pointer. Accepts the fragment form (`#/paths/...`) and unescaped path keys.
     */
    public function explain(string $pointer): SourceMapEntry
    {
        $asked = JsonPointer::tokens($pointer);
        $tokens = JsonPointer::resolve($this->document, $asked);

        if ($tokens === null) {
            return $this->explainAbsent($asked);
        }

        $canonical = JsonPointer::fromTokens($tokens);
        $node = $this->nodeAt($tokens);
        $scalar = !is_array($node);
        $stages = $this->lastWritersUnder($canonical);
        $writers = $this->writers[$canonical] ?? [];

        $field = $this->fieldFor($tokens);

        return new SourceMapEntry(
            pointer: $canonical,
            exists: true,
            value: $scalar ? $node : null,
            leafCount: array_sum($stages),
            stages: $stages,
            earlierStages: $scalar ? array_slice($writers, 0, -1) : [],
            reference: $this->referenceOnPath($tokens),
            operation: $this->operationFor($tokens),
            field: $field,
            fieldChangedBy: $field === null ? null : $this->changerOf($tokens),
            componentKey: $this->componentKeyFor($tokens),
            componentClass: $this->componentClasses[$this->componentKeyFor($tokens) ?? ''] ?? null,
            component: $this->componentProvenance[$this->componentKeyFor($tokens) ?? ''] ?? null,
        );
    }

    // region Whole-document reads

    /**
     * The stage that last wrote each value of the document, keyed by pointer in document order.
     *
     * @return array<string, class-string<SpecStage>>
     */
    public function lastWriters(): array
    {
        $lastWriters = [];

        foreach ($this->leaves as $pointer => $_) {
            $writers = $this->writers[$pointer] ?? [];

            if ($writers !== []) {
                $lastWriters[$pointer] = $writers[array_key_last($writers)];
            }
        }

        return $lastWriters;
    }

    /**
     * Pointers of the operations the document has and an action was recorded for.
     *
     * @return list<string>
     */
    public function operationPointers(): array
    {
        return array_values(array_filter(
            array_keys($this->operations),
            fn(string $pointer): bool => $this->has(JsonPointer::tokens($pointer)),
        ));
    }

    /**
     * One entry per derived-field record of an operation, each at the pointer the record explains.
     *
     * A field that was built and then removed keeps its entry, which names what removed it.
     *
     * @return list<SourceMapEntry>
     */
    public function fieldEntries(string $operationPointer): array
    {
        $operation = JsonPointer::tokens($operationPointer);
        $entries = [];

        foreach ($this->operations[$operationPointer]->fields ?? [] as $field) {
            // The status record explains the response entry of the status it names.
            $tokens = $field->field === 'status'
                ? [...$operation, 'responses', $field->value]
                : [...$operation, $field->field];

            // Never through the shorthand reading: the tokens are exact, and a field that is gone
            // must not resolve to some other node.
            $entry = $this->has($tokens)
                ? $this->explain(JsonPointer::fromTokens($tokens))
                : $this->explainAbsent($tokens);

            if ($entry->field === $field) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Names of the document's component schemas, in document order.
     *
     * @return list<string>
     */
    public function componentKeys(): array
    {
        $schemas = $this->nodeAt(['components', 'schemas']);

        return is_array($schemas) ? array_map(strval(...), array_keys($schemas)) : [];
    }

    /**
     * Whether the document has a node at exactly these tokens.
     *
     * @param list<string> $tokens
     */
    private function has(array $tokens): bool
    {
        return JsonPointer::resolve($this->document, $tokens) === $tokens;
    }

    // endregion

    /**
     * What rewrote a derived field after its record was taken, if anything did.
     *
     * The records are taken when the operation is built. A later stage (a config override, a
     * document transformer) or one of the operation's own transformers can replace the value
     * afterwards, leaving the record to describe one the document no longer has.
     *
     * @param list<string> $tokens
     */
    private function changerOf(array $tokens): ?string
    {
        // Judged on the whole field, not on the node asked about: a list an override shortened
        // keeps its surviving elements untouched, and an element asked about on its own says
        // nothing of a sibling that was replaced.
        $member = $tokens[3] ?? null;
        $fieldRoot = JsonPointer::fromTokens(array_slice($tokens, 0, $member === 'responses' ? 5 : 4));

        $laterStage = array_find(
            array_keys($this->lastWritersUnder($fieldRoot)),
            static fn(string $stage): bool => $stage !== PathsStage::class,
        );

        if ($laterStage !== null) {
            return $laterStage;
        }

        foreach ($this->removals as $removed => $stage) {
            if ($removed === $fieldRoot || str_starts_with($removed, $fieldRoot . '/')) {
                return $stage;
            }
        }

        $transformed = $this->operationFor($tokens)->transformedMembers ?? [];

        return in_array($member, $transformed, strict: true) ? self::OPERATION_TRANSFORMER : null;
    }

    /**
     * Explains a pointer the document does not have: what removed it, if anything did, and the
     * closest ancestor that does exist.
     *
     * @param list<string> $asked
     */
    private function explainAbsent(array $asked): SourceMapEntry
    {
        $ancestor = [];

        for ($length = count($asked) - 1; $length >= 1; $length--) {
            $resolved = JsonPointer::resolve($this->document, array_slice($asked, 0, $length));

            if ($resolved !== null) {
                $ancestor = $resolved;
                $remainder = array_slice($asked, $length);

                break;
            }
        }

        $tokens = [...$ancestor, ...($remainder ?? $asked)];

        // With the whole path item gone there is no key left to resolve a plain-slash path against,
        // so the canonical tokens are recovered from what was recorded about it instead.
        if ($this->operationFor($tokens) === null) {
            $tokens = $this->recoverTokens($asked) ?? $tokens;
        }

        $canonical = JsonPointer::fromTokens($tokens);

        // A derived field that is gone still has its record: something removed what was built.
        $field = $this->fieldFor($tokens);

        return new SourceMapEntry(
            pointer: $canonical,
            exists: false,
            removedBy: $this->removerOf($tokens),
            nearestPointer: JsonPointer::fromTokens($ancestor),
            reference: $this->referenceOnPath($ancestor),
            operation: $this->operationFor($tokens),
            field: $field,
            fieldChangedBy: $field === null ? null : $this->changerOf($tokens),
            componentKey: $this->componentKeyFor($tokens),
            componentClass: $this->componentClasses[$this->componentKeyFor($tokens) ?? ''] ?? null,
            component: $this->componentProvenance[$this->componentKeyFor($tokens) ?? ''] ?? null,
        );
    }

    /**
     * @param list<string> $tokens
     */
    private function nodeAt(array $tokens): mixed
    {
        $node = $this->document;

        foreach ($tokens as $token) {
            if (!is_array($node) || !array_key_exists($token, $node)) {
                return null;
            }

            $node = $node[$token];
        }

        return $node;
    }

    /**
     * Counts the values at or below a pointer by the stage that last wrote each, most first.
     *
     * @return array<class-string<SpecStage>, int>
     */
    private function lastWritersUnder(string $pointer): array
    {
        $counts = [];

        foreach ($this->leaves as $leaf => $_) {
            if ($leaf !== $pointer && !str_starts_with($leaf, $pointer . '/')) {
                continue;
            }

            $writers = $this->writers[$leaf] ?? [];

            if ($writers === []) {
                continue;
            }

            $last = $writers[array_key_last($writers)];
            $counts[$last] = ($counts[$last] ?? 0) + 1;
        }

        arsort($counts);

        return $counts;
    }

    /**
     * The stage that removed the pointer, or something at or below it.
     *
     * Compared in a form that ignores how slashes were typed: a removed path item is no longer in
     * the document to resolve an unescaped path key against, so the tokens asked for cannot be
     * turned into the canonical pointer the removal was recorded under.
     *
     * @param list<string> $tokens
     *
     * @return ?class-string<SpecStage>
     */
    private function removerOf(array $tokens): ?string
    {
        $asked = self::looseForm($tokens);

        foreach ($this->removals as $removed => $stage) {
            $candidate = self::looseForm(JsonPointer::tokens($removed));

            if ($candidate === $asked || str_starts_with($candidate, $asked . '/')) {
                return $stage;
            }
        }

        return null;
    }

    /**
     * Rebuilds the canonical tokens of a pointer the document no longer resolves, from the
     * operations and removals recorded while it still did.
     *
     * @param list<string> $asked
     *
     * @return ?list<string>
     */
    private function recoverTokens(array $asked): ?array
    {
        $askedForm = self::looseForm($asked);

        foreach (array_keys($this->operations) as $pointer) {
            $operation = JsonPointer::tokens($pointer);

            // The pointer asked for is the operation or lies inside it.
            for ($length = count($operation); $length <= count($asked); $length++) {
                if (self::looseForm(array_slice($asked, 0, $length)) === self::looseForm($operation)) {
                    return [...$operation, ...array_slice($asked, $length)];
                }
            }
        }

        foreach (array_keys($this->removals) as $pointer) {
            $removed = JsonPointer::tokens($pointer);

            // The pointer asked for is the removed value or one of its ancestors.
            for ($length = 1; $length <= count($removed); $length++) {
                $prefix = array_slice($removed, 0, $length);

                if (self::looseForm($prefix) === $askedForm) {
                    return $prefix;
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $tokens
     */
    private static function looseForm(array $tokens): string
    {
        return implode('/', array_map(
            static fn(string $token): string => trim($token, '/'),
            $tokens,
        ));
    }

    /**
     * The `$ref` target of the deepest node on the path that is a reference.
     *
     * A pointer into a referenced schema finds nothing below the reference, and a pointer at one
     * explains only the reference itself: either way the reader wants the target next.
     *
     * @param list<string> $tokens
     */
    private function referenceOnPath(array $tokens): ?string
    {
        $reference = null;
        $node = $this->document;

        foreach ($tokens as $token) {
            if (!is_array($node) || !array_key_exists($token, $node)) {
                break;
            }

            $node = $node[$token];

            if (is_array($node) && is_string($node['$ref'] ?? null)) {
                $reference = $node['$ref'];
            }
        }

        return $reference;
    }

    /**
     * @param list<string> $tokens
     */
    private function operationFor(array $tokens): ?OperationOrigin
    {
        if (count($tokens) < 3 || !in_array($tokens[0], ['paths', 'webhooks'], strict: true)) {
            return null;
        }

        return $this->operations[JsonPointer::fromTokens(array_slice($tokens, 0, 3))] ?? null;
    }

    /**
     * The derived-field record covering the pointer, when it falls inside one.
     *
     * @param list<string> $tokens
     */
    private function fieldFor(array $tokens): ?FieldProvenance
    {
        $operation = $this->operationFor($tokens);
        $member = $tokens[3] ?? null;

        if ($operation === null || $member === null) {
            return null;
        }

        if (in_array($member, self::DERIVED_OPERATION_FIELDS, strict: true)) {
            return $operation->field($member);
        }

        // The status record describes the primary response only, so it explains a response entry
        // just when that entry is the status it names.
        $status = $operation->field('status');

        if ($member === 'responses' && isset($tokens[4]) && $status !== null) {
            return str_starts_with($status->value, $tokens[4]) ? $status : null;
        }

        return null;
    }

    /**
     * @param list<string> $tokens
     */
    private function componentKeyFor(array $tokens): ?string
    {
        if (count($tokens) < 3 || $tokens[0] !== 'components' || $tokens[1] !== 'schemas') {
            return null;
        }

        return $tokens[2];
    }
}
