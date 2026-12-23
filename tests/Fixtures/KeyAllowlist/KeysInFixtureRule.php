<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\KeyAllowlist;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Radiergummi\OpenApi\Contracts\Extraction\SelfDocumentingRule;
use Radiergummi\OpenApi\Support\Extraction\RuleDocumentation;

use function array_diff_key;
use function array_flip;
use function is_array;

/**
 * Fixture rule accepting an array whose keys all come from a fixed set, documented as a key
 * allowlist.
 */
final readonly class KeysInFixtureRule implements SelfDocumentingRule, ValidationRule
{
    /**
     * @param list<string> $keys
     */
    public function __construct(private array $keys) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_array($value) || array_diff_key($value, array_flip($this->keys)) !== []) {
            $fail('The :attribute field contains keys that are not allowed.');
        }
    }

    public function documentation(): RuleDocumentation
    {
        return new RuleDocumentation(type: 'object', propertyNames: $this->keys);
    }
}
