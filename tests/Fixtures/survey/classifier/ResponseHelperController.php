<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Survey\Classifier;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\Response as Status;

/**
 * The consumer-app shape the survey classifier has to read: a controller base class wrapping
 * `response()` in semantically-named, body-less status helpers.
 */
abstract class ResponseHelperBaseController extends Controller
{
    protected function empty(int $status = Status::HTTP_NO_CONTENT): Response
    {
        return response()->noContent($status);
    }

    protected function accepted(): Response
    {
        return response()->noContent(Status::HTTP_ACCEPTED);
    }

    /** Reaches its status through another helper, a hop the library refuses to follow. */
    protected function acceptedByDelegation(): Response
    {
        return $this->empty(Status::HTTP_ACCEPTED);
    }

    /** Carries a body, so it is not a body-less status helper at all. */
    protected function acceptedWithBody(): JsonResponse
    {
        return response()->json(['queued' => true], Status::HTTP_ACCEPTED);
    }

    protected function gone(): Response
    {
        return response()->noContent(Status::HTTP_GONE);
    }
}

class ResponseHelperController extends ResponseHelperBaseController
{
    public function destroy(): Response
    {
        return $this->empty();
    }

    public function queue(): Response
    {
        return $this->accepted();
    }

    public function queueWithHeader(): Response
    {
        return $this->accepted()->header('Retry-After', '30');
    }

    /** The status arrives as an aliased class constant at the call site. */
    public function queueWithExplicitStatus(): Response
    {
        return $this->empty(Status::HTTP_ACCEPTED);
    }

    public function queueByDelegation(): Response
    {
        return $this->acceptedByDelegation();
    }

    public function queueThroughVariable(): Response
    {
        $response = $this->accepted();

        return $response;
    }

    public function queueWithBody(): JsonResponse
    {
        return $this->acceptedWithBody();
    }

    public function queueThenMutated(): Response
    {
        return $this->accepted()->setContent('surprise');
    }

    public function retired(): Response
    {
        return $this->gone();
    }

    public function plainNoContent(): Response
    {
        return response()->noContent();
    }
}
