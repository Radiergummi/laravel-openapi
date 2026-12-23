<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Plugins\Core\Support;

use Illuminate\Container\Attributes\Scoped;
use Illuminate\Validation\ValidationException;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Nop;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Radiergummi\OpenApi\Support\MethodBody\MethodBodyScanner;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

use function array_filter;
use function array_values;
use function class_exists;
use function count;
use function in_array;
use function interface_exists;
use function is_a;
use function ltrim;
use function sprintf;

use const PHP_INT_MAX;

/**
 * Reads the exception class of a `never` action whose whole body is one `throw new X(...)`.
 *
 * Such a throw says what a `@throws X` tag would, so the class can go through the same mapping.
 * Anything else is refused: the bar is a status the action is certain to answer with, and every
 * other shape leaves room for another one.
 *
 * @internal
 */
#[Scoped]
final readonly class SoleThrowReader
{
    public function __construct(
        private MethodBodyScanner $scanner,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * The class the action throws, or null when the body is not a lone throw that can be mapped
     * by class.
     *
     * A lone throw that is refused is logged; a body that is not a lone throw is not, since
     * nothing was attempted. Nor is a class in `$declaredThrows`: its `@throws` tag already
     * decides what is documented.
     *
     * @param list<string> $declaredThrows Classes the action names in `@throws`.
     *
     * @return null|class-string<Throwable>
     */
    public function thrownClass(ReflectionMethod $method, array $declaredThrows = []): ?string
    {
        $returnType = $method->getReturnType();

        if (!$returnType instanceof ReflectionNamedType || $returnType->getName() !== 'never') {
            return null;
        }

        $throw = $this->soleThrow($method);

        if ($throw === null) {
            return null;
        }

        $new = $throw->expr;

        // `self`, `static` and `parent` are names too, but name no class by themselves.
        if (!$new instanceof New_ || !$new->class instanceof Name || $new->class->isSpecialClassName()) {
            return $this->refuse($method, 'what it throws is not `new` of a named class');
        }

        $class = $new->class->toString();

        if (in_array($class, self::normalised($declaredThrows), strict: true)) {
            return null;
        }

        if (!(class_exists($class) || interface_exists($class)) || !is_a($class, Throwable::class, true)) {
            return $this->refuse($method, sprintf('%s is not an exception class that can be loaded', $class));
        }

        if (self::takesStatusAsArgument($class)) {
            return $this->refuse(
                $method,
                sprintf('%s takes its status as a constructor argument, so no mapping fits every throw', $class),
            );
        }

        if (is_a($class, ValidationException::class, true) && !self::isSinglePositionalArgument($new)) {
            return $this->refuse(
                $method,
                sprintf('%s can be given a response of its own beyond its first argument', $class),
            );
        }

        return $class;
    }

    /**
     * Logs that a lone throw whose class was read has no mapping to take a status from.
     */
    public function noteUnmapped(ReflectionMethod $method, string $class): void
    {
        $this->refuse(
            $method,
            sprintf(
                "%s has no #[ExceptionResponse] and no config('openapi.exception_responses') entry "
                . 'under its full class name',
                $class,
            ),
        );
    }

    /**
     * The throw that is the method's only statement, or null.
     */
    private function soleThrow(ReflectionMethod $method): ?Throw_
    {
        // The whole body, not a window of it: a statement past the window would go unseen, and
        // with it the reason the throw may never be reached. A comment that follows the last
        // statement is left behind as a no-op node and is not a statement.
        $statements = array_values(array_filter(
            $this->scanner->firstStatements($method, PHP_INT_MAX),
            static fn(Stmt $statement): bool => !$statement instanceof Nop,
        ));

        if (count($statements) !== 1) {
            return null;
        }

        $statement = $statements[0];

        return $statement instanceof Expression && $statement->expr instanceof Throw_
            ? $statement->expr
            : null;
    }

    /**
     * Whether the class is built by the constructor of the HTTP exception base class, whose first
     * argument is the status served.
     *
     * @param class-string $class
     */
    private static function takesStatusAsArgument(string $class): bool
    {
        if (!is_a($class, HttpException::class, true)) {
            return false;
        }

        return new ReflectionMethod($class, '__construct')->getDeclaringClass()->getName()
            === HttpException::class;
    }

    /**
     * Whether the `new` passes exactly one argument, by position and not unpacked.
     */
    private static function isSinglePositionalArgument(New_ $new): bool
    {
        if (count($new->args) !== 1) {
            return false;
        }

        $argument = $new->args[0];

        return $argument instanceof Arg && $argument->name === null && !$argument->unpack;
    }

    /**
     * @param list<string> $classes
     *
     * @return list<string>
     */
    private static function normalised(array $classes): array
    {
        $normalised = [];

        foreach ($classes as $class) {
            $normalised[] = ltrim($class, '\\');
        }

        return $normalised;
    }

    private function refuse(ReflectionMethod $method, string $reason): null
    {
        $this->logger->notice(sprintf(
            '%s::%s() never returns and only throws, but its error response was not derived from '
            . 'the throw: %s. Declare the exception with @throws and map it with '
            . "#[ExceptionResponse] or config('openapi.exception_responses'), or document the "
            . 'response with #[Response].',
            $method->getDeclaringClass()->getName(),
            $method->getName(),
            $reason,
        ));

        return null;
    }
}
