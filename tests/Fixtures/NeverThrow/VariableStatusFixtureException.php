<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\NeverThrow;

use Radiergummi\OpenApi\Attributes\ExceptionResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Mapped to one status, but its own constructor passes on whichever it is given. */
#[ExceptionResponse(status: 400, description: 'Bad request.')]
class VariableStatusFixtureException extends HttpException
{
    public function __construct(string $message = '', int $status = 400)
    {
        parent::__construct($status, $message);
    }
}
