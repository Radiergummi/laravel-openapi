<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Fixture for the `decimal:<scale>` cast in every spelling that matters.
 *
 * `amount`, `whole`, `precise`, `padded` and `padded_whole` are cast strings Eloquent serialises
 * through its own decimal cast and have no migration column. `rate` and `discount` sit over columns
 * whose scale or nullability differs from the cast, and `weight` is a decimal column with no cast
 * at all.
 *
 * Every other cast departs from the exact `decimal:<digits>` spelling. Eloquent gives `capitalised`
 * and `encrypted` no decimal formatting, and throws on `bare`, `empty`, `worded`, `negative` and
 * `paired`. It does format `spaced`, `signed`, `fractional` and `trailing` to two places, by PHP's
 * numeric coercion of the argument, which the generator does not rely on.
 */
class DecimalCastArticle extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:2',
        'whole' => 'decimal:0',
        'precise' => 'decimal:10',
        'padded' => 'decimal:02',
        'padded_whole' => 'decimal:00',
        'rate' => 'decimal:2',
        'discount' => 'decimal:2',
        'bare' => 'decimal',
        'empty' => 'decimal:',
        'worded' => 'decimal:abc',
        'negative' => 'decimal:-1',
        'capitalised' => 'Decimal:2',
        'encrypted' => 'encrypted:decimal:2',
        'paired' => 'decimal:2,3',
        'spaced' => 'decimal: 2',
        'signed' => 'decimal:+2',
        'fractional' => 'decimal:2.0',
        'trailing' => "decimal:2\n",
    ];

    protected $fillable = ['weight'];
}
