<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Plugins\Core\Lint;

use Radiergummi\OpenApi\Contracts\Lint\Rule;
use Radiergummi\OpenApi\Contracts\Lint\Severity;
use Radiergummi\OpenApi\Lint\FindingsCollector;
use Radiergummi\OpenApi\Support\Extraction\ValidationRulesToSchema;

/**
 * Registration stub for the `rule.invalid-property-name` finding.
 *
 * Detection runs in {@see ValidationRulesToSchema}: non-string property names are dropped and this
 * rule ID is emitted into the {@see FindingsCollector}. This class exists only to register the
 * rule ID so suppressions, severity overrides, and the lint catalog work correctly.
 */
final class RuleInvalidPropertyName implements Rule
{
    public string $id = 'rule.invalid-property-name';
    public Severity $severity = Severity::Underspecified;
    public string $description = 'A SelfDocumentingRule returned a non-string property name; the entry was dropped.';
}
