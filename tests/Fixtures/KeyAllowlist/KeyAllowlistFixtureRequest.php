<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\KeyAllowlist;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Fixture FormRequest whose fields carry a self-documenting key-allowlist rule: beside Laravel's
 * `array` rule, on a nullable field, on its own, with quantifiers and a wildcard value rule, and
 * with a named key declared after (`limits`) and before (`ratings`) the wildcard, and on both
 * sides of a nullable one (`scores`).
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
            'weights' => ['array', 'min:1', 'max:2', new KeysInFixtureRule(['small', 'medium', 'large'])],
            'weights.*' => ['integer'],
            'limits' => ['array', new KeysInFixtureRule(['daily', 'monthly'])],
            'limits.*' => ['integer', 'max:100'],
            'limits.daily' => ['required'],
            'limits.monthly' => ['integer', 'max:500'],
            'ratings' => ['array', new KeysInFixtureRule(['taste', 'price'])],
            'ratings.taste' => ['required'],
            'ratings.*' => ['integer', 'max:5'],
            'scores' => ['array', new KeysInFixtureRule(['first', 'second'])],
            'scores.first' => ['integer', 'max:3'],
            'scores.*' => ['nullable', 'integer', 'max:5'],
            'scores.second' => ['integer', 'max:3'],
        ];
    }
}
