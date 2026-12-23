<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\NeverThrow;

use RuntimeException;

/** Mapped in the tests by its short name only, the way a config key can be written. */
class ShortNameFixtureException extends RuntimeException {}
