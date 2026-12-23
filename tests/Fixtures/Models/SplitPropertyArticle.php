<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Fixture for columns whose only type source is a nullable `@property` tag of a structured type,
 * which the nullability rule has already split into a `oneOf` by the time the migration is read.
 * Each column's migration declares keywords that belong to neither `oneOf` branch as they stand.
 *
 * @property null|Author               $author
 * @property null|list<string>         $labels
 * @property null|array{theme: string} $settings
 */
class SplitPropertyArticle extends Model
{
    public $timestamps = false;

    protected $table = 'split_property_articles';

    protected $guarded = [];

    protected $attributes = [
        'settings' => '{"theme":"dark"}',
    ];
}
