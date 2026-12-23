<?php

declare(strict_types=1);

use Radiergummi\OpenApi\Tests\Fixtures\Survey\Classifier\ResponseHelperController;
use Radiergummi\OpenApi\Tests\TestCase;

require_once __DIR__ . '/../../tools/survey/classify.php';
require_once __DIR__ . '/../../tools/survey/typedness.php';
require_once __DIR__ . '/../Fixtures/survey/classifier/ResponseHelperController.php';

uses(TestCase::class);

/**
 * Classify one fixture action the way classify.php does for a route, with the library's readers
 * taken from the application container.
 *
 * @return array{shape: string, returnType: string}
 */
function survey_classifier_record(string $action, bool $withLibraryReaders = true): array
{
    $method = new ReflectionMethod(ResponseHelperController::class, $action);

    return [
        'shape' => classify_actionShape(
            $method,
            $withLibraryReaders ? ClassifyLibraryReaders::fromContainer(app()) : null,
        ),
        'returnType' => (string) $method->getReturnType(),
    ];
}

it('labels a body-less same-class helper by the status the library reads from it', function (
    string $action,
    string $shape,
): void {
    expect(survey_classifier_record($action)['shape'])->toBe($shape);
})->with([
    'helper default status' => ['destroy', 'same-class helper (no content, 204)'],
    'accepted helper' => ['queue', 'same-class helper (no content, 202)'],
    'accepted helper through a header chain' => ['queueWithHeader', 'same-class helper (no content, 202)'],
    'aliased constant at the call site' => ['queueWithExplicitStatus', 'same-class helper (no content, 202)'],
]);

it('keeps the generic label for a helper the library refuses to read', function (
    string $action,
    string $shape,
): void {
    $record = survey_classifier_record($action);

    expect($record['shape'])->toBe($shape)
        ->and(survey_isNoContentShape($record['shape'], $record['returnType']))->toBeFalse();
})->with([
    'delegating helper' => ['queueByDelegation', '->acceptedbydelegation() chain'],
    'helper reached through a variable' => ['queueThroughVariable', '->accepted() chain (via $var)'],
    'body-bearing helper' => ['queueWithBody', '->acceptedwithbody() chain'],
    'body-mutating chain at the call site' => ['queueThenMutated', '->setcontent() chain'],
    'non-success status' => ['retired', '->gone() chain'],
    'helper longer than the statement window' => ['queueUnlessFound', '->acceptedunlessfound() chain'],
]);

it('leaves the labels of other shapes untouched', function (): void {
    expect(survey_classifier_record('plainNoContent')['shape'])->toBe('response()->noContent()');
});

it('falls back to the generic chain label when the app has no library helper reader', function (): void {
    expect(survey_classifier_record('queue', withLibraryReaders: false)['shape'])->toBe('->accepted() chain');
});

it('scores an accepted-helper operation as correctly empty, not genuinely missing', function (): void {
    // The library documents a contentless 202 here. The status alone proves nothing (a 202 may
    // carry a body), so only the classification can credit it.
    $operation = ['responses' => ['202' => ['description' => 'Accepted']]];

    $classified = survey_operationOutcome($operation, 'post', [], survey_classifier_record('queue'));
    $stale = survey_operationOutcome($operation, 'post', [], [
        'shape' => '->accepted() chain',
        'returnType' => 'Illuminate\Http\Response',
    ]);
    $unclassified = survey_operationOutcome($operation, 'post', [], null);

    expect($classified['response'])->toBe('correctlyEmpty')
        ->and($stale['response'])->toBe('genuinelyMissing')
        ->and($unclassified['response'])->toBe('genuinelyMissing');
});

it('scores an operation whose helper is longer than the statement window as genuinely missing', function (): void {
    // The library withdraws the status it cannot prove and falls back to a contentless 200.
    $fallback = ['responses' => ['200' => ['description' => 'OK']]];
    $noContent = ['responses' => ['204' => ['description' => 'No Content']]];

    expect(survey_operationOutcome($fallback, 'post', [], survey_classifier_record('queueUnlessFound'))['response'])
        ->toBe('genuinelyMissing')
        ->and(survey_operationOutcome($noContent, 'delete', [], survey_classifier_record('destroy'))['response'])
        ->toBe('correctlyEmpty');
});

it('moves accepted-helper operations out of genuinelyMissing in the metrics and the typedness split', function (): void {
    $spec = ['paths' => [
        '/api/jobs' => ['post' => ['responses' => ['202' => ['description' => 'Accepted']]]],
        '/api/jobs/{job}' => ['delete' => ['responses' => ['204' => ['description' => 'No Content']]]],
        '/api/jobs/{job}/retry' => ['post' => ['responses' => ['200' => ['description' => 'OK']]]],
    ]];
    $classification = [
        ['uri' => '/api/jobs', 'verb' => 'post', ...survey_classifier_record('queue')],
        ['uri' => '/api/jobs/{job}', 'verb' => 'delete', ...survey_classifier_record('destroy')],
        ['uri' => '/api/jobs/{job}/retry', 'verb' => 'post', ...survey_classifier_record('queueByDelegation')],
    ];
    $run = ['generateExit' => 0, 'lintExit' => 0, 'generateStderr' => false, 'bootOutcome' => 'booted'];

    $metrics = surveyMetrics($spec, ['findings' => []], $run, '/api', null, $classification);
    $typedness = typednessMetrics($spec, $classification, '/api');

    expect($metrics['responseCoverage']['correctlyEmpty'])->toBe(2)
        ->and($metrics['responseCoverage']['genuinelyMissing'])->toBe(1)
        ->and($metrics['responseCoverage']['genuinelyMissingByShape'])
        ->toBe(['->acceptedbydelegation() chain' => 1])
        ->and($typedness['correctlyEmptyActions'])->toBe(2)
        ->and($typedness['dynamicActions'])->toBe(1);
});

it('writes the helper label through the one function the scorers match on', function (): void {
    expect(survey_sameClassHelperShape(202))->toBe('same-class helper (no content, 202)')
        ->and(survey_isNoContentShape(survey_sameClassHelperShape(202), ''))->toBeTrue()
        ->and(typedness_shape_class(survey_sameClassHelperShape(202)))->toBe('no-content');
});

it('classifies helper returns when run as a script against a booted app', function (): void {
    // The script takes the library's readers from the app it boots, so only a real run proves that
    // lookup. The stand-in app is a Testbench application reusing this checkout's vendor directory.
    $root = dirname(__DIR__, 2);
    $appDirectory = sys_get_temp_dir() . '/survey-classify-' . bin2hex(random_bytes(6));
    mkdir("$appDirectory/vendor", 0o777, true);
    mkdir("$appDirectory/bootstrap", 0o777, true);

    file_put_contents(
        "$appDirectory/vendor/autoload.php",
        sprintf("<?php\n\nreturn require %s;\n", var_export("$root/vendor/autoload.php", true)),
    );
    file_put_contents("$appDirectory/bootstrap/app.php", sprintf(
        <<<'PHP'
            <?php

            require_once %s;

            use Radiergummi\OpenApi\Tests\Fixtures\Survey\Classifier\ResponseHelperController;

            return Orchestra\Testbench\Foundation\Application::create(
                resolvingCallback: static function ($app): void {
                    $router = $app->make('router');
                    $router->post('/api/jobs', [ResponseHelperController::class, 'queue']);
                    $router->delete('/api/jobs/{job}', [ResponseHelperController::class, 'destroy']);
                    $router->get('/web/jobs', [ResponseHelperController::class, 'destroy']);
                },
            );
            PHP,
        var_export("$root/tests/Fixtures/survey/classifier/ResponseHelperController.php", true),
    ));

    $command = escapeshellarg(PHP_BINARY)
        . ' ' . escapeshellarg("$root/tools/survey/classify.php")
        . ' ' . escapeshellarg($appDirectory) . ' --prefix=/api 2>/dev/null';

    exec($command, $output, $exit);

    unlink("$appDirectory/vendor/autoload.php");
    unlink("$appDirectory/bootstrap/app.php");
    rmdir("$appDirectory/vendor");
    rmdir("$appDirectory/bootstrap");
    rmdir($appDirectory);

    /** @var list<array{uri: string, verb: string, shape: string}> $records */
    $records = json_decode(implode("\n", $output), true);
    $shapes = array_column($records, 'shape', 'uri');

    expect($exit)->toBe(0)
        ->and($shapes)->toBe([
            '/api/jobs' => 'same-class helper (no content, 202)',
            '/api/jobs/{job}' => 'same-class helper (no content, 204)',
        ]);
});
