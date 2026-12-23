<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Support;

use Radiergummi\OpenApi\Lint\FindingOrigin;
use Radiergummi\OpenApi\Support\Generator\Stages\OverridesStage;
use Radiergummi\OpenApi\Support\Provenance\FieldProvenance;
use Radiergummi\OpenApi\Support\Provenance\OperationOrigin;
use Radiergummi\OpenApi\Support\Provenance\SourceMapEntry;

/**
 * Builds a `FindingOrigin` for formatter tests without running a generation.
 */
final class FindingOriginFactory
{
    /**
     * An origin with an action, a derived field a later stage rewrote, and that stage.
     */
    public static function staleSummary(): FindingOrigin
    {
        $origin = FindingOrigin::fromEntry(new SourceMapEntry(
            pointer: '/paths/~1users/get/summary',
            exists: true,
            value: 'From config',
            leafCount: 1,
            stages: [OverridesStage::class => 1],
            operation: new OperationOrigin(
                action: 'App\\Http\\UserController::index',
                file: 'app/Http/UserController.php',
                line: 12,
                routeName: 'users.index',
                fields: [],
            ),
            field: new FieldProvenance('summary', 'List users', '#[Summary] (method)', 'author override'),
            fieldChangedBy: OverridesStage::class,
        ));

        assert($origin instanceof FindingOrigin);

        return $origin;
    }
}
