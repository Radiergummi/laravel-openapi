<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\PhpStan\Data;

use Radiergummi\OpenApi\Attributes\Response;
use Radiergummi\OpenApi\Enums\MediaType;
use stdClass;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class ResponseContentlessStatusHasBodyFixture
{
    #[Response(status: 204, description: 'No content', schema: ['type' => 'string'])]
    public function schemaOnNoContent(): array
    {
        return [];
    }

    #[Response(status: 205, description: 'Reset content', ref: stdClass::class)]
    public function refOnResetContent(): array
    {
        return [];
    }

    #[Response(status: 304, description: 'Not modified', ref: stdClass::class, schema: ['type' => 'string'])]
    public function bothOnNotModified(): array
    {
        return [];
    }

    #[Response(204, 'No content', stdClass::class)]
    public function positionalRef(): array
    {
        return [];
    }

    #[Response(204, 'No content', null, ['type' => 'string'])]
    public function positionalSchemaAfterNullRef(): array
    {
        return [];
    }

    #[Response(status: HttpResponse::HTTP_NO_CONTENT, description: 'No content', ref: stdClass::class)]
    public function constantStatus(): array
    {
        return [];
    }

    #[Response(status: 204, description: 'No content')]
    public function noBody(): array
    {
        return [];
    }

    #[Response(status: 204, description: 'No content', ref: null, schema: null)]
    public function explicitNullBody(): array
    {
        return [];
    }

    #[Response(status: 204, description: 'No content', mediaType: MediaType::Json)]
    public function mediaTypeWithoutBody(): array
    {
        return [];
    }

    #[Response(status: 200, description: 'OK', ref: stdClass::class)]
    public function bodyOnStatusThatAllowsContent(): array
    {
        return [];
    }

    #[Response(status: PHP_INT_SIZE === 8 ? 204 : 205, description: 'Dynamic', ref: stdClass::class)]
    public function nonLiteralStatus(): array
    {
        return [];
    }
}
