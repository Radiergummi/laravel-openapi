<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\NeverThrow;

/** Mapped in config; the constructor that takes the status is its parent's. */
class InheritedVariableStatusFixtureException extends VariableStatusFixtureException {}
