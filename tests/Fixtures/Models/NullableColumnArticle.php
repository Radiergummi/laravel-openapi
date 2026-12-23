<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Fixture for nullable columns whose nullability comes from the migration alone.
 *
 * `name`, `payload`, `tier`, `plan` and `size` have neither a cast nor a `@property` tag, so the
 * migration is the only source of their keywords: `name` gets a length bound and no type,
 * `payload` a structured type, and `tier` and `plan` an `enum` and no type. `size` is the
 * non-nullable counterpart. `tags` and `labels` are `array` casts over a `string($n)` column,
 * whose length bound cannot apply to them; the tag makes `labels` a list where `tags` is a map.
 *
 * @property list<string> $labels
 */
class NullableColumnArticle extends Model
{
    public $timestamps = false;

    protected $table = 'nullable_column_articles';

    protected $casts = [
        'labels' => 'array',
        'tags' => 'array',
    ];

    protected $fillable = [
        'name',
        'tags',
        'labels',
        'payload',
        'tier',
        'plan',
        'size',
    ];
}
