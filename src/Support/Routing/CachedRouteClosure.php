<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Support\Routing;

use Closure;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteAction;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Native;
use Laravel\SerializableClosure\Serializers\Signed;
use Laravel\SerializableClosure\Support\SelfReference;
use Laravel\SerializableClosure\UnsignedSerializableClosure;
use Throwable;

use function is_string;
use function unserialize;

/**
 * Restores the closure handler of a route loaded from the route cache.
 *
 * `route:cache` stores a closure handler as a serialised string, so nothing about the closure
 * can be reflected until it is restored. Restoring defines and binds the closure and never
 * calls it. Like the framework at dispatch, it autoloads the closure's scope class and runs a
 * `SerializableClosure::resolveUseVariablesUsing()` callback when the application set one.
 *
 * @internal
 */
final class CachedRouteClosure
{
    /**
     * The classes the closure serialiser itself consists of.
     *
     * Everything else in a payload (a bound `$this`, an object in `use`) comes back as an
     * incomplete class, so no such object is revived and none of its magic methods run.
     */
    private const array ALLOWED_CLASSES = [
        SerializableClosure::class,
        UnsignedSerializableClosure::class,
        Native::class,
        Signed::class,
        SelfReference::class,
    ];

    /**
     * Restores the route's handler when it is a cached closure.
     *
     * Returns null for any other handler, and for a payload that cannot be restored.
     *
     * @return null|(Closure(mixed ...): mixed)
     */
    public static function restore(Route $route): ?Closure
    {
        $handler = $route->getAction('uses');

        if (!is_string($handler) || !RouteAction::containsSerializedClosure(['uses' => $handler])) {
            return null;
        }

        try {
            $restored = unserialize($handler, ['allowed_classes' => self::ALLOWED_CLASSES]);

            return $restored instanceof SerializableClosure
                || $restored instanceof UnsignedSerializableClosure
                    ? $restored->getClosure()
                    : null;
        } catch (Throwable) {
            return null;
        }
    }
}
