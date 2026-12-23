<?php

declare(strict_types=1);

/**
 * Leaf-level diff of the generated specs in two corpus snapshots.
 *
 * metrics.php counts fields (paths, operations, schemas, findings), so a change that edits or
 * removes a keyword inside an existing schema moves no number in results.json. This diff is the
 * instrument that sees it: every document is flattened to JSON-pointer => leaf, the two known
 * sources of per-boot churn are masked, and every pointer whose leaf differs is listed, with the
 * number of leaves compared as the denominator.
 *
 * Both arguments are directories laid out like a survey workspace (`apps/<name>/generated-spec.json`
 * and `generated-spec.stack.json`, plus an optional `manifest.json`), which is what snapshot.sh
 * writes.
 *
 * Usage: php specdiff.php <baseline-dir> <candidate-dir> [--json]
 *        php specdiff.php --self-test
 * Exit:  0 no differing leaf, 1 at least one, 2 usage error or nothing comparable.
 */
const SURVEY_SPEC_VARIANTS = ['generated-spec.json', 'generated-spec.stack.json'];

/**
 * Per-boot churn that is not a spec change. Livewire mounts its endpoints under a hash derived
 * from the app key, which every bootstrap regenerates; it reaches path keys, string values and
 * the operationId slugified from the path. An unnamed route that inherits a group name prefix
 * keeps Laravel's random `generated::<16 chars>` name, which reaches only the operationId.
 *
 * A token that does not match exactly (a shorter hash, a longer suffix) stays unmasked and shows
 * up as a difference: the masks fail loud, never quiet.
 */
const SURVEY_SPEC_MASKS = [
    'livewire-hash' => [
        'pattern' => '/livewire([-_])[0-9a-f]{8,}(?![0-9A-Za-z])/',
        'replacement' => 'livewire$1<hash>',
        'operationIdOnly' => false,
    ],
    'generated-operation-id' => [
        'pattern' => '/generated(::|_)[0-9A-Za-z]{16}(?![0-9A-Za-z])/',
        'replacement' => 'generated$1<random>',
        'operationIdOnly' => true,
    ],
];

/**
 * Apply the churn masks to one key or string value, counting each replacement.
 *
 * @param array<string, int> $maskHits replacements made so far, by mask name
 */
function surveySpecMask(string $text, bool $isOperationId, array &$maskHits): string
{
    foreach (SURVEY_SPEC_MASKS as $name => $mask) {
        if ($mask['operationIdOnly'] && !$isOperationId) {
            continue;
        }

        $masked = preg_replace($mask['pattern'], $mask['replacement'], $text, -1, $count);

        if ($masked !== null && $count > 0) {
            $text = $masked;
            $maskHits[$name] = ($maskHits[$name] ?? 0) + $count;
        }
    }

    return $text;
}

/**
 * Flatten a decoded spec (objects as stdClass) into JSON-pointer => JSON-encoded leaf.
 *
 * An empty object or array is itself a leaf (`{}` / `[]`), so `absent` against `type: []` is a
 * difference instead of two documents with the same leaves. Scalars keep their JSON type, so
 * `1`, `1.0`, `"1"` and `true` are four different leaves. A non-empty container contributes no
 * leaf of its own; its kind is recorded in `$containers` so the caller can tell an object from an
 * array with the same children.
 *
 * @param array<string, string> $leaves     collected leaves, by pointer
 * @param array<string, string> $containers kind of each non-empty container (`{…}` or `[…]`),
 *                                          by pointer
 * @param array<string, int>    $maskHits   replacements made so far, by mask name
 *
 * @throws RuntimeException when masking maps two distinct keys onto the same pointer
 */
function surveySpecFlatten(
    mixed $node,
    string $pointer,
    ?string $key,
    array &$leaves,
    array &$containers,
    array &$maskHits,
): void {
    $children = match (true) {
        $node instanceof stdClass => get_object_vars($node),
        is_array($node) => $node,
        default => null,
    };

    if ($children === null) {
        $leaf = is_string($node)
            ? surveySpecMask($node, $key === 'operationId', $maskHits)
            : $node;

        $leaves[$pointer] = (string) json_encode(
            $leaf,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );

        return;
    }

    if ($children === []) {
        $leaves[$pointer] = $node instanceof stdClass ? '{}' : '[]';

        return;
    }

    $containers[$pointer] = $node instanceof stdClass ? '{…}' : '[…]';
    $seen = [];

    foreach ($children as $childKey => $child) {
        $childKey = (string) $childKey;
        $segment = $node instanceof stdClass ? surveySpecMask($childKey, false, $maskHits) : $childKey;
        $childPointer = $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], $segment);

        if ($node instanceof stdClass && isset($seen[$segment])) {
            throw new RuntimeException(
                "masking collapsed two distinct keys onto {$childPointer}; the diff would hide one",
            );
        }

        $seen[$segment] = true;

        surveySpecFlatten($child, $childPointer, $childKey, $leaves, $containers, $maskHits);
    }
}

/**
 * Every pointer whose leaf differs between two decoded specs, in pointer order.
 *
 * @return array{
 *     leaves: int,
 *     differences: list<array{pointer: string, baseline: null|string, candidate: null|string}>,
 *     masked: array{baseline: array<string, int>, candidate: array<string, int>},
 * } `leaves` is the size of the pointer union, a `null` side means the pointer is absent there
 *
 * @throws RuntimeException when masking maps two distinct keys onto the same pointer
 */
function surveySpecDiffDocuments(mixed $baseline, mixed $candidate): array
{
    $baselineLeaves = $candidateLeaves = [];
    $baselineHits = $candidateHits = [];

    $baselineContainers = $candidateContainers = [];

    surveySpecFlatten($baseline, '', null, $baselineLeaves, $baselineContainers, $baselineHits);
    surveySpecFlatten($candidate, '', null, $candidateLeaves, $candidateContainers, $candidateHits);

    // An object and an array with the same children (`["a"]` against `{"0":"a"}`) have the same
    // leaves, so a container that changed kind is compared as one more leaf at its own pointer.
    foreach (array_intersect_key($baselineContainers, $candidateContainers) as $pointer => $kind) {
        if ($candidateContainers[$pointer] !== $kind) {
            $baselineLeaves[$pointer] = $kind;
            $candidateLeaves[$pointer] = $candidateContainers[$pointer];
        }
    }

    $pointers = array_keys($baselineLeaves + $candidateLeaves);
    sort($pointers, SORT_STRING);

    $differences = [];

    foreach ($pointers as $pointer) {
        $pointer = (string) $pointer;
        $before = $baselineLeaves[$pointer] ?? null;
        $after = $candidateLeaves[$pointer] ?? null;

        if ($before !== $after) {
            $differences[] = ['pointer' => $pointer, 'baseline' => $before, 'candidate' => $after];
        }
    }

    return [
        'leaves' => count($pointers),
        'differences' => $differences,
        'masked' => ['baseline' => $baselineHits, 'candidate' => $candidateHits],
    ];
}

/**
 * Read one spec document, telling a missing file from one that is not a JSON object.
 *
 * @return array{state: 'missing'|'ok'|'unreadable', document: mixed}
 */
function surveySpecLoad(string $path): array
{
    if (!is_file($path)) {
        return ['state' => 'missing', 'document' => null];
    }

    $document = json_decode((string) file_get_contents($path));

    return $document instanceof stdClass
        ? ['state' => 'ok', 'document' => $document]
        : ['state' => 'unreadable', 'document' => null];
}

/**
 * Provenance of a snapshot directory, from its manifest.json when it has one.
 *
 * @return array{
 *     directory: string,
 *     libraryCommit: null|string,
 *     generatedAt: null|string,
 *     trees: array<string, null|string>,
 * } `trees` maps each app with a recorded source tree to its fingerprint (null when clean)
 */
function surveySpecSnapshotInfo(string $directory): array
{
    $manifest = json_decode((string) @file_get_contents($directory . '/manifest.json'), true);
    $manifest = is_array($manifest) ? $manifest : [];
    $trees = [];

    foreach ((array) ($manifest['apps'] ?? []) as $app) {
        if (is_array($app) && is_string($app['name'] ?? null) && is_array($app['sourceTree'] ?? null)) {
            $fingerprint = $app['sourceTree']['fingerprint'] ?? null;
            $trees[$app['name']] = is_string($fingerprint) ? $fingerprint : null;
        }
    }

    return [
        'directory' => $directory,
        'libraryCommit' => is_string($manifest['libraryCommit'] ?? null) ? $manifest['libraryCommit'] : null,
        'generatedAt' => is_string($manifest['generatedAt'] ?? null) ? $manifest['generatedAt'] : null,
        'trees' => $trees,
    ];
}

/**
 * App directory names under a snapshot's `apps/`.
 *
 * @return list<string>
 */
function surveySpecApps(string $directory): array
{
    $names = [];

    foreach (glob($directory . '/apps/*', GLOB_ONLYDIR) ?: [] as $path) {
        $names[] = basename($path);
    }

    return $names;
}

/**
 * Diff every spec document of two snapshot directories.
 *
 * A document readable on one side only is one difference at the document root. A document that
 * is missing or unreadable on both sides cannot be compared and is reported under `notCompared`,
 * so an app that never generated is visible instead of counting as an unchanged one.
 *
 * @return array{
 *     baseline: array<string, mixed>,
 *     candidate: array<string, mixed>,
 *     warnings: list<string>,
 *     documents: list<array{app: string, variant: string, leaves: int, differing: int}>,
 *     notCompared: list<array{app: string, variant: string, reason: string}>,
 *     masked: array{baseline: array<string, int>, candidate: array<string, int>},
 *     leaves: int,
 *     differing: int,
 *     differences: list<array{app: string, variant: string, pointer: string, baseline: null|string, candidate: null|string}>,
 * }
 *
 * @throws RuntimeException when the directories are the same snapshot, or masking collapses keys
 */
function surveySpecDiffSnapshots(string $baselineDirectory, string $candidateDirectory): array
{
    $baseline = surveySpecSnapshotInfo($baselineDirectory);
    $candidate = surveySpecSnapshotInfo($candidateDirectory);

    if (realpath($baselineDirectory) === realpath($candidateDirectory)) {
        throw new RuntimeException('baseline and candidate are the same directory');
    }

    $warnings = [];

    if ($baseline['libraryCommit'] === null || $candidate['libraryCommit'] === null) {
        $warnings[] = 'a snapshot has no manifest.json: cannot tell which library commit it measured';
    } elseif ($baseline['libraryCommit'] === $candidate['libraryCommit']) {
        if ($baseline['generatedAt'] === $candidate['generatedAt']) {
            throw new RuntimeException(sprintf(
                'both snapshots are the same corpus run (library %s, generated %s): '
                . 'the candidate run did not finish or was never snapshotted',
                $baseline['libraryCommit'],
                (string) $baseline['generatedAt'],
            ));
        }

        $warnings[] = sprintf(
            'both snapshots measured library %s: this compares two runs of the same code, '
            . 'not a candidate against a baseline',
            $baseline['libraryCommit'],
        );
    }

    foreach ($baseline['trees'] as $app => $fingerprint) {
        if (array_key_exists($app, $candidate['trees']) && $candidate['trees'][$app] !== $fingerprint) {
            $warnings[] = "{$app}: the app source tree differs between the snapshots, "
                . 'so its differences may come from the app and not from the library';
        }
    }

    $apps = array_values(array_unique([
        ...surveySpecApps($baselineDirectory),
        ...surveySpecApps($candidateDirectory),
    ]));
    sort($apps, SORT_STRING);

    $documents = $notCompared = $differences = [];
    $masked = ['baseline' => [], 'candidate' => []];

    foreach ($apps as $app) {
        foreach (SURVEY_SPEC_VARIANTS as $variant) {
            $before = surveySpecLoad("{$baselineDirectory}/apps/{$app}/{$variant}");
            $after = surveySpecLoad("{$candidateDirectory}/apps/{$app}/{$variant}");

            if ($before['state'] !== 'ok' && $after['state'] !== 'ok') {
                $notCompared[] = [
                    'app' => $app,
                    'variant' => $variant,
                    'reason' => "baseline {$before['state']}, candidate {$after['state']}",
                ];

                continue;
            }

            if ($before['state'] !== 'ok' || $after['state'] !== 'ok') {
                $documents[] = ['app' => $app, 'variant' => $variant, 'leaves' => 1, 'differing' => 1];
                $differences[] = [
                    'app' => $app,
                    'variant' => $variant,
                    'pointer' => '',
                    'baseline' => "(document {$before['state']})",
                    'candidate' => "(document {$after['state']})",
                ];

                continue;
            }

            $diff = surveySpecDiffDocuments($before['document'], $after['document']);

            $documents[] = [
                'app' => $app,
                'variant' => $variant,
                'leaves' => $diff['leaves'],
                'differing' => count($diff['differences']),
            ];

            foreach ($diff['differences'] as $difference) {
                $differences[] = ['app' => $app, 'variant' => $variant, ...$difference];
            }

            foreach (['baseline', 'candidate'] as $side) {
                foreach ($diff['masked'][$side] as $name => $count) {
                    $masked[$side][$name] = ($masked[$side][$name] ?? 0) + $count;
                }
            }
        }
    }

    unset($baseline['trees'], $candidate['trees']);

    return [
        'baseline' => $baseline,
        'candidate' => $candidate,
        'warnings' => $warnings,
        'documents' => $documents,
        'notCompared' => $notCompared,
        'masked' => $masked,
        'leaves' => array_sum(array_column($documents, 'leaves')),
        'differing' => count($differences),
        'differences' => $differences,
    ];
}

/**
 * Render a snapshot diff as the plain-text report.
 *
 * @param array<string, mixed> $result a surveySpecDiffSnapshots() result
 */
function surveySpecRender(array $result): string
{
    $lines = [];

    foreach (['baseline', 'candidate'] as $side) {
        $lines[] = sprintf(
            '%-10s %s  (library %s, generated %s)',
            $side . ':',
            $result[$side]['directory'],
            $result[$side]['libraryCommit'] ?? 'unknown',
            $result[$side]['generatedAt'] ?? 'unknown',
        );
    }

    foreach ($result['warnings'] as $warning) {
        $lines[] = 'warn: ' . $warning;
    }

    $lines[] = '';

    foreach ($result['differences'] as $difference) {
        $lines[] = sprintf(
            '%s  %s  %s',
            $difference['app'],
            $difference['variant'],
            $difference['pointer'] === '' ? '(document)' : $difference['pointer'],
        );
        $lines[] = '    - ' . ($difference['baseline'] ?? '(absent)');
        $lines[] = '    + ' . ($difference['candidate'] ?? '(absent)');
    }

    if ($result['differences'] !== []) {
        $lines[] = '';
    }

    $lines[] = 'per document (differing leaves of leaves compared):';

    foreach ($result['documents'] as $document) {
        $lines[] = sprintf(
            '  %-18s %-26s %d of %d',
            $document['app'],
            $document['variant'],
            $document['differing'],
            $document['leaves'],
        );
    }

    foreach ($result['notCompared'] as $document) {
        $lines[] = sprintf(
            '  %-18s %-26s NOT COMPARED (%s)',
            $document['app'],
            $document['variant'],
            $document['reason'],
        );
    }

    $lines[] = '';

    foreach (array_keys(SURVEY_SPEC_MASKS) as $name) {
        $lines[] = sprintf(
            'masked %s: %d in baseline, %d in candidate',
            $name,
            $result['masked']['baseline'][$name] ?? 0,
            $result['masked']['candidate'][$name] ?? 0,
        );
    }

    $lines[] = sprintf(
        'documents compared: %d, not compared: %d',
        count($result['documents']),
        count($result['notCompared']),
    );
    $lines[] = sprintf('differing leaves: %d of %d', $result['differing'], $result['leaves']);

    return implode("\n", $lines) . "\n";
}

/**
 * Positive controls: each mask hides only its own churn, and each target shape is detected.
 *
 * @return list<string> one message per failed check, empty when all pass
 */
function surveySpecSelfTest(): array
{
    $failures = [];
    $checks = 0;

    /** @param list<string> $expectedPointers */
    $expect = static function (
        string $label,
        string $baseline,
        string $candidate,
        array $expectedPointers,
    ) use (&$failures, &$checks): void {
        $checks++;
        $diff = surveySpecDiffDocuments(json_decode($baseline), json_decode($candidate));
        $pointers = array_column($diff['differences'], 'pointer');

        if ($pointers !== $expectedPointers) {
            $failures[] = sprintf(
                '%s: expected [%s], got [%s]',
                $label,
                implode(', ', $expectedPointers),
                implode(', ', $pointers),
            );
        }

        printf("  %s %s\n", $pointers === $expectedPointers ? 'ok  ' : 'FAIL', $label);
    };

    $path = static fn(string $key, string $operationId): string => (string) json_encode(
        ['paths' => [$key => ['post' => ['operationId' => $operationId]]]],
    );

    // region Livewire hash
    $expect(
        'livewire hash in a path key and its operationId slug is masked',
        $path('/livewire-0a1b2c3d/update', 'post_livewire_0a1b2c3d_update'),
        $path('/livewire-9f8e7d6c/update', 'post_livewire_9f8e7d6c_update'),
        [],
    );
    $expect(
        'livewire hash in a string value is masked',
        '{"servers":[{"url":"/livewire-0a1b2c3d/livewire.js"}]}',
        '{"servers":[{"url":"/livewire-9f8e7d6c/livewire.js"}]}',
        [],
    );
    $expect(
        'a change beside a masked livewire hash in a key is reported',
        $path('/livewire-0a1b2c3d/update', 'x'),
        $path('/livewire-9f8e7d6c/upload', 'x'),
        ['/paths/~1livewire-<hash>~1update/post/operationId', '/paths/~1livewire-<hash>~1upload/post/operationId'],
    );
    $expect(
        'a change beside a masked livewire hash in a value is reported',
        '{"servers":[{"url":"/livewire-0a1b2c3d/livewire.js"}]}',
        '{"servers":[{"url":"/livewire-9f8e7d6c/livewire.min.js"}]}',
        ['/servers/0/url'],
    );
    $expect(
        'a change beside a masked livewire hash in an operationId is reported',
        $path('/x', 'post_livewire_0a1b2c3d_update'),
        $path('/x', 'put_livewire_9f8e7d6c_update'),
        ['/paths/~1x/post/operationId'],
    );
    $expect(
        'a livewire word that is not a hash is not masked',
        '{"tags":["livewire-component"],"x":"livewire_defaced"}',
        '{"tags":["livewire-components"],"x":"livewire_deface"}',
        ['/tags/0', '/x'],
    );
    // endregion

    // region Generated operationId suffix
    $expect(
        'generated operationId suffix is masked in both spellings',
        '{"a":{"operationId":"api.generated_AbCdEfGh12345678"},"b":{"operationId":"generated::AbCdEfGh12345678.get"}}',
        '{"a":{"operationId":"api.generated_ZyXwVuTs87654321"},"b":{"operationId":"generated::ZyXwVuTs87654321.get"}}',
        [],
    );
    $expect(
        'a change beside a masked generated suffix is reported',
        '{"a":{"operationId":"api.generated_AbCdEfGh12345678"}}',
        '{"a":{"operationId":"web.generated_ZyXwVuTs87654321"}}',
        ['/a/operationId'],
    );
    $expect(
        'a generated-looking token outside an operationId is not masked',
        '{"a":{"description":"generated_AbCdEfGh12345678"}}',
        '{"a":{"description":"generated_ZyXwVuTs87654321"}}',
        ['/a/description'],
    );
    $expect(
        'a generated token of another length is not masked',
        '{"a":{"operationId":"generated_AbCdEfGh1234567"}}',
        '{"a":{"operationId":"generated_ZyXwVuTs8765432"}}',
        ['/a/operationId'],
    );
    // endregion

    // region Target shapes
    $schema = static fn(string $body): string => '{"components":{"schemas":{"A":{"properties":{"id":'
        . $body . '}}}}}';
    $id = '/components/schemas/A/properties/id';

    $expect('identical documents have no difference', $schema('{"type":"integer"}'), $schema('{"type":"integer"}'), []);
    $expect(
        'a removed keyword is reported',
        $schema('{"type":"integer","minimum":0}'),
        $schema('{"type":"integer"}'),
        [$id . '/minimum'],
    );
    $expect(
        'a changed keyword value is reported',
        $schema('{"type":"integer"}'),
        $schema('{"type":"string"}'),
        [$id . '/type'],
    );
    $expect(
        'absent against an empty array is reported',
        $schema('{"format":"x"}'),
        $schema('{"format":"x","type":[]}'),
        [$id . '/type'],
    );
    $expect(
        'an empty object against an empty array is reported',
        $schema('{"properties":{}}'),
        $schema('{"properties":[]}'),
        [$id . '/properties'],
    );
    $expect(
        'a list that became an object with the same members is reported',
        $schema('{"enum":["a","b"]}'),
        $schema('{"enum":{"0":"a","1":"b"}}'),
        [$id . '/enum'],
    );
    $expect(
        'an object that became a list is reported at every level it happens',
        '{"a":{"0":{"0":"x"}},"b":{"k":1}}',
        '{"a":[["x"]],"b":{"k":1}}',
        ['/a', '/a/0'],
    );
    $expect(
        'an emptied container is reported',
        $schema('{"enum":["a"]}'),
        $schema('{"enum":[]}'),
        [$id . '/enum', $id . '/enum/0'],
    );
    $expect(
        'scalar types are not juggled',
        '{"a":1,"b":0,"c":null,"d":"1.0"}',
        '{"a":"1","b":false,"c":"","d":1.0}',
        ['/a', '/b', '/c', '/d'],
    );
    $expect('an integer against a float is reported', '{"a":1,"b":100}', '{"a":1.0,"b":1e2}', ['/a', '/b']);
    $expect('null against absent is reported', '{"a":{"x":null}}', '{"a":{"y":1}}', ['/a/x', '/a/y']);
    $expect(
        'numeric and special keys keep distinct pointers',
        '{"responses":{"200":{"a/b":1,"a~b":1,"":1}}}',
        '{"responses":{"200":{"a/b":2,"a~b":2,"":2}}}',
        ['/responses/200/', '/responses/200/a~0b', '/responses/200/a~1b'],
    );
    // endregion

    $checks++;

    try {
        surveySpecDiffDocuments(
            json_decode('{"/livewire-0a1b2c3d/x":1,"/livewire-9f8e7d6c/x":2}'),
            json_decode('{}'),
        );
        $failures[] = 'two keys collapsing under a mask must be refused, not merged';
        echo "  FAIL two keys collapsing under a mask are refused\n";
    } catch (RuntimeException) {
        echo "  ok   two keys collapsing under a mask are refused\n";
    }

    $checks++;
    $masked = surveySpecDiffDocuments(
        json_decode($path('/livewire-0a1b2c3d/update', 'api.generated_AbCdEfGh12345678')),
        json_decode('{}'),
    )['masked']['baseline'];
    $counted = $masked === ['livewire-hash' => 1, 'generated-operation-id' => 1];

    if (!$counted) {
        $failures[] = 'mask hits are not counted: ' . json_encode($masked);
    }

    printf("  %s mask hits are counted\n", $counted ? 'ok  ' : 'FAIL');

    printf("%d checks, %d failed\n", $checks, count($failures));

    return $failures;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    $arguments = array_slice($argv, 1);

    if ($arguments === ['--self-test']) {
        exit(surveySpecSelfTest() === [] ? 0 : 1);
    }

    $json = in_array('--json', $arguments, true);
    $directories = array_values(array_filter(
        $arguments,
        static fn(string $argument): bool => !str_starts_with($argument, '--'),
    ));

    if (count($directories) !== 2 || count($arguments) !== 2 + (int) $json) {
        fwrite(STDERR, "usage: specdiff.php <baseline-dir> <candidate-dir> [--json]\n");
        fwrite(STDERR, "       specdiff.php --self-test\n");

        exit(2);
    }

    foreach ($directories as $directory) {
        if (!is_dir($directory . '/apps')) {
            fwrite(STDERR, "specdiff.php: {$directory} has no apps/ directory: not a snapshot\n");

            exit(2);
        }
    }

    try {
        $result = surveySpecDiffSnapshots($directories[0], $directories[1]);
    } catch (RuntimeException $exception) {
        fwrite(STDERR, 'specdiff.php: ' . $exception->getMessage() . "\n");

        exit(2);
    }

    echo $json
        ? json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
        : surveySpecRender($result);

    if ($result['documents'] === []) {
        fwrite(STDERR, "specdiff.php: no document could be compared, so this is not a clean result\n");

        exit(2);
    }

    exit($result['differing'] > 0 ? 1 : 0);
}
