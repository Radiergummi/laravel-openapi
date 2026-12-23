<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\CachedRoutes;

use Closure;

/**
 * An application object a route closure is bound to, counting how often it is unserialised.
 */
final class WakeupProbe
{
    public static int $restorations = 0;

    public string $label = 'probe';

    public function handler(): Closure
    {
        return fn(): string => $this->label;
    }

    public function __wakeup(): void
    {
        self::$restorations++;
    }
}
