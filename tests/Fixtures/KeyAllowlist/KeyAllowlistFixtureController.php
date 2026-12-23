<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\KeyAllowlist;

use Illuminate\Routing\Controller;

final class KeyAllowlistFixtureController extends Controller
{
    /**
     * @return array<string, mixed>
     */
    public function store(KeyAllowlistFixtureRequest $request): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function storeData(KeyAllowlistFixtureData $data): array
    {
        return [];
    }
}
