<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Index;

use Closure;
use Vusys\Exocomp\Analysis\Analyser;
use Vusys\Exocomp\Project\AutoloadMap;
use Vusys\Exocomp\Project\Project;
use Vusys\Exocomp\Source\ParseFailure;
use Vusys\Exocomp\Source\SourceFile;
use Vusys\Exocomp\Symbol\Identifier;

/**
 * The inheritance of the classes the index does not hold, as far as the project's own classes
 * reach into them (#129, #128).
 *
 * `App\Models\User extends Authenticatable`, and `Authenticatable` extends `Model` in `vendor/`,
 * which is not indexed by default. The index records the first hop, written in the project's
 * file, and nothing beyond it, so a walk down from `Model` never found `User`, and one up from
 * `User` stopped at `Authenticatable`. Indexing all of `vendor/` to fix that costs sixty
 * thousand files for a few hundred.
 *
 * So each class an indexed class names as a parent, interface or trait, and is not itself
 * indexed, is placed through Composer's autoload map and its file read for its own parents, and
 * so on up. A PHP built-in is read by reflection, and a Laravel class alias (`extends \Eloquent`)
 * is followed to the class it names, as an `extends`, the way a `class_alias()` is indexed.
 *
 * The files read are kept in the index under a root of their own, {@see self::rootFor()}, so the
 * parse is paid once, is shared like any other blob, and is re-read when its bytes move on. They
 * are never part of the project's answers: only their edges are used, to walk through.
 *
 * A name that cannot be read any of those ways is remembered, so an answer that could have run
 * through it can say so rather than present a partial list as the whole.
 */
final class Ancestry
{
    /** @var array<string, list<array{kind: string, to: string}>|null> by folded name; null when unreadable */
    private array $parents = [];

    /** @var array<string, array<string, list<string>>>|null folded parent => kind => children */
    private ?array $children = null;

    /** @var array<string, string> folded name => name, for names nothing could be read for */
    private array $unreadable = [];

    private readonly string $ancestryRoot;

    /**
     * @param  (Closure(string): ?string)|null  $alias  the class a global alias names
     */
    public function __construct(
        private readonly IndexStore $store,
        private readonly Project $project,
        private readonly AutoloadMap $map,
        private readonly ?Closure $alias = null,
        private readonly Analyser $analyser = new Analyser,
    ) {
        $this->ancestryRoot = self::rootFor($project->root);
    }

    public static function rootFor(string $root): string
    {
        return $root.'#ancestry';
    }

    /**
     * What a class the index does not hold extends, implements and uses; nothing when it could
     * not be read, which {@see self::unreadable()} then names.
     *
     * @return list<array{kind: string, to: string}>
     */
    public function parentsOf(string $name): array
    {
        $key = Identifier::fold(ltrim($name, '\\'));

        if (! array_key_exists($key, $this->parents)) {
            $this->parents[$key] = $this->resolve(ltrim($name, '\\'));
        }

        return $this->parents[$key] ?? [];
    }

    /**
     * The classes outside the index that name this one with an edge of this kind.
     *
     * @return list<string>
     */
    public function childrenOf(string $name, string $kind): array
    {
        return $this->walk()[Identifier::fold(ltrim($name, '\\'))][$kind] ?? [];
    }

    /**
     * The names an indexed class's ancestry reaches that could not be read at all: not indexed,
     * not where Composer would place them, not built into PHP, and not an alias.
     *
     * @return list<string>
     */
    public function unreadable(): array
    {
        $this->walk();

        return array_values($this->unreadable);
    }

    /**
     * Forgets what this process worked out, when the index moved underneath it. What was read
     * stays in the store, checked against the file it came from before it is used again.
     */
    public function forget(): void
    {
        $this->parents = [];
        $this->children = null;
        $this->unreadable = [];
    }

    /**
     * Every name reached up from the indexed classes, inverted into who extends what.
     *
     * @return array<string, array<string, list<string>>>
     */
    private function walk(): array
    {
        if ($this->children !== null) {
            return $this->children;
        }

        $children = [];
        $queue = $this->store->unindexedTargets($this->project->root);
        $seen = [];

        while ($queue !== []) {
            $name = array_shift($queue);
            $key = Identifier::fold($name);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            foreach ($this->parentsOf($name) as $edge) {
                $children[Identifier::fold($edge['to'])][$edge['kind']][] = $name;

                if (! $this->indexed($edge['to'])) {
                    $queue[] = $edge['to'];
                }
            }
        }

        $this->prune();

        return $this->children = $children;
    }

    /**
     * Drops the read files that are gone from disk, after a `composer update` removed a package,
     * so the root of read files does not grow without bound. One still there but no longer
     * reached is kept: a type walked up from a call site may be reached again.
     */
    private function prune(): void
    {
        $gone = array_filter(
            array_keys($this->store->filesIn($this->ancestryRoot)),
            fn (string $path): bool => ! is_file($this->project->path($path)),
        );

        if ($gone === []) {
            return;
        }

        $this->store->beginBatch();

        foreach ($gone as $path) {
            $this->store->forgetFile($this->ancestryRoot, $path);
        }

        $this->store->commitBatch();
    }

    private function indexed(string $name): bool
    {
        return array_any(
            $this->store->byFqn($this->project->root, $name),
            static fn (SymbolRecord $record): bool => $record->isClassLike(),
        );
    }

    /**
     * @return list<array{kind: string, to: string}>|null
     */
    private function resolve(string $name): ?array
    {
        // First, because a polyfill's stub of a built-in (`Stringable`) is never loaded.
        $class = $this->builtIn($name);

        if ($class instanceof \ReflectionClass) {
            $kind = $class->isInterface() ? 'extends' : 'implements';
            $parent = $class->getParentClass();

            return [
                ...($parent === false ? [] : [['kind' => 'extends', 'to' => $parent->getName()]]),
                ...array_map(static fn (string $interface): array => ['kind' => $kind, 'to' => $interface], $class->getInterfaceNames()),
            ];
        }

        $declared = $this->declared($name);

        if ($declared !== null) {
            return $declared;
        }

        $aliased = str_contains($name, '\\') || ! $this->alias instanceof Closure ? null : ($this->alias)($name);

        if ($aliased !== null && Identifier::fold($aliased) !== Identifier::fold($name)) {
            return [['kind' => 'extends', 'to' => ltrim($aliased, '\\')]];
        }

        $this->unreadable[Identifier::fold($name)] = $name;

        return null;
    }

    /**
     * The edges of a class read from its file: the copy already in the store while the file is
     * unchanged, otherwise the file Composer's map places it in, read now.
     *
     * @return list<array{kind: string, to: string}>|null
     */
    private function declared(string $name): ?array
    {
        $kept = [];

        foreach ($this->store->byFqn($this->ancestryRoot, $name) as $record) {
            if ($record->isClassLike()) {
                $kept[] = $record->path;
            }
        }

        $stamps = $this->store->stampsFor($this->ancestryRoot, $kept);

        foreach ($kept as $path) {
            $absolute = $this->project->path($path);
            $stamp = $stamps[$path] ?? null;

            if ($stamp !== null && @filesize($absolute) === $stamp['size'] && @filemtime($absolute) === $stamp['mtime']) {
                return $this->store->edgesFrom($this->ancestryRoot, $name);
            }
        }

        foreach ($this->map->candidates($name) as $absolute) {
            $path = $this->project->displayPath($absolute);

            if ($this->read($absolute, $path) && array_any(
                $this->store->byFqn($this->ancestryRoot, $name),
                static fn (SymbolRecord $record): bool => $record->isClassLike() && $record->path === $path,
            )) {
                return $this->store->edgesFrom($this->ancestryRoot, $name);
            }
        }

        return null;
    }

    /**
     * Records one file under the root of read files, parsing it only when its bytes are new.
     */
    private function read(string $absolute, string $path): bool
    {
        $hash = @hash_file('xxh128', $absolute);
        $size = @filesize($absolute);
        $mtime = @filemtime($absolute);

        if ($hash === false || $size === false || $mtime === false) {
            return false;
        }

        $this->store->beginBatch();

        try {
            if (! $this->store->hasBlob($hash)) {
                $this->store->putBlob($hash, FileFacts::from($this->analyser->analyse(SourceFile::fromPath($absolute, $path))));
            }

            $this->store->putFile($this->ancestryRoot, $path, $hash, $mtime, $size);
        } catch (ParseFailure) {
            return false;
        } finally {
            $this->store->commitBatch();
        }

        return true;
    }

    /**
     * @return \ReflectionClass<object>|null
     */
    private function builtIn(string $name): ?\ReflectionClass
    {
        if (! class_exists($name, false) && ! interface_exists($name, false) && ! trait_exists($name, false)) {
            return null;
        }

        $class = new \ReflectionClass($name);

        return $class->isInternal() ? $class : null;
    }
}
