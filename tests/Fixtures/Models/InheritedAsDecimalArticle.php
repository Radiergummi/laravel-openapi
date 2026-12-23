<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

/**
 * Fixture for a model whose `asDecimal()` replacement is inherited from an application base model.
 */
class InheritedAsDecimalArticle extends ZeroStrippingBaseModel
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'price' => 'decimal:2',
    ];
}
