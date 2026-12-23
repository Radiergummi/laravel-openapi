<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\PhpStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Radiergummi\OpenApi\PhpStan\Rules\ResponseContentlessStatusHasBodyRule;

/**
 * @extends RuleTestCase<ResponseContentlessStatusHasBodyRule>
 */
final class ResponseContentlessStatusHasBodyRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ResponseContentlessStatusHasBodyRule();
    }

    public function testFlagsBodyOnContentlessStatus(): void
    {
        $message = static fn(int $status): string => "#[Response] declares a body on status {$status}, "
            . 'which forbids content; the response is emitted without it.';

        $this->analyse([__DIR__ . '/Data/response-contentless-status-has-body.php'], [
            [$message(204), 14],
            [$message(205), 20],
            [$message(304), 26],
            [$message(204), 32],
            [$message(204), 38],
            [$message(204), 44],
        ]);
    }
}
