<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Radiergummi\OpenApi\Tests\Fixtures\Enums\ArticleStatus;
use Radiergummi\OpenApi\Tests\Fixtures\Factories\RawValueArticleFactory;

/**
 * Fixture for the raw values a factory, a migration default and static `$attributes` contribute
 * beside a property whose schema comes from elsewhere.
 *
 * The first group of casts pairs each property with a stored value the cast serialises into another
 * JSON type or shape, so the raw value contradicts the schema it sits on. The second group holds
 * values that already are what the schema describes. `plan`, `tier` and `note` have no cast and no
 * tag: the enum columns give the first two members but no type, and `note` has nothing at all.
 *
 * @property list<string> $labels
 * @property string       $level
 * @property string       $mode
 *
 * @use HasFactory<RawValueArticleFactory>
 */
class RawValueArticle extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $guarded = [];

    protected $fillable = ['plan', 'tier', 'note'];

    protected $casts = [
        'price' => 'decimal:2',
        'fee' => 'decimal:2',
        'tax' => 'decimal:2',
        'surcharge' => 'decimal:2',
        'active' => 'boolean',
        'count' => 'integer',
        'half' => 'integer',
        'ratio' => 'float',
        'label' => 'string',
        'published_at' => 'datetime',
        'released_on' => 'date:Y-m-d',
        'options' => 'array',
        'rank' => 'integer',
        'quota' => 'integer',
        'entries' => 'array',
        'blank' => 'array',

        'exact_price' => 'decimal:2',
        'enabled' => 'boolean',
        'total' => 'integer',
        'round' => 'integer',
        'score' => 'float',
        'whole_score' => 'float',
        'title' => 'string',
        'created_on' => 'datetime',
        'offset_at' => 'datetime',
        'served_at' => 'datetime',
        'day' => 'date:Y-m-d',
        'retired_at' => 'datetime',
        'status' => ArticleStatus::class,
        'settings' => 'array',
        'labels' => 'array',
        'kind' => 'string',
    ];

    protected $attributes = [
        'price' => 0,
        'active' => 1,
        'count' => '3',
        'options' => '{"a":1}',
        'rank' => null,
        'quota' => 5,
        // A list and an empty array are JSON arrays, which the object an untagged array cast
        // documents does not admit.
        'entries' => ['a', 'b'],
        'blank' => [],

        'exact_price' => '0.00',
        'enabled' => false,
        'total' => 3,
        'retired_at' => null,
        'settings' => ['a' => 1],
        'labels' => [],
        // No JSON type can be named for an object, so it cannot be judged.
        'kind' => ArticleStatus::Draft,
        'note' => 'n/a',
    ];

    protected static function newFactory(): Factory
    {
        return RawValueArticleFactory::new();
    }
}
