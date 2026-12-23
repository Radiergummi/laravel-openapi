<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Support\Provenance;

use Radiergummi\OpenApi\Routing\ActionDescriptor;

use function array_find;

/**
 * Where one emitted operation came from: the route action behind it and the source and reason
 * recorded for each of its derived fields.
 *
 * @internal
 */
final readonly class OperationOrigin
{
    /**
     * @param ?string               $action             `Controller::method`, or null for a closure.
     * @param ?string               $file               File declaring the action.
     * @param ?int                  $line               Line the action starts on.
     * @param ?string               $routeName          Route name, when the route has one.
     * @param list<FieldProvenance> $fields             One record per derived operation field.
     * @param list<string>          $transformedMembers Operation members (`summary`, `responses`)
     *                                                  an operation transformer changed after the
     *                                                  field records were taken.
     */
    public function __construct(
        public ?string $action,
        public ?string $file,
        public ?int $line,
        public ?string $routeName,
        public array $fields,
        public array $transformedMembers = [],
    ) {}

    /**
     * @param list<string> $members
     */
    public function withTransformedMembers(array $members): self
    {
        return new self(
            action: $this->action,
            file: $this->file,
            line: $this->line,
            routeName: $this->routeName,
            fields: $this->fields,
            transformedMembers: $members,
        );
    }

    /**
     * @param list<FieldProvenance> $fields
     */
    public static function fromDescriptor(ActionDescriptor $descriptor, array $fields): self
    {
        $action = $descriptor->controller !== null && $descriptor->method !== null
            ? $descriptor->controller->getName() . '::' . $descriptor->method->getName()
            : null;

        return new self(
            action: $action,
            file: $descriptor->actionReflector?->getFileName() ?: null,
            line: $descriptor->actionReflector?->getStartLine() ?: null,
            routeName: $descriptor->route->getName(),
            fields: $fields,
        );
    }

    /**
     * The record for one derived field, e.g. `summary` or `status`.
     */
    public function field(string $name): ?FieldProvenance
    {
        return array_find(
            $this->fields,
            static fn(FieldProvenance $provenance): bool => $provenance->field === $name,
        );
    }
}
