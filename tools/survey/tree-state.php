<?php

declare(strict_types=1);

/**
 * Consumer-app source-tree state: which generation-relevant files differ from the pinned commit.
 *
 * Layer A is defined on unmodified source, but annotation scratch from a lift stays in the app
 * tree until someone resets it. surveyTreeState() is the shared read behind both the corpus.sh
 * pre-flight (which refuses a dirty tree) and the per-app `sourceTree` record in manifest.json.
 *
 * Only paths that can change a generated spec are inspected, so caches, sqlite files, `.env` and
 * build output never trip the guard. Files the harness itself writes there are excluded: the
 * published package config, plus whatever an app's bootstrap declares in `bootstrapWrites`.
 *
 * Usage: php tree-state.php <corpus.json> <workspace> [<only-app>]
 * Exit:  0 every inspected tree is clean, 3 at least one is dirty, 2 usage or unreadable corpus.
 */
const SURVEY_SOURCE_PATHS = ['app', 'src', 'routes', 'config'];

const SURVEY_HARNESS_WRITES = ['config/openapi.php'];

const SURVEY_TREE_DIRTY_EXIT = 3;

/**
 * The paths inspected for one corpus app, and the harness-written files excluded from them.
 *
 * @param array<string, mixed> $app a corpus.json app entry
 *
 * @return array{sourcePaths: list<string>, harnessWrites: list<string>}
 */
function surveyTreePolicy(array $app): array
{
    $strings = static fn(mixed $value): array => array_values(array_filter(
        is_array($value) ? $value : [],
        static fn(mixed $item): bool => is_string($item) && $item !== '',
    ));

    return [
        'sourcePaths' => array_values(array_unique([
            ...SURVEY_SOURCE_PATHS,
            ...$strings($app['sourcePaths'] ?? null),
        ])),
        'harnessWrites' => array_values(array_unique([
            ...SURVEY_HARNESS_WRITES,
            ...$strings($app['bootstrapWrites'] ?? null),
        ])),
    ];
}

/**
 * Modified, deleted and untracked files under the source paths of a cloned app.
 *
 * The fingerprint hashes each dirty path with its status and current content, so two runs carry
 * the same fingerprint exactly when they measured the same modified tree.
 *
 * @param list<string> $sourcePaths   repo-relative paths that can affect generation
 * @param list<string> $harnessWrites repo-relative files the harness writes, never counted
 *
 * @return null|array{dirtyFiles: int, fingerprint: null|string, paths: list<string>} null for
 *                                                                                    a directory that is not a git checkout
 */
function surveyTreeState(string $repository, array $sourcePaths, array $harnessWrites): ?array
{
    if (!is_dir($repository . '/.git') && !is_file($repository . '/.git')) {
        return null;
    }

    $git = 'git --no-optional-locks -C ' . escapeshellarg($repository);

    exec($git . ' rev-parse --git-dir 2>/dev/null', $ignored, $exitCode);

    if ($exitCode !== 0) {
        return null;
    }

    // NUL-separated records keep paths with spaces or quotes intact.
    $output = (string) shell_exec(sprintf(
        '%s status --porcelain=v1 -z --untracked-files=all -- %s 2>/dev/null',
        $git,
        implode(' ', array_map(escapeshellarg(...), $sourcePaths)),
    ));

    $records = explode("\0", $output);
    $statuses = [];

    for ($index = 0; $index < count($records); $index++) {
        $record = $records[$index];

        if (strlen($record) < 4) {
            continue;
        }

        $status = substr($record, 0, 2);
        $path = substr($record, 3);

        // A rename or copy record is followed by its original path as a separate field.
        if ($status[0] === 'R' || $status[0] === 'C') {
            $index++;
        }

        if (!in_array($path, $harnessWrites, true)) {
            $statuses[$path] = $status;
        }
    }

    ksort($statuses, SORT_STRING);

    if ($statuses === []) {
        return ['dirtyFiles' => 0, 'fingerprint' => null, 'paths' => []];
    }

    $hash = hash_init('sha256');

    foreach ($statuses as $path => $status) {
        $file = $repository . '/' . $path;
        $content = is_file($file) ? (string) hash_file('sha256', $file) : 'absent';

        hash_update($hash, $path . "\0" . $status . "\0" . $content . "\n");
    }

    return [
        'dirtyFiles' => count($statuses),
        'fingerprint' => hash_final($hash),
        'paths' => array_map(strval(...), array_keys($statuses)),
    ];
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    $corpusPath = $argv[1] ?? null;
    $workspace = $argv[2] ?? null;
    $only = $argv[3] ?? '';

    if ($corpusPath === null || $workspace === null) {
        fwrite(STDERR, "usage: tree-state.php <corpus.json> <workspace> [<only-app>]\n");

        exit(2);
    }

    $corpus = json_decode((string) @file_get_contents($corpusPath), true);

    if (!is_array($corpus['apps'] ?? null)) {
        fwrite(STDERR, "tree-state.php: cannot read corpus apps from {$corpusPath}\n");

        exit(2);
    }

    $shown = 5;
    $dirtyApps = 0;

    foreach ($corpus['apps'] as $app) {
        $name = (string) ($app['name'] ?? '');

        if ($name === '' || ($only !== '' && $name !== $only)) {
            continue;
        }

        $policy = surveyTreePolicy($app);
        $state = surveyTreeState(
            $workspace . '/apps/' . $name . '/repo',
            $policy['sourcePaths'],
            $policy['harnessWrites'],
        );

        // Not cloned yet: setup.sh will produce a pristine tree.
        if ($state === null || $state['dirtyFiles'] === 0) {
            continue;
        }

        $dirtyApps++;

        fwrite(STDERR, sprintf(
            "  %s: %d modified or untracked file(s) under %s\n",
            $name,
            $state['dirtyFiles'],
            implode(', ', $policy['sourcePaths']),
        ));

        foreach (array_slice($state['paths'], 0, $shown) as $path) {
            fwrite(STDERR, "      {$path}\n");
        }

        if ($state['dirtyFiles'] > $shown) {
            fwrite(STDERR, sprintf("      (+%d more)\n", $state['dirtyFiles'] - $shown));
        }
    }

    exit($dirtyApps > 0 ? SURVEY_TREE_DIRTY_EXIT : 0);
}
