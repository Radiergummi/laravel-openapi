<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Parent of {@see DecimalAccessorArticle}, contributing a get mutator by inheritance.
 */
class LegacyAccessorParentArticle extends Model
{
    public function getParentPriceAttribute(mixed $value): string
    {
        return 'EUR ' . $value;
    }
}
