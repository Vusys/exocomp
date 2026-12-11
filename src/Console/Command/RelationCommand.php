<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Console\Command;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Vusys\Exocomp\Analysis\Declaration;
use Vusys\Exocomp\Console\CommandContext;
use Vusys\Exocomp\Console\IndexedCommand;
use Vusys\Exocomp\Index\SymbolGraph;
use Vusys\Exocomp\Index\SymbolRecord;
use Vusys\Exocomp\Output\Result;
use Vusys\Exocomp\Output\Row;
use Vusys\Exocomp\Output\Section;
use Vusys\Exocomp\Project\AmbiguousName;
use Vusys\Exocomp\Project\SymbolNotFound;
use Vusys\Exocomp\Symbol\Confidence;
use Vusys\Exocomp\Symbol\Identifier;
use Vusys\Exocomp\Symbol\SymbolKind;
use Vusys\Exocomp\Symbol\SymbolRef;

/**
 * The shared body of the three inheritance queries.
 *
 * All of this is syntactic. Working out who extends a class needs the `extends` clause and
 * nothing else — no types, no inference — which is why the inheritance graph lands a whole
 * phase before the machinery usually assumed to be its prerequisite.
 */
abstract class RelationCommand extends IndexedCommand
{
    protected function configure(): void
    {
        parent::configure();

        $this
            ->addArgument('name', InputArgument::REQUIRED, 'The class, interface or trait to look for users of')
            ->addOption('direct', null, InputOption::VALUE_NONE, 'Only immediate relations, not the whole subtree');

        $this->addUnresolvedOption();
    }

    /**
     * @return list<SymbolRecord>
     */
    abstract protected function relatives(SymbolGraph $graph, string $fqn, bool $recursive): array;

    abstract protected function noun(int $count): string;

    /**
     * The kind the subject has to be for the question to make sense, with the command that
     * answers the question for the other kinds; null when any class-like will do.
     *
     * @return ?array{SymbolKind, string}
     */
    protected function expects(): ?array
    {
        return null;
    }

    protected function answer(InputInterface $input, CommandContext $context): Result
    {
        $notes = [];
        $graph = $this->graph($input, $context, $notes);
        $ref = SymbolRef::parse($this->stringArgument($input, 'name') ?? '');
        $subject = $graph->namedClassLike($ref->owner);

        // Resolving the subject first means "no such class" and "no subclasses" are different
        // answers. Conflating them would let a typo read as a clean bill of health.
        //
        // The index is not the only place a class can be, though. "Everything that extends
        // `Illuminate\Database\Eloquent\Model`" is one of the most useful questions there is,
        // and its subject lives in `vendor/`, which is not indexed — so a subject the index does
        // not know is looked up through Composer's autoload map before it is refused. The edges
        // themselves were never the problem: they are recorded by the files that declare the
        // children, so they exist whether or not the parent does.
        $fqn = $subject instanceof SymbolRecord ? $subject->fqn : $this->outsideTheIndex($ref, $graph, $context, $notes);

        // A short name the locator corrected is in the index after all, under its real name,
        // and is held to the same kind check as when it is asked for by that name.
        $subject ??= $graph->classLike($fqn);

        // "0 implementors" of a class, or "0 users" of something that is not a trait, read as
        // an answer when the question could not have one.
        $expected = $this->expects();

        if ($expected !== null && $subject instanceof SymbolRecord && $subject->kind !== $expected[0]) {
            throw new SymbolNotFound($ref->owner, sprintf(
                '%s is %s %s, not %s %s — %s',
                $subject->fqn,
                $subject->kind === SymbolKind::InterfaceType ? 'an' : 'a',
                $subject->kind->value,
                $expected[0] === SymbolKind::InterfaceType ? 'an' : 'a',
                $expected[0]->value,
                sprintf($expected[1], "'".$subject->fqn."'"),
            ));
        }

        $recursive = ! $this->boolOption($input, 'direct');
        $records = $this->relatives($graph, $fqn, $recursive);
        $records = [...$records, ...$this->anonymousRelatives($graph, $context, [$fqn, ...array_map(static fn (SymbolRecord $record): string => $record->fqn, $recursive ? $records : [])], $recursive)];
        // A class that cannot be read is outside the application, and nothing outside the
        // application extends a class of its own, so only a subject outside it can be missed.
        $undecided = $recursive && (! $subject instanceof SymbolRecord || str_starts_with($subject->path, 'vendor/'))
            ? $this->undecided($graph, $records)
            : [];
        $width = $this->addressWidth([...$records, ...array_column($undecided, 0)]);

        [$kept, $elided] = $context->budget->apply(array_map(
            fn (SymbolRecord $record): Row => $this->located($record, $width, '   '.$record->kind->value),
            $records,
        ));

        [$unresolved, $groups] = $this->unresolvedBlock(array_map(
            function (array $pair) use ($width): Row {
                $reason = sprintf('%s is not indexed, built in, an alias, or anywhere Composer would place it', $pair[1]);
                $row = $this->located($pair[0], $width, '   '.$reason);

                return new Row($row->file, $row->line, $row->column, $row->fqn, $row->kind, $row->text, Confidence::Textual, $reason, $row->extra, true);
            },
            $undecided,
        ), $input);

        return new Result(
            header: sprintf('%d %s of %s', count($records), $this->noun(count($records)), $fqn).$this->breakdown($records),
            sections: [new Section('', $kept)],
            unresolvedTitle: 'not decided: the ancestry runs into a class that cannot be read',
            unresolved: $unresolved,
            elided: $elided,
            notes: [...$notes, ...$context->notes()],
            found: $records !== [],
            unresolvedGroups: $groups,
            complete: $undecided === [],
        );
    }

    /**
     * The classes not listed whose ancestry could not be followed to its end, each with the
     * class it stops at: any of them may be one of the relatives.
     *
     * @param  list<SymbolRecord>  $records
     * @return list<array{SymbolRecord, string}>
     */
    private function undecided(SymbolGraph $graph, array $records): array
    {
        $listed = array_fill_keys(array_map(static fn (SymbolRecord $record): string => Identifier::fold($record->fqn), $records), true);
        $undecided = [];

        foreach ($graph->unreadableAncestors($this->edges()) as $name => $stopped) {
            foreach ($stopped as $record) {
                $key = Identifier::fold($record->fqn);

                if (! isset($listed[$key])) {
                    $listed[$key] = true;
                    $undecided[] = [$record, $name];
                }
            }
        }

        return $undecided;
    }

    /**
     * The edge kinds that make a class one of the relatives: the first is the direct relation,
     * the rest are followed down from there, as {@see SymbolGraph} follows them.
     *
     * @return non-empty-list<string>
     */
    abstract protected function edges(): array;

    /**
     * Anonymous classes related to the subject or to one of its named relatives. They are not
     * in the index, which records declarations by name, so the files mentioning one of those
     * names and writing `new class` are read for them. A Laravel migration is one, and left out
     * the answer said "8 subclasses" of `Migration` where 313 more extended it.
     *
     * @param  list<string>  $related
     * @return list<SymbolRecord>
     */
    private function anonymousRelatives(SymbolGraph $graph, CommandContext $context, array $related, bool $recursive): array
    {
        $folded = array_fill_keys(array_map(Identifier::fold(...), $related), true);
        $kinds = $recursive ? $this->edges() : [$this->edges()[0]];
        $paths = [];

        foreach ($related as $fqn) {
            foreach ($graph->pathsMentioning($this->shortName($fqn)) as $path) {
                $paths[$path] = true;
            }
        }

        $found = [];

        foreach (array_keys($paths) as $path) {
            $absolute = $context->project->root.'/'.$path;
            $source = @file_get_contents($absolute);

            if ($source === false || preg_match('/\bnew\s+(#\[.*?\]\s*)*(readonly\s+)?class\b/is', $source) !== 1) {
                continue;
            }

            foreach ($context->locator->analyse($absolute)->anonymousClasses as $anonymous) {
                $class = $anonymous->declaration;

                if ($class === null || ! $this->relates($class, $kinds, $folded)) {
                    continue;
                }

                $found[] = new SymbolRecord(
                    path: $path,
                    fqn: $class->fqn,
                    name: $class->name,
                    kind: $class->kind,
                    owner: null,
                    line: $class->startLine,
                    endLine: $class->endLine,
                    column: $class->startColumn,
                    signature: $class->signature,
                    fullSignature: $class->fullSignature,
                    modifiers: implode(' ', $class->modifiers),
                    isPromoted: false,
                    hasBody: true,
                );
            }
        }

        return $found;
    }

    /**
     * @param  list<string>  $kinds
     * @param  array<string, true>  $folded
     */
    private function relates(Declaration $class, array $kinds, array $folded): bool
    {
        $targets = ['extends' => $class->extends, 'implements' => $class->implements, 'uses' => $class->traits];

        foreach ($kinds as $kind) {
            foreach ($targets[$kind] ?? [] as $target) {
                if (isset($folded[Identifier::fold($target)])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What else the count holds besides classes. An interface extending the subject is listed,
     * because its implementors implement the subject too, but it implements nothing itself, and
     * a bare "2 implementors" overstated the concrete classes.
     *
     * @param  list<SymbolRecord>  $records
     */
    protected function breakdown(array $records): string
    {
        $interfaces = count(array_filter($records, static fn (SymbolRecord $record): bool => $record->kind === SymbolKind::InterfaceType));

        return $interfaces === 0 || ($this->expects()[0] ?? null) !== SymbolKind::InterfaceType
            ? ''
            : sprintf('  (%d of them %s that extend%s it)', $interfaces, $interfaces === 1 ? 'an interface' : 'interfaces', $interfaces === 1 ? 's' : '');
    }

    /**
     * @param  list<string>  $notes
     */
    private function outsideTheIndex(SymbolRef $ref, SymbolGraph $graph, CommandContext $context, array &$notes): string
    {
        try {
            $located = $context->locator->locateOwner($ref);
        } catch (AmbiguousName $ambiguous) {
            throw $ambiguous;
        } catch (SymbolNotFound) {
            $name = ltrim($ref->owner, '\\');

            // `Throwable`, `JsonSerializable`: PHP declares them, and the classes that inherit
            // them through a built-in parent are followed by reflection.
            if ((class_exists($name, false) || interface_exists($name, false)) && new \ReflectionClass($name)->isInternal()) {
                return new \ReflectionClass($name)->getName();
            }

            throw new SymbolNotFound($ref->owner, sprintf(
                '"%s" is not a class, interface or trait in the index, and Composer cannot place it either — check the name with: exocomp locate %s',
                $ref->owner,
                $this->shortName($ref->owner),
            ));
        }

        if ($graph->classLike($located->declaration->fqn) instanceof SymbolRecord) {
            return $located->declaration->fqn;
        }

        $notes[] = sprintf(
            '%s is outside the indexed source roots; it was placed at %s through Composer\'s autoload map',
            $located->declaration->fqn,
            $located->analysis->file->displayPath,
        );

        return $located->declaration->fqn;
    }

    private function shortName(string $fqn): string
    {
        $position = strrpos($fqn, '\\');

        return $position === false ? $fqn : substr($fqn, $position + 1);
    }
}
