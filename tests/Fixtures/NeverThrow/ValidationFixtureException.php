<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\NeverThrow;

use Illuminate\Validation\ValidationException;
use Radiergummi\OpenApi\Attributes\ExceptionResponse;

/** A mapped subclass, which still takes a response as its second argument. */
#[ExceptionResponse(status: 422, description: 'The given data was invalid.')]
class ValidationFixtureException extends ValidationException {}
