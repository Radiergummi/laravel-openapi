<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Fixture for a model whose `asDecimal()` replacement arrives through a trait.
 */
class TraitAsDecimalArticle extends Model
{
    use StripsDecimalZeros;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'price' => 'decimal:2',
    ];
}
