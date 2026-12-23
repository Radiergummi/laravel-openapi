<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Lint;

use ArrayObject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Routing\Controller;
use Radiergummi\OpenApi\Attributes\Response;
use Radiergummi\OpenApi\Attributes\Spec;

/**
 * Actions whose `#[Response]` draws a finding from a rule that reads the routes before any spec is
 * built, so the finding names an operation but no spec.
 */
final class OriginPreBuildController extends Controller
{
    private const array SCHEMA = ['type' => 'object'];

    #[Response(status: 204, description: 'No content, with a body', schema: self::SCHEMA)]
    public function contentless(): HttpResponse
    {
        return response()->noContent();
    }

    #[Response(status: 204, description: 'No content, with a body', schema: self::SCHEMA)]
    public function contentlessOnAnotherDomain(): HttpResponse
    {
        return response()->noContent();
    }

    #[Response(status: 422, description: 'A ref nothing resolves', ref: ArrayObject::class)]
    public function unresolvable(): JsonResponse
    {
        return response()->json();
    }

    #[Spec('pinned')]
    #[Response(status: 204, description: 'No content, with a body', schema: self::SCHEMA)]
    public function pinnedContentless(): HttpResponse
    {
        return response()->noContent();
    }

    #[Spec(['pinned', 'no-such-spec'])]
    public function partlyPinned(): mixed
    {
        return null;
    }

    #[Spec('no-such-spec')]
    #[Response(status: 204, description: 'No content, with a body', schema: self::SCHEMA)]
    public function orphanedContentless(): HttpResponse
    {
        return response()->noContent();
    }
}
