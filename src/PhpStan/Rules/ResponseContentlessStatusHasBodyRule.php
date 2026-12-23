<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\PhpStan\Rules;

use Override;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleError;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\ShouldNotHappenException;
use Radiergummi\OpenApi\Attributes\Response;
use Radiergummi\OpenApi\PhpStan\Support\AttributeHelpers;
use Radiergummi\OpenApi\Support\Http\HttpStatus;

use function assert;
use function count;
use function is_int;
use function sprintf;

/**
 * Flags `#[Response]` usages that declare a body (`ref` or `schema`) on a status that forbids
 * content (204, 205, 304).
 *
 * The generator leaves the body out of the document, so the argument has no effect and usually
 * means the status or the body was copied from another response. Only statically known statuses
 * are checked; the `response.contentless-status-has-body` lint rule covers the rest.
 *
 * @implements Rule<Node\Attribute>
 */
final class ResponseContentlessStatusHasBodyRule implements Rule
{
    #[Override]
    public function getNodeType(): string
    {
        return Node\Attribute::class;
    }

    /**
     * @return list<RuleError>
     *
     * @throws ShouldNotHappenException
     */
    #[Override]
    public function processNode(Node $node, Scope $scope): array
    {
        assert($node instanceof Node\Attribute);

        if ($node->name->toString() !== Response::class) {
            return [];
        }

        if (
            !AttributeHelpers::argumentIsProvided($node, 'ref')
            && !AttributeHelpers::argumentIsProvided($node, 'schema')
        ) {
            return [];
        }

        $status = $this->resolveStatus($node, $scope);

        if ($status === null || !HttpStatus::forbidsContent($status)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                '#[Response] declares a body on status %d, which forbids content; '
                . 'the response is emitted without it.',
                $status,
            ))->identifier('openapi.response.contentlessStatusHasBody')->build(),
        ];
    }

    /** The status when it is a single statically known integer, null otherwise. */
    private function resolveStatus(Node\Attribute $attribute, Scope $scope): ?int
    {
        $argument = AttributeHelpers::getArgument($attribute, 'status');

        if ($argument === null) {
            return null;
        }

        $constants = $scope->getType($argument->value)->getConstantScalarValues();

        if (count($constants) !== 1 || !is_int($constants[0])) {
            return null;
        }

        return $constants[0];
    }
}
