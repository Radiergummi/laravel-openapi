<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Lint;

use Illuminate\Contracts\Support\Arrayable;
use Override;
use Radiergummi\OpenApi\Contracts\Generator\SpecStage;
use Radiergummi\OpenApi\Support\Provenance\SourceMap;
use Radiergummi\OpenApi\Support\Provenance\SourceMapEntry;

use function array_keys;
use function array_map;
use function class_basename;
use function class_exists;
use function implode;
use function sprintf;

/**
 * Where the value a finding reports on came from, as far as the {@see SourceMap} recorded it.
 *
 * Holds only what was recorded: a part that is unknown is absent, never filled in.
 *
 * @internal The class is internal; the array shape of {@see self::toArray()} is what
 *           `openapi:lint --explain --format=json` prints and is the stable part.
 *
 * @implements Arrayable<string, mixed>
 */
final readonly class FindingOrigin implements Arrayable
{
    /**
     * @param SourceMapEntry                $entry     The entry of the pointer the finding was
     *                                                 matched to.
     * @param bool                          $field     Whether the entry's derived-field record is
     *                                                 part of the origin.
     * @param bool                          $component Whether the entry's component record is.
     * @param list<class-string<SpecStage>> $stages    Stages that last wrote the value, when the
     *                                                 match is fine enough for that to say anything.
     */
    private function __construct(
        private SourceMapEntry $entry,
        private bool $field,
        private bool $component,
        private array $stages,
    ) {}

    /**
     * Builds the origin from an entry, or returns null when the entry holds nothing to cite.
     *
     * @param bool $operationOnly Cite the enclosing operation and nothing finer.
     */
    public static function fromEntry(SourceMapEntry $entry, bool $operationOnly = false): ?self
    {
        // A record taken for a value the document does not have describes something else.
        $fine = $entry->exists && !$operationOnly;

        $origin = new self(
            entry: $entry,
            field: $fine && $entry->field !== null,
            // A component key alone is read off the pointer; only a record says where it came from.
            component: !$operationOnly
                && ($entry->component !== null || $entry->componentClass !== null),
            stages: $fine ? array_keys($entry->stages) : [],
        );

        return $entry->operation === null && !$origin->component && $origin->stages === []
            ? null
            : $origin;
    }

    /**
     * Name of the route the cited operation was built from, null when unnamed or not cited.
     */
    public function routeName(): ?string
    {
        return $this->entry->operation?->routeName;
    }

    /**
     * One plain-text line per known part, coarse to fine.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        $lines = [];
        $operation = $this->entry->operation;

        if ($operation !== null) {
            $line = $operation->action ?? 'closure';

            if ($operation->file !== null) {
                $line .= ", {$operation->file}:{$operation->line}";
            }

            $lines[] = $line;
        }

        $field = $this->field ? $this->entry->field : null;

        if ($field !== null) {
            $line = "{$field->field} from {$field->source} ({$field->reason})";
            $changedBy = $this->entry->fieldChangedBy;

            if ($changedBy !== null) {
                $line .= sprintf(
                    ', as built, before %s changed it',
                    class_exists($changedBy) ? class_basename($changedBy) : $changedBy,
                );
            }

            $lines[] = $line;
        }

        if ($this->component) {
            $lines[] = $this->componentLine();
        }

        if ($this->stages !== []) {
            $lines[] = 'written by ' . implode(', ', array_map(class_basename(...), $this->stages));
        }

        return $lines;
    }

    private function componentLine(): string
    {
        $line = "schema {$this->entry->componentKey}";

        if ($this->entry->componentClass !== null) {
            $line .= " built from {$this->entry->componentClass}";
        }

        $provenance = $this->entry->component;

        if ($provenance === null) {
            return $line;
        }

        $line .= ' by ' . class_basename($provenance->producer);

        if ($provenance->degraded) {
            $line .= ' (degraded' . ($provenance->reason !== null ? ": {$provenance->reason}" : '') . ')';
        }

        return $line;
    }

    #[Override]
    public function toArray(): array
    {
        return [
            'pointer' => $this->entry->pointer,
            'stages' => $this->stages,
            'operation' => $this->entry->operationRecord(),
            'field' => $this->field ? $this->entry->fieldRecord() : null,
            'component' => $this->component ? $this->entry->componentRecord() : null,
        ];
    }
}
