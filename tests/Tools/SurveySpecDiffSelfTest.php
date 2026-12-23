<?php

declare(strict_types=1);

/**
 * The spec diff's own positive controls, run as part of the tooling suite.
 *
 * The survey gate trusts this script to report every changed leaf and to hide nothing except
 * per-boot churn. Its controls live beside the masks they check, so running them here is what
 * turns a broken mask into a red build instead of a quietly blind gate.
 */
it('passes every positive control of the spec diff', function (): void {
    $script = __DIR__ . '/../../tools/survey/specdiff.php';

    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' --self-test 2>&1', $output, $exitCode);

    $summary = (string) end($output);

    expect($exitCode)->toBe(0, implode("\n", $output))
        ->and($summary)->toMatch('/^\d+ checks, 0 failed$/')
        ->and((int) $summary)->toBeGreaterThan(0);
});
