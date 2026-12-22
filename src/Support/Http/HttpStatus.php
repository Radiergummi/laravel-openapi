<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Support\Http;

use function in_array;

/**
 * Facts about HTTP status codes the generator and the linter both need, kept in one place so
 * they cannot drift apart.
 *
 * @internal
 */
final class HttpStatus
{
    /**
     * The statuses RFC 9110 forbids content on (sections 15.3.5, 15.3.6 and 15.4.5). The 1xx
     * range forbids it too, but no response the generator documents can carry one.
     *
     * @var list<int>
     */
    private const array CONTENTLESS = [204, 205, 304];

    /** Whether a response with this status may not carry content at all. */
    public static function forbidsContent(int $status): bool
    {
        return in_array($status, self::CONTENTLESS, strict: true);
    }
}
