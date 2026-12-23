<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Support\Provenance;

use Illuminate\Container\Attributes\Scoped;
use JsonException;
use OpenApi\Annotations as OA;
use Radiergummi\OpenApi\Contracts\Generator\SpecStage;
use RuntimeException;

use function array_key_exists;
use function array_key_last;
use function is_array;
use function json_decode;
use function json_encode;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * Collects, during one generation run, which pipeline stage wrote each value of the document and
 * which route action each operation was built from.
 *
 * Off unless {@see enable()} is called, so an ordinary generation pays nothing: attribution works
 * by serialising the document after every stage and comparing it with the previous snapshot, which
 * is far too slow to do unasked.
 *
 * Stage attribution answers "which stage last changed the value at this pointer". A stage that
 * reorders a list therefore counts as the writer of every element whose index moved.
 *
 * @internal
 */
#[Scoped]
final class SourceMapRecorder
{
    public private(set) bool $recording = false;

    /**
     * Leaves of the document as of the last recorded stage, keyed by JSON Pointer.
     *
     * @var array<string, mixed>
     */
    private array $leaves = [];

    /**
     * Every stage that set or changed a pointer, oldest first.
     *
     * @var array<string, non-empty-list<class-string<SpecStage>>>
     */
    private array $writers = [];

    /**
     * The stage that removed a pointer which an earlier stage had written.
     *
     * @var array<string, class-string<SpecStage>>
     */
    private array $removals = [];

    /** @var array<string, OperationOrigin> */
    private array $operations = [];

    /** @var array<array-key, mixed> */
    private array $document = [];

    public function enable(): void
    {
        $this->recording = true;
    }

    /**
     * Attributes everything that differs from the previous snapshot to `$stage`.
     *
     * @param class-string<SpecStage> $stage
     *
     * @throws RuntimeException if the document cannot be serialised after the stage
     */
    public function recordStage(string $stage, OA\OpenApi $document): void
    {
        if (!$this->recording) {
            return;
        }

        try {
            $decoded = json_decode(
                json_encode($document, JSON_THROW_ON_ERROR),
                associative: true,
                flags: JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $exception) {
            // Skipping the stage would silently attribute its writes to the next one.
            throw new RuntimeException(
                sprintf('Could not serialise the document after %s: %s', $stage, $exception->getMessage()),
                previous: $exception,
            );
        }

        $this->document = is_array($decoded) ? $decoded : [];

        $leaves = [];
        self::flatten($this->document, [], $leaves);

        foreach ($leaves as $pointer => $value) {
            if (array_key_exists($pointer, $this->leaves) && $this->leaves[$pointer] === $value) {
                continue;
            }

            unset($this->removals[$pointer]);

            $writers = $this->writers[$pointer] ?? [];

            if ($writers === [] || $writers[array_key_last($writers)] !== $stage) {
                $writers[] = $stage;
            }

            $this->writers[$pointer] = $writers;
        }

        foreach ($this->leaves as $pointer => $value) {
            if (!array_key_exists($pointer, $leaves)) {
                $this->removals[$pointer] = $stage;
            }
        }

        $this->leaves = $leaves;
    }

    /**
     * Remembers the action behind the operation at `$pointer` (`/paths/~1users/get`).
     */
    public function recordOperation(string $pointer, OperationOrigin $origin): void
    {
        if ($this->recording) {
            $this->operations[$pointer] = $origin;
        }
    }

    /**
     * Freezes what was recorded, joined with the component registry's own provenance.
     *
     * @param array<string, SchemaProvenance> $componentProvenance Keyed by component name.
     * @param array<string, class-string>     $componentClasses    Component name to source class.
     */
    public function build(array $componentProvenance, array $componentClasses): SourceMap
    {
        return new SourceMap(
            document: $this->document,
            leaves: $this->leaves,
            writers: $this->writers,
            removals: $this->removals,
            operations: $this->operations,
            componentProvenance: $componentProvenance,
            componentClasses: $componentClasses,
        );
    }

    /**
     * Collects every scalar and every empty container, keyed by pointer.
     *
     * An empty container is a leaf of its own: `required: []` appearing or vanishing is a change
     * no scalar underneath would show.
     *
     * @param array<array-key, mixed> $node
     * @param list<int|string>        $tokens
     * @param array<string, mixed>    $leaves
     */
    private static function flatten(array $node, array $tokens, array &$leaves): void
    {
        if ($node === []) {
            $leaves[JsonPointer::fromTokens($tokens)] = [];

            return;
        }

        foreach ($node as $key => $value) {
            if (is_array($value)) {
                self::flatten($value, [...$tokens, $key], $leaves);

                continue;
            }

            $leaves[JsonPointer::fromTokens([...$tokens, $key])] = $value;
        }
    }
}
