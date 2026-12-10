<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Framework\Laravel;

use Closure;
use PhpParser\Node;
use PhpParser\NodeFinder;
use Vusys\Exocomp\Analysis\LiteralValue;
use Vusys\Exocomp\Project\ClassSource;
use Vusys\Exocomp\Project\LoadedClass;
use Vusys\Exocomp\Symbol\Confidence;

/**
 * `Storage::disk()` to the class that actually runs.
 *
 * 678 measured searches were facade questions, and another 205 were reading `vendor/` framework
 * internals by hand to answer exactly this. The chain is three hops and none of them is
 * visible from the call site: the facade returns an accessor string from a protected method,
 * the string is a container alias, and the alias points at a concrete class registered in the
 * framework's own bootstrap.
 *
 * All three hops are read from source. The last one — the core alias table — lives in
 * `Illuminate\Foundation\Application`, which is in `vendor/`; that file is located through
 * Composer's autoload map and read on its own, so the answer does not require indexing sixty
 * thousand vendor files to get at one array.
 *
 * Nothing is hardcoded. A table of "Storage means FilesystemManager" baked into this tool would
 * be right until the framework changed and would then be wrong without saying so.
 */
final class FacadeResolver
{
    private const string APPLICATION = 'Illuminate\Foundation\Application';

    /**
     * The framework's own facades live here and are not indexed, so a name under this prefix is
     * the one facade candidate that cannot be recognised from the corpus graph.
     */
    public const string FACADE_NAMESPACE = 'Illuminate\Support\Facades\\';

    /** @var ?array<string, string> */
    private ?array $coreAliases = null;

    /** @var list<string> */
    private array $notes = [];

    /**
     * @param  Closure(string): ?Binding  $bindings  what the application's providers bind a key
     *                                               to ({@see ContainerReader::concreteFor()})
     */
    public function __construct(
        private readonly ClassSource $source,
        private readonly Closure $bindings,
    ) {}

    /**
     * The facade class a name refers to: a fully-qualified one as written, a short one tried
     * against the framework's facade namespace first and then against every class of that name
     * the caller offers. A facade and the class behind it often share a short name, so the first
     * of those is not enough. They are read lazily, and only until one is a facade.
     *
     * @param  iterable<string>  $others
     */
    public function facadeClass(string $name, iterable $others): ?LoadedClass
    {
        if (str_contains($name, '\\')) {
            return $this->asFacade($name);
        }

        $facade = $this->asFacade(self::FACADE_NAMESPACE.$name);

        if ($facade instanceof LoadedClass) {
            return $facade;
        }

        foreach ($others as $candidate) {
            $facade = $this->asFacade($candidate);

            if ($facade instanceof LoadedClass) {
                return $facade;
            }
        }

        return null;
    }

    private function asFacade(string $fqn): ?LoadedClass
    {
        $class = $this->source->load($fqn);

        return $class instanceof LoadedClass && $this->isFacade($class) ? $class : null;
    }

    /**
     * What `getFacadeAccessor()` returns: a class name, or the container key that stands for one.
     *
     * @return ?array{string, bool} the accessor, and whether it is already a class name
     */
    public function accessor(LoadedClass $facade): ?array
    {
        $method = $facade->node->getMethod('getFacadeAccessor');

        if (! $method instanceof Node\Stmt\ClassMethod) {
            return null;
        }

        foreach (new NodeFinder()->findInstanceOf([$method], Node\Stmt\Return_::class) as $return) {
            if (! $return->expr instanceof Node\Expr) {
                continue;
            }

            $className = LiteralValue::className($return->expr);

            if ($className !== null) {
                return [$className, true];
            }

            $value = LiteralValue::scalar($return->expr);

            if (is_string($value)) {
                return [$value, false];
            }
        }

        return null;
    }

    /**
     * The concrete class behind an accessor string, and how it was established.
     *
     * A binding wins over the accessor as written, class name or not: `Gate` returns
     * `GateContract::class`, and what runs is what the container binds that interface to (#149).
     * The last element says whether what was found is an interface or an abstract class, which
     * is a type a call can be checked against but never the code that runs.
     *
     * @return array{?string, Confidence, string, bool}
     */
    public function concrete(string $accessor, bool $isClassName): array
    {
        $binding = ($this->bindings)($accessor);

        if ($binding instanceof Binding && $binding->concrete !== null) {
            return [$binding->concrete, Confidence::Inferred, sprintf('bound to "%s" in %s', $accessor, $binding->registeredBy ?? 'a service provider'), $this->abstractness($binding->concrete) !== null];
        }

        // Bound, but to what is not known: several bindings could win, or the one that does is
        // built by a factory too involved to read. The framework's default is not the answer.
        if ($binding instanceof Binding) {
            return [null, Confidence::Textual, $binding->kind === 'ambiguous'
                ? sprintf('"%s" is %s', $accessor, $binding->note)
                : sprintf('"%s" is bound in %s, %s', $accessor, $binding->registeredBy ?? $binding->path, $binding->note ?? 'to a class that is not named'), false];
        }

        if ($isClassName) {
            $abstract = $this->abstractness($accessor);

            return [
                $accessor,
                Confidence::Resolved,
                $abstract === null
                    ? 'the facade names its class directly'
                    : sprintf('%s is %s, and no service provider read binds it, so what runs is undecided', $accessor, $abstract),
                $abstract !== null,
            ];
        }

        $core = $this->coreAliases()[$accessor] ?? null;

        if ($core !== null) {
            return [$core, Confidence::Inferred, sprintf('"%s" is a core container alias, read from %s', $accessor, self::APPLICATION), false];
        }

        return [
            null,
            Confidence::Textual,
            sprintf('the facade resolves the container key "%s", which nothing in this project or in the framework\'s own alias table binds', $accessor),
            false,
        ];
    }

    /**
     * "an interface" or "abstract" for a class that cannot be what runs, null for one that can.
     */
    private function abstractness(string $fqn): ?string
    {
        $node = $this->source->load($fqn)?->node;

        return match (true) {
            $node instanceof Node\Stmt\Interface_ => 'an interface',
            $node instanceof Node\Stmt\Class_ && $node->isAbstract() => 'abstract',
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    public function notes(): array
    {
        return $this->notes;
    }

    private function isFacade(LoadedClass $class): bool
    {
        foreach ($class->analysis->declarations as $declaration) {
            if (strcasecmp($declaration->fqn, $class->fqn) !== 0) {
                continue;
            }

            foreach ($declaration->extends as $parent) {
                if (strcasecmp($parent, LaravelProfile::FACADE) === 0) {
                    return true;
                }
            }
        }

        // A facade one level removed from the base still is one; its own parent has to be asked.
        return $class->node instanceof Node\Stmt\Class_
            && $class->node->extends instanceof Node\Name
            && $this->extendsFacade($class->node->extends->toString(), 0);
    }

    private function extendsFacade(string $fqn, int $depth): bool
    {
        if ($depth > 8 || strcasecmp($fqn, LaravelProfile::FACADE) === 0) {
            return strcasecmp($fqn, LaravelProfile::FACADE) === 0;
        }

        $parent = $this->source->load($fqn);

        if (! $parent instanceof LoadedClass || ! $parent->node instanceof Node\Stmt\Class_ || ! $parent->node->extends instanceof Node\Name) {
            return false;
        }

        return $this->extendsFacade($parent->node->extends->toString(), $depth + 1);
    }

    /**
     * The framework's own alias table, parsed out of `registerCoreContainerAliases()`.
     *
     * @return array<string, string>
     */
    private function coreAliases(): array
    {
        if ($this->coreAliases !== null) {
            return $this->coreAliases;
        }

        $this->coreAliases = [];
        $application = $this->source->load(self::APPLICATION);

        if (! $application instanceof LoadedClass) {
            $this->notes[] = self::APPLICATION.' could not be read, so core container aliases are unavailable';

            return $this->coreAliases;
        }

        $method = $application->node->getMethod('registerCoreContainerAliases');

        if (! $method instanceof Node\Stmt\ClassMethod) {
            return $this->coreAliases;
        }

        foreach (new NodeFinder()->findInstanceOf([$method], Node\Expr\Array_::class) as $array) {
            foreach ($array->items as $item) {
                if (! $item->key instanceof Node\Expr || ! $item->value instanceof Node\Expr\Array_) {
                    continue;
                }

                $alias = LiteralValue::scalar($item->key);
                $first = $item->value->items[0]->value ?? null;
                $class = $first === null ? null : LiteralValue::className($first);

                // The list is ordered concrete-first, then the contracts it satisfies. The
                // concrete class is the one someone chasing `Storage::disk()` is after.
                if (is_string($alias) && $class !== null) {
                    $this->coreAliases[$alias] = $class;
                }
            }
        }

        return $this->coreAliases;
    }
}
