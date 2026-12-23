<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Support\Provenance;

use function array_key_exists;
use function array_map;
use function array_slice;
use function count;
use function explode;
use function implode;
use function is_array;
use function rawurldecode;
use function str_replace;
use function str_starts_with;
use function substr;

/**
 * JSON Pointer (RFC 6901) reading and writing for the spec source map.
 *
 * @internal
 */
final class JsonPointer
{
    /** @codeCoverageIgnore */
    private function __construct() {}

    /**
     * Builds the pointer for a list of reference tokens.
     *
     * @param list<int|string> $tokens
     */
    public static function fromTokens(array $tokens): string
    {
        if ($tokens === []) {
            return '';
        }

        return '/' . implode('/', array_map(self::escape(...), $tokens));
    }

    /**
     * Splits a pointer into its reference tokens, accepting the URI fragment form (`#/paths`).
     *
     * @return list<string>
     */
    public static function tokens(string $pointer): array
    {
        // The fragment form is percent-encoded on top of the pointer escapes; the plain form is
        // not, and a literal `%20` in a key must survive there.
        if (str_starts_with($pointer, '#')) {
            $pointer = rawurldecode(substr($pointer, 1));
        }

        if ($pointer === '' || $pointer === '/') {
            return [];
        }

        if (!str_starts_with($pointer, '/')) {
            $pointer = '/' . $pointer;
        }

        return array_map(self::unescape(...), array_slice(explode('/', $pointer), 1));
    }

    /**
     * Resolves tokens against a decoded document, returning the canonical tokens of the node found.
     *
     * The tokens are followed as written first, so a correctly escaped pointer always means what
     * RFC 6901 says it means. Only when that finds nothing are they read as shorthand: path keys
     * contain slashes, and nobody types `~1` for them, so `/paths/api/users/get` finds the
     * `/api/users` path item.
     *
     * @param array<array-key, mixed> $document
     * @param list<string>            $tokens
     *
     * @return ?list<string> Null when no node matches.
     */
    public static function resolve(array $document, array $tokens): ?array
    {
        return self::exists($document, $tokens) ? $tokens : self::resolveShorthand($document, $tokens);
    }

    /**
     * @param array<array-key, mixed> $document
     * @param list<string>            $tokens
     */
    private static function exists(array $document, array $tokens): bool
    {
        $node = $document;

        foreach ($tokens as $token) {
            if (!is_array($node) || !array_key_exists($token, $node)) {
                return false;
            }

            $node = $node[$token];
        }

        return true;
    }

    /**
     * Matches the longest run of tokens that joins into one key of the current node, with or
     * without the leading slash a path key carries.
     *
     * @param array<array-key, mixed> $document
     * @param list<string>            $tokens
     *
     * @return ?list<string>
     */
    private static function resolveShorthand(array $document, array $tokens): ?array
    {
        if ($tokens === []) {
            return [];
        }

        for ($length = count($tokens); $length >= 1; $length--) {
            $joined = implode('/', array_slice($tokens, 0, $length));

            foreach ([$joined, '/' . $joined] as $key) {
                if (!array_key_exists($key, $document)) {
                    continue;
                }

                $rest = array_slice($tokens, $length);

                if ($rest === []) {
                    return [$key];
                }

                if (!is_array($document[$key])) {
                    continue;
                }

                $resolved = self::resolveShorthand($document[$key], $rest);

                if ($resolved !== null) {
                    return [$key, ...$resolved];
                }
            }
        }

        return null;
    }

    private static function escape(int|string $token): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], (string) $token);
    }

    private static function unescape(string $token): string
    {
        return str_replace(['~1', '~0'], ['/', '~'], $token);
    }
}
