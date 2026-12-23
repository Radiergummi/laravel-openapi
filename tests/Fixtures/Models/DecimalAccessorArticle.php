<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * Fixture for a `decimal:2` cast that a get mutator overrides on serialisation.
 *
 * `price` to `über_preis` each have a mutator in one of the forms Eloquent recognises, so the cast
 * never formats the value the model serves. `stored_price` only defines a setter, which Eloquent
 * still casts on read: it is the one attribute the reflection-only guard over-matches.
 *
 * `amount` and `subtotal` share their name with a method that is no accessor, and `plain` with
 * none at all: Eloquent casts all three.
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
        'über_preis' => 'decimal:2',
        'stored_price' => 'decimal:2',
        'amount' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'plain' => 'decimal:2',
    ];

    public function getPriceAttribute(mixed $value): string
    {
        return 'EUR ' . $value;
    }

    public function getÜberPreisAttribute(mixed $value): string
    {
        return 'EUR ' . $value;
    }

    public function amount(): string
    {
        return 'EUR ' . $this->getAttribute('amount');
    }

    /**
     * Has no native return type on purpose: without a declared `Attribute` one it is no accessor.
     *
     * @return string
     */
    public function subtotal()
    {
        return 'EUR ' . $this->getAttribute('subtotal');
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
