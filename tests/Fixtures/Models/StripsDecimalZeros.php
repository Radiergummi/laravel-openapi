<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

/**
 * Replaces Eloquent's decimal formatting with one that drops trailing zeros.
 */
trait StripsDecimalZeros
{
    protected function asDecimal($value, $decimals): string
    {
        return rtrim(rtrim(parent::asDecimal($value, $decimals), '0'), '.');
    }
}
