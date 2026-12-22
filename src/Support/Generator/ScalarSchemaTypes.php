<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Support\Generator;

/**
 * The JSON Schema type names that describe a scalar value.
 *
 * Holds the list only. Each reader keeps its own rule over it, because the rules answer different
 * questions and disagree on the same input: whether a type can be widened to admit null is not
 * whether a possibly nullable type is scalar. `null` is deliberately not a member.
 *
 * @internal
 */
final class ScalarSchemaTypes
{
    /** @var list<string> */
    public const array NAMES = ['string', 'integer', 'number', 'boolean'];
}
