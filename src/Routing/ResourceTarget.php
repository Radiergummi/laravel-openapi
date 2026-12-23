<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Routing;

use Radiergummi\OpenApi\Support\Http\HttpStatus;

/*
 * The resource an action returns: its class and cardinality. When no concrete resource is named
 * but the wrapped model is knowable, `modelClass` is set instead. A target with neither is
 * ambiguous: the collection item class cannot be derived.
 */
final class ResourceTarget
{
    public bool $isAmbiguous {
        get => $this->resourceClass === null && $this->modelClass === null;
    }

    /**
     * Whether the resource is part of the document at all. An action that authored a status which
     * cannot carry a resource body (any non-2xx, or `204` / `205`, on which RFC 9110 forbids
     * content) returns the resource at runtime but documents no response for it.
     */
    public bool $carriesBody {
        get => $this->authoredStatus === null || (
            $this->authoredStatus >= 200
            && $this->authoredStatus < 300
            && !HttpStatus::forbidsContent($this->authoredStatus)
        );
    }

    /**
     * @param null|class-string $resourceClass
     * @param null|class-string $modelClass     Model wrapped by a base `JsonResource`; mutually
     *                                          exclusive with `resourceClass`.
     * @param bool              $paginated      Whether a collection carries the
     *                                          `{data, links, meta}` envelope or a plain `{data}`
     *                                          envelope.
     * @param null|int          $authoredStatus The status the action authored on a
     *                                          `response()->json(<resource>, <status>)` wrapper,
     *                                          whatever it is: a status that cannot carry a
     *                                          resource body is a valid reading, not an absent
     *                                          one. Null means none was authored, none was
     *                                          statically readable, or several returns disagreed,
     *                                          so the conventional status applies.
     */
    public function __construct(
        public readonly ?string $resourceClass,
        public readonly bool $isCollection,
        public readonly ?string $modelClass = null,
        public readonly bool $paginated = true,
        public readonly ?int $authoredStatus = null,
    ) {}
}
