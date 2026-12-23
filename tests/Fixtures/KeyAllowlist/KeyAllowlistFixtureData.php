<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\KeyAllowlist;

use Spatie\LaravelData\Data;

/**
 * Fixture Data class whose bare `array` properties carry a self-documenting key-allowlist rule,
 * beside one whose declared element type says it is a list.
 */
final class KeyAllowlistFixtureData extends Data
{
    /**
     * @param array<array-key, mixed> $dimensions
     * @param array<array-key, mixed> $weights
     * @param list<string>            $tags
     */
    public function __construct(
        public array $dimensions,
        public array $weights,
        public array $tags,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'dimensions' => ['array', new KeysInFixtureRule(['width', 'height'])],
            'weights' => ['array', 'min:1', new KeysInFixtureRule(['small', 'large'])],
            'weights.*' => ['integer'],
            'tags' => ['array', new KeysInFixtureRule(['first'])],
        ];
    }
}
