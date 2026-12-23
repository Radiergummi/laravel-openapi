<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Plugins\Core\ErrorContributors;

use Closure;
use Illuminate\Container\Attributes\Config;
use Illuminate\Container\Attributes\Scoped;
use Override;
use Radiergummi\OpenApi\Attributes\ExceptionResponse;
use Radiergummi\OpenApi\Contracts\Lint\Severity;
use Radiergummi\OpenApi\Contracts\Registry\ErrorResponseContributor;
use Radiergummi\OpenApi\Errors\ErrorDescriptor;
use Radiergummi\OpenApi\Lint\Finding;
use Radiergummi\OpenApi\Lint\FindingLocation;
use Radiergummi\OpenApi\Lint\FindingsCollector;
use Radiergummi\OpenApi\Plugins\Core\Support\SoleThrowReader;
use Radiergummi\OpenApi\Routing\ActionDescriptor;
use Radiergummi\OpenApi\Support\Routing\ThrowsExtractor;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;

use function array_any;
use function array_map;
use function base_path;
use function class_basename;
use function class_exists;
use function in_array;
use function interface_exists;
use function is_a;
use function ltrim;
use function realpath;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strtoupper;

/**
 * Infers error responses from `@throws` annotations on the action.
 *
 * Each `@throws` FQCN is checked for a {@see ExceptionResponse} attribute; otherwise it falls
 * back to `config('openapi.exception_responses')`. Unmapped exceptions emit a `throws.unmapped`
 * finding. A `never` action whose whole body is one `throw new X(...)` counts as declaring `X`.
 */
#[Scoped]
final readonly class ThrowsErrorContributor implements ErrorResponseContributor
{
    /**
     * `$otherContributors` yields the registered contributors but this one. It is resolved late,
     * since they are built alongside it.
     *
     * @param array<string, array{status: int, description: string}> $exceptionMap
     * @param null|Closure(): list<ErrorResponseContributor>         $otherContributors
     */
    public function __construct(
        private FindingsCollector $findings,
        private ThrowsExtractor $throwsExtractor,
        private SoleThrowReader $soleThrowReader,
        #[Config('openapi.exception_responses', default: [])]
        private array $exceptionMap = [],
        private ?Closure $otherContributors = null,
    ) {}

    /**
     * @return list<ErrorDescriptor>
     */
    #[Override]
    public function contribute(ActionDescriptor $descriptor): array
    {
        // region @throws walk
        $descriptors = [];

        foreach ($descriptor->throws as $throw) {
            $entry = $this->resolveFromAttribute($throw)
                ?? $this->matchException($throw, $this->exceptionMap);

            if ($entry === null) {
                $this->emitUnmapped($descriptor, $throw);

                continue;
            }

            $exceptionClass = (class_exists($throw) || interface_exists($throw))
            && is_a($throw, Throwable::class, true)
                ? $throw
                : null;

            $descriptors[] = new ErrorDescriptor(
                status: (int) $entry['status'],
                exceptionClass: $exceptionClass,
                description: (string) $entry['description'],
                action: $descriptor,
            );
        }

        $this->emitTransitiveThrowsFindings($descriptor);
        // endregion

        $implicit = $this->implicitThrow($descriptor);

        if ($implicit === null || $this->isSupplied($implicit->status, $descriptor, $descriptors)) {
            return $descriptors;
        }

        return [...$descriptors, $implicit];
    }

    /**
     * Maps the exception a `never` action throws as its whole body, as if it were declared.
     *
     * The class is fully resolved, so it is looked up under that name only: a config key written
     * as a short name may have been meant for another class of that name. And since the author
     * declared nothing, an unmapped class raises no finding.
     */
    private function implicitThrow(ActionDescriptor $descriptor): ?ErrorDescriptor
    {
        $method = $descriptor->method;
        $class = $method === null
            ? null
            : $this->soleThrowReader->thrownClass($method, $descriptor->throws);

        if ($method === null || $class === null) {
            return null;
        }

        $entry = $this->resolveFromAttribute($class) ?? $this->exceptionMap[$class] ?? null;

        if ($entry === null) {
            $this->soleThrowReader->noteUnmapped($method, $class);

            return null;
        }

        return new ErrorDescriptor(
            status: (int) $entry['status'],
            exceptionClass: $class,
            description: (string) $entry['description'],
            action: $descriptor,
            // The author declared nothing, so the description must not become the one every
            // other operation shares for the status.
            shareableDescription: false,
        );
    }

    /**
     * Whether a declared throw or another contributor already documents the status.
     *
     * An undeclared throw only fills a gap. What a form request, a route binding or a middleware
     * says about the status describes a response that is served before the throw is reached, and
     * this contributor runs ahead of them, so it has to ask instead of being overruled.
     *
     * @param list<ErrorDescriptor> $declared
     */
    private function isSupplied(int $status, ActionDescriptor $action, array $declared): bool
    {
        $others = $this->otherContributors === null ? [] : ($this->otherContributors)();
        $supplied = $declared;

        foreach ($others as $contributor) {
            $supplied = [...$supplied, ...$contributor->contribute($action)];
        }

        return array_any(
            $supplied,
            static fn(ErrorDescriptor $descriptor): bool => $descriptor->status === $status,
        );
    }

    /**
     * Reports an Action `handle()` whose declared `@throws` are not redeclared on the controller
     * method, at generation time (where the `@throws` are already walked) rather than by a lint
     * rule re-running the walk (`throws.transitive-missing`).
     */
    private function emitTransitiveThrowsFindings(ActionDescriptor $descriptor): void
    {
        $method = $descriptor->method;

        if ($method === null) {
            return;
        }

        foreach ($method->getParameters() as $parameter) {
            $actionClass = $this->resolveActionClass($parameter);

            if ($actionClass === null) {
                continue;
            }

            $this->compareTransitiveThrows($descriptor, $method, $actionClass);
        }
    }

    /**
     * @return null|class-string
     */
    private function resolveActionClass(ReflectionParameter $parameter): ?string
    {
        $type = $parameter->getType();

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        $className = $type->getName();

        if (!class_exists($className) || !$this->isActionClass($className)) {
            return null;
        }

        return $className;
    }

    /**
     * Heuristic: a class is an "Action" if its name ends with `Action` or it lives in a
     * `Domain\*\Actions` namespace.
     */
    private function isActionClass(string $className): bool
    {
        return str_ends_with($className, 'Action') || str_contains($className, '\\Actions\\');
    }

    /**
     * @param class-string $actionClass
     */
    private function compareTransitiveThrows(
        ActionDescriptor $descriptor,
        ReflectionMethod $method,
        string $actionClass,
    ): void {
        try {
            $handleMethod = new ReflectionMethod($actionClass, 'handle');
        } catch (ReflectionException) {
            return;
        }

        $exceptionTypes = $this->throwsExtractor->extract($handleMethod);

        if ($exceptionTypes === []) {
            return;
        }

        $controllerThrows = array_map(
            static fn(string $fqcn): string => ltrim($fqcn, '\\'),
            $descriptor->throws,
        );

        $actionShortName = $handleMethod->getDeclaringClass()->getShortName();
        $controllerShortName = $descriptor->controller?->getShortName() ?? '(unknown)';
        $controllerName = $descriptor->controller?->getName();
        $methodName = $method->getName();
        $location = FindingLocation::fromDescriptor($descriptor);

        foreach ($exceptionTypes as $exceptionType) {
            if ($exceptionType === '' || in_array($exceptionType, $controllerThrows, true)) {
                continue;
            }

            $this->findings->emit(new Finding(
                ruleId: 'throws.transitive-missing',
                severity: Severity::Degraded,
                message: sprintf(
                    '%s::handle() declares @throws %s, but %s::%s() does not redeclare it',
                    $actionShortName,
                    $exceptionType,
                    $controllerShortName,
                    $methodName,
                ),
                location: $location,
                fixHint: sprintf(
                    'Add @throws %s to %s::%s() or add a matching #[ExceptionResponse] attribute.',
                    $exceptionType,
                    $controllerShortName,
                    $methodName,
                ),
                context: $controllerName !== null ? [Finding::CONTEXT_SOURCE_CLASS => $controllerName] : [],
            ));
        }
    }

    /**
     * @return null|array{status: int, description: string}
     */
    private function resolveFromAttribute(string $fqcn): ?array
    {
        if (!class_exists($fqcn)) {
            return null;
        }

        $attrs = new ReflectionClass($fqcn)->getAttributes(
            ExceptionResponse::class,
            ReflectionAttribute::IS_INSTANCEOF,
        );

        if ($attrs === []) {
            return null;
        }

        $attribute = $attrs[0]->newInstance();

        return ['status' => $attribute->status, 'description' => $attribute->description];
    }

    /**
     * @param array<string, array{status: int, description: string}> $map
     *
     * @return null|array{status: int, description: string}
     */
    private function matchException(string $name, array $map): ?array
    {
        if (isset($map[$name])) {
            return $map[$name];
        }

        $basename = class_basename($name);

        return $map[$basename] ?? null;
    }

    private function emitUnmapped(ActionDescriptor $descriptor, string $throw): void
    {
        $this->findings->emit(
            new Finding(
                ruleId: 'throws.unmapped',
                severity: Severity::Underspecified,
                message: sprintf(
                    'Exception %s thrown from %s %s has no mapping',
                    $throw,
                    strtoupper($descriptor->route->methods()[0] ?? 'GET'),
                    $descriptor->route->uri(),
                ),
                location: new FindingLocation(
                    file: $descriptor->method?->getFileName() ?: null,
                    line: $descriptor->method?->getStartLine() ?: null,
                    routeName: $descriptor->route->getName(),
                    routeMethod: $descriptor->httpMethod,
                    routeUri: $descriptor->route->uri(),
                ),
                fixHint: $this->buildThrowsUnmappedHint($throw),
                context: ['exception' => $throw],
            ),
        );
    }

    /** Vendor/built-in exceptions point to config only; app exceptions get both options. */
    private function buildThrowsUnmappedHint(string $exception): string
    {
        $basename = class_basename($exception);

        if (!class_exists($exception) && !interface_exists($exception)) {
            return sprintf(
                'Register "%s" in config/openapi.php (exception_responses map). '
                . 'The class could not be autoloaded — verify the @throws FQCN is correct.',
                $basename,
            );
        }

        if ($this->isVendorOrBuiltin($exception)) {
            return sprintf(
                'Register "%s" in config/openapi.php (exception_responses map), '
                . "e.g.: %s => ['status' => 500, 'description' => '...'].",
                $basename,
                "\\{$exception}::class",
            );
        }

        return sprintf(
            'Add #[ExceptionResponse(status: ..., description: ...)] to %s, '
            . 'or register it in config/openapi.php (exception_responses map).',
            $basename,
        );
    }

    /** Whether the exception lives outside the application source tree. */
    private function isVendorOrBuiltin(string $fqcn): bool
    {
        try {
            if (!class_exists($fqcn)) {
                return true;
            }

            $file = new ReflectionClass($fqcn)->getFileName();
        } catch (ReflectionException) {
            return true;
        }

        // Built-in classes have no file.
        if ($file === false) {
            return true;
        }

        $vendorDir = realpath(base_path('vendor'));

        return $vendorDir !== false && str_starts_with(
            realpath($file) ?: $file,
            $vendorDir,
        );
    }
}
