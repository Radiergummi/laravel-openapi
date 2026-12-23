<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\NeverThrow;

use Radiergummi\OpenApi\Attributes\ExceptionResponse;
use RuntimeException;

#[ExceptionResponse(status: 410, description: 'The resource is gone for good.')]
class GoneFixtureException extends RuntimeException {}
