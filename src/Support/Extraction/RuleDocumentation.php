<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Support\Extraction;

use Radiergummi\OpenApi\Contracts\Extraction\SelfDocumentingRule;

/**
 * Metadata returned by a {@see SelfDocumentingRule}. All fields are optional. Schema constraints
 * are written only when the target descriptor has no value yet; `$description` is appended rather
 * than overwritten.
 *
 * `$propertyNames` is the key allowlist of an object ("these keys, nothing else") and closes the
 * object by itself. `$additionalProperties: false` closes an object whose keys are declared by
 * dotted sibling rules (`meta.width`); beside `$propertyNames` it is left out of the schema,
 * because it would reject the allowlisted keys too.
 */
final readonly class RuleDocumentation
{
    /**
     * @param null|list<float|int|string> $enum
     * @param null|list<string>           $propertyNames
     */
    public function __construct(
        public ?string $description = null,
        public ?string $type = null,
        public ?string $format = null,
        public ?string $pattern = null,
        public ?array $enum = null,
        public ?int $minLength = null,
        public ?int $maxLength = null,
        public int|float|null $minimum = null,
        public int|float|null $maximum = null,
        public mixed $example = null,
        public ?bool $additionalProperties = null,
        public ?array $propertyNames = null,
    ) {}
}
