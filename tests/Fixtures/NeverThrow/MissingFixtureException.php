<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\NeverThrow;

use Radiergummi\OpenApi\Attributes\ExceptionResponse;
use RuntimeException;

/** Shares its status with the shipped not-found mapping, under a description of its own. */
#[ExceptionResponse(status: 404, description: 'Missing, says the throw.')]
class MissingFixtureException extends RuntimeException {}
