<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Support\Provenance;

use JsonException;

use function array_filter;
use function array_flip;
use function array_map;
use function array_unique;
use function array_values;
use function json_encode;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The source map of one generated document as a file other tools read.
 *
 * Holds nothing that differs between two runs on the same code or between two machines: no
 * timestamp, no absolute path inside the project, no name Laravel made up for an unnamed route.
 *
 * @internal The class is internal; the shape of {@see self::toArray()} is the documented format
 *           of `openapi:generate --source-map` and changes only under the rule stated there.
 */
final readonly class SourceMapArtifact
{
    /**
     * Raised only when an existing member changes meaning or is removed. New members do not
     * raise it; readers ignore what they do not know.
     */
    public const int VERSION = 1;

    /** Prefix of the name Laravel gives an unnamed route when it compiles the route collection. */
    private const string GENERATED_ROUTE_NAME_PREFIX = 'generated::';

    /**
     * @param string $spec        Name of the spec the document was generated for.
     * @param string $document    File name of the document; the map sits beside it.
     * @param string $projectRoot Directory that file paths are written relative to.
     */
    public function __construct(
        private SourceMap $map,
        private string $spec,
        private string $document,
        private string $projectRoot,
    ) {}

    /**
     * @return array{
     *     version: int,
     *     spec: string,
     *     document: string,
     *     stages: list<class-string>,
     *     values: array<string, int>,
     *     operations: array<string, array<string, mixed>>,
     *     components: array<string, array<string, mixed>>,
     * }
     */
    public function toArray(): array
    {
        $lastWriters = $this->map->lastWriters();
        $stages = array_values(array_unique($lastWriters));
        $indexes = array_flip($stages);

        $operations = [];

        foreach ($this->map->operationPointers() as $pointer) {
            $record = $this->map->explain($pointer)->operationRecord();

            if ($record === null) {
                continue;
            }

            $operations[$pointer] = [
                'action' => $record['action'],
                'file' => $record['file'] === null ? null : $this->relativePath($record['file']),
                'line' => $record['line'],
                'route' => self::stableRouteName($record['route']),
                'fields' => array_values(array_filter(array_map(
                    static fn(SourceMapEntry $entry): ?array => $entry->fieldRecord(),
                    $this->map->fieldEntries($pointer),
                ))),
            ];
        }

        $components = [];

        foreach ($this->map->componentKeys() as $key) {
            $pointer = JsonPointer::fromTokens(['components', 'schemas', $key]);
            $record = $this->map->explain($pointer)->componentRecord();

            if ($record !== null) {
                $components[$key] = $record;
            }
        }

        return [
            'version' => self::VERSION,
            'spec' => $this->spec,
            'document' => $this->document,
            'stages' => $stages,
            'values' => array_map(static fn(string $stage): int => $indexes[$stage], $lastWriters),
            'operations' => $operations,
            'components' => $components,
        ];
    }

    /**
     * The file's content: pretty-printed, slashes and Unicode unescaped, one trailing newline.
     *
     * @throws JsonException
     */
    public function toJson(): string
    {
        $content = $this->toArray();

        // These three are objects whatever their keys. Left as arrays, an empty one would be
        // written as a JSON list, and so would schemas named "0", "1", ...
        foreach (['values', 'operations', 'components'] as $member) {
            $content[$member] = (object) $content[$member];
        }

        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        return json_encode($content, $flags | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * Writes a path below the project root relative to it, always with forward slashes.
     *
     * A file outside the root has no form that is stable across machines and stays absolute.
     */
    private function relativePath(string $file): string
    {
        $file = str_replace('\\', '/', $file);
        // With the separator, so that `/srv/app-old` is not taken to be inside `/srv/app`.
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/') . '/';

        return str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;
    }

    /**
     * Drops a route name Laravel generated: it is random, so it differs from run to run.
     */
    private static function stableRouteName(?string $name): ?string
    {
        return $name !== null && str_starts_with($name, self::GENERATED_ROUTE_NAME_PREFIX)
            ? null
            : $name;
    }
}
