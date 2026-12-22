<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature;

use Psr\Log\NullLogger;
use Radiergummi\OpenApi\Support\Generator\ComponentSchemaRegistry;
use Radiergummi\OpenApi\Support\Generator\JsonSchemaFromType;
use Radiergummi\OpenApi\Tests\Fixtures\Models\CaselessStatus;
use Radiergummi\OpenApi\Tests\Fixtures\StatusFixtureEnum;

// TODO(tracker §5): these tests call JsonSchemaFromType directly; rewrite to
// drive openapi:generate against a route returning a response containing the enum.

uses()->group('openapi');

it('OAPI-034: BackedEnum with per-case PHPDoc produces a markdown description on the schema', function (): void {
    $schemaFromType = new JsonSchemaFromType(new NullLogger(), new ComponentSchemaRegistry());
    $schema = $schemaFromType->fromBackedEnumClass(StatusFixtureEnum::class);

    expect($schema->description)
        ->toBeString()
        ->and($schema->description)->toContain('active')
        ->and($schema->description)->toContain('Active and visible to all users.')
        ->and($schema->description)->toContain('archived')
        ->and($schema->description)->toContain('Archived and hidden from normal views.')
        ->and($schema->description)->toContain('draft')
        ->and($schema->description)->toContain('Draft that has not been published yet.');
});

it('OAPI-034: each enum case description line starts with a backtick-quoted value', function (): void {
    $schemaFromType = new JsonSchemaFromType(new NullLogger(), new ComponentSchemaRegistry());
    $schema = $schemaFromType->fromBackedEnumClass(StatusFixtureEnum::class);

    $lines = explode("\n", $schema->description);

    expect($lines)->toHaveCount(3);

    foreach ($lines as $line) {
        expect($line)->toMatch('/^- `[^`]+`: .+/');
    }
});

it('documents a caseless backed enum as an unconstrained schema rather than an empty enum', function (): void {
    $schemaFromType = new JsonSchemaFromType(new NullLogger(), new ComponentSchemaRegistry());
    $schema = $schemaFromType->fromBackedEnumClass(CaselessStatus::class);

    expect(json_decode(json_encode($schema), associative: true))->toBe([]);
});
