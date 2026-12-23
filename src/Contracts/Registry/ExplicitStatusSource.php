<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Contracts\Registry;

/**
 * Where a resolver read an explicit success status from, so `openapi:why` can attribute the status
 * to the place the author would look for it.
 *
 * Part of the {@see PrimaryResponseResolver} seam; not a committed public contract while the
 * package is pre-1.0.
 */
enum ExplicitStatusSource
{
    /**
     * The status is written in the action's body, such as the second argument of
     * `response()->json()`.
     */
    case HandlerBody;

    /**
     * The status follows from the action's declared return type alone, such as a redirect class.
     */
    case DeclaredReturnType;
}
