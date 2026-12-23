<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Fixture for a model that replaces `asDecimal()`, so a `decimal:2` cast serves `"12.3"`.
 */
class OverriddenAsDecimalArticle extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'price' => 'decimal:2',
    ];

    protected function asDecimal($value, $decimals): string
    {
        return rtrim(rtrim(parent::asDecimal($value, $decimals), '0'), '.');
    }
}
