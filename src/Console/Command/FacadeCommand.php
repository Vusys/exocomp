<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Console\Command;

use PhpParser\Node\Stmt\ClassMethod;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Vusys\Exocomp\Analysis\ImportKind;
use Vusys\Exocomp\Console\CommandContext;
use Vusys\Exocomp\Console\IndexedFrameworkCommand;
use Vusys\Exocomp\Framework\Laravel\Binding;
use Vusys\Exocomp\Framework\Laravel\ClassAliases;
use Vusys\Exocomp\Framework\Laravel\FacadeResolver;
use Vusys\Exocomp\Index\SymbolGraph;
use Vusys\Exocomp\Output\Address;
use Vusys\Exocomp\Output\Result;
use Vusys\Exocomp\Output\Row;
use Vusys\Exocomp\Output\Section;
use Vusys\Exocomp\Project\ClassSource;
use Vusys\Exocomp\Project\LoadedClass;
use Vusys\Exocomp\Project\SymbolNotFound;
use Vusys\Exocomp\Source\ParseFailure;
use Vusys\Exocomp\Symbol\Confidence;
use Vusys\Exocomp\Symbol\SymbolRef;

/**
 * A facade call to the class and method that actually run.
 *
 * 678 measured searches were facade questions, and 205 more were reading `vendor/` by hand to
 * answer exactly this. The chain has three hops and none is visible from the call site:
 * `Storage::disk()` goes to a protected accessor method, which returns a container key, which
 * the framework's own bootstrap binds to a class. Following it manually means opening three
 * files in a directory nobody wants to be in.
 */
#[AsCommand(name: 'facade', description: 'Resolve a facade — and optionally one of its methods — to the class that runs')]
final class FacadeCommand extends IndexedFrameworkCommand
{
    protected function configure(): void
    {
        parent::configure();

        $this->addArgument('facade', InputArgument::REQUIRED, 'A facade, optionally with a method: Storage or Storage::disk');
    }

    protected function answer(InputInterface $input, CommandContext $context): Result
    {
        $notes = [];
        $graph = $this->graph($input, $context, $notes);
        $container = $this->container($input, $context, $graph);

        $ref = SymbolRef::parse($this->stringArgument($input, 'facade') ?? '');
        $source = new ClassSource($context->project, $graph, $context->locator);
        $resolver = new FacadeResolver($source, $container->concreteFor(...));

        $facade = $resolver->facadeClass($ref->owner, $this->classesNamed($ref->owner, $graph, $context));

        if (! $facade instanceof LoadedClass) {
            throw new SymbolNotFound($ref->owner, sprintf(
                '"%s" is not a facade — nothing by that name extends %s. Facades are tried as %s%s first, then as a class in this project, then as the class a Laravel alias of that name names, then as a class this project imports by that name.',
                $ref->owner,
                'Illuminate\Support\Facades\Facade',
                'Illuminate\Support\Facades\\',
                $ref->owner,
            ));
        }

        $accessor = $resolver->accessor($facade);

        if ($accessor === null) {
            throw new SymbolNotFound($facade->fqn, sprintf(
                '%s declares no getFacadeAccessor(), so there is nothing to resolve it through',
                $facade->fqn,
            ));
        }

        [$key, $isClassName] = $accessor;
        [$concrete, $confidence, $because, $undecided] = $resolver->concrete($key, $isClassName);

        // An interface or abstract class is a type, not the code that runs (#149).
        if ($undecided) {
            $confidence = Confidence::Textual;
        }

        // Several bindings of the key could win (#150): each is listed, and none is the answer.
        $bound = $concrete === null ? $container->candidatesFor($key) : [];
        $candidates = array_values(array_filter($bound, static fn (Binding $binding): bool => $binding->concrete !== null));
        $targets = $candidates === []
            ? [[$concrete, $because, $undecided ? sprintf('declared on %s, which is not what runs: what runs is whatever the container binds it to', $concrete) : null]]
            : array_map(static fn (Binding $binding): array => [
                $binding->concrete,
                sprintf('bound to "%s" in %s, one of %d bindings that may be the one the container gives', $key, $binding->registeredBy ?? $binding->path, count($bound)),
                sprintf('declared on %s, one of %d classes "%s" may be bound to', $binding->concrete, count($bound), $key),
            ], $candidates);

        $rows = array_map(static fn (array $target): Row => new Row(
            file: $facade->path,
            line: $facade->node->getStartLine(),
            column: null,
            fqn: $target[0],
            kind: 'facade',
            text: sprintf('%s  %s  →  %s', Address::of($facade->path, $facade->node->getStartLine()), $facade->fqn, $target[0] ?? '?'),
            confidence: $confidence,
            note: $target[1],
            extra: ['facade' => $facade->fqn, 'accessor' => $key, 'concrete' => $target[0]],
            carriesAddress: true,
        ), $targets);

        $sections = [new Section('', $rows)];
        $unresolved = [];
        // The question is what runs: a facade with no known concrete class, or a method that
        // could not be placed, has not answered it, and the gap is in what could be read.
        $answered = $concrete !== null && ! $undecided;

        if ($ref->hasMember()) {
            $found = [];

            foreach ($targets as [$class, , $undecidedBecause]) {
                [$placed, $missing] = $this->method($source, $facade, $class, (string) $ref->member, $confidence, $undecidedBecause);
                $found = [...$found, ...$placed];
                $unresolved = [...$unresolved, ...$missing];
            }

            $sections[] = new Section('method', array_values(array_unique($found, SORT_REGULAR)));
            $answered = $found !== [];
        }

        // `extend()` decorates whatever the binding builds, and may return something else.
        foreach ($container->bindings() as $binding) {
            if ($binding->kind === 'extend' && strcasecmp($binding->abstract, $key) === 0) {
                $notes[] = sprintf('"%s" is also decorated by extend() in %s (%s), so what runs is what that closure returns', $key, $binding->registeredBy ?? $binding->path, Address::of($binding->path, $binding->line));
            }
        }

        return new Result(
            header: $isClassName && $concrete === $key && ! $undecided
                ? sprintf('%s names its class directly', $facade->fqn)
                : sprintf('%s resolves through the container key "%s"', $facade->fqn, $key),
            sections: $sections,
            unresolvedTitle: 'not resolved',
            unresolved: $unresolved,
            notes: [...$notes, $because, ...$resolver->notes(), ...$container->notes(), ...$context->notes()],
            found: $answered,
            complete: false,
        );
    }

    /**
     * Every class a short name could be: each one the index declares, not only the first, since
     * a package facade often shares its short name with the class behind it; then the class a
     * Laravel alias of that name names, `Eventy` (#165); then each one a project file imports
     * under that name, which is how a facade in `vendor/` is found.
     *
     * @return iterable<string>
     */
    private function classesNamed(string $short, SymbolGraph $graph, CommandContext $context): iterable
    {
        foreach ($graph->byName($short) as $record) {
            if ($record->isClassLike()) {
                yield $record->fqn;
            }
        }

        $aliased = new ClassAliases($context->project)->of($short)?->fqn;

        if ($aliased !== null) {
            yield $aliased;
        }

        foreach ($graph->pathsMentioning($short) as $path) {
            try {
                $imports = $context->locator->analyse($context->project->path($path))->imports;
            } catch (ParseFailure) {
                continue;
            }

            foreach ($imports as $import) {
                if ($import->kind === ImportKind::ClassLike && strcasecmp($import->alias, $short) === 0) {
                    yield $import->fqn;
                }
            }
        }
    }

    /**
     * The method as it is declared on the concrete class.
     *
     * This reads the class rather than the index, because the concrete class is usually a
     * framework one and `vendor/` is not indexed. Asking the index would report
     * `FilesystemManager::disk()` as undeclared — which is false, and false in the worst
     * direction, since the message would read as a fact about the framework rather than as a
     * gap in what had been indexed.
     *
     * A facade method that genuinely is not declared is the ordinary case rather than an error:
     * the framework's managers forward what they do not implement, and plenty of the rest are
     * macros. Both are reported as what they are.
     *
     * @return array{list<Row>, list<Row>}
     */
    private function method(ClassSource $source, LoadedClass $facade, ?string $concrete, string $member, Confidence $confidence, ?string $undecidedBecause): array
    {
        // A facade can declare its own static methods, and the important ones do: `fake()`,
        // `spy()` and `swap()` live on the facade rather than on the class it resolves to.
        // Looking only at the concrete class reports those as forwarded or macroed, which is
        // wrong about a method declared twenty lines above the accessor.
        $own = $this->declaredMethod($source, $facade->fqn, $member, Confidence::Resolved, 0);

        if ($own instanceof Row) {
            return [[$own], []];
        }

        if ($concrete === null) {
            return [[], [new Row(
                file: '',
                line: null,
                column: null,
                fqn: null,
                kind: 'method',
                text: $member,
                confidence: Confidence::Textual,
                note: 'the concrete class is unknown, so the method cannot be placed',
            )]];
        }

        $found = $this->declaredMethod($source, $concrete, $member, $confidence, 0);

        // Declared on an interface no binding read replaces, or on one of several classes the
        // key may be bound to: where the method may be, not what runs.
        if ($found instanceof Row && $undecidedBecause !== null) {
            return [[], [new Row($found->file, $found->line, $found->column, $found->fqn, $found->kind, $found->text, $found->confidence, $undecidedBecause, $found->extra, $found->carriesAddress)]];
        }

        if ($found instanceof Row) {
            return [[$found], []];
        }

        $class = $source->load($concrete);
        $readable = $class instanceof LoadedClass;

        return [[], [new Row(
            // Where the forwarding happens, if the class could be read; there is no declaration.
            file: $readable ? $class->path : '',
            line: null,
            column: null,
            fqn: $concrete,
            kind: 'method',
            text: $concrete.'::'.$member,
            confidence: Confidence::Textual,
            note: $readable
                ? 'not declared anywhere on the concrete class — it is forwarded, macroed, or handled by __call, none of which is resolvable from the source'
                : 'the concrete class could not be read, so whether it declares this method is unknown',
        )]];
    }

    /**
     * The method, looked for on the class and then up its parents and traits.
     */
    private function declaredMethod(ClassSource $source, string $fqn, string $member, Confidence $confidence, int $depth): ?Row
    {
        if ($depth > 8) {
            return null;
        }

        $class = $source->load($fqn);

        if (! $class instanceof LoadedClass) {
            return null;
        }

        $method = $class->node->getMethod($member);

        if ($method instanceof ClassMethod) {
            return new Row(
                file: $class->path,
                line: $method->getStartLine(),
                column: null,
                fqn: $fqn.'::'.$method->name->toString(),
                kind: 'method',
                text: sprintf('%s  %s::%s()', Address::of($class->path, $method->getStartLine()), $fqn, $method->name->toString()),
                // The method is exactly as well known as the class it was looked for on: a
                // facade that names its class outright gives a resolved answer, and one reached
                // through a container alias gives an inferred one.
                confidence: $confidence,
                note: $depth === 0 ? null : 'inherited into '.$fqn,
                extra: ['method' => $method->name->toString()],
                carriesAddress: true,
            );
        }

        foreach ($this->parentsOf($class) as $parent) {
            $found = $this->declaredMethod($source, $parent, $member, $confidence, $depth + 1);

            if ($found instanceof Row) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function parentsOf(LoadedClass $class): array
    {
        foreach ($class->analysis->declarations as $declaration) {
            if (strcasecmp($declaration->fqn, $class->fqn) === 0) {
                return [...$declaration->traits, ...$declaration->extends];
            }
        }

        return [];
    }
}
