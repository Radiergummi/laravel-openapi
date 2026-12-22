<?php

declare(strict_types=1);

use Illuminate\Http\Resources\Json\JsonResource;
use Radiergummi\OpenApi\Routing\ResourceTarget;

uses()->group('openapi');

it('carries a body unless the authored status forbids one', function (?int $status, bool $expected): void {
    $target = new ResourceTarget(
        resourceClass: JsonResource::class,
        isCollection: false,
        authoredStatus: $status,
    );

    expect($target->carriesBody)->toBe($expected);
})->with([
    'no authored status' => [null, true],
    '200' => [200, true],
    '201' => [201, true],
    '204 No Content' => [204, false],
    '205 Reset Content' => [205, false],
    '302' => [302, false],
    '403' => [403, false],
    '500' => [500, false],
]);
