<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature\Plugins\Core;

use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Route;
use LogicException;
use Radiergummi\OpenApi\Support\Generator\OpenApiGenerator;
use Radiergummi\OpenApi\Support\Spec\SpecRegistry;
use Radiergummi\OpenApi\Tests\Fixtures\Models\DecimalCastArticle;

uses()->group('openapi');

class DecimalCastResponseController extends Controller
{
    public function show(): DecimalCastArticle
    {
        throw new LogicException('Signature-only fixture; never invoked.');
    }
}

beforeEach(function (): void {
    Route::get('/decimal-cast-articles/{article}', [DecimalCastResponseController::class, 'show']);
});

it('documents a decimal cast with its pattern in a valid document', function (): void {
    $document = app(OpenApiGenerator::class)
        ->generate(app(SpecRegistry::class)->default(), app()->environment());

    expect($document->validate())->toBeTrue();

    $properties = generateSpec()['components']['schemas']['DecimalCastArticle']['properties'];

    expect($properties['amount'])->toBe(['type' => 'string', 'pattern' => '^-?\d+\.\d{2}$'])
        ->and($properties['whole'])->toBe(['type' => 'string', 'pattern' => '^-?\d+$'])
        ->and($properties['discount'])->toBe([
            'type' => ['string', 'null'],
            'pattern' => '^-?\d+\.\d{2}$',
        ])
        ->and($properties['encrypted'])->toBe(['type' => 'string']);
});

it('keeps the backslashes of the pattern intact in both output formats', function (): void {
    $document = app(OpenApiGenerator::class)
        ->generate(app(SpecRegistry::class)->default(), app()->environment());

    $fromJson = json_decode($document->toJson(), associative: true, flags: JSON_THROW_ON_ERROR);

    expect($document->toYaml())->toContain("pattern: '^-?\\d+\\.\\d{2}$'")
        ->and($fromJson['components']['schemas']['DecimalCastArticle']['properties']['amount'])
        ->toBe(['type' => 'string', 'pattern' => '^-?\d+\.\d{2}$']);
});
