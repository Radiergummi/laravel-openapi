<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Container\BindingResolutionException;
use InvalidArgumentException;
use JsonException;
use Radiergummi\OpenApi\Support\Generator\OpenApiGenerationOrchestrator;
use Radiergummi\OpenApi\Support\Provenance\SourceMapEntry;
use Radiergummi\OpenApi\Support\Spec\SpecRegistry;
use ReflectionException;
use RuntimeException;
use Symfony\Component\TypeInfo\Exception\UnsupportedException;
use UnexpectedValueException;

use function array_keys;
use function array_map;
use function class_basename;
use function class_exists;
use function count;
use function implode;
use function is_string;
use function json_encode;
use function sprintf;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Explains where one value of the generated document comes from.
 *
 * Takes a JSON Pointer into the document and reports the pipeline stage that wrote it, the route
 * action or component builder behind it, and, for a derived operation field, which source won.
 * `openapi:why` answers the neighbouring question of whether a route is in a spec at all.
 */
class ExplainCommand extends Command
{
    protected $signature = 'openapi:explain
        {pointer : JSON Pointer into the generated document, e.g. /paths/api/users/get/summary.}
        {--spec= : Name of the spec to explain. Defaults to the default spec.}
        {--json : Print the explanation as JSON.}';

    protected $description = 'Explain where a value in the generated OpenAPI document comes from';

    /**
     * @throws BindingResolutionException
     * @throws InvalidArgumentException
     * @throws JsonException
     * @throws ReflectionException
     * @throws RuntimeException
     * @throws UnexpectedValueException
     * @throws UnsupportedException
     */
    public function handle(OpenApiGenerationOrchestrator $orchestrator, SpecRegistry $registry): int
    {
        $specOption = $this->option('spec');
        $spec = is_string($specOption) && $specOption !== '' ? $specOption : $registry->default()->name;

        if (!$registry->has($spec)) {
            $this->components->error("Spec '{$spec}' is not defined.");

            return self::FAILURE;
        }

        $entry = $orchestrator->explainOne($spec)->explain((string) $this->argument('pointer'));

        if ($this->option('json')) {
            $this->line(json_encode(
                $this->toArray($spec, $entry),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ));
        } else {
            $this->render($spec, $entry);
        }

        return $entry->exists ? self::SUCCESS : self::FAILURE;
    }

    // region Private helpers

    /**
     * @throws JsonException
     */
    private function render(string $spec, SourceMapEntry $entry): void
    {
        $this->line('Pointer: ' . ($entry->pointer === '' ? '(document root)' : $entry->pointer));
        $this->line('  spec: ' . $spec);

        if (!$entry->exists) {
            $this->renderAbsent($entry);
        } elseif ($entry->leafCount === 1 && $entry->stages !== [] && $entry->value !== null) {
            $this->line('  value: ' . json_encode($entry->value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->line(sprintf('  contains: %d value(s)', $entry->leafCount));
        }

        $this->renderStages($entry);
        $this->renderOperation($entry);
        $this->renderComponent($entry);

        if ($entry->reference !== null) {
            $this->line('');
            $this->line("References {$entry->reference}; explain that pointer for what it contains.");
        }
    }

    private function renderAbsent(SourceMapEntry $entry): void
    {
        $this->line('  not in the document');

        if ($entry->removedBy !== null) {
            $this->line('  removed by: ' . class_basename($entry->removedBy));
        }

        $this->line('  nearest existing: ' . ($entry->nearestPointer ?: '(document root)'));
    }

    private function renderStages(SourceMapEntry $entry): void
    {
        if ($entry->stages === []) {
            return;
        }

        $this->line('');
        $this->line(count($entry->stages) === 1 ? 'Written by:' : 'Written by (values per stage):');

        foreach ($entry->stages as $stage => $leaves) {
            $this->line(sprintf(
                '    %s%s',
                class_basename($stage),
                count($entry->stages) === 1 ? '' : " ({$leaves})",
            ));
        }

        if ($entry->earlierStages !== []) {
            $this->line('    earlier: ' . implode(', ', array_map(class_basename(...), $entry->earlierStages)));
        }
    }

    private function renderOperation(SourceMapEntry $entry): void
    {
        $operation = $entry->operation;

        if ($operation === null) {
            return;
        }

        $this->line('');
        $this->line('Operation:');
        $this->line('    action: ' . ($operation->action ?? '(closure)'));

        if ($operation->file !== null) {
            $this->line("    declared at: {$operation->file}:{$operation->line}");
        }

        if ($operation->routeName !== null) {
            $this->line("    route: {$operation->routeName}");
        }

        $field = $entry->field;

        if ($field === null) {
            return;
        }

        $this->line('');
        $this->line($entry->fieldChangedBy === null
            ? "Field {$field->field}:"
            : sprintf(
                'Field %s (as built, before %s changed it):',
                $field->field,
                class_exists($entry->fieldChangedBy)
                    ? class_basename($entry->fieldChangedBy)
                    : $entry->fieldChangedBy,
            ));
        $this->line("    source: {$field->source} ({$field->reason})");

        foreach ($field->supersededBy as $candidate) {
            $this->line("    superseded: {$candidate}");
        }
    }

    private function renderComponent(SourceMapEntry $entry): void
    {
        if ($entry->componentKey === null) {
            return;
        }

        $this->line('');
        $this->line("Component {$entry->componentKey}:");

        if ($entry->componentClass !== null) {
            $this->line("    built from: {$entry->componentClass}");
        }

        $provenance = $entry->component;

        if ($provenance === null) {
            return;
        }

        $detail = class_basename($provenance->producer);

        if ($provenance->degraded) {
            $detail .= ' (degraded' . ($provenance->reason !== null ? ": {$provenance->reason}" : '') . ')';
        } elseif ($provenance->reason !== null) {
            $detail .= " ({$provenance->reason})";
        }

        $this->line("    producer: {$detail}");

        foreach ($provenance->supersededBy as $producer) {
            $this->line('    superseded: ' . class_basename($producer));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(string $spec, SourceMapEntry $entry): array
    {
        return [
            'spec' => $spec,
            'pointer' => $entry->pointer,
            'exists' => $entry->exists,
            'value' => $entry->value,
            'values' => $entry->leafCount,
            'stages' => array_map(
                static fn(string $stage, int $leaves): array => ['stage' => $stage, 'values' => $leaves],
                array_keys($entry->stages),
                $entry->stages,
            ),
            'earlierStages' => $entry->earlierStages,
            'removedBy' => $entry->removedBy,
            'nearestPointer' => $entry->nearestPointer,
            'reference' => $entry->reference,
            'operation' => $entry->operation === null ? null : [
                'action' => $entry->operation->action,
                'file' => $entry->operation->file,
                'line' => $entry->operation->line,
                'route' => $entry->operation->routeName,
            ],
            'field' => $entry->field === null ? null : [
                'field' => $entry->field->field,
                'value' => $entry->field->value,
                'source' => $entry->field->source,
                'reason' => $entry->field->reason,
                'supersededBy' => $entry->field->supersededBy,
                'changedBy' => $entry->fieldChangedBy,
            ],
            'component' => $entry->componentKey === null ? null : [
                'key' => $entry->componentKey,
                'class' => $entry->componentClass,
                'producer' => $entry->component?->producer,
                'degraded' => $entry->component?->degraded,
                'reason' => $entry->component?->reason,
                'supersededBy' => $entry->component->supersededBy ?? [],
            ],
        ];
    }

    // endregion
}
