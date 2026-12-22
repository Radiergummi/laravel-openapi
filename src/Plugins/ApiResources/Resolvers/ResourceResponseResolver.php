<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Plugins\ApiResources\Resolvers;

use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Resources\Json\JsonResource;
use OpenApi\Annotations as OA;
use Override;
use Psr\Log\LoggerInterface;
use Radiergummi\OpenApi\Contracts\Lint\Severity;
use Radiergummi\OpenApi\Contracts\Registry\PrimaryResponse;
use Radiergummi\OpenApi\Contracts\Registry\PrimaryResponseResolver;
use Radiergummi\OpenApi\Contracts\Routing\ResourceTargetLocator;
use Radiergummi\OpenApi\Enums\MediaType;
use Radiergummi\OpenApi\Lint\Finding;
use Radiergummi\OpenApi\Lint\FindingLocation;
use Radiergummi\OpenApi\Lint\FindingsCollector;
use Radiergummi\OpenApi\Plugins\ApiResources\Attributes\ResourceField;
use Radiergummi\OpenApi\Plugins\ApiResources\Support\ResourceEnvelopeFactory;
use Radiergummi\OpenApi\Plugins\ApiResources\Support\ResourceToArrayReader;
use Radiergummi\OpenApi\Plugins\ApiResources\Support\SchemaFromResource;
use Radiergummi\OpenApi\Plugins\ApiResources\Support\WrappedModelLocator;
use Radiergummi\OpenApi\Routing\ActionDescriptor;
use Radiergummi\OpenApi\Routing\ResourceTarget;
use Radiergummi\OpenApi\Support\Extraction\EloquentModelToSchema;
use Radiergummi\OpenApi\Support\Generator\ComponentSchemaRegistry;
use Radiergummi\OpenApi\Support\Http\HttpStatus;
use ReflectionClass;
use ReflectionException;
use Symfony\Component\HttpFoundation\Response as HttpFoundationResponse;

use function sprintf;

/**
 * Resolves an Eloquent API Resource return type into its success response: the status the action
 * authored on a `response()->json(<resource>, <status>)` wrapper, or `200 OK` otherwise.
 *
 * Returns null when the action is not a resource endpoint, when it returns a collection type whose
 * item class is undeclared (the latter is reported by the `resource.response-ambiguous` lint rule),
 * or when the authored status is not a success. A success that forbids content (`204`, `205`) is
 * documented under its own status, without the envelope.
 */
#[Scoped]
final class ResourceResponseResolver implements PrimaryResponseResolver
{
    /**
     * Actions whose refused resource has been noted this run, so an action reached through several
     * routes or verbs is reported once.
     *
     * @var array<string, true>
     */
    private array $notedRefusals = [];

    public function __construct(
        private readonly ResourceTargetLocator $locator,
        private readonly SchemaFromResource $schemaFromResource,
        private readonly ResourceEnvelopeFactory $envelopeFactory,
        private readonly EloquentModelToSchema $modelToSchema,
        private readonly ComponentSchemaRegistry $componentRegistry,
        private readonly FindingsCollector $findings,
        private readonly ResourceToArrayReader $toArrayReader,
        private readonly WrappedModelLocator $wrappedModelLocator,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @throws ReflectionException
     */
    #[Override]
    public function resolvePrimaryResponse(ActionDescriptor $descriptor): ?PrimaryResponse
    {
        $target = $this->locator->locate($descriptor);

        if ($target === null || $target->isAmbiguous) {
            return null;
        }

        // Ahead of every other step on purpose: an authored status that cannot carry the envelope
        // means this response does not exist, so nothing may be emitted or registered for it.
        if ($target->authoredStatus !== null && !$this->carriesResourceBody($target->authoredStatus)) {
            $this->noteRefusedResource($descriptor, $target->authoredStatus);

            return $this->contentlessResponse($target->authoredStatus);
        }

        $this->emitEmptyResourceFinding($descriptor, $target);

        $ref = $this->refFor($target);

        $envelope = match (true) {
            !$target->isCollection => $this->envelopeFactory->single($ref),
            $target->paginated => $this->envelopeFactory->collection($ref),
            default => $this->envelopeFactory->unpaginatedCollection($ref),
        };

        $status = $target->authoredStatus ?? 200;

        return PrimaryResponse::of(new OA\Response([
            'response' => (string) $status,
            'description' => HttpFoundationResponse::$statusTexts[$status] ?? sprintf('HTTP %d', $status),
            'content' => [MediaType::Json->schema($envelope)],
        ]), statusIsExplicit: $target->authoredStatus !== null);
    }

    /**
     * Whether a status may carry a resource envelope: a 2xx that is allowed content at all.
     */
    private function carriesResourceBody(int $status): bool
    {
        return $status >= 200 && $status < 300 && !HttpStatus::forbidsContent($status);
    }

    /**
     * The response for an authored status that cannot carry the envelope: the status alone when it
     * is a success RFC 9110 forbids content on, nothing otherwise.
     *
     * The status is certain even though the body is refused, so yielding it would let the route
     * convention document a success the action never returns. A non-2xx is an error response and
     * must not claim the primary slot. With the Core plugin enabled the inline-JSON resolver has
     * already claimed an unattributed action, so this is reached with one only on an action
     * carrying `#[ResponseResource]`, or in a registry assembled without Core.
     */
    private function contentlessResponse(int $status): ?PrimaryResponse
    {
        if (!HttpStatus::forbidsContent($status) || $status < 200 || $status >= 300) {
            return null;
        }

        return PrimaryResponse::of(new OA\Response([
            'response' => (string) $status,
            'description' => HttpFoundationResponse::$statusTexts[$status] ?? sprintf('HTTP %d', $status),
        ]), statusIsExplicit: true);
    }

    /**
     * Notes, once per action and run, that a resource went undocumented because of the status it
     * is returned under.
     *
     * The wording has to hold on an action that already carries `#[ResponseResource]`, so unlike
     * the return-expression reader's notice it never advises adding that attribute: the resource is
     * known here, and it is the status that needs the author's attention.
     */
    private function noteRefusedResource(ActionDescriptor $descriptor, int $status): void
    {
        $method = $descriptor->method;

        if ($method === null) {
            return;
        }

        $action = sprintf('%s::%s', $method->getDeclaringClass()->getName(), $method->getName());

        if (isset($this->notedRefusals[$action])) {
            return;
        }

        $this->notedRefusals[$action] = true;

        $this->logger->notice(match (true) {
            !HttpStatus::forbidsContent($status) => sprintf(
                '%s returns a resource under an authored %d, which is not a success status; no '
                . 'resource response is documented.',
                $action,
                $status,
            ),
            HttpStatus::bodyIsStrippedBeforeSending($status) => sprintf(
                '%s returns a resource under an authored %d, which cannot carry a response body; '
                . 'the status is documented without the resource.',
                $action,
                $status,
            ),
            default => sprintf(
                '%s returns a resource under an authored %d, which cannot carry a response body; '
                . 'the status is documented without the resource. The application still sends '
                . 'it at runtime.',
                $action,
                $status,
            ),
        });
    }

    /**
     * Reports a resource response the generator cannot give a real schema, at generation time
     * rather than by re-reading the resource in a lint rule. Two disjoint cases, preserving which
     * rule ID fires: the base/abstract `JsonResource` with no inferable shape ships an empty
     * `{data: {}}` envelope (`resource.response-empty`); a concrete resource with no
     * `#[ResourceField]` and no inferable shape has an empty schema (`resource.fields-undeclared`).
     *
     * @throws ReflectionException
     */
    private function emitEmptyResourceFinding(ActionDescriptor $descriptor, ResourceTarget $target): void
    {
        $resourceClass = $target->resourceClass;

        // Wrapped-model targets document the model's schema, not an empty envelope.
        if ($resourceClass === null) {
            return;
        }

        $isBaseOrAbstract = $resourceClass === JsonResource::class
            || new ReflectionClass($resourceClass)->isAbstract();

        // A concrete resource that already declares its output keys is fully specified.
        if (
            !$isBaseOrAbstract
            && new ReflectionClass($resourceClass)->getAttributes(ResourceField::class) !== []
        ) {
            return;
        }

        // Shared emptiness gate: skip when the shape is inferable from toArray() or a wrapped model.
        /** @var class-string<JsonResource> $resourceClass */
        $inferred = $this->toArrayReader->read($resourceClass);

        if ($inferred !== null && $inferred->fields !== []) {
            return;
        }

        if ($inferred === null && $this->wrappedModelLocator->locate($resourceClass) !== null) {
            return;
        }

        $controllerName = $descriptor->controller?->getName();
        $context = $controllerName !== null ? [Finding::CONTEXT_SOURCE_CLASS => $controllerName] : [];
        $location = FindingLocation::fromDescriptor($descriptor);
        $method = $descriptor->httpMethod?->forDisplay() ?? '?';
        $uri = $descriptor->route->uri();

        $this->findings->emit($isBaseOrAbstract
            ? new Finding(
                ruleId: 'resource.response-empty',
                severity: Severity::Degraded,
                message: sprintf(
                    '%s %s resolves to %s — the response schema is an empty {data: {}} envelope',
                    $method,
                    $uri,
                    $resourceClass,
                ),
                location: $location,
                fixHint: 'Type the return to a concrete JsonResource (with #[ResourceField]s or an @mixin model), '
                . 'or add #[ResponseResource(SomeResource::class)] to the action.',
                context: $context,
            )
            : new Finding(
                ruleId: 'resource.fields-undeclared',
                severity: Severity::Degraded,
                message: sprintf(
                    '%s %s returns %s but it declares no #[ResourceField] — the response schema is empty',
                    $method,
                    $uri,
                    $resourceClass,
                ),
                location: $location,
                fixHint: 'Declare each output key with a class-level #[ResourceField] on the resource, '
                . 'or add an @mixin model annotation the generator can resolve fields against.',
                context: $context,
            ));
    }

    /**
     * The qualified `$ref` the envelope wraps: the resource's component, or, for a wrapped-model
     * target (`new JsonResource($model)`), the model's component directly.
     *
     * @throws ReflectionException
     */
    private function refFor(ResourceTarget $target): string
    {
        if ($target->modelClass !== null) {
            /** @var class-string<Model> $modelClass */
            $modelClass = $target->modelClass;

            return $this->componentRegistry->qualifyKey($this->modelToSchema->build($modelClass));
        }

        /** @var class-string<JsonResource> $resourceClass */
        $resourceClass = $target->resourceClass;

        return $this->schemaFromResource->buildRef($resourceClass);
    }
}
