<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Lint\Rules;

use OpenApi\Annotations as OA;
use Override;
use Radiergummi\OpenApi\Contracts\Lint\Rule;
use Radiergummi\OpenApi\Contracts\Lint\Severity;
use Radiergummi\OpenApi\Lint\Finding;
use Radiergummi\OpenApi\Lint\FindingLocation;
use Radiergummi\OpenApi\Lint\LintContext;
use Radiergummi\OpenApi\Lint\Tree\ComponentSchemaNode;
use Radiergummi\OpenApi\Lint\Tree\FieldNode;
use Radiergummi\OpenApi\Lint\Visitors\ComponentSchemaRule as ComponentSchemaRuleVisitor;
use Radiergummi\OpenApi\Lint\Visitors\FieldRule as FieldRuleVisitor;

use function Radiergummi\OpenApi\is_undefined;
use function sprintf;

/**
 * Reports schemas that declare `type`, `oneOf`, `anyOf` or `allOf` as an empty array.
 *
 * JSON Schema 2020-12 requires each of these arrays to hold at least one member, so a conformant
 * validator rejects the document. An empty `enum` is legal (if unsatisfiable) and is reported
 * separately by {@see SchemaEnumEmpty}.
 */
final class SchemaKeywordArrayEmpty implements Rule, FieldRuleVisitor, ComponentSchemaRuleVisitor
{
    public string $id = 'schema.keyword-array-empty';
    public Severity $severity = Severity::Broken;
    public string $description = 'A schema declares type, oneOf, anyOf or allOf as an empty array, which is not valid JSON Schema.';

    /** @var list<string> */
    private const array NON_EMPTY_ARRAY_KEYWORDS = ['type', 'oneOf', 'anyOf', 'allOf'];

    /**
     * @return iterable<Finding>
     */
    #[Override]
    public function checkField(FieldNode $field, LintContext $context): iterable
    {
        foreach ($this->emptyKeywords($field->raw) as $keyword) {
            yield $this->finding(
                sprintf('Field "%s"', $field->name),
                $keyword,
                $field->pointer($keyword),
            );
        }
    }

    /**
     * @return iterable<Finding>
     */
    #[Override]
    public function checkComponentSchema(ComponentSchemaNode $componentSchema, LintContext $context): iterable
    {
        foreach ($this->emptyKeywords($componentSchema->raw) as $keyword) {
            yield $this->finding(
                sprintf('Component schema "%s"', $componentSchema->name),
                $keyword,
                $componentSchema->pointer($keyword),
            );
        }
    }

    /**
     * Reads the raw schema because the tree cannot represent the defect: an empty `type` array
     * collapses to "no type declared" on the node.
     *
     * @return list<string>
     */
    private function emptyKeywords(?OA\Schema $schema): array
    {
        if ($schema === null) {
            return [];
        }

        $empty = [];

        foreach (self::NON_EMPTY_ARRAY_KEYWORDS as $keyword) {
            $value = $schema->{$keyword};

            if (!is_undefined($value) && $value === []) {
                $empty[] = $keyword;
            }
        }

        return $empty;
    }

    private function finding(string $subject, string $keyword, string $pointer): Finding
    {
        return new Finding(
            ruleId: $this->id,
            severity: $this->severity,
            message: sprintf(
                '%1$s declares an empty %2$s array (%2$s: []), which is not valid JSON Schema',
                $subject,
                $keyword,
            ),
            location: new FindingLocation(jsonPointer: $pointer),
            fixHint: sprintf('Give %s at least one member or remove the keyword.', $keyword),
        );
    }
}
