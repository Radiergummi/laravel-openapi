<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\NeverThrow;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** Inherits the constructor whose first argument is the status, so no mapping fits every throw. */
class StatusArgumentFixtureException extends HttpException {}
