<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\CachedRoutes;

use Closure;

/**
 * An application object a route closure is bound to, counting how often it is unserialised.
 */
final class UnserializeProbe
{
    public static int $restorations = 0;

    public string $label = 'probe';

    public function handler(): Closure
    {
        return fn(): string => $this->label;
    }

    /**
     * @return array{label: string}
     */
    public function __serialize(): array
    {
        return ['label' => $this->label];
    }

    /**
     * @param array{label: string} $data
     */
    public function __unserialize(array $data): void
    {
        self::$restorations++;
        $this->label = $data['label'];
    }
}
