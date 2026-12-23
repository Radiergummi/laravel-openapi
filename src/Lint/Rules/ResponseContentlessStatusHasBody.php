<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Lint\Rules;

use OpenApi\Annotations as OA;
use Override;
use Radiergummi\OpenApi\Attributes\Response;
use Radiergummi\OpenApi\Contracts\Lint\Rule;
use Radiergummi\OpenApi\Contracts\Lint\Severity;
use Radiergummi\OpenApi\Lint\Finding;
use Radiergummi\OpenApi\Lint\FindingLocation;
use Radiergummi\OpenApi\Lint\FindingsCollector;
use Radiergummi\OpenApi\Lint\LintContext;
use Radiergummi\OpenApi\Lint\Tree\ResponseNode;
use Radiergummi\OpenApi\Lint\Visitors\PreBuildRule;
use Radiergummi\OpenApi\Lint\Visitors\ResponseRule as ResponseRuleVisitor;
use Radiergummi\OpenApi\Support\Http\HttpStatus;
use Radiergummi\OpenApi\Support\Spec\SpecRegistry;

use function is_array;
use function sprintf;

/**
 * Reports a body declared on a status RFC 9110 forbids content on (204, 205, 304).
 *
 * The inverse of {@see ResponseSuccessEmptyBody}, checked from two sides. An authored
 * `#[Response]` never reaches the document with its body, because the generator leaves it out, so
 * the attribute is read directly and the finding says what was dropped. Any other source (a
 * harvested annotation, a plugin, a transformer) is caught on the document.
 */
final class ResponseContentlessStatusHasBody implements Rule, PreBuildRule, ResponseRuleVisitor
{
    public string $id = self::ID;
    public Severity $severity = Severity::Degraded;
    public string $description = 'A response declares a body on a status that forbids content (204/205/304). An authored #[Response] is emitted without it.';

    public const string ID = 'response.contentless-status-has-body';

    #[Override]
    public function checkConfiguration(
        SpecRegistry $specs,
        array $descriptors,
        FindingsCollector $findings,
    ): void {
        foreach ($descriptors as $descriptor) {
            foreach ($descriptor->actionAttributes(Response::class) as $reflectionAttribute) {
                $response = $reflectionAttribute->newInstance();

                if (
                    !HttpStatus::forbidsContent($response->status)
                    || ($response->schema === null && $response->ref === null)
                ) {
                    continue;
                }

                $findings->emit(new Finding(
                    ruleId: self::ID,
                    severity: $this->severity,
                    message: sprintf(
                        '#[Response] declares a body on status %d, which forbids content; '
                        . 'the response is emitted without it.',
                        $response->status,
                    ),
                    location: FindingLocation::fromDescriptor($descriptor),
                    fixHint: 'Remove `schema:` / `ref:` from the attribute, or declare the body on a status that may carry one.',
                    context: ['status' => $response->status],
                ));
            }
        }
    }

    /**
     * @return iterable<Finding>
     */
    #[Override]
    public function checkResponse(ResponseNode $response, LintContext $context): iterable
    {
        if (!HttpStatus::forbidsContent((int) $response->statusCode) || !$this->declaresContent($response->raw)) {
            return;
        }

        $operation = $response->operation();

        yield new Finding(
            ruleId: $this->id,
            severity: $this->severity,
            message: sprintf(
                'Response %s on %s declares content, which the status forbids',
                $response->statusCode,
                $operation !== null
                    ? sprintf('%s %s', $operation->method->forDisplay(), $operation->pathUri)
                    : '<unknown operation>',
            ),
            fixHint: 'Remove the content from this response, or move it to a status that may carry one.',
        );
    }

    private function declaresContent(?OA\Response $response): bool
    {
        if ($response === null) {
            return false;
        }

        // @phpstan-ignore nullCoalesce.property (swagger-php may leave property unset at runtime)
        $content = $response->content ?? null;

        return is_array($content) && $content !== [];
    }
}
