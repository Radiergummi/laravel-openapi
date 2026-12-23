<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

/**
 * Contributes a get mutator to {@see DecimalAccessorArticle} from a trait.
 */
trait HasLegacyTraitPriceAccessor
{
    public function getTraitPriceAttribute(mixed $value): string
    {
        return 'EUR ' . $value;
    }
}
