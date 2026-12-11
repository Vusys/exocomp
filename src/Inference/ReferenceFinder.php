<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Inference;

use Closure;
use PhpParser\NodeTraverser;
use PhpToken;
use Vusys\Exocomp\Analysis\Analyser;
use Vusys\Exocomp\Analysis\NameSiteCollector;
use Vusys\Exocomp\Framework\Laravel\AuthModel;
use Vusys\Exocomp\Framework\Laravel\Binding;
use Vusys\Exocomp\Framework\Laravel\BladeSource;
use Vusys\Exocomp\Framework\Laravel\ClassAliases;
use Vusys\Exocomp\Framework\Laravel\ContainerReader;
use Vusys\Exocomp\Framework\Laravel\ServiceProviders;
use Vusys\Exocomp\Index\Index;
use Vusys\Exocomp\Index\SymbolGraph;
use Vusys\Exocomp\Index\SymbolRecord;
use Vusys\Exocomp\Project\ClassSource;
use Vusys\Exocomp\Project\InstalledFunctions;
use Vusys\Exocomp\Project\Project;
use Vusys\Exocomp\Project\SymbolLocator;
use Vusys\Exocomp\Source\ParseFailure;
use Vusys\Exocomp\Source\SourceFile;
use Vusys\Exocomp\Symbol\Confidence;
use Vusys\Exocomp\Symbol\Identifier;
use Vusys\Exocomp\Symbol\SymbolKind;
use Vusys\Exocomp\Symbol\SymbolRef;

/**
 * Every reference to a symbol across the corpus.
 *
 * Candidate files come from the index's record of what each file *mentions*, which is what
 * makes this affordable: a name is referred to in a handful of files, not in six and a half
 * thousand, and only the handful is parsed.
 *
 * That narrowing is also the one place recall could silently be lost, so it is deliberately
 * coarse — the short name alone, case-folded. Anything that could refer to the symbol has to
 * write its name somewhere, except through the dynamic constructs this engine reports as
 * unresolved anyway.
 */
final class ReferenceFinder
{
    /** @var list<string> */
    private array $notes = [];

    private int $unsearched = 0;

    private int $excluded = 0;

    private bool $undeclared = false;

    public function __construct(
        private readonly Project $project,
        private readonly Index $index,
        private readonly Analyser $analyser = new Analyser,
        private readonly ?SymbolLocator $locator = null,
    ) {}

    /**
     * @param  float|null  $deadline  a `microtime(true)` past which no further file is opened; what
     *                                was found is returned, and {@see self::unsearched()} says how
     *                                much was not looked at
     * @param  (callable(int $searched, int $of): void)|null  $progress
     * @return list<Reference>
     */
    public function find(SymbolRef $target, bool $includeStrings = false, ?float $deadline = null, ?callable $progress = null): array
    {
        $graph = $this->index->graph();
        $magic = Magic::forProject($graph, new ClassSource($this->project, $graph, $this->locator), $this->project);
        $shortName = $this->shortName($target->hasMember() ? (string) $target->member : $target->owner);
        $source = new ClassSource($this->project, $graph, $this->locator);
        $container = null;
        $aliases = new ClassAliases($this->project);
        $types = new TypeResolver($graph, $magic, static function (string $abstract) use (&$container, $graph, $source): ?Binding {
            $container ??= new ContainerReader($graph, $source)->read();

            return $container->concreteFor($abstract);
        }, InstalledFunctions::forProject($this->project), $source, AuthModel::lazily($this->project), $aliases);

        // A member the framework lets you call by another name is mentioned by that other name
        // and no other, so the narrowing has to look for both. Getting this wrong would not
        // produce an error — it would produce an empty answer with full confidence in it, which
        // on a rename is how a codebase breaks at runtime.
        $spellings = $target->hasMember() ? $magic->spellings($target->owner, $shortName) : [];
        $undeclared = $this->undeclared($target, $graph, $magic);

        if ($undeclared !== null) {
            $this->notes[] = $undeclared;
            $this->undeclared = true;
        }

        $eloquent = $target->hasMember() ? new EloquentChain($target->owner, $graph, $source, $magic) : null;
        $references = [];

        // A trait method's alias is called on the class using the trait, whose file need not
        // mention the trait at all, so for a trait the spelling alone narrows.
        $isTrait = $graph->classLike($target->owner)?->kind === SymbolKind::TraitType;
        // A class is also mentioned by the names Laravel aliases to it, `\MailHelper`.
        $aliasNames = $target->hasMember() ? [] : $aliases->namesFor($target->owner);
        $candidates = $this->candidates($shortName, $spellings, $isTrait ? null : $this->shortName($target->owner), $aliasNames);

        if ($target->hasMember() && ! $isTrait) {
            $candidates = $this->withCallables($candidates, $shortName, $this->shortName($target->owner));
        }

        // A class is found by its name alone, which the index has already resolved and kept.
        $byName = ! $target->hasMember() && ($graph->classLike($target->owner) instanceof SymbolRecord || ! $graph->function($target->owner) instanceof SymbolRecord);
        $names = [Identifier::fold($target->owner), ...array_map(Identifier::fold(...), $aliasNames)];

        foreach ($candidates as $searched => $path) {
            if ($deadline !== null && microtime(true) > $deadline) {
                $this->unsearched = count($candidates) - $searched;

                break;
            }

            if ($progress !== null) {
                $progress($searched, count($candidates));
            }

            $absolute = $this->project->path($path);

            if (! is_file($absolute)) {
                continue;
            }

            try {
                if ($byName) {
                    $references = [...$references, ...$this->namedAt($target, $this->nameSitesOf((string) @file_get_contents($absolute), $path), $names, $path, $types)];

                    continue;
                }

                [$analysis, $statements] = $this->analyser->analyseWithAst(SourceFile::fromPath($absolute, $path));
            } catch (ParseFailure $failure) {
                // A file that will not parse cannot be searched, and saying so matters: "no
                // references" and "could not look" are different answers, and on a rename the
                // difference is a broken codebase.
                $this->notes[] = sprintf('%s:%d could not be parsed, so it was not searched', $failure->path, $failure->startLine);

                continue;
            }

            $scanner = new ReferenceScanner($target, $analysis, $graph, $types, $magic, $spellings, $undeclared === null, 'no declaration of this name', $eloquent);
            new NodeTraverser($scanner)->traverse($statements);

            $references = [...$references, ...$scanner->references()];
            $this->excluded += $scanner->excluded();
        }

        $references = [...$references, ...$this->bladeReferences($target, $graph, $types, $magic, [...$spellings, ...$aliasNames], $undeclared === null, $eloquent, $shortName, $byName ? $names : null)];

        if ($includeStrings) {
            $references = [...$references, ...$this->stringReferences($target)];
        }

        usort($references, static fn (Reference $a, Reference $b): int => [$a->path, $a->line, $a->column]
            <=> [$b->path, $b->line, $b->column]);

        return $references;
    }

    /**
     * References in Blade views, read through {@see BladeSource}: what `{{ }}`, `@php`, directive
     * arguments and `@inject` hold, and the component classes `<x-…>` and `<livewire:…>` tags
     * name. A view's PHP is read by its syntax, not compiled by Laravel, so nothing found there
     * is stronger than `inferred`.
     *
     * @param  list<string>  $spellings
     * @param  list<string>|null  $names  the folded names a class is written as, when the target is one
     * @return list<Reference>
     */
    private function bladeReferences(SymbolRef $target, SymbolGraph $graph, TypeResolver $types, Magic $magic, array $spellings, bool $declared, ?EloquentChain $eloquent, string $shortName, ?array $names): array
    {
        $directories = $this->viewDirectories($graph);

        if ($directories === []) {
            return [];
        }

        // What a view would have to contain to mention the target: its name, another spelling,
        // or, for a component, its tag.
        $kebab = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $this->shortName($target->owner)));
        $needles = array_values(array_unique(array_filter([$shortName, ...$spellings, $target->hasMember() ? null : $kebab], static fn (?string $needle): bool => $needle !== null && $needle !== '')));
        $compiler = new BladeSource;
        $found = [];
        $read = 0;
        $files = [];

        foreach ($directories as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), '.blade.php')) {
                    $files[$file->getPathname()] = $file;
                }
            }
        }

        foreach ($files as $file) {
            $read++;
            $contents = (string) @file_get_contents($file->getPathname());

            if (! array_any($needles, static fn (string $needle): bool => stripos($contents, $needle) !== false)) {
                continue;
            }

            $path = $this->project->displayPath($file->getPathname());

            try {
                if ($names !== null) {
                    $inView = $this->namedAt($target, $this->nameSitesOf($contents, $path, $compiler->toPhp(...)), $names, $path, $types);
                } else {
                    [$analysis, $statements] = $this->analyser->analyseWithAst(SourceFile::fromString($compiler->toPhp($contents), $path));
                    $scanner = new ReferenceScanner($target, $analysis, $graph, $types, $magic, $spellings, $declared, 'no declaration of this name', $eloquent);
                    new NodeTraverser($scanner)->traverse($statements);
                    $inView = $scanner->references();
                }
            } catch (ParseFailure $failure) {
                $this->notes[] = sprintf('%s:%d could not be read as PHP, so it was not searched', $path, $failure->startLine);

                continue;
            }

            foreach ($inView as $reference) {
                $found[] = new Reference(
                    path: $reference->path,
                    line: $reference->line,
                    column: $reference->column,
                    kind: $reference->kind,
                    confidence: $reference->confidence === Confidence::Resolved ? Confidence::Inferred : $reference->confidence,
                    reason: $reference->reason.', in a Blade view',
                    snippet: $reference->snippet,
                    context: 'view '.$path,
                );
            }
        }

        if ($read > 0) {
            $this->notes[] = sprintf(
                '%d Blade view%s %s searched too; what a view references is at most inferred, because its PHP is read by syntax rather than compiled by Laravel',
                $read,
                $read === 1 ? '' : 's',
                $read === 1 ? 'was' : 'were',
            );
        }

        return $found;
    }

    /**
     * The class names a file writes: kept by the index for these bytes, or read now and kept.
     * They are a fact about the bytes alone, so the same bytes anywhere share them. Under
     * `--no-sync` a file's bytes need not be the ones indexed, which is why they are hashed here
     * rather than looked up by path. A Blade view is kept under its own bytes too, apart from
     * PHP's, so it is compiled only when it changes.
     *
     * @param  (Closure(string): string)|null  $compile  turns a view's bytes into the PHP to read
     * @return array<string, list<array{string, string, int, int, string, string}>>
     *
     * @throws ParseFailure
     */
    private function nameSitesOf(string $contents, string $path, ?Closure $compile = null): array
    {
        $hash = ($compile instanceof Closure ? 'blade:' : '').hash('xxh128', $contents);
        $sites = $this->index->store->nameSites($hash);

        if ($sites === null) {
            $php = $compile instanceof Closure ? $compile($contents) : $contents;
            $sites = $this->analyser->analyse(SourceFile::fromString($php, $path), nameSites: true)->nameSites ?? [];
            $this->index->store->putNameSites($hash, $sites);
        }

        return $sites;
    }

    /**
     * The references to a class among the names a file writes: each name that resolves to it,
     * `resolved`, and each global name Laravel aliases to it, `\MailHelper`, which is no more
     * than `inferred` because the name written is the alias's and renaming the class does not
     * rewrite it.
     *
     * @param  array<string, list<array{string, string, int, int, string, string}>>  $sites  {@see NameSiteCollector::sites()}
     * @param  list<string>  $names  the folded class name and its aliases: no other site can match
     * @return list<Reference>
     */
    private function namedAt(SymbolRef $target, array $sites, array $names, string $path, TypeResolver $types): array
    {
        $found = [];

        foreach (array_unique($names) as $name) {
            foreach ($sites[$name] ?? [] as [$kind, $written, $line, $column, $snippet, $context]) {
                [$confidence, $reason] = match (true) {
                    strcasecmp($written, $target->owner) === 0 => [Confidence::Resolved, $kind === NameSiteCollector::IMPORT ? 'use statement' : 'resolved name'],
                    $kind === NameSiteCollector::IMPORT => [null, ''],
                    default => $this->aliasedTo($written, $target->owner, $types),
                };

                if ($confidence !== null) {
                    $found[] = new Reference($path, $line, $column, $kind, $confidence, $reason, $snippet, str_replace(NameSiteCollector::PATH, $path, $context));
                }
            }
        }

        return $found;
    }

    /**
     * @return array{?Confidence, string}
     */
    private function aliasedTo(string $written, string $owner, TypeResolver $types): array
    {
        $alias = $types->aliased($written);

        return $alias instanceof ResolvedType && strcasecmp((string) $alias->fqn, $owner) === 0
            ? [Confidence::weakest($alias->confidence, Confidence::Inferred), $alias->reason]
            : [null, ''];
    }

    /**
     * `resources/views`, and every view directory a service provider registers with
     * `loadViewsFrom()` (#162), which is where a package's views live. One a provider computes
     * is not searched, and the notes say so.
     *
     * @return list<string>
     */
    private function viewDirectories(SymbolGraph $graph): array
    {
        $providers = ServiceProviders::read($graph, new ClassSource($this->project, $graph, $this->locator), $this->project);
        $this->notes = [...$this->notes, ...$providers->unfollowedNote(ServiceProviders::VIEWS, 'the views they register were not searched')];
        $directories = [$this->project->path('resources/views')];

        foreach ($providers->followed(ServiceProviders::VIEWS) as $registration) {
            $directories[] = (string) $registration->target;
        }

        // A directory inside another is walked once, as part of the outer one.
        $directories = array_values(array_unique(array_filter($directories, is_dir(...))));
        sort($directories);

        return array_values(array_filter($directories, static fn (string $directory): bool => ! array_any($directories, static fn (string $outer): bool => str_starts_with($directory, $outer.'/'))));
    }

    /**
     * A class name written as a string is invisible to name resolution and to the index, and it
     * is the hazard that makes a rename dangerous: config arrays, container bindings keyed by
     * string, and `morphTo` type columns all hold them. Finding them means reading files the
     * index would not have suggested, so it is opt-in — and everything found this way is
     * `textual`, because a matching string is not evidence that it means the class.
     *
     * @return list<Reference>
     */
    private function stringReferences(SymbolRef $target): array
    {
        $needle = $target->hasMember() ? (string) $target->member : $target->owner;
        $found = [];

        foreach ($this->index->store->paths($this->project->root) as $path) {
            $absolute = $this->project->path($path);
            $contents = is_file($absolute) ? @file_get_contents($absolute) : false;

            if ($contents === false) {
                continue;
            }

            foreach ($this->literalOccurrences($contents, $needle) as [$line, $column, $snippet]) {
                $found[] = new Reference(
                    path: $path,
                    line: $line,
                    column: $column,
                    kind: 'string',
                    confidence: Confidence::Textual,
                    reason: 'the name appears as a string literal',
                    snippet: $snippet,
                    context: '(string literal)',
                );
            }
        }

        return $found;
    }

    /**
     * @return list<array{int, int, string}>
     */
    private function literalOccurrences(string $contents, string $needle): array
    {
        // Both spellings a PHP string can use for a namespace separator.
        $candidates = array_unique([$needle, str_replace('\\', '\\\\', $needle)]);

        if (array_filter($candidates, static fn (string $candidate): bool => str_contains($contents, $candidate)) === []) {
            return [];
        }

        // Only inside a string token, and only as a whole name: `function sync()` and `'async'`
        // are not the string `'sync'`.
        $pattern = '/(?<![\w\\\\])(?:'.implode('|', array_map(static fn (string $candidate): string => preg_quote($candidate, '/'), $candidates)).')(?![\w\\\\])/';
        $found = [];

        foreach (PhpToken::tokenize($contents) as $token) {
            if (! $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                continue;
            }

            preg_match_all($pattern, $token->text, $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[0] as [, $offset]) {
                $position = $token->pos + $offset;
                $lineStart = (int) strrpos("\n".substr($contents, 0, $position), "\n");
                $lines = substr_count($token->text, "\n", 0, $offset);
                $text = trim(explode("\n", $token->text)[$lines]);

                // Cut on a character boundary. This runs over arbitrary source, so a byte cut
                // would split a multi-byte character and produce a record that is not valid
                // UTF-8 — the same fault this tool's own `check` rule exists to catch.
                $snippet = strlen($text) > 90 ? mb_strcut($text, 0, 90, 'UTF-8').'…' : $text;

                $found[] = [$token->line + $lines, $position - $lineStart + 1, $snippet];
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * Whether the member searched for is provably declared nowhere in the class's ancestry —
     * which makes every match a name rather than a reference to anything that was asked about.
     */
    public function searchedForNothing(): bool
    {
        return $this->undeclared;
    }

    /**
     * How many calls were proved not to be on the target and left out — see {@see EloquentChain}.
     */
    public function excluded(): int
    {
        return $this->excluded;
    }

    /**
     * How many candidate files were never opened because the deadline passed first. Anything
     * other than zero means the answer is a lower bound, and must be reported as one.
     */
    public function unsearched(): int
    {
        return $this->unsearched;
    }

    /**
     * Whether the member being searched for is declared at all.
     *
     * Asked once, about the target, rather than at every call site — it is a property of the
     * question, not of the answers. A name that no declaration and no magic accounts for still
     * matches text, and those matches are worth showing; calling them references to a
     * declaration that is not there is not.
     *
     * Only a class read to the end of its ancestry can prove this. Anything whose parents leave
     * the corpus — which is most of a framework application — has an API larger than anything
     * readable, and an absence there says nothing.
     */
    private function undeclared(SymbolRef $target, SymbolGraph $graph, Magic $magic): ?string
    {
        if (! $target->hasMember()) {
            return null;
        }

        $owner = $target->owner;
        $member = (string) $target->member;
        $members = new Members($graph);

        foreach ([SymbolKind::Method, SymbolKind::Property, SymbolKind::Constant, SymbolKind::EnumCase] as $kind) {
            if ($members->declared($owner, $member, $kind) instanceof SymbolRecord) {
                return null;
            }
        }

        if (! $members->isComplete($owner)) {
            return null;
        }

        if ($magic->method($owner, $member) instanceof MagicMember || $magic->property($owner, $member) instanceof MagicMember) {
            return null;
        }

        return sprintf('%s declares no %s, and its ancestry is readable to the end — so every match is a name, not a reference to a declaration', $owner, $member);
    }

    /**
     * The files worth opening.
     *
     * The primary name narrows on its own: anything that could refer to the symbol has to write
     * its name somewhere. A second spelling cannot narrow on its own — `active` appears in 719
     * files of one measured application against 9 for `scopeActive` — so it is paired with the
     * owner's short name, which costs nothing in recall: a call site whose receiver *resolves*
     * to a class had that class's name written in the same file, in an import, a type hint, a
     * docblock or the `extends` clause. That is the same argument the primary narrowing already
     * rests on, applied to the other half of the pair.
     *
     * Without the pairing this search took 30 seconds where it takes two.
     *
     * @param  list<string>  $spellings
     * @param  list<string>  $aliases  other names the class is written as
     * @return list<string>
     */
    private function candidates(string $primary, array $spellings, ?string $owner, array $aliases = []): array
    {
        $paths = [];

        foreach ([[$primary], ...array_map(static fn (string $alias): array => [$alias], $aliases), ...array_map(static fn (string $spelling): array => $owner === null ? [$spelling] : [$spelling, $owner], $spellings)] as $names) {
            foreach ($this->index->store->pathsMentioning($this->project->root, $names) as $path) {
                $paths[$path] = true;
            }
        }

        $found = array_keys($paths);
        sort($found);

        return $found;
    }

    /**
     * Adds the files that may name the member as a callable, `[Order::class, 'refund']`. The
     * method half is a string, which the index does not record as a mention, so these are the
     * files that mention the class and `::class`, kept when the name is written there quoted:
     * a cheap read, and a parse only for those.
     *
     * ponytail: a subclass named in the pair, `[SubOrder::class, 'refund']`, is not looked for;
     * that needs the subclasses' short names here too.
     *
     * @param  list<string>  $candidates
     * @return list<string>
     */
    private function withCallables(array $candidates, string $member, string $owner): array
    {
        $paths = array_fill_keys($candidates, true);
        $quoted = '/([\'"])'.preg_quote($member, '/').'\1/i';

        foreach ($this->index->store->pathsMentioning($this->project->root, [$owner, 'class']) as $path) {
            $absolute = $this->project->path($path);

            if (! isset($paths[$path]) && is_file($absolute) && preg_match($quoted, (string) @file_get_contents($absolute)) === 1) {
                $paths[$path] = true;
            }
        }

        $found = array_keys($paths);
        sort($found);

        return $found;
    }

    private function shortName(string $fqn): string
    {
        $position = strrpos($fqn, '\\');

        return $position === false ? $fqn : substr($fqn, $position + 1);
    }
}
