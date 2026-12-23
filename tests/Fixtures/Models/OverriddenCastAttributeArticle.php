<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Fixture for a model that replaces `castAttribute()`, so a `decimal:2` cast serves a float.
 */
class OverriddenCastAttributeArticle extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'price' => 'decimal:2',
    ];

    protected function castAttribute($key, $value): mixed
    {
        return $key === 'price' ? (float) $value : parent::castAttribute($key, $value);
    }
}
