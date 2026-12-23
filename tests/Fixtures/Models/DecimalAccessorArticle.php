<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * Fixture for a `decimal:2` cast that a get mutator overrides on serialisation.
 *
 * Every attribute but `plain` has a mutator in one of the forms Eloquent recognises, so the cast
 * never formats the value the model serves. `stored_price` only defines a setter, which Eloquent
 * still casts on read: it is the one attribute the reflection-only guard over-matches.
 */
class DecimalAccessorArticle extends LegacyAccessorParentArticle
{
    use HasLegacyTraitPriceAccessor;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'price' => 'decimal:2',
        'total' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'parent_price' => 'decimal:2',
        'trait_price' => 'decimal:2',
        'stored_price' => 'decimal:2',
        'plain' => 'decimal:2',
    ];

    public function getPriceAttribute(mixed $value): string
    {
        return 'EUR ' . $value;
    }

    /**
     * @return Attribute<string, never>
     */
    protected function total(): Attribute
    {
        return Attribute::make(get: static fn(mixed $value): string => 'EUR ' . $value);
    }

    /**
     * @return Attribute<string, never>
     */
    protected function unitPrice(): Attribute
    {
        return Attribute::make(get: static fn(mixed $value): string => 'EUR ' . $value);
    }

    /**
     * @return Attribute<never, string>
     */
    protected function storedPrice(): Attribute
    {
        return Attribute::make(set: static fn(mixed $value): string => (string) $value);
    }
}
