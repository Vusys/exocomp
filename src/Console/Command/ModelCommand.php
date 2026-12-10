<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Vusys\Exocomp\Console\CommandContext;
use Vusys\Exocomp\Console\IndexedFrameworkCommand;
use Vusys\Exocomp\Framework\Laravel\Dispatched;
use Vusys\Exocomp\Framework\Laravel\DispatchEdge;
use Vusys\Exocomp\Framework\Laravel\EloquentModel;
use Vusys\Exocomp\Framework\Laravel\LaravelProfile;
use Vusys\Exocomp\Framework\Laravel\ModelFact;
use Vusys\Exocomp\Framework\Laravel\ModelReader;
use Vusys\Exocomp\Framework\Laravel\ObserverReader;
use Vusys\Exocomp\Framework\Laravel\ServiceProviders;
use Vusys\Exocomp\Output\Address;
use Vusys\Exocomp\Output\Result;
use Vusys\Exocomp\Output\Row;
use Vusys\Exocomp\Output\Section;
use Vusys\Exocomp\Project\ClassSource;
use Vusys\Exocomp\Project\SymbolNotFound;

/**
 * Everything an Eloquent model is, in one call.
 *
 * The 139 measured searches for `$table`, `$fillable` and `$casts` were mostly a file-opening
 * exercise: the answer is routinely on a parent or flattened in from a trait, so finding
 * nothing in the model's own body is the normal first result rather than the answer. This
 * walks the chain once and says which class each fact came from.
 *
 * The relations are the part no language-only tool gives you. `phpactor` can say that
 * `lines()` exists and returns `HasMany`; it cannot say that the far end is `App\Models\OrderLine`,
 * which is the thing being asked. And where the far end genuinely is not knowable — a `morphTo`,
 * a class named by a computed string — that is reported as a finding rather than as an absence.
 */
#[AsCommand(name: 'model', description: 'Describe an Eloquent model: table, attributes, casts, relations, scopes and traits')]
final class ModelCommand extends IndexedFrameworkCommand
{
    /**
     * The order facts are presented in — most-asked first. `table` and the relations are what
     * the measured searches were after; the rest is what someone reads next.
     *
     * @var list<array{string, string}>
     */
    private const array GROUPS = [
        ['attribute', 'attributes'],
        ['relation', 'relations'],
        ['accessor', 'accessors'],
        ['casts', 'casts'],
        ['attributes', 'attribute defaults'],
        ['fillable', 'fillable'],
        ['guarded', 'guarded'],
        ['hidden', 'hidden'],
        ['visible', 'visible'],
        ['appends', 'appends'],
        ['with', 'eager loaded'],
        ['touches', 'touches'],
        ['dates', 'dates'],
        ['local scope', 'local scopes'],
        ['scope', 'global scopes'],
        ['observer', 'observers'],
        ['trait', 'traits'],
        ['annotated', 'annotated properties'],
    ];

    protected function configure(): void
    {
        parent::configure();

        $this
            ->addArgument('model', InputArgument::REQUIRED, 'A model class, by short name (Order) or fully-qualified name')
            ->addOption('only', null, InputOption::VALUE_REQUIRED, 'Show one group only: '.implode(', ', array_column(self::GROUPS, 0)));
    }

    protected function answer(InputInterface $input, CommandContext $context): Result
    {
        $notes = [];
        $graph = $this->graph($input, $context, $notes);
        $profile = $this->laravel($context);

        $name = trim($this->stringArgument($input, 'model') ?? '', '\\');
        $record = $this->resolveClass($graph->byName($name), $name, $notes);

        $reader = new ModelReader($graph, new ClassSource($context->project, $graph, $context->locator));

        if (! $reader->isModel($record->fqn)) {
            throw new SymbolNotFound($record->fqn, sprintf(
                '%s is not an Eloquent model — nothing in its ancestry extends %s. Use "exocomp members %s" to read it as an ordinary class.',
                $record->fqn,
                LaravelProfile::MODEL,
                $record->fqn,
            ));
        }

        $providers = $this->providers($input, $context, $graph);
        $model = $reader->read(
            $record->fqn,
            static fn (): array => $profile->schema($context->project, $providers)->tables(),
        );
        $notes = [...$notes, ...$providers->unfollowedNote(ServiceProviders::MIGRATIONS, 'the tables they create are not checked against')];

        if (! $model instanceof EloquentModel) {
            throw new SymbolNotFound($record->fqn, sprintf('%s is indexed but its source could not be read', $record->fqn));
        }

        return $this->present($model, $input, $context, $notes);
    }

    /**
     * @param  list<string>  $notes
     */
    private function present(EloquentModel $model, InputInterface $input, CommandContext $context, array $notes): Result
    {
        $only = $this->stringOption($input, 'only');
        $sections = [];
        $shown = 0;

        foreach (self::GROUPS as [$group, $title]) {
            // `--only scope` means scopes of either kind.
            if ($only !== null && $only !== $group && ($only !== 'scope' || $group !== 'local scope')) {
                continue;
            }

            $facts = $group === 'observer' ? $this->observers($model->fqn, $context) : $model->group($group);

            if ($facts === []) {
                continue;
            }

            $width = Address::width(array_map(
                static fn (ModelFact $fact): string => Address::of($fact->path, $fact->line),
                $facts,
            ));

            $sections[] = new Section($title, array_map(
                fn (ModelFact $fact): Row => $this->row($fact, $width),
                $facts,
            ));

            $shown += count($facts);
        }

        $declinedWidth = Address::width(array_map(
            static fn (ModelFact $fact): string => Address::of($fact->path, $fact->line),
            $model->declined,
        ));

        // `--only` narrows the sections, and it has to narrow the trailing block the same way
        // rather than suppressing it: a scope that could not be read is the most important thing
        // `--only scope` has to say.
        $declined = $only === null
            ? $model->declined
            : array_values(array_filter($model->declined, static fn (ModelFact $fact): bool => $fact->group === $only));

        if ($only !== null && $sections === [] && $declined === []) {
            throw new SymbolNotFound($only, sprintf('%s has nothing in the "%s" group', $model->fqn, $only));
        }

        [$kept, $elided] = $context->budget->apply(array_map(
            fn (ModelFact $fact): Row => $this->row($fact, $declinedWidth, withNote: false),
            $declined,
        ));

        return new Result(
            header: sprintf('%s   %s', $model->fqn, Address::of($model->path, $model->line)),
            sections: $sections,
            unresolvedTitle: 'not read from the source',
            unresolved: $kept,
            elided: $elided,
            notes: [...$notes, ...$model->notes, ...$context->notes()],
        );
    }

    /**
     * The observers registered for the model: `#[ObservedBy]`, `Model::observe()` and an event
     * provider's `$observers`, read where `reaches` reads them.
     *
     * @return list<ModelFact>
     */
    private function observers(string $model, CommandContext $context): array
    {
        $short = Dispatched::shortName($model);
        $paths = [];

        foreach (['observe', 'observers', 'ObservedBy'] as $spelling) {
            $paths = [...$paths, ...$context->index()->store->pathsMentioning($context->project->root, [$short, $spelling])];
        }

        return array_map(
            static fn (DispatchEdge $edge): ModelFact => new ModelFact('observer', Dispatched::shortName((string) $edge->counterpart), $edge->counterpart, $edge->confidence, $edge->path, $edge->line, $edge->note, $edge->counterpart),
            new ObserverReader()->read($model, array_values(array_unique($paths)), $context->project->path(...)),
        );
    }

    /**
     * @param  bool  $withNote  false for the trailing block, which renders the reason in its own
     *                          column — spelling it out twice would double the widest line in
     *                          the answer
     */
    private function row(ModelFact $fact, int $width, bool $withNote = true): Row
    {
        // Padded even with no value, so a note lines up with the values above and below it.
        $label = sprintf('%-22s %s', $fact->name, $fact->value ?? '');
        $text = rtrim(str_pad(Address::of($fact->path, $fact->line), $width).'  '.$label.($withNote && $fact->note !== null ? '   '.$fact->note : ''));

        return new Row(
            file: $fact->path,
            line: $fact->line,
            column: null,
            fqn: $fact->declaredBy,
            kind: $fact->group,
            text: $text,
            confidence: $fact->confidence,
            note: $fact->note,
            extra: ['name' => $fact->name, 'value' => $fact->value],
            carriesAddress: true,
        );
    }
}
