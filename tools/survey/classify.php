<?php

declare(strict_types=1);

/**
 * Per-route action return-shape classifier (app-context, deterministic).
 *
 * Boots a consumer app, enumerates its routes under an API prefix, reflects each controller action,
 * and labels the action's return EXPRESSION with a source-shape string. This is the signal the
 * generated spec cannot carry: whether an empty 2xx is *correctly* empty (a void/no-content action)
 * or a *give-up* empty (the action returns a body the generator could not resolve). metrics.php joins
 * these shapes with the spec's substantive-ness to produce the three-way responseCoverage breakdown
 * (#413). It does NOT decide substantive-ness — only the source shape.
 *
 * Coupled edit site: the library's body-scan readers (`src/Plugins/Core/Resolvers/
 * InlineJsonResponseResolver.php` and `src/Plugins/Core/Support/SameClassResponseHelperReader.php`).
 * The same-class helper read is not restated here: it calls the library's own reader, loaded from
 * the consumer app's autoloader, so it cannot drift. The remaining labels are matched by hand, and
 * `tests/Tools/SurveyClassifierParityTest.php` fails when the library documents a contentless
 * response that these labels would let the scorer report as `genuinelyMissing`.
 *
 * Emits a JSON array of {uri, verb, action, returnType, shape} records to stdout.
 *
 * Usage: php classify.php <repo-dir> [--prefix=/api] > classify.json
 *   <repo-dir> is the consumer app root (must have vendor/ + bootstrap/app.php).
 */

use Illuminate\Contracts\Container\Container;
use Illuminate\Routing\Route;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Closure as ClosureExpr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_ as NewExpr;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use Radiergummi\OpenApi\Plugins\Core\Resolvers\InlineJsonResponseResolver;
use Radiergummi\OpenApi\Plugins\Core\Support\SameClassResponseHelperReader;
use Radiergummi\OpenApi\Support\MethodBody\MethodBodyScanner;

require_once __DIR__ . '/metrics.php';

/**
 * Parse a file once.
 *
 * @return null|list<Stmt>
 */
function classify_fileStatements(string $file): ?array
{
    /** @var array<string, null|list<Stmt>> $cache */
    static $cache = [];

    if (array_key_exists($file, $cache)) {
        return $cache[$file];
    }

    try {
        $code = @file_get_contents($file);
        $cache[$file] = $code === false ? null : (new ParserFactory())->createForHostVersion()->parse($code);
    } catch (Throwable) {
        $cache[$file] = null;
    }

    return $cache[$file];
}

/** Find the ClassMethod node for a ReflectionMethod (the overload whose line range contains it). */
function classify_methodNode(ReflectionMethod $method): ?ClassMethod
{
    $file = $method->getDeclaringClass()->getFileName();

    if ($file === false) {
        return null;
    }

    $statements = classify_fileStatements($file);

    if ($statements === null) {
        return null;
    }

    $candidates = (new NodeFinder())->find(
        $statements,
        static fn(Node $node): bool => $node instanceof ClassMethod
            && $node->name->toString() === $method->getName(),
    );
    $start = $method->getStartLine();

    foreach ($candidates as $candidate) {
        if ($candidate->getStartLine() <= $start && $candidate->getEndLine() >= $start) {
            return $candidate;
        }
    }

    return $candidates[0] ?? null;
}

/**
 * Method-level returns, skipping nested closures/classes.
 *
 * @param list<Node> $statements
 *
 * @return list<Return_>
 */
function classify_methodReturns(array $statements): array
{
    $found = [];
    $walk = function (Node $node) use (&$walk, &$found): void {
        if ($node instanceof ClosureExpr || $node instanceof ArrowFunction || $node instanceof ClassLike) {
            return;
        }

        if ($node instanceof Return_) {
            $found[] = $node;
        }

        foreach ($node->getSubNodeNames() as $sub) {
            $children = $node->{$sub};

            foreach (is_array($children) ? $children : [$children] as $child) {
                if ($child instanceof Node) {
                    $walk($child);
                }
            }
        }
    };

    foreach ($statements as $statement) {
        $walk($statement);
    }

    return $found;
}

function classify_shortName(string $fullyQualifiedName): string
{
    $position = strrpos($fullyQualifiedName, '\\');

    return $position === false ? $fullyQualifiedName : substr($fullyQualifiedName, $position + 1);
}

/** Peel resource-preserving `->additional(...)` wrappers. */
function classify_unwrapAdditional(Expr $expression): Expr
{
    while ($expression instanceof MethodCall
        && $expression->name instanceof Identifier
        && strtolower($expression->name->toString()) === 'additional') {
        $expression = $expression->var;
    }

    return $expression;
}

/**
 * The library's own readers, taken from the consumer app, so the same-class helper read is the
 * library's and not a restatement of it.
 */
final readonly class ClassifyLibraryReaders
{
    public function __construct(
        public SameClassResponseHelperReader $helperReader,
        public MethodBodyScanner $scanner,
    ) {}

    /**
     * Null when the app has no library build that ships the helper reader: helper returns then
     * keep their generic chain label, which is also what such a build makes of them.
     */
    public static function fromContainer(Container $container): ?self
    {
        if (
            !class_exists(SameClassResponseHelperReader::class)
            || !method_exists(SameClassResponseHelperReader::class, 'unwrapPreservingChain')
            || !defined(InlineJsonResponseResolver::class . '::STATEMENT_LIMIT')
        ) {
            return null;
        }

        try {
            return new self(
                $container->make(SameClassResponseHelperReader::class),
                $container->make(MethodBodyScanner::class),
            );
        } catch (Throwable) {
            return null;
        }
    }
}

/**
 * The no-content shape of an action that directly returns `$this->helper(...)`, or null when the
 * library's reader does not resolve the helper to a body-less success status.
 *
 * Every bound is the library's own: its statement window, its name-resolved statements (a status
 * passed as an aliased class constant only evaluates on those), its chain unwrapping, the declaring
 * class `$this` resolves against, and the helper read itself. A helper the library refuses (a
 * delegation, a variable indirection, a body-bearing construction) is therefore refused here too.
 */
function classify_sameClassHelperShape(ReflectionMethod $action, ClassifyLibraryReaders $readers): ?string
{
    try {
        $statements = $readers->scanner->firstStatements($action, InlineJsonResponseResolver::STATEMENT_LIMIT);
    } catch (Throwable) {
        return null;
    }

    foreach ($statements as $statement) {
        if (!$statement instanceof Return_ || $statement->expr === null) {
            continue;
        }

        [$core, $bodyMutatingChain] = SameClassResponseHelperReader::unwrapPreservingChain($statement->expr);

        if (
            !$core instanceof MethodCall
            || $core->isFirstClassCallable()
            || !$core->name instanceof Identifier
            || !$core->var instanceof Variable
            || $core->var->name !== 'this'
        ) {
            continue;
        }

        if ($bodyMutatingChain) {
            return null;
        }

        try {
            $status = $readers->helperReader->read(
                $action->getDeclaringClass()->getName(),
                $core->name->toString(),
                $core->getArgs(),
            )->status;
        } catch (Throwable) {
            return null;
        }

        // The library only lets a success status claim the primary response.
        return $status !== null && $status >= 200 && $status <= 299
            ? survey_sameClassHelperShape($status)
            : null;
    }

    return null;
}

/** Label a return expression with a source-shape string. */
function classify_expressionShape(Expr $expression): string
{
    $expression = classify_unwrapAdditional($expression);

    if ($expression instanceof StaticCall && $expression->name instanceof Identifier) {
        $method = strtolower($expression->name->toString());
        $class = $expression->class instanceof Name ? $expression->class->toString() : '<dynamic>';

        if ($method === 'collection') {
            return 'resource::collection';
        }

        if ($method === 'make' || $method === 'collect') {
            return 'resource::' . $method;
        }

        return 'static-call:' . classify_shortName($class) . '::' . $method;
    }

    if ($expression instanceof NewExpr) {
        return $expression->class instanceof Name
            ? 'new ' . classify_shortName($expression->class->toString()) . '(...)'
            : 'new <dynamic>';
    }

    if ($expression instanceof MethodCall && $expression->name instanceof Identifier) {
        $method = strtolower($expression->name->toString());

        if ($method === 'toresource' || $method === 'toresourcecollection') {
            return '->' . $expression->name->toString() . '()';
        }

        if ($method === 'json') {
            $argument = $expression->getArgs()[0]->value ?? null;

            return $argument instanceof Expr\Array_
                ? 'response()->json([array literal])'
                : 'response()->json(<non-literal>)';
        }

        if ($method === 'nocontent') {
            return 'response()->noContent()';
        }

        return '->' . $method . '() chain';
    }

    if ($expression instanceof Expr\Array_) {
        return 'array literal';
    }

    if ($expression instanceof Expr\Ternary || $expression instanceof Expr\Match_) {
        return 'conditional/ternary';
    }

    if ($expression instanceof Variable) {
        return 'variable (unresolved)';
    }

    if (
        $expression instanceof Expr\ConstFetch
        && in_array(strtolower($expression->name->toString()), ['null', 'true', 'false'], true)
    ) {
        return 'scalar literal (' . strtolower($expression->name->toString()) . ')';
    }

    if ($expression instanceof Node\Scalar) {
        return 'scalar literal';
    }

    return 'other (' . (new ReflectionClass($expression))->getShortName() . ')';
}

/**
 * Resolve `return $var;` to its single unconditional assignment, mirroring the reader.
 *
 * @param list<Stmt> $statements
 */
function classify_resolveVariable(Variable $variable, array $statements): ?Expr
{
    if (!is_string($variable->name)) {
        return null;
    }

    $name = $variable->name;
    $topLevel = [];

    foreach ($statements as $statement) {
        if ($statement instanceof Stmt\Expression && $statement->expr instanceof Assign
            && $statement->expr->var instanceof Variable && $statement->expr->var->name === $name) {
            $topLevel[] = $statement->expr;
        }
    }

    $all = (new NodeFinder())->find($statements, static fn(Node $node): bool => $node instanceof Assign
        && $node->var instanceof Variable && $node->var->name === $name);

    return count($topLevel) === 1 && count($all) === 1 ? $topLevel[0]->expr : null;
}

/** Label one controller action's return shape. */
function classify_actionShape(ReflectionMethod $method, ?ClassifyLibraryReaders $readers): string
{
    $returnType = $method->getReturnType();
    $node = classify_methodNode($method);

    if ($node === null || $node->stmts === null) {
        return $returnType !== null && strtolower((string) $returnType) === 'void'
            ? 'void/no-body'
            : 'no-body (abstract/interface)';
    }

    $returns = classify_methodReturns($node->stmts);

    if ($returns === []) {
        return 'no return (void-like)';
    }

    $topReturn = null;

    foreach ($node->stmts as $statement) {
        if ($statement instanceof Return_) {
            $topReturn = $statement;

            break;
        }
    }

    if ($topReturn === null) {
        return 'conditional returns only';
    }

    if (count($returns) > 1) {
        return 'multiple returns';
    }

    $expression = $topReturn->expr;

    if ($expression === null) {
        return 'return; (void)';
    }

    if ($expression instanceof Variable) {
        $resolved = classify_resolveVariable($expression, $node->stmts);

        return $resolved === null
            ? 'variable (not single-assigned)'
            : classify_expressionShape($resolved) . ' (via $var)';
    }

    // Asked only for a single, directly-returned expression: the library refuses a helper reached
    // through a variable, and a branching action has no one shape to label.
    $helperShape = $readers === null ? null : classify_sameClassHelperShape($method, $readers);

    return $helperShape ?? classify_expressionShape($expression);
}

// CLI entry, only when invoked directly, so the file is safe to require in tests.
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    $repoDir = $argv[1] ?? null;
    $prefix = '/api';

    foreach (array_slice($argv, 2) as $arg) {
        if (str_starts_with($arg, '--prefix=')) {
            $prefix = substr($arg, 9);
        }
    }

    if ($repoDir === null || !is_dir($repoDir)) {
        fwrite(STDERR, "usage: classify.php <repo-dir> [--prefix=/api]\n");
        exit(2);
    }

    require $repoDir . '/vendor/autoload.php';

    /** @var Illuminate\Foundation\Application $app */
    $app = require $repoDir . '/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    $router = $app->make('router');
    $readers = ClassifyLibraryReaders::fromContainer($app);

    if ($readers === null) {
        fwrite(STDERR, "classify.php: the app's library build has no same-class helper reader; "
            . "`\$this->helper()` returns keep their generic chain label\n");
    }

    $records = [];

    foreach ($router->getRoutes() as $route) {
        /** @var Route $route */
        $uri = '/' . ltrim($route->uri(), '/');

        if ($prefix !== '' && !str_starts_with($uri, rtrim($prefix, '/'))) {
            continue;
        }

        $action = $route->getActionName();

        foreach ($route->methods() as $verb) {
            $verb = strtolower($verb);

            if (!in_array($verb, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                continue;
            }

            $record = ['uri' => $uri, 'verb' => $verb, 'action' => $action, 'returnType' => '', 'shape' => null];

            if ($action === 'Closure' || !str_contains($action, '@')) {
                $record['shape'] = 'closure/invokable-or-unknown';
                $records[] = $record;

                continue;
            }

            [$class, $methodName] = explode('@', $action, 2);

            try {
                $method = new ReflectionMethod($class, $methodName);
            } catch (Throwable) {
                $record['shape'] = 'reflection-failed';
                $records[] = $record;

                continue;
            }

            $returnType = $method->getReturnType();
            $record['returnType'] = $returnType === null ? '' : (string) $returnType;
            $record['shape'] = classify_actionShape($method, $readers);
            $records[] = $record;
        }
    }

    echo json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}
