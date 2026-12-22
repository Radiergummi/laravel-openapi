<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature\Plugins\ApiResources\Lint;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;
use Radiergummi\OpenApi\Attributes\ResponseResource;
use Radiergummi\OpenApi\Lint\Finding;
use Radiergummi\OpenApi\Plugins\ApiResources\Attributes\ResourceField;
use Radiergummi\OpenApi\Plugins\ApiResources\Lint\Rules\ResourceFieldTypeMissing;
use Radiergummi\OpenApi\Plugins\ApiResources\Support\ResourceClassLocator;
use Radiergummi\OpenApi\Tests\Support\ActionDescriptorFactory;
use Radiergummi\OpenApi\Tests\Support\OperationNodeFactory;

uses()->group('openapi', 'plugin:api-resources');

#[ResourceField('id', type: 'integer')]
#[ResourceField('mystery')]
class TypelessFieldResource extends JsonResource {}

class TypelessFieldController
{
    public function show(): TypelessFieldResource
    {
        throw new LogicException('Signature-only fixture; never invoked.');
    }

    public function created(): JsonResponse
    {
        return response()->json(TypelessFieldResource::make(null), 201);
    }

    public function forbidden(): JsonResponse
    {
        return response()->json(TypelessFieldResource::make(null), 403);
    }

    public function noContent(): JsonResponse
    {
        return response()->json(TypelessFieldResource::make(null), 204);
    }

    public function resetContent(): JsonResponse
    {
        return response()->json(TypelessFieldResource::make(null), 205);
    }

    #[ResponseResource(TypelessFieldResource::class)]
    public function attributedForbidden(): JsonResponse
    {
        return response()->json(TypelessFieldResource::make(null), 403);
    }

    #[ResponseResource(TypelessFieldResource::class)]
    public function attributedCreated(): JsonResponse
    {
        return response()->json(TypelessFieldResource::make(null), 201);
    }
}

/**
 * @return list<Finding>
 */
function typelessFieldFindings(string $method): array
{
    $descriptor = ActionDescriptorFactory::forControllerMethod(TypelessFieldController::class, $method, '/typeless');

    return iterator_to_array(
        new ResourceFieldTypeMissing(ResourceClassLocator::create())->checkOperation(
            OperationNodeFactory::forDescriptor($descriptor),
            OperationNodeFactory::emptyContext(),
        ),
        preserve_keys: false,
    );
}

it('flags a #[ResourceField] with no type', function (): void {
    $descriptor = ActionDescriptorFactory::forControllerMethod(TypelessFieldController::class, 'show', '/typeless');

    $rule = new ResourceFieldTypeMissing(ResourceClassLocator::create());
    $findings = iterator_to_array($rule->checkOperation(
        OperationNodeFactory::forDescriptor($descriptor),
        OperationNodeFactory::emptyContext(),
    ));

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->ruleId)->toBe('resource.field-type-missing')
        ->and($findings[0]->message)->toContain('mystery');
});

it('stays silent when the resource is wrapped in a status that cannot carry it', function (string $method): void {
    expect(typelessFieldFindings($method))->toBe([]);
})->with([
    'non-2xx' => 'forbidden',
    '204 No Content' => 'noContent',
    '205 Reset Content' => 'resetContent',
    'non-2xx beside #[ResponseResource]' => 'attributedForbidden',
]);

it('still flags the field when the resource is wrapped in a body-bearing 2xx', function (string $method): void {
    $findings = typelessFieldFindings($method);

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->message)->toContain('mystery');
})->with([
    'inferred' => 'created',
    'beside #[ResponseResource]' => 'attributedCreated',
]);
