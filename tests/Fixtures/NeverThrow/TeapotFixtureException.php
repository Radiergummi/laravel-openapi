<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\NeverThrow;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** An unmapped subclass of a mapped exception that renders a status of its own. */
class TeapotFixtureException extends NotFoundHttpException
{
    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => 'teapot'], 418);
    }
}
