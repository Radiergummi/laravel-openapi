<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Fixtures\Models;

/**
 * Fixture for a model that inherits both its `decimal:2` cast and a `castAttribute()` replacement.
 */
class InheritedCastAttributeArticle extends OverriddenCastAttributeArticle {}
