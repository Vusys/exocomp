<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Vusys\Exocomp\Console\CommandContext;
use Vusys\Exocomp\Console\IndexedFrameworkCommand;
use Vusys\Exocomp\Framework\Laravel\Column;
use Vusys\Exocomp\Framework\Laravel\SchemaReplay;
use Vusys\Exocomp\Framework\Laravel\ServiceProviders;
use Vusys\Exocomp\Framework\Laravel\Table;
use Vusys\Exocomp\Output\Address;
use Vusys\Exocomp\Output\Result;
use Vusys\Exocomp\Output\Row;
use Vusys\Exocomp\Output\Section;
use Vusys\Exocomp\Project\SymbolNotFound;
use Vusys\Exocomp\Symbol\Confidence;

/**
 * What a table looks like, reconstructed from the schema dump and the migrations after it.
 *
 * This answers 108 measured searches that were reading migration files by hand to work out
 * whether a column exists and what it holds — the `firstOrCreate`-versus-unique-index family of
 * question, where the answer decides whether a race condition is real.
 *
 * Nothing here is read from a database, and every row says so: a reconstruction is
 * {@see Confidence::Inferred} however carefully it is assembled, because a migration that was
 * never run, or a rollback, or a hand-applied change, are all invisible from the source. Where
 * the reader hit something it could not follow — raw SQL, most often — the table is reported as
 * incomplete rather than quietly short a column.
 *
 * The migrations a package's service provider registers with `loadMigrationsFrom()` are part of
 * the history, so the providers are read from the index, which is why this needs one (#154).
 */
#[AsCommand(name: 'schema', description: 'Reconstruct a table\'s columns and indexes from the migration history')]
final class SchemaCommand extends IndexedFrameworkCommand
{
    protected function configure(): void
    {
        parent::configure();

        $this->addArgument('table', InputArgument::OPTIONAL, 'The table to describe; omit to list every table the history creates');
    }

    protected function answer(InputInterface $input, CommandContext $context): Result
    {
        $this->refuseRevision($context, 'it replays the migration directory as it stands');

        $notes = [];
        $providers = $this->providers($input, $context, $this->graph($input, $context, $notes));
        $schema = $this->laravel($context)->schema($context->project, $providers);
        $schema->addNotes($notes);
        $name = $this->stringArgument($input, 'table');

        return $name === null
            ? $this->listTables($schema, $context, $providers)
            : $this->describe($schema, $name, $context, $providers);
    }

    /**
     * `database/migrations`, and the paths providers add, for an answer that found nothing,
     * with any `loadMigrationsFrom()` that could not be followed.
     *
     * @return array{string, string}
     */
    private function read(ServiceProviders $providers, string $conjunction): array
    {
        $registered = count($providers->followed(ServiceProviders::MIGRATIONS));

        return [
            $registered === 0
                ? 'database/migrations'
                : sprintf('database/migrations %s the %s service providers register', $conjunction, $registered === 1 ? 'path' : $registered.' paths'),
            implode('', array_map(static fn (string $note): string => '; '.$note, $providers->unfollowedNote(ServiceProviders::MIGRATIONS, 'the migrations they load are missing'))),
        ];
    }

    private function describe(SchemaReplay $schema, string $name, CommandContext $context, ServiceProviders $providers): Result
    {
        [$read, $unfollowed] = $this->read($providers, 'or');
        $table = $schema->table($name);

        if (! $table instanceof Table && $schema->history($name) !== null) {
            throw new SymbolNotFound($name, sprintf('there is no table called "%s" now: it was %s', $name, $schema->history($name)));
        }

        if (! $table instanceof Table) {
            throw new SymbolNotFound($name, sprintf(
                'no migration in %s creates a table called "%s" — %d migrations were read%s%s',
                $read,
                $name,
                $schema->migrationsRead(),
                $schema->dumps() === [] ? ' and there is no squashed schema dump' : ', on top of '.implode(', ', $schema->dumps()),
                $unfollowed,
            ));
        }

        $columns = array_values($table->columns);
        $addresses = array_map(
            static fn (Column $column): string => Address::of($column->path, $column->line),
            $columns,
        );
        $width = Address::width($addresses);

        [$kept, $elided] = $context->budget->apply(array_map(
            fn (Column $column): Row => $this->columnRow($table, $column, $width),
            $columns,
        ));

        $sections = [new Section(sprintf('columns of %s', $table->name), $kept)];

        if ($table->indexes !== []) {
            $indexWidth = Address::width(array_map(static fn (array $index): string => Address::of($index['path'], $index['line']), $table->indexes));
            $sections[] = new Section('indexes', array_map(
                fn (array $index): Row => $this->indexRow($table, $index, $indexWidth),
                $table->indexes,
            ));
        }

        return new Result(
            header: sprintf(
                '%s — %d column%s, %d index%s',
                $table->name,
                count($table->columns),
                count($table->columns) === 1 ? '' : 's',
                count($table->indexes),
                count($table->indexes) === 1 ? '' : 'es',
            ),
            sections: $sections,
            unresolvedTitle: 'not read',
            unresolved: array_map(
                static fn (array $entry): Row => new Row(
                    file: $entry['path'],
                    line: $entry['line'],
                    column: null,
                    fqn: null,
                    kind: 'migration',
                    text: Address::of($entry['path'], $entry['line']),
                    confidence: Confidence::Textual,
                    note: $entry['reason'],
                    carriesAddress: true,
                ),
                $table->unread,
            ),
            elided: $elided,
            notes: [
                ...($table->connection === null ? [] : [sprintf('created on the "%s" connection, not the default one', $table->connection)]),
                ...$this->provenance($schema),
                ...$schema->notes(),
            ],
        );
    }

    private function listTables(SchemaReplay $schema, CommandContext $context, ServiceProviders $providers): Result
    {
        [$read, $unfollowed] = $this->read($providers, 'and');
        $tables = $schema->tables();
        $width = Address::width(array_map(
            static fn (Table $table): string => Address::of($table->createdIn ?? 'database/migrations', $table->createdAtLine === 0 ? null : $table->createdAtLine),
            array_values($tables),
        ));

        if ($tables === []) {
            throw new SymbolNotFound('schema', sprintf(
                'no tables could be reconstructed — %d migrations were read from %s%s',
                $schema->migrationsRead(),
                $read,
                $unfollowed,
            ));
        }

        [$kept, $elided] = $context->budget->apply(array_map(
            fn (Table $table): Row => new Row(
                file: $table->createdIn ?? 'database/migrations',
                line: $table->createdAtLine === 0 ? null : $table->createdAtLine,
                column: null,
                fqn: null,
                kind: 'table',
                text: rtrim(sprintf(
                    '%s  %-40s %d columns%s',
                    str_pad(Address::of($table->createdIn ?? 'database/migrations', $table->createdAtLine === 0 ? null : $table->createdAtLine), $width),
                    $table->name,
                    count($table->columns),
                    $table->isComplete() ? '' : '   (incomplete)',
                )),
                confidence: Confidence::Inferred,
                extra: ['table' => $table->name, 'columns' => count($table->columns), 'complete' => $table->isComplete()],
                carriesAddress: true,
            ),
            array_values($tables),
        ));

        return new Result(
            header: sprintf('%d tables', count($tables)),
            sections: [new Section('', $kept)],
            elided: $elided,
            notes: [...$this->provenance($schema), ...$schema->notes()],
        );
    }

    private function columnRow(Table $table, Column $column, int $width): Row
    {
        return new Row(
            file: $column->path,
            line: $column->line,
            column: null,
            fqn: null,
            kind: 'column',
            text: rtrim(str_pad(Address::of($column->path, $column->line), $width).'  '.str_pad($column->name, 32).' '.$column->render()),
            confidence: Confidence::Inferred,
            extra: ['table' => $table->name, 'column' => $column->name, 'type' => $column->type, 'modifiers' => implode(' ', $column->modifiers)],
            carriesAddress: true,
        );
    }

    /**
     * @param  array{kind: string, columns: list<string>, path: string, line: int, name?: string, references?: string}  $index
     */
    private function indexRow(Table $table, array $index, int $width): Row
    {
        return new Row(
            file: $index['path'],
            line: $index['line'],
            column: null,
            fqn: null,
            kind: 'index',
            text: rtrim(sprintf('%s  %-10s %s   %s', str_pad(Address::of($index['path'], $index['line']), $width), $index['kind'], implode(', ', $index['columns']), isset($index['references']) ? '(→ '.$index['references'].')' : $index['name'] ?? '')),
            confidence: Confidence::Inferred,
            extra: ['table' => $table->name, 'index' => $index['kind'], 'columns' => implode(',', $index['columns'])] + (isset($index['name']) ? ['name' => $index['name']] : []) + (isset($index['references']) ? ['references' => $index['references']] : []),
            carriesAddress: true,
        );
    }

    /**
     * Where the answer came from, stated every time.
     *
     * @return list<string>
     */
    private function provenance(SchemaReplay $schema): array
    {
        $sources = $schema->dumps();
        $sources[] = sprintf('%d migrations', $schema->migrationsRead())
            .($schema->migrationsSkipped() === 0 ? '' : sprintf(', skipping the %d %s as run', $schema->migrationsSkipped(), count($schema->dumps()) === 1 ? 'the dump records' : 'the dumps record'));

        return [sprintf(
            'reconstructed from %s; this is the source\'s account of the schema, not the database\'s',
            implode(' then ', $sources),
        )];
    }
}
