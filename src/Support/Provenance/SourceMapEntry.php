<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Support\Provenance;

use Radiergummi\OpenApi\Contracts\Generator\SpecStage;

/**
 * Everything the source map knows about one JSON Pointer of a generated document.
 *
 * @internal
 */
final readonly class SourceMapEntry
{
    /**
     * @param string                              $pointer        Canonical pointer of the node, or
     *                                                            of what was asked for when absent.
     * @param bool                                $exists         Whether the document has the node.
     * @param mixed                               $value          The value, for a scalar node.
     * @param int                                 $leafCount      Values at or below the node.
     * @param array<class-string<SpecStage>, int> $stages         Stage that last wrote each of those
     *                                                            values, with how many it wrote.
     * @param list<class-string<SpecStage>>       $earlierStages  Stages a scalar node passed through
     *                                                            before its last writer, oldest first.
     * @param ?class-string<SpecStage>            $removedBy      Stage that removed an absent node
     *                                                            an earlier stage had written.
     * @param ?string                             $nearestPointer Closest existing ancestor of an
     *                                                            absent node.
     * @param ?string                             $reference      `$ref` target of the closest
     *                                                            ancestor that is a reference.
     * @param ?OperationOrigin                    $operation      Route action behind the enclosing
     *                                                            operation.
     * @param ?FieldProvenance                    $field          Source of the derived operation
     *                                                            field the pointer falls in.
     * @param ?string                             $fieldChangedBy What rewrote the field after that
     *                                                            record was taken: a later stage's
     *                                                            class, or the operation-transformer
     *                                                            label. The record then describes a
     *                                                            value the document no longer has.
     * @param ?string                             $componentKey   Enclosing component schema's name.
     * @param ?class-string                       $componentClass Class that schema was built from.
     * @param ?SchemaProvenance                   $component      Producer of that schema.
     */
    public function __construct(
        public string $pointer,
        public bool $exists,
        public mixed $value = null,
        public int $leafCount = 0,
        public array $stages = [],
        public array $earlierStages = [],
        public ?string $removedBy = null,
        public ?string $nearestPointer = null,
        public ?string $reference = null,
        public ?OperationOrigin $operation = null,
        public ?FieldProvenance $field = null,
        public ?string $fieldChangedBy = null,
        public ?string $componentKey = null,
        public ?string $componentClass = null,
        public ?SchemaProvenance $component = null,
    ) {}

    /**
     * The enclosing operation's action as plain data, shared by every JSON output of the map.
     *
     * @return ?array{action: ?string, file: ?string, line: ?int, route: ?string}
     */
    public function operationRecord(): ?array
    {
        return $this->operation === null ? null : [
            'action' => $this->operation->action,
            'file' => $this->operation->file,
            'line' => $this->operation->line,
            'route' => $this->operation->routeName,
        ];
    }

    /**
     * The derived-field record as plain data.
     *
     * @return ?array{
     *     field: string,
     *     value: string,
     *     source: string,
     *     reason: string,
     *     supersededBy: list<string>,
     *     changedBy: ?string,
     * }
     */
    public function fieldRecord(): ?array
    {
        return $this->field === null ? null : [
            'field' => $this->field->field,
            'value' => $this->field->value,
            'source' => $this->field->source,
            'reason' => $this->field->reason,
            'supersededBy' => $this->field->supersededBy,
            'changedBy' => $this->fieldChangedBy,
        ];
    }

    /**
     * The enclosing component schema's record as plain data.
     *
     * @return ?array{
     *     key: string,
     *     class: ?class-string,
     *     producer: ?class-string,
     *     degraded: ?bool,
     *     reason: ?string,
     *     supersededBy: list<class-string>,
     * }
     */
    public function componentRecord(): ?array
    {
        return $this->componentKey === null ? null : [
            'key' => $this->componentKey,
            'class' => $this->componentClass,
            'producer' => $this->component?->producer,
            'degraded' => $this->component?->degraded,
            'reason' => $this->component?->reason,
            'supersededBy' => $this->component->supersededBy ?? [],
        ];
    }
}
