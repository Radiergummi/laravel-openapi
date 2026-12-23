<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An application base model that replaces `asDecimal()` for every model extending it.
 */
abstract class ZeroStrippingBaseModel extends Model
{
    protected function asDecimal($value, $decimals): string
    {
        return rtrim(rtrim(parent::asDecimal($value, $decimals), '0'), '.');
    }
}
