<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures;

use Illuminate\Http\Response as HttpResponse;
use Radiergummi\OpenApi\Attributes\Response;

/**
 * Actions authoring a `#[Response]` body on a status RFC 9110 forbids content on, beside one on a
 * status that may carry it.
 */
final class ContentlessStatusResponseController
{
    private const array SCHEMA = [
        'type' => 'object',
        'properties' => ['authored' => ['type' => 'string']],
    ];

    #[Response(status: 204, description: 'No content, with an authored body', schema: self::SCHEMA)]
    public function noContentWithSchema(): HttpResponse
    {
        return response()->noContent();
    }

    #[Response(status: 205, description: 'Reset, with an authored body', schema: self::SCHEMA)]
    public function resetContentWithSchema(): HttpResponse
    {
        return response()->noContent(205);
    }

    #[Response(status: 304, description: 'Not modified, with an authored body', schema: self::SCHEMA)]
    public function notModifiedWithSchema(): HttpResponse
    {
        return response()->noContent();
    }

    #[Response(status: 204, description: 'No content, with an authored ref', ref: AddressFixtureData::class)]
    public function noContentWithRef(): HttpResponse
    {
        return response()->noContent();
    }

    #[Response(status: 205, description: 'Reset, described only')]
    public function resetContentWithoutBody(): HttpResponse
    {
        return response()->noContent(205);
    }

    #[Response(status: 202, description: 'Accepted, with an authored body', schema: self::SCHEMA)]
    public function acceptedWithSchema(): HttpResponse
    {
        return response()->noContent(202);
    }
}
