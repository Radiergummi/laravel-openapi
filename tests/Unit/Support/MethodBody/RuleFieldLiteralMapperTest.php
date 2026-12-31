<?php

declare(strict_types=1);

use Illuminate\Validation\ConditionalRules;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\Expression;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Radiergummi\OpenApi\Support\MethodBody\RuleFieldLiteralMapper;

uses()->group('openapi');

function ruleExpression(string $code): Expr
{
    $statements = new ParserFactory()->createForNewestSupportedVersion()->parse(
        "<?php use Illuminate\\Validation\\Rule; {$code};",
    );
    $statement = new NodeTraverser(new NameResolver())->traverse($statements ?? [])[1];

    assert($statement instanceof Expression);

    return $statement->expr;
}

it('rebuilds a conditional call from its literal branches', function (
    string $code,
    array|string $rules,
    array $defaultRules,
): void {
    expect(RuleFieldLiteralMapper::map(ruleExpression($code)))
        ->toEqual([new ConditionalRules(true, $rules, $defaultRules)]);
})->with([
    'inside a rule list' => ['[Rule::when($condition, ["nullable"])]', ['nullable'], []],
    'as the whole ruleset' => ['Rule::when($condition, "nullable|integer")', 'nullable|integer', []],
    'both branches' => ['[Rule::when($condition, ["required"], ["nullable"])]', ['required'], ['nullable']],
    'unless' => ['[Rule::unless($condition, ["nullable"])]', ['nullable'], []],
    'a dynamic element' => ['[Rule::when($condition, ["nullable", Rule::unique("a")])]', ['nullable'], []],
    'one unreadable branch' => ['[Rule::when($condition, $rules, ["nullable"])]', [], ['nullable']],
]);

it('drops a conditional call it cannot read', function (string $code): void {
    expect(RuleFieldLiteralMapper::map(ruleExpression($code)))->toBe(['integer']);
})->with([
    'closure rules' => ['[Rule::when($condition, fn () => ["nullable"]), "integer"]'],
    'named arguments' => ['[Rule::when(condition: true, rules: ["nullable"]), "integer"]'],
    'spread arguments' => ['[Rule::when(...$arguments), "integer"]'],
    'another class' => ['[Other::when($condition, ["nullable"]), "integer"]'],
]);
