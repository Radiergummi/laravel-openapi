<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Radiergummi\OpenApi\Contracts\Registry\PrimaryResponseResolver;
use Radiergummi\OpenApi\Registry\OpenApiRegistry;
use Radiergummi\OpenApi\Routing\ActionDescriptor;
use Radiergummi\OpenApi\Tests\TestCase;

require_once __DIR__ . '/../../tools/survey/classify.php';

uses(TestCase::class);

/*
 * The drift guard between the library's response readers and the survey classifier.
 *
 * It replays every controller fixture the library's own tests use through the library's registered
 * primary-response resolvers and through the classifier, and compares the two. Teaching the library
 * a new contentless return shape means adding a controller fixture for it, which this sweep picks
 * up by itself: if the classifier cannot label that shape as no-content, the test fails.
 */

/**
 * Source shapes that write a body the library drops only because the status forbids content.
 *
 * They are body-less by status and never by shape, so the classifier must keep calling them
 * body-bearing; the scorer's 204/205 rule is what credits them. Adding a label here is a decision
 * that a shape can only ever be contentless at 204/205: a shape that can be contentless at any
 * other status needs a no-content label in the classifier instead.
 */
const SURVEY_PARITY_STATUS_CARRIED_SHAPES = [
    'new JsonResponse(...)',
    'response()->json([array literal])',
    'response()->json(<non-literal>)',
    '->setstatuscode() chain',
];

/**
 * Every concrete, loadable class declared in the library's top-level controller fixtures.
 *
 * @return list<class-string>
 */
function survey_parity_fixtureControllers(): array
{
    $parser = (new ParserFactory())->createForHostVersion();
    $classes = [];

    foreach (glob(__DIR__ . '/../Fixtures/*Controller*.php') ?: [] as $file) {
        $statements = $parser->parse((string) file_get_contents($file)) ?? [];
        $resolved = (new NodeTraverser(new NameResolver()))->traverse($statements);

        foreach ((new NodeFinder())->findInstanceOf($resolved, Class_::class) as $class) {
            $name = $class->namespacedName?->toString();

            if ($name !== null && !$class->isAbstract() && class_exists($name)) {
                $classes[] = $name;
            }
        }
    }

    return $classes;
}

/**
 * The contentless 2xx status the library documents for an action, or null when it documents a
 * body or nothing at all.
 *
 * @param ReflectionClass<object> $controller
 */
function survey_parity_libraryContentlessStatus(ReflectionClass $controller, ReflectionMethod $method): ?string
{
    $descriptor = new ActionDescriptor(
        route: new Route(['GET'], '/parity', [$controller->getName(), $method->getName()]),
        controller: $controller,
        method: $method,
        summary: null,
        description: null,
    );

    foreach (app(OpenApiRegistry::class)->primaryResponseResolvers as $resolverClass) {
        $resolver = app($resolverClass);
        assert($resolver instanceof PrimaryResponseResolver);

        $response = $resolver->resolvePrimaryResponse($descriptor)?->response;

        if ($response === null) {
            continue;
        }

        /** @var array{response?: int|string, content?: array<string, mixed>} $document */
        $document = json_decode(json_encode($response, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $status = (string) ($document['response'] ?? '');

        return ($document['content'] ?? []) === [] && preg_match('/^2\d\d$/', $status) === 1 ? $status : null;
    }

    return null;
}

it('never lets an operation the library documents as contentless score as genuinely missing', function (): void {
    $readers = ClassifyLibraryReaders::fromContainer(app());
    $divergent = [];
    $compared = 0;
    $comparedByClassificationAlone = 0;
    $helperShapes = 0;

    expect($readers)->not->toBeNull();

    foreach (survey_parity_fixtureControllers() as $class) {
        $controller = new ReflectionClass($class);

        foreach ($controller->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (
                $method->getDeclaringClass()->getName() !== $class
                || $method->isConstructor()
                || $method->isStatic()
                || $method->isAbstract()
            ) {
                continue;
            }

            $status = survey_parity_libraryContentlessStatus($controller, $method);

            if ($status === null) {
                continue;
            }

            $compared++;
            $shape = classify_actionShape($method, $readers);
            $returnType = (string) $method->getReturnType();
            $outcome = survey_operationOutcome(
                ['responses' => [$status => ['description' => 'contentless']]],
                'get',
                [],
                ['shape' => $shape, 'returnType' => $returnType],
            );
            $classifiedNoContent = survey_isNoContentShape($shape, $returnType);
            $statusCarried = in_array($shape, SURVEY_PARITY_STATUS_CARRIED_SHAPES, true)
                && in_array($status, ['204', '205'], true);

            $comparedByClassificationAlone += in_array($status, ['204', '205'], true) ? 0 : 1;
            $helperShapes += str_starts_with($shape, SURVEY_SAME_CLASS_HELPER_SHAPE_PREFIX) ? 1 : 0;

            // The second clause is stricter than the scorer on purpose: a 204 would hide a shape
            // the classifier does not know, and its 202 sibling in a real app would then be
            // reported as missing. Only the shapes named above may lean on the status.
            if ($outcome['response'] === 'genuinelyMissing' || (!$classifiedNoContent && !$statusCarried)) {
                $divergent[] = sprintf(
                    '%s::%s documents a contentless %s, but classifies as "%s"',
                    $class,
                    $method->getName(),
                    $status,
                    $shape,
                );
            }
        }
    }

    expect($divergent)->toBe(
        [],
        "The library documents these fixture actions as contentless, but tools/survey/classify.php\n"
        . "does not label them as a no-content shape, so the survey would under-report them.\n"
        . "Teach classify.php the shape (or, for a body the status alone strips, add its label to\n"
        . 'SURVEY_PARITY_STATUS_CARRIED_SHAPES).',
    );

    // Guard the sweep itself against going vacuous: it must reach the fixtures, including ones only
    // the classification can credit and ones read through the same-class helper.
    expect($compared)->toBeGreaterThanOrEqual(20)
        ->and($comparedByClassificationAlone)->toBeGreaterThanOrEqual(1)
        ->and($helperShapes)->toBeGreaterThanOrEqual(1);
});

it('never calls a helper return no-content when the library does not document it as contentless', function (): void {
    // The converse, for the one label that is derived from a library read: it must not credit an
    // action as correctly empty that the library itself did not resolve.
    $readers = ClassifyLibraryReaders::fromContainer(app());
    $overclaimed = [];
    $helperShapes = 0;

    foreach (survey_parity_fixtureControllers() as $class) {
        $controller = new ReflectionClass($class);

        foreach ($controller->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $class || $method->isAbstract()) {
                continue;
            }

            $shape = classify_actionShape($method, $readers);

            if (!str_starts_with($shape, SURVEY_SAME_CLASS_HELPER_SHAPE_PREFIX)) {
                continue;
            }

            $helperShapes++;
            $status = survey_parity_libraryContentlessStatus($controller, $method);

            if ($status === null || $shape !== survey_sameClassHelperShape((int) $status)) {
                $overclaimed[] = sprintf('%s::%s classifies as "%s"', $class, $method->getName(), $shape);
            }
        }
    }

    expect($helperShapes)->toBeGreaterThanOrEqual(1)
        ->and($overclaimed)->toBe([]);
});
