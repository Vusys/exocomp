<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Framework\Laravel;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use Vusys\Exocomp\Analysis\Analyser;
use Vusys\Exocomp\Analysis\LiteralValue;
use Vusys\Exocomp\Index\SymbolGraph;
use Vusys\Exocomp\Output\Counted;
use Vusys\Exocomp\Project\ClassSource;
use Vusys\Exocomp\Project\LoadedClass;
use Vusys\Exocomp\Project\LoadedFiles;
use Vusys\Exocomp\Project\Project;

/**
 * What the project's service providers register with the framework, read from their source: the
 * directories `loadMigrationsFrom()`, `loadViewsFrom()` and `loadRoutesFrom()` add, the files
 * `mergeConfigFrom()` merges under a key, and the middleware aliases `aliasMiddleware()` adds.
 *
 * A modular application, Bagisto or anything built on nwidart/laravel-modules, keeps its
 * migrations, config, views and routes in its packages and hands each to the framework from a
 * provider, so an answer that reads only `database/migrations`, `config` and `resources/views`
 * misses most of the application while sounding complete.
 *
 * Providers are found as {@see ContainerReader} finds them, by inheritance from
 * `ServiceProvider` in the indexed source roots: a package in `packages/` is read when Composer
 * autoloads it, and a dependency's providers only when dependencies are indexed (`--vendor`).
 * A path is followed when it can be read off the page: a literal, `__DIR__`, `__FILE__`,
 * `dirname()` of one, the framework's `base_path()`-style helpers with a literal argument, and
 * concatenations of those. Anything else is kept as a registration not followed, with the
 * reason, so the answer that needed it can say so rather than guess.
 */
final class ServiceProviders
{
    public const string MIGRATIONS = 'migrations';

    public const string CONFIG = 'config';

    public const string VIEWS = 'views';

    public const string ROUTES = 'routes';

    public const string MIDDLEWARE = 'middleware';

    /**
     * The provider methods read, and what each registers. All but `aliasMiddleware()` are the
     * provider's own and called on `$this`; the router's is reached in several ways.
     *
     * @var array<string, string>
     */
    private const array METHODS = [
        'loadmigrationsfrom' => self::MIGRATIONS,
        'mergeconfigfrom' => self::CONFIG,
        'replaceconfigrecursivelyfrom' => self::CONFIG,
        'loadviewsfrom' => self::VIEWS,
        'loadroutesfrom' => self::ROUTES,
        'aliasmiddleware' => self::MIDDLEWARE,
    ];

    /**
     * The path helpers, and where each points beneath the project root.
     *
     * @var array<string, string>
     */
    private const array HELPERS = [
        'base_path' => '',
        'app_path' => 'app',
        'config_path' => 'config',
        'database_path' => 'database',
        'resource_path' => 'resources',
        'storage_path' => 'storage',
    ];

    /** @var list<ProviderRegistration> */
    private array $registrations = [];

    private int $providersRead = 0;

    private function __construct(private readonly Project $project) {}

    public static function read(SymbolGraph $graph, ClassSource $source, Project $project): self
    {
        $reader = new self($project);

        foreach ($graph->subclasses(LaravelProfile::SERVICE_PROVIDER, recursive: true) as $record) {
            $class = $source->load($record->fqn);

            if ($class instanceof LoadedClass) {
                $reader->providersRead++;
                $reader->readProvider($class);
            }
        }

        return $reader;
    }

    public function providersRead(): int
    {
        return $this->providersRead;
    }

    /**
     * Every registration of one kind, followed or not, in the order the providers were read.
     *
     * @return list<ProviderRegistration>
     */
    public function of(string $kind): array
    {
        return array_values(array_filter($this->registrations, static fn (ProviderRegistration $registration): bool => $registration->kind === $kind));
    }

    /**
     * The registrations of one kind that were followed.
     *
     * @return list<ProviderRegistration>
     */
    public function followed(string $kind): array
    {
        return array_values(array_filter($this->of($kind), static fn (ProviderRegistration $registration): bool => $registration->followed()));
    }

    /**
     * A note naming the registrations of one kind that were not followed, or nothing.
     *
     * @return list<string>
     */
    public function unfollowedNote(string $kind, string $consequence): array
    {
        $missed = array_values(array_filter($this->of($kind), static fn (ProviderRegistration $registration): bool => ! $registration->followed()));

        if ($missed === []) {
            return [];
        }

        return [sprintf(
            '%s in service providers could not be followed, so %s: %s',
            Counted::of(count($missed), $missed[0]->method()),
            $consequence,
            implode(', ', array_map(static fn (ProviderRegistration $registration): string => sprintf('%s (%s)', $registration->site(), $registration->reason), array_slice($missed, 0, 3))).(count($missed) > 3 ? ', …' : ''),
        )];
    }

    private function readProvider(LoadedClass $class): void
    {
        $file = $this->project->path($class->path);

        foreach (new NodeFinder()->find([$class->node], static fn (Node $node): bool => ($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall) && $node->name instanceof Node\Identifier) as $call) {
            assert($call instanceof Expr\MethodCall || $call instanceof Expr\StaticCall);
            assert($call->name instanceof Node\Identifier);
            $kind = self::METHODS[$call->name->toLowerString()] ?? null;

            if ($kind === null || ($kind !== self::MIDDLEWARE && ! $this->onThis($call))) {
                continue;
            }

            $arguments = Analyser::arguments($call);
            $first = $arguments[0]->value ?? null;
            $second = $arguments[1]->value ?? null;
            $line = $call->getStartLine();

            if ($kind === self::MIDDLEWARE) {
                $alias = $first instanceof Expr ? LiteralValue::scalar($first) : null;
                $middleware = $second instanceof Expr ? LiteralValue::className($second) ?? (is_string($named = LiteralValue::scalar($second)) ? $named : null) : null;

                $this->registrations[] = is_string($alias) && $middleware !== null
                    ? new ProviderRegistration($kind, $class->fqn, $class->path, $line, $middleware, $alias)
                    : new ProviderRegistration($kind, $class->fqn, $class->path, $line, null, is_string($alias) ? $alias : null, is_string($alias) ? 'the class is not named literally' : 'the alias is not a literal');

                continue;
            }

            $key = $second instanceof Expr && in_array($kind, [self::CONFIG, self::VIEWS], true) ? LiteralValue::scalar($second) : null;
            $key = is_string($key) ? $key : null;

            if (in_array($kind, [self::CONFIG, self::VIEWS], true) && $key === null) {
                $this->registrations[] = new ProviderRegistration($kind, $class->fqn, $class->path, $line, null, null, $kind === self::CONFIG ? 'the key is not a literal' : 'the namespace is not a literal');

                continue;
            }

            // `loadMigrationsFrom([…])` and `loadViewsFrom([…], 'x')` take a list of paths.
            $paths = $first instanceof Expr\Array_ && $kind !== self::CONFIG && $kind !== self::ROUTES
                ? array_map(static fn (Node\ArrayItem $item): Expr => $item->value, $first->items)
                : [$first];

            foreach ($paths as $expression) {
                $path = $expression instanceof Expr ? $this->path($expression, $file) : null;

                // A path that is not there is followed all the same: it registers nothing.
                $this->registrations[] = $path === null
                    ? new ProviderRegistration($kind, $class->fqn, $class->path, $line, null, $key, 'the path is computed')
                    : new ProviderRegistration($kind, $class->fqn, $class->path, $line, $path, $key);
            }
        }
    }

    private function onThis(Expr\MethodCall|Expr\StaticCall $call): bool
    {
        return $call instanceof Expr\MethodCall && $call->var instanceof Expr\Variable && $call->var->name === 'this';
    }

    /**
     * The absolute path an expression names, or null when it has to be run to be known.
     */
    private function path(Expr $expression, string $file): ?string
    {
        $value = $this->evaluate($expression, $file);

        if ($value === null) {
            return null;
        }

        return LoadedFiles::normalise(str_starts_with($value, '/') ? $value : $this->project->root.'/'.$value);
    }

    private function evaluate(Expr $expression, string $file): ?string
    {
        if ($expression instanceof Node\Scalar\String_) {
            return $expression->value;
        }

        if ($expression instanceof Node\Scalar\MagicConst\Dir) {
            return dirname($file);
        }

        if ($expression instanceof Node\Scalar\MagicConst\File) {
            return $file;
        }

        if ($expression instanceof Expr\BinaryOp\Concat) {
            $left = $this->evaluate($expression->left, $file);
            $right = $this->evaluate($expression->right, $file);

            return $left === null || $right === null ? null : $left.$right;
        }

        if (! $expression instanceof Expr\FuncCall || ! $expression->name instanceof Node\Name) {
            return null;
        }

        $function = strtolower(ltrim($expression->name->toString(), '\\'));
        $arguments = Analyser::arguments($expression);
        $first = $arguments[0]->value ?? null;

        if ($function === 'dirname' && $first instanceof Expr) {
            $levels = isset($arguments[1]) ? LiteralValue::scalar($arguments[1]->value) : 1;
            $inner = $this->evaluate($first, $file);

            return $inner === null || ! is_int($levels) || $levels < 1 ? null : dirname($inner, $levels);
        }

        if (! array_key_exists($function, self::HELPERS)) {
            return null;
        }

        $base = rtrim($this->project->root.'/'.self::HELPERS[$function], '/');

        if (! $first instanceof Expr) {
            return $base;
        }

        $relative = $this->evaluate($first, $file);

        return $relative === null ? null : $base.'/'.ltrim($relative, '/');
    }
}
