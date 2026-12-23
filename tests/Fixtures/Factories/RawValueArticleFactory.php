<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Radiergummi\OpenApi\Tests\Fixtures\Models\RawValueArticle;

/**
 * Literal values only, so each property's example is known to the test that reads it.
 *
 * @extends Factory<RawValueArticle>
 */
class RawValueArticleFactory extends Factory
{
    protected $model = RawValueArticle::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // region Values the property's own schema rejects
            'price' => 12.3,
            'fee' => '7.5',
            'tax' => 'abc',
            'surcharge' => "12.30\n",
            'active' => 1,
            'count' => '42',
            'half' => 2.5,
            'ratio' => '0.5',
            'label' => 5,
            'published_at' => '2024-01-02 03:04:05',
            'released_on' => '2024-01-02 00:00:00',
            'options' => '{"a":1}',
            'rank' => null,
            'plan' => 'trial',
            // endregion

            // region Values the property's own schema accepts
            'exact_price' => '12.30',
            'enabled' => true,
            'total' => 42,
            'round' => 2.0,
            'score' => 0.5,
            'whole_score' => 1,
            'title' => 'Hello',
            'created_on' => '2024-01-02T03:04:05Z',
            'offset_at' => '2024-01-02T03:04:05+02:00',
            'served_at' => '2024-01-02T03:04:05.000000Z',
            'day' => '2024-01-02',
            'retired_at' => null,
            'tier' => 'paid',
            'status' => 'draft',
            'note' => 7,
            // endregion
        ];
    }
}
