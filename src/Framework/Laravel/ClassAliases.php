<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Framework\Laravel;

use PhpParser\Node;
use PhpParser\NodeFinder;
use Vusys\Exocomp\Analysis\Analyser;
use Vusys\Exocomp\Analysis\LiteralValue;
use Vusys\Exocomp\Inference\ResolvedType;
use Vusys\Exocomp\Project\Project;
use Vusys\Exocomp\Source\ParseFailure;
use Vusys\Exocomp\Source\SourceFile;
use Vusys\Exocomp\Symbol\Confidence;
use Vusys\Exocomp\Symbol\Identifier;

/**
 * The global class names Laravel's `AliasLoader` turns into `class_alias()` at boot.
 *
 * `\Helper::foo()` in a Laravel 5 application is `App\Misc\Helper::foo()`, because
 * `config/app.php` says `'Helper' => App\Misc\Helper::class`; `\Eventy::filter()` is a package
 * facade, because the package's `extra.laravel.aliases` says so and package discovery registers
 * it. Read as written, both are calls on global classes that do not exist.
 *
 * The table is read, never run: a literal `'aliases' => [...]`, and Laravel 9 to 10's
 * `Facade::defaultAliases()->merge([...])->toArray()`, whose defaults are read from the
 * framework's `Facade`. Anything else is reported by {@see unreadable()} rather than guessed.
 * As Laravel merges them, a package's alias wins over the config's.
 */
final class ClassAliases
{
    private const string FACADE = 'vendor/laravel/framework/src/Illuminate/Support/Facades/Facade.php';

    /** @var array<string, ResolvedType>|null by alias, exactly as `AliasLoader` matches it */
    private ?array $aliases = null;

    private ?string $unreadable = null;

    public function __construct(private readonly Project $project) {}

    /**
     * The class an alias names, as sure as what registers it, or null for a name nothing
     * registers.
     */
    public function of(string $name): ?ResolvedType
    {
        return $this->aliases()[ltrim($name, '\\')] ?? null;
    }

    /**
     * Every alias registered for a class.
     *
     * @return list<string>
     */
    public function namesFor(string $fqn): array
    {
        $names = [];

        foreach ($this->aliases() as $name => $type) {
            if (Identifier::fold((string) $type->fqn) === Identifier::fold(ltrim($fqn, '\\'))) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Why some aliases could not be read, or null when the whole table was.
     */
    public function unreadable(): ?string
    {
        $this->aliases();

        return $this->unreadable;
    }

    /**
     * @return array<string, ResolvedType>
     */
    private function aliases(): array
    {
        return $this->aliases ??= [...$this->configured(), ...$this->discovered()];
    }

    /**
     * `config/app.php`'s `aliases`, or, where it sets none, the framework's own default config's
     * (Laravel 11 on), which is a convention rather than a registration.
     *
     * @return array<string, ResolvedType>
     */
    private function configured(): array
    {
        $statements = $this->parse('config/app.php');

        if ($statements === null) {
            return [];
        }

        $value = $this->aliasesIn($statements);

        if ($value instanceof Node\Expr) {
            return $this->expression($value, 'config/app.php', Confidence::Resolved);
        }

        $defaults = $this->parse('vendor/laravel/framework/config/app.php');
        $value = $defaults === null ? null : $this->aliasesIn($defaults);

        return $value instanceof Node\Expr ? $this->expression($value, "Laravel's own config/app.php", Confidence::Inferred) : [];
    }

    /**
     * @return array<string, ResolvedType>
     */
    private function expression(Node\Expr $value, string $file, Confidence $confidence): array
    {
        if ($value instanceof Node\Expr\Array_) {
            return $this->literal($value, $confidence, static fn (int $line): string => sprintf('%s:%d', $file, $line));
        }

        // `Facade::defaultAliases()->merge([...])->toArray()`, read from the inside out.
        if ($value instanceof Node\Expr\MethodCall && $value->name instanceof Node\Identifier) {
            $method = Identifier::fold($value->name->toString());
            $arguments = Analyser::arguments($value);

            if (in_array($method, ['toarray', 'all'], true) && $arguments === []) {
                return $this->expression($value->var, $file, $confidence);
            }

            if ($method === 'merge' && count($arguments) === 1 && $arguments[0]->value instanceof Node\Expr\Array_) {
                return [...$this->expression($value->var, $file, $confidence), ...$this->expression($arguments[0]->value, $file, $confidence)];
            }
        }

        if ($value instanceof Node\Expr\StaticCall && $value->class instanceof Node\Name && $value->name instanceof Node\Identifier
            && Identifier::fold(Analyser::resolvedName($value->class)) === Identifier::fold(LaravelProfile::FACADE)
            && Identifier::fold($value->name->toString()) === 'defaultaliases') {
            return $this->defaults($file, $confidence);
        }

        $this->unreadable = sprintf('%s builds its aliases in a way this tool cannot read', $file);

        return [];
    }

    /**
     * The framework's defaults, the literal `Facade::defaultAliases()` returns.
     *
     * @return array<string, ResolvedType>
     */
    private function defaults(string $file, Confidence $confidence): array
    {
        $method = null;

        foreach (new NodeFinder()->findInstanceOf($this->parse(self::FACADE) ?? [], Node\Stmt\ClassMethod::class) as $candidate) {
            if (Identifier::fold($candidate->name->toString()) === 'defaultaliases') {
                $method = $candidate;
            }
        }

        $array = $method === null ? null : new NodeFinder()->findFirstInstanceOf([$method], Node\Expr\Array_::class);

        if (! $array instanceof Node\Expr\Array_) {
            $this->unreadable = sprintf('%s uses Facade::defaultAliases(), which could not be read from %s', $file, self::FACADE);

            return [];
        }

        return $this->literal($array, $confidence, static fn (): string => sprintf('Facade::defaultAliases(), which %s uses', $file));
    }

    /**
     * What package discovery registers: `bootstrap/cache/packages.php` where Laravel has written
     * it, and otherwise each installed package's `extra.laravel.aliases`, less any the
     * application's `dont-discover` turns away.
     *
     * @return array<string, ResolvedType>
     */
    private function discovered(): array
    {
        $aliases = [];

        foreach ($this->manifest() ?? $this->installed() as $package => $classes) {
            foreach ($classes as $alias => $class) {
                $class = ltrim($class, '\\');
                $aliases[$alias] = ResolvedType::of($class, Confidence::Inferred, sprintf('%s is an alias of %s that the package %s registers by package discovery', $alias, $class, $package));
            }
        }

        return $aliases;
    }

    /**
     * @return array<string, array<string, string>>|null
     */
    private function manifest(): ?array
    {
        $statements = $this->parse('bootstrap/cache/packages.php');
        $returned = $statements === null ? null : new NodeFinder()->findFirstInstanceOf($statements, Node\Stmt\Return_::class);

        if (! $returned instanceof Node\Stmt\Return_ || ! $returned->expr instanceof Node\Expr\Array_) {
            return null;
        }

        $packages = [];

        foreach ($returned->expr->items as $package) {
            $name = $package->key instanceof Node\Expr ? LiteralValue::scalar($package->key) : null;

            foreach ($package->value instanceof Node\Expr\Array_ ? $package->value->items : [] as $item) {
                if (is_string($name) && $item->key instanceof Node\Expr && LiteralValue::scalar($item->key) === 'aliases') {
                    foreach (LiteralValue::pairs($item->value) as $pair) {
                        if ($pair['value'] !== null) {
                            $packages[$name][$pair['key']] = $pair['value'];
                        }
                    }
                }
            }
        }

        return $packages;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function installed(): array
    {
        $installed = $this->json('vendor/composer/installed.json');
        $ignored = $this->dig($this->json('composer.json'), 'extra', 'laravel', 'dont-discover') ?? [];

        if (! is_array($ignored) || in_array('*', $ignored, true)) {
            return [];
        }

        $packages = [];

        // Composer 2 wraps the list in `packages`; Composer 1 wrote the list alone.
        $list = $this->dig($installed, 'packages') ?? $installed;

        foreach (is_array($list) ? $list : [] as $package) {
            $aliases = $this->dig($package, 'extra', 'laravel', 'aliases');
            $name = $this->dig($package, 'name');

            if (! is_array($aliases) || ! is_string($name) || in_array($name, $ignored, true)) {
                continue;
            }

            foreach ($aliases as $alias => $class) {
                if (is_string($alias) && is_string($class)) {
                    $packages[$name][$alias] = $class;
                }
            }
        }

        return $packages;
    }

    /**
     * @param  callable(int): string  $where
     * @return array<string, ResolvedType>
     */
    private function literal(Node\Expr\Array_ $array, Confidence $confidence, callable $where): array
    {
        $aliases = [];

        foreach (LiteralValue::pairs($array) as $pair) {
            // A class name written as a string need not be qualified: `'Eventy' => 'Events'` is
            // the global class `Events`.
            $class = $pair['value'] === null ? null : ltrim($pair['value'], '\\');

            if ($class !== null && $class !== '') {
                $aliases[$pair['key']] = ResolvedType::of($class, $confidence, sprintf('%s is an alias of %s in %s', $pair['key'], $class, $where($pair['line'])));
            }
        }

        return $aliases;
    }

    /**
     * The value of `'aliases'` in the array a config file returns.
     *
     * @param  array<Node>  $statements
     */
    private function aliasesIn(array $statements): ?Node\Expr
    {
        foreach ($statements as $statement) {
            if (! $statement instanceof Node\Stmt\Return_ || ! $statement->expr instanceof Node\Expr\Array_) {
                continue;
            }

            foreach ($statement->expr->items as $item) {
                if ($item->key instanceof Node\Expr && LiteralValue::scalar($item->key) === 'aliases') {
                    return $item->value;
                }
            }
        }

        return null;
    }

    /**
     * @return array<Node>|null
     */
    private function parse(string $relative): ?array
    {
        $path = $this->project->path($relative);

        if (! is_file($path)) {
            return null;
        }

        try {
            return new Analyser()->analyseWithAst(SourceFile::fromPath($path, $relative))[1];
        } catch (ParseFailure) {
            $this->unreadable = sprintf('%s could not be parsed', $relative);

            return null;
        }
    }

    /**
     * A value nested in decoded JSON, or null where any step is missing.
     */
    private function dig(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (! is_array($value) || ! array_key_exists($key, $value)) {
                return null;
            }

            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @return array<mixed>
     */
    private function json(string $relative): array
    {
        $path = $this->project->path($relative);
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
