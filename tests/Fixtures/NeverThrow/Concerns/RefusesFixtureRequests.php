<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\Concerns;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException as Refused;

/** Declares an action in another namespace than the controller using it, under an alias. */
trait RefusesFixtureRequests
{
    public function fromTrait(): never
    {
        throw new Refused('Not here.');
    }
}
