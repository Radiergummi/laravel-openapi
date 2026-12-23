<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\NeverThrow;

use Radiergummi\OpenApi\Attributes\ExceptionResponse;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Built by PHP's own constructor, whose integer is the exception code and never the status. */
#[ExceptionResponse(status: 409, description: 'Conflict.')]
class InterfaceFixedFixtureException extends RuntimeException implements HttpExceptionInterface
{
    public function getStatusCode(): int
    {
        return 409;
    }

    public function getHeaders(): array
    {
        return [];
    }
}
