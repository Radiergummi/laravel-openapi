<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Support\MethodBody;

use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rule;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;

use function array_all;
use function array_any;
use function array_is_list;
use function count;
use function in_array;
use function is_array;
use function is_string;

/**
 * Maps a single validation field's value expression to its literal ruleset.
 *
 * Passes through literal strings and string-list constants; for array literals keeps only the
 * literal elements and drops dynamic ones (e.g. `Rule::unique()` refines validation, not the
 * schema shape). A `Rule::when()` / `Rule::unless()` call is rebuilt as the {@see ConditionalRules}
 * Laravel would return, from its literal branches; the condition itself is never evaluated.
 *
 * Returns null for a fully dynamic value. Shared by the readers that recover a
 * `rules` array literal from a method body, so the per-field tolerance stays in lockstep.
 *
 * @internal
 */
final readonly class RuleFieldLiteralMapper
{
    /**
     * @return null|array<int, mixed>|string
     */
    public static function map(Expr $fieldValue): string|array|null
    {
        if (!$fieldValue instanceof Array_) {
            $conditional = self::conditionalRules($fieldValue);

            if ($conditional !== null) {
                return [$conditional];
            }

            try {
                $evaluated = AstLiteralEvaluator::evaluate($fieldValue);
            } catch (NonLiteralValueException) {
                return null;
            }

            if (is_string($evaluated)) {
                return $evaluated;
            }

            if (
                is_array($evaluated)
                && array_is_list($evaluated)
                && array_all($evaluated, static fn(mixed $element): bool => is_string($element))
            ) {
                return $evaluated;
            }

            return null;
        }

        $elements = [];

        foreach ($fieldValue->items as $item) {
            if ($item->unpack || $item->key !== null) {
                return null;
            }

            $conditional = self::conditionalRules($item->value);

            if ($conditional !== null) {
                $elements[] = $conditional;

                continue;
            }

            try {
                $elements[] = AstLiteralEvaluator::evaluate($item->value);
            } catch (NonLiteralValueException) {
                // Dynamic element (a Rule object, a call): keep the literal rest of the list.
                continue;
            }
        }

        return $elements;
    }

    /**
     * Rebuilds a `Rule::when()` / `Rule::unless()` call, or returns null when the expression is
     * neither, or when none of its branches is readable.
     */
    private static function conditionalRules(Expr $expression): ?ConditionalRules
    {
        if (
            !$expression instanceof StaticCall
            || !$expression->class instanceof Name
            || $expression->class->toString() !== Rule::class
            || !$expression->name instanceof Identifier
            || !in_array($expression->name->toLowerString(), ['when', 'unless'], strict: true)
            || $expression->isFirstClassCallable()
        ) {
            return null;
        }

        $arguments = $expression->getArgs();

        if (
            count($arguments) < 2
            || array_any(
                $arguments,
                static fn(Arg $argument): bool => $argument->unpack || $argument->name !== null,
            )
        ) {
            return null;
        }

        $rules = self::map($arguments[1]->value);
        $defaultRules = isset($arguments[2]) ? self::map($arguments[2]->value) : [];

        if ($rules === null && ($defaultRules === null || $defaultRules === [])) {
            return null;
        }

        // The condition is unknown here and no consumer evaluates it, so any value will do, and
        // `unless` needs no swap of its branches.
        return new ConditionalRules(true, $rules ?? [], $defaultRules ?? []);
    }
}
