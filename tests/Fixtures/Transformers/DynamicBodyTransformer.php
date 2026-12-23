<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Transformers;

use League\Fractal\TransformerAbstract;
use Radiergummi\OpenApi\Tests\Fixtures\Models\Article;

use function array_merge;

/**
 * A dynamic `transform()` body — the returned variable is assigned a non-literal expression
 * (a runtime merge), outside the bounded case; the reader must refuse it.
 */
final class DynamicBodyTransformer extends TransformerAbstract
{
    /**
     * @return array<string, mixed>
     */
    public function transform(Article $article): array
    {
        $data = array_merge(['id' => $article->id], $article->toArray());

        return $data;
    }
}
