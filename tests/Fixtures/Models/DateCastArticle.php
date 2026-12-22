<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One column per spelling of the date-only casts.
 */
class DateCastArticle extends Model
{
    protected $guarded = [];

    public $timestamps = false;

    protected $casts = [
        'bare_date' => 'date',
        'immutable_bare_date' => 'immutable_date',
        'calendar_date' => 'date:Y-m-d',
        'immutable_calendar_date' => 'immutable_date:Y-m-d',
        'custom_date' => 'date:d/m/Y',
    ];
}
