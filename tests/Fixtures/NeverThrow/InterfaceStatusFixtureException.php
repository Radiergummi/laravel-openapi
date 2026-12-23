<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\NeverThrow;

use Radiergummi\OpenApi\Attributes\ExceptionResponse;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Implements the HTTP exception interface itself and serves the status it is given, untyped. */
#[ExceptionResponse(status: 400, description: 'Bad request.')]
class InterfaceStatusFixtureException extends RuntimeException implements HttpExceptionInterface
{
    public function __construct(private readonly mixed $status = 400, private $fallback = null)
    {
        parent::__construct('Bad request.');
    }

    public function getStatusCode(): int
    {
        return (int) ($this->status ?? $this->fallback);
    }

    public function getHeaders(): array
    {
        return [];
    }
}
