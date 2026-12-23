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

    /**
     * Longer than the library's statement window, with a body-bearing return out of its sight.
     *
     * @param null|array<string, mixed> $job
     */
    protected function acceptedUnlessFound(?array $job): Response|JsonResponse
    {
        if ($job === null) {
            return response()->noContent(Status::HTTP_ACCEPTED);
        }

        $trace = [];
        $trace[] = 'step 1';
        $trace[] = 'step 2';
        $trace[] = 'step 3';
        $trace[] = 'step 4';
        $trace[] = 'step 5';
        $trace[] = 'step 6';
        $trace[] = 'step 7';
        $trace[] = 'step 8';

        return response()->json($job + ['trace' => $trace]);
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

    public function queueUnlessFound(): Response|JsonResponse
    {
        return $this->acceptedUnlessFound(null);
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
