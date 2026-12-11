<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Framework\Laravel;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use Vusys\Exocomp\Analysis\Analyser;
use Vusys\Exocomp\Analysis\LiteralValue;
use Vusys\Exocomp\Index\SymbolGraph;
use Vusys\Exocomp\Index\SymbolRecord;
use Vusys\Exocomp\Output\Counted;
use Vusys\Exocomp\Project\ClassSource;
use Vusys\Exocomp\Project\LoadedClass;
use Vusys\Exocomp\Symbol\Confidence;

/**
 * Reads the container out of the service providers.
 *
 * Container bindings are where a language-only call graph comes apart: `app(Reader::class)`
 * returns something whose class is decided in a file the call site never mentions, and the 22
 * measured searches for bindings were people following that thread by hand.
 *
 * Providers are found by inheritance rather than by convention — anything extending
 * `ServiceProvider`, wherever it lives — because an application that keeps providers outside
 * `app/Providers` is not an unusual application.
 *
 * A binding whose concrete side is a closure is followed exactly one step: a closure whose
 * return is a single `new X` is that X, and anything more involved is declined. Guessing
 * further would produce the confident half-answer that makes a graph untrustworthy.
 */
final class ContainerReader
{
    /** @var list<string> */
    private const array BINDS = ['bind', 'bindif', 'singleton', 'singletonif', 'scoped', 'scopedif', 'instance'];

    /** @var list<Binding> */
    private array $bindings = [];

    /** @var list<Binding> */
    private array $declined = [];

    /** @var list<Binding> */
    private array $morphMap = [];

    /** @var list<string> */
    private array $notes = [];

    private int $providersRead = 0;

    /** @var list<string> */
    private array $unread = [];

    public function __construct(
        private readonly SymbolGraph $graph,
        private readonly ClassSource $source,
    ) {}

    /**
     * @param  ?callable(string): list<ConfigEntry>  $config  resolves a config key to its
     *                                                        definitions, so a morph map given
     *                                                        as `config('morph-map')` can be
     *                                                        followed rather than declined
     */
    public function read(?callable $config = null): self
    {
        foreach ($this->providers() as $record) {
            $class = $this->source->load($record->fqn);

            if (! $class instanceof LoadedClass) {
                continue;
            }

            $this->providersRead++;
            $this->readDeclaredBindings($class);
            $this->readBindings($class);
            $this->readAliases($class);
            $this->readContextual($class);
            $this->readMorphMap($class, $config);
        }

        return $this;
    }

    /**
     * @return list<Binding>
     */
    public function bindings(): array
    {
        return $this->bindings;
    }

    /**
     * @return list<Binding>
     */
    public function declined(): array
    {
        return $this->declined;
    }

    /**
     * @return list<Binding>
     */
    public function morphMap(): array
    {
        return $this->morphMap;
    }

    public function providersRead(): int
    {
        return $this->providersRead;
    }

    /**
     * The classes that may be service providers but were not read, because their ancestry could
     * not be followed: a "none" is then not the whole story.
     *
     * @return list<string>
     */
    public function unread(): array
    {
        return $this->unread;
    }

    /**
     * @return list<string>
     */
    public function notes(): array
    {
        return [...$this->notes, ...$this->source->notes()];
    }

    /**
     * @param  list<string>  $notes  what reading the config said, which the morph map is read from
     */
    public function addNotes(array $notes): void
    {
        $this->notes = [...$this->notes, ...$notes];
    }

    /**
     * What an abstract name resolves to, if anything registered it.
     *
     * One binding when one can be said to win ({@see self::candidatesFor()}); when several can,
     * a binding with no concrete class, of kind `ambiguous`, whose note names them. A binding
     * with no concrete class means the key is bound but to what is not known, so a caller does
     * not fall back to a framework default the application replaced.
     */
    public function concreteFor(string $abstract): ?Binding
    {
        $candidates = $this->candidatesFor($abstract);

        if (count($candidates) < 2) {
            return $candidates[0] ?? null;
        }

        return new Binding(
            $abstract,
            null,
            'ambiguous',
            $candidates[0]->path,
            $candidates[0]->line,
            Confidence::Textual,
            sprintf('bound %d ways, and which one the container gives is decided at runtime: %s', count($candidates), implode(', ', array_map(
                static fn (Binding $binding): string => sprintf('%s in %s', $binding->concrete ?? 'a class its factory decides', $binding->registeredBy ?? $binding->path),
                $candidates,
            ))),
        );
    }

    /**
     * Every binding of an abstract name that may be the one the container gives (#150).
     *
     * The last registration wins, and Laravel registers the framework's providers first, then
     * the packages' and then the application's, so an application provider that rebinds
     * `translator` replaces the framework's binding whether or not the framework's provider is
     * still registered. A `bindIf()` replaces nothing. Within one of those tiers the order is not
     * read, so two bindings to different classes are both candidates, and a tier whose bindings
     * are all conditional leaves the tier below it in the running.
     *
     * @return list<Binding> the most likely first
     */
    public function candidatesFor(string $abstract): array
    {
        $tiers = [];

        // A binding whose factory could not be read still replaces what came before it.
        foreach ([...$this->bindings, ...$this->declined] as $binding) {
            if ($binding->context === null && ! in_array($binding->kind, ['extend', 'tag', 'morph'], true) && strcasecmp($binding->abstract, $abstract) === 0) {
                $tiers[$this->tier($binding)][] = $binding;
            }
        }

        krsort($tiers);
        $candidates = [];

        foreach ($tiers as $tier) {
            foreach (array_reverse($tier) as $binding) {
                $candidates[strtolower($binding->concrete ?? $binding->path.':'.$binding->line)] ??= $binding;
            }

            if (! array_all($tier, static fn (Binding $binding): bool => $binding->conditional)) {
                break;
            }
        }

        return array_values($candidates);
    }

    /**
     * When a binding is registered, relative to the others: a `bindIf()` replaces nothing, the
     * framework's providers run first, then the packages', then the application's.
     */
    private function tier(Binding $binding): int
    {
        return match (true) {
            str_ends_with($binding->kind, 'if') => 0,
            str_starts_with((string) $binding->registeredBy, 'Illuminate\\') => 1,
            str_starts_with($binding->path, 'vendor/') => 2,
            default => 3,
        };
    }

    /**
     * @return list<SymbolRecord>
     */
    private function providers(): array
    {
        $found = $this->graph->subclasses(LaravelProfile::SERVICE_PROVIDER, recursive: true);

        if ($found === []) {
            $this->notes[] = 'no class in the indexed source roots extends '.LaravelProfile::SERVICE_PROVIDER;
        }

        // A provider is found by its ancestry, through `vendor/` as well (#128). One whose
        // ancestry runs into a class that cannot be read may be a provider all the same.
        $listed = array_fill_keys(array_map(static fn (SymbolRecord $record): string => strtolower($record->fqn), $found), true);

        foreach ($this->graph->unreadableAncestors(['extends']) as $name => $records) {
            foreach ($records as $record) {
                if (str_ends_with($record->fqn, 'Provider') && ! isset($listed[strtolower($record->fqn)])) {
                    $this->unread[] = sprintf('%s (%s cannot be read)', $record->fqn, $name);
                }
            }
        }

        if ($this->unread !== []) {
            $this->notes[] = sprintf(
                '%s not read, because %s ancestry runs into a class that is not indexed, built in, an alias, or anywhere Composer would place it, so whether %s a service provider is not known: %s',
                Counted::of(count($this->unread), 'possible service provider'),
                count($this->unread) === 1 ? 'its' : 'their',
                count($this->unread) === 1 ? 'it is' : 'they are',
                implode(', ', $this->unread),
            );
        }

        return $found;
    }

    private function readBindings(LoadedClass $class): void
    {
        foreach ($this->containerCalls($class) as [$method, $arguments, $line, $conditional]) {
            // `extend(X::class, fn ($x) => …)` decorates what the container gives for X, and
            // `tag([A::class, B::class], 'name')` is what `tagged('name')` gives back.
            if ($method === 'extend' && ($abstract = $arguments === [] ? null : $this->name($arguments[0]->value, $class)) !== null) {
                $this->bindings[] = new Binding($abstract, null, 'extend', $class->path, $line, Confidence::Inferred, 'decorated by a closure: what the container gives is what that returns', $class->fqn);

                continue;
            }

            if ($method === 'tag' && count($arguments) >= 2 && is_string($tag = LiteralValue::scalar($arguments[1]->value))) {
                $tagged = $arguments[0]->value instanceof Expr\Array_ ? array_map(static fn (Node\ArrayItem $item): Expr => $item->value, $arguments[0]->value->items) : [$arguments[0]->value];

                foreach ($tagged as $item) {
                    $member = $this->name($item, $class);

                    if ($member !== null) {
                        $this->bindings[] = new Binding($tag, $member, 'tag', $class->path, $line, Confidence::Resolved, 'tagged; tagged() gives every class with the tag', $class->fqn);
                    }
                }

                continue;
            }

            if (! in_array($method, self::BINDS, true)) {
                continue;
            }

            $abstract = $arguments === [] ? null : $this->name($arguments[0]->value, $class);

            if ($abstract === null) {
                $this->declined[] = new Binding('?', null, $method, $class->path, $line, Confidence::Textual, 'the abstract is not named literally', $class->fqn);

                continue;
            }

            // `singleton(Foo::class)` with no second argument binds the class to itself.
            $second = $arguments[1]->value ?? null;

            if (! $second instanceof Expr) {
                $this->bindings[] = new Binding($abstract, $abstract, $method, $class->path, $line, Confidence::Resolved, 'bound to itself', $class->fqn, conditional: $conditional);

                continue;
            }

            $this->recordConcrete($class, $abstract, $method, $second, $line, conditional: $conditional);
        }
    }

    private function recordConcrete(LoadedClass $class, string $abstract, string $method, Expr $expression, int $line, ?string $context = null, bool $conditional = false): void
    {
        $direct = $this->name($expression);

        if ($direct !== null) {
            $literal = $expression instanceof Expr\ClassConstFetch;

            $this->bindings[] = new Binding(
                $abstract,
                $direct,
                $method,
                $class->path,
                $line,
                $literal ? Confidence::Resolved : Confidence::Inferred,
                $literal ? null : 'named by a string rather than ::class',
                $class->fqn,
                $context,
                $conditional,
            );

            return;
        }

        $looked = $this->containerLookup($expression);

        if ($looked !== null) {
            $this->bindings[] = new Binding($abstract, $looked, $method, $class->path, $line, Confidence::Inferred, 'the factory resolves it from the container', $class->fqn, $context, $conditional);

            return;
        }

        // `instance('x', new Gateway())`: the object itself, not a factory.
        if ($expression instanceof Expr\New_ && $expression->class instanceof Node\Name) {
            $this->bindings[] = new Binding($abstract, Analyser::resolvedName($expression->class), $method, $class->path, $line, Confidence::Resolved, 'the instance is a `new`', $class->fqn, $context, $conditional);

            return;
        }

        $constructed = $this->singleConstruction($expression);

        if ($constructed !== null) {
            $this->bindings[] = new Binding(
                $abstract,
                $constructed,
                $method,
                $class->path,
                $line,
                Confidence::Inferred,
                'the factory returns one `new`, so this is what it builds',
                $class->fqn,
                $context,
                $conditional,
            );

            return;
        }

        $this->declined[] = new Binding(
            $abstract,
            null,
            $method,
            $class->path,
            $line,
            Confidence::Textual,
            'built by a factory that does more than construct one class',
            $class->fqn,
            $context,
            $conditional,
        );
    }

    /**
     * A closure whose return is a single `new X`, and nothing cleverer. Following further would
     * mean evaluating the factory, which is where a static reader starts inventing answers.
     */
    private function singleConstruction(Expr $expression): ?string
    {
        if (! $expression instanceof Expr\Closure && ! $expression instanceof Expr\ArrowFunction) {
            return null;
        }

        $constructions = [];

        foreach (new NodeFinder()->findInstanceOf([$expression], Expr\New_::class) as $new) {
            if ($new->class instanceof Node\Name) {
                $constructions[Analyser::resolvedName($new->class)] = true;
            }
        }

        return count($constructions) === 1 ? array_key_first($constructions) : null;
    }

    /**
     * `public $bindings = [A::class => B::class]` and `public $singletons = [...]`, the
     * declarative form the framework registers for a provider before calling `register()`.
     */
    private function readDeclaredBindings(LoadedClass $class): void
    {
        foreach ($class->node->getProperties() as $property) {
            foreach ($property->props as $item) {
                $kind = match ($item->name->toString()) {
                    'bindings' => 'bind',
                    'singletons' => 'singleton',
                    default => null,
                };

                if ($kind === null || ! $item->default instanceof Expr) {
                    continue;
                }

                foreach (LiteralValue::pairs($item->default) as $pair) {
                    $this->bindings[] = $pair['value'] === null
                        ? new Binding($pair['key'], null, $kind, $class->path, $pair['line'], Confidence::Textual, sprintf('declared in $%s, with a value that is not a class name', $item->name->toString()), $class->fqn)
                        : new Binding($pair['key'], $pair['value'], $kind, $class->path, $pair['line'], Confidence::Resolved, sprintf('declared in $%s', $item->name->toString()), $class->fqn);
                }
            }
        }
    }

    private function readAliases(LoadedClass $class): void
    {
        foreach ($this->containerCalls($class) as [$method, $arguments, $line]) {
            if ($method !== 'alias' || count($arguments) < 2) {
                continue;
            }

            $abstract = $this->name($arguments[0]->value);
            $alias = LiteralValue::scalar($arguments[1]->value);

            if ($abstract === null || ! is_string($alias)) {
                continue;
            }

            $this->bindings[] = new Binding($alias, $abstract, 'alias', $class->path, $line, Confidence::Resolved, null, $class->fqn);
        }
    }

    /**
     * `$this->app->when(X::class)->needs(Y::class)->give(Z::class)`.
     *
     * A contextual binding is invisible from the consumer's side — X asks for Y and gets Z, and
     * nothing at either end says so. Reporting it alongside the plain bindings is the point.
     */
    private function readContextual(LoadedClass $class): void
    {
        foreach (new NodeFinder()->findInstanceOf([$class->node], Expr\MethodCall::class) as $call) {
            if (! $call->name instanceof Node\Identifier || strcasecmp($call->name->toString(), 'give') !== 0) {
                continue;
            }

            $needs = $call->var;

            if (! $needs instanceof Expr\MethodCall || ! $needs->name instanceof Node\Identifier || strcasecmp($needs->name->toString(), 'needs') !== 0) {
                continue;
            }

            $when = $needs->var;

            if (! $when instanceof Expr\MethodCall || ! $when->name instanceof Node\Identifier || strcasecmp($when->name->toString(), 'when') !== 0) {
                continue;
            }

            $context = Analyser::arguments($when)[0]->value ?? null;
            $abstract = Analyser::arguments($needs)[0]->value ?? null;
            $concrete = Analyser::arguments($call)[0]->value ?? null;

            if ($context === null || $abstract === null || $concrete === null) {
                continue;
            }

            $abstractName = $this->name($abstract, $class);

            // `when([A::class, B::class])` gives the same binding to each.
            $contexts = $context instanceof Expr\Array_
                ? array_values(array_filter(array_map(fn (Node\ArrayItem $item): ?string => $this->name($item->value, $class), $context->items), static fn (?string $name): bool => $name !== null))
                : array_filter([$this->name($context, $class)], static fn (?string $name): bool => $name !== null);

            if ($abstractName === null || $contexts === []) {
                continue;
            }

            foreach ($contexts as $contextName) {
                // `needs('$currency')->give('GBP')`: a primitive, given as a value, not a class.
                if (str_starts_with($abstractName, '$') && ! $concrete instanceof Expr\ClassConstFetch) {
                    $value = LiteralValue::scalar($concrete);
                    $this->bindings[] = new Binding($abstractName, $value === null ? null : var_export($value, true), 'contextual', $class->path, $call->getStartLine(), $value === null ? Confidence::Textual : Confidence::Resolved, 'a primitive given to the constructor', $class->fqn, $contextName);

                    continue;
                }

                $this->recordConcrete($class, $abstractName, 'contextual', $concrete, $call->getStartLine(), $contextName);
            }
        }
    }

    /**
     * @param  ?callable(string): list<ConfigEntry>  $config
     */
    private function readMorphMap(LoadedClass $class, ?callable $config): void
    {
        foreach (new NodeFinder()->findInstanceOf([$class->node], Expr\StaticCall::class) as $call) {
            if (! $call->class instanceof Node\Name || ! $call->name instanceof Node\Identifier) {
                continue;
            }

            $method = strtolower($call->name->toString());

            if (! in_array($method, ['morphmap', 'enforcemorphmap'], true)) {
                continue;
            }

            $argument = Analyser::arguments($call)[0]->value ?? null;

            if ($argument === null) {
                continue;
            }

            if ($argument instanceof Expr\Array_) {
                foreach (LiteralValue::pairs($argument) as $pair) {
                    $this->morphMap[] = new Binding($pair['key'], $pair['value'], 'morph', $class->path, $pair['line'], Confidence::Resolved, null, $class->fqn);
                }

                continue;
            }

            $this->morphMapFromConfig($class, $argument, $call->getStartLine(), $config);
        }
    }

    /**
     * `Relation::morphMap(config('morph-map'))` is a common spelling, and declining it would
     * leave the map empty on applications that use it — which is to say, on the ones with
     * enough polymorphic relations to need one.
     *
     * @param  ?callable(string): list<ConfigEntry>  $config
     */
    private function morphMapFromConfig(LoadedClass $class, Expr $argument, int $line, ?callable $config): void
    {
        $key = $this->configKey($argument);

        if ($key === null || $config === null) {
            $this->declined[] = new Binding('morph map', null, 'morph', $class->path, $line, Confidence::Textual, 'the map is built at runtime', $class->fqn);

            return;
        }

        $entries = $config($key);
        $found = 0;

        foreach ($entries as $entry) {
            if ($entry->value === null || ! str_starts_with($entry->key, $key.'.') || str_contains(substr($entry->key, strlen($key) + 1), '.')) {
                continue;
            }

            $found++;
            $this->morphMap[] = new Binding(
                substr($entry->key, strlen($key) + 1),
                $entry->value,
                'morph',
                $entry->path,
                $entry->line,
                Confidence::Inferred,
                sprintf('read from config("%s"), registered by %s', $key, $class->fqn),
                $class->fqn,
            );
        }

        if ($found === 0) {
            $this->declined[] = new Binding('morph map', null, 'morph', $class->path, $line, Confidence::Textual, sprintf('registered from config("%s"), which defines nothing', $key), $class->fqn);
        }
    }

    private function configKey(Expr $expression): ?string
    {
        if (! $expression instanceof Expr\FuncCall
            || ! $expression->name instanceof Node\Name
            || ! Analyser::isGlobalFunction($expression->name, 'config')) {
            return null;
        }

        $first = Analyser::arguments($expression)[0]->value ?? null;
        $key = $first === null ? null : LiteralValue::scalar($first);

        return is_string($key) ? $key : null;
    }

    /**
     * Every call made on the container, however it was reached — `$this->app->…`, `app()->…`
     * and `App::…` are the same registration written three ways.
     *
     * Each says whether it is made inside an `if`, `switch`, `match` or ternary, and so may not
     * be made at all.
     *
     * @return list<array{string, array<int, Node\Arg>, int, bool}>
     */
    private function containerCalls(LoadedClass $class): array
    {
        $finder = new NodeFinder;
        $branches = $finder->find([$class->node], static fn (Node $node): bool => $node instanceof Node\Stmt\If_
            || $node instanceof Node\Stmt\Switch_
            || $node instanceof Expr\Match_
            || $node instanceof Expr\Ternary);
        $conditional = static fn (Node $call): bool => array_any($branches, static fn (Node $branch): bool => $branch->getStartFilePos() <= $call->getStartFilePos() && $call->getEndFilePos() <= $branch->getEndFilePos());
        $calls = [];

        foreach ($finder->findInstanceOf([$class->node], Expr\MethodCall::class) as $call) {
            if ($call->name instanceof Node\Identifier && $this->isContainer($call->var)) {
                $calls[] = [strtolower($call->name->toString()), Analyser::arguments($call), $call->getStartLine(), $conditional($call)];
            }
        }

        foreach ($finder->findInstanceOf([$class->node], Expr\StaticCall::class) as $call) {
            if ($call->class instanceof Node\Name && $call->name instanceof Node\Identifier) {
                $class_ = Analyser::resolvedName($call->class);

                if (str_ends_with($class_, '\App') || $class_ === 'App') {
                    $calls[] = [strtolower($call->name->toString()), Analyser::arguments($call), $call->getStartLine(), $conditional($call)];
                }
            }
        }

        return $calls;
    }

    private function isContainer(Expr $receiver): bool
    {
        if ($receiver instanceof Expr\PropertyFetch
            && $receiver->var instanceof Expr\Variable
            && $receiver->var->name === 'this'
            && $receiver->name instanceof Node\Identifier) {
            return strcasecmp($receiver->name->toString(), 'app') === 0;
        }

        return $receiver instanceof Expr\FuncCall
            && $receiver->name instanceof Node\Name
            && Analyser::isGlobalFunction($receiver->name, 'app');
    }

    private function name(Expr $expression, ?LoadedClass $in = null): ?string
    {
        $named = LiteralValue::className($expression) ?? (is_string($value = LiteralValue::scalar($expression)) ? $value : null);

        // `self::GATEWAY_KEY`, `Keys::GATEWAY`: a constant holding the name.
        if ($named === null && $expression instanceof Expr\ClassConstFetch && $expression->class instanceof Node\Name && $expression->name instanceof Node\Identifier) {
            $owner = in_array($expression->class->toLowerString(), ['self', 'static'], true) && $in instanceof LoadedClass
                ? $in->fqn
                : Analyser::resolvedName($expression->class);
            $named = $this->source->constantValue($owner, $expression->name->toString());
        }

        return $named;
    }

    /**
     * A factory whose one return is a container lookup, `$app->make(X::class)`, `app(X::class)`,
     * `resolve(X::class)` or `$app[X::class]`: it builds whatever X resolves to.
     */
    private function containerLookup(Expr $expression): ?string
    {
        if ($expression instanceof Expr\ArrowFunction) {
            $returned = $expression->expr;
        } elseif ($expression instanceof Expr\Closure) {
            $returns = new NodeFinder()->findInstanceOf($expression->stmts, Node\Stmt\Return_::class);
            $returned = count($returns) === 1 ? $returns[0]->expr : null;
        } else {
            return null;
        }

        $argument = match (true) {
            $returned instanceof Expr\MethodCall && $returned->name instanceof Node\Identifier && in_array($returned->name->toLowerString(), ['make', 'makewith', 'get'], true) => Analyser::arguments($returned)[0]->value ?? null,
            $returned instanceof Expr\FuncCall && $returned->name instanceof Node\Name && (Analyser::isGlobalFunction($returned->name, 'app') || Analyser::isGlobalFunction($returned->name, 'resolve')) => Analyser::arguments($returned)[0]->value ?? null,
            $returned instanceof Expr\ArrayDimFetch => $returned->dim,
            default => null,
        };

        return $argument instanceof Expr ? LiteralValue::className($argument) : null;
    }
}
