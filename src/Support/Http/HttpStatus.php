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

    /**
     * The statuses whose body the framework discards before sending, mirroring Symfony's
     * `Response::isEmpty()`. Narrower than the set above: a `205` goes out with whatever body
     * the action wrote.
     *
     * @var list<int>
     */
    private const array BODY_STRIPPED_BEFORE_SENDING = [204, 304];

    /** Whether a response with this status may not carry content at all. */
    public static function forbidsContent(int $status): bool
    {
        return in_array($status, self::CONTENTLESS, strict: true);
    }

    /** Whether the application sends no body under this status, whatever the action wrote. */
    public static function bodyIsStrippedBeforeSending(int $status): bool
    {
        return in_array($status, self::BODY_STRIPPED_BEFORE_SENDING, strict: true);
    }
}
