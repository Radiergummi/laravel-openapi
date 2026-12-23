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
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

use function array_any;
use function array_filter;
use function array_values;
use function class_exists;
use function count;
use function in_array;
use function interface_exists;
use function is_a;
use function ltrim;
use function sprintf;
use function str_starts_with;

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
final class SoleThrowReader
{
    /**
     * Namespaces whose HTTP exceptions are known to fix their status, whatever they are given.
     */
    private const array FRAMEWORK_NAMESPACES = ['Symfony\\', 'Illuminate\\'];

    /**
     * Actions already told about, so one registered under several verbs or routes is noted once.
     *
     * @var array<string, true>
     */
    private array $noted = [];

    public function __construct(
        private readonly MethodBodyScanner $scanner,
        private readonly LoggerInterface $logger = new NullLogger(),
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

        if (self::mayBeGivenItsStatus($class, $new)) {
            return $this->refuse(
                $method,
                sprintf(
                    '%s is an HTTP exception given an argument that its own constructor may serve as '
                    . 'the status',
                    $class,
                ),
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
     * Whether an argument of the `new` reaches a constructor parameter that could be the status.
     *
     * That is a parameter that accepts an integer, on an HTTP exception whose constructor is
     * written by the application: the mapping names one status, and such a class can be thrown
     * with another. PHP's, Symfony's and Laravel's constructors take an integer too (the
     * exception code), but never as the status.
     *
     * @param class-string $class
     */
    private static function mayBeGivenItsStatus(string $class, New_ $new): bool
    {
        if (!is_a($class, HttpExceptionInterface::class, true)) {
            return false;
        }

        $constructor = new ReflectionClass($class)->getConstructor();
        $declaringClass = $constructor?->getDeclaringClass();

        if ($constructor === null || $declaringClass === null || $declaringClass->isInternal()) {
            return false;
        }

        foreach (self::FRAMEWORK_NAMESPACES as $namespace) {
            if (str_starts_with($declaringClass->getName(), $namespace)) {
                return false;
            }
        }

        $parameters = $constructor->getParameters();

        foreach ($new->args as $position => $argument) {
            $reached = $argument instanceof Arg
                ? self::parametersReached($parameters, $argument, $position)
                : $parameters;

            if (array_any($reached, self::acceptsInteger(...))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The parameters an argument can end up in.
     *
     * @param list<ReflectionParameter> $parameters
     *
     * @return list<ReflectionParameter>
     */
    private static function parametersReached(array $parameters, Arg $argument, int $position): array
    {
        // What is unpacked is unknown, keys included, so it can reach any parameter.
        if ($argument->unpack) {
            return $parameters;
        }

        $variadic = array_values(array_filter(
            $parameters,
            static fn(ReflectionParameter $parameter): bool => $parameter->isVariadic(),
        ));

        if ($argument->name !== null) {
            $name = $argument->name->toString();
            $named = array_values(array_filter(
                $parameters,
                static fn(ReflectionParameter $parameter): bool => $parameter->getName() === $name,
            ));

            return $named === [] ? $variadic : $named;
        }

        return isset($parameters[$position]) ? [$parameters[$position]] : $variadic;
    }

    private static function acceptsInteger(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        if ($type === null) {
            return true;
        }

        $members = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];

        return array_any(
            $members,
            static fn(ReflectionType $member): bool => $member instanceof ReflectionNamedType
                && in_array($member->getName(), ['int', 'mixed'], strict: true),
        );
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
        $action = $method->getDeclaringClass()->getName() . '::' . $method->getName();

        if (isset($this->noted[$action])) {
            return null;
        }

        $this->noted[$action] = true;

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
