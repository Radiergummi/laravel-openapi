<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\KeyAllowlist;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Fixture FormRequest whose fields carry a self-documenting key-allowlist rule: beside Laravel's
 * `array` rule, on a nullable field, and on its own.
 */
final class KeyAllowlistFixtureRequest extends FormRequest
{
    /**
     * @return array<string, list<string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'dimensions' => ['required', 'array', new KeysInFixtureRule(['width', 'height'])],
            'labels' => ['nullable', 'array', new KeysInFixtureRule(['en', 'de'])],
            'flags' => [new KeysInFixtureRule(['beta'])],
        ];
    }
}
