<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\NeverThrow;

use Radiergummi\OpenApi\Attributes\ExceptionResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** An HTTP exception whose own constructor fixes the status. */
#[ExceptionResponse(status: 402, description: 'Payment is required.')]
class FixedStatusFixtureException extends HttpException
{
    public function __construct(string $message = 'Payment is required.')
    {
        parent::__construct(402, $message);
    }
}
