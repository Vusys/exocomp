<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Index;

use PhpParser\PhpVersion;
use Vusys\Exocomp\Console\Application;
use Vusys\Exocomp\Framework\Laravel\ClassAliases;
use Vusys\Exocomp\Project\AutoloadMap;
use Vusys\Exocomp\Project\Project;

/**
 * Where the cache lives, and when it is brought up to date.
 *
 * It lives outside the project on purpose. Worktrees are disposable and are created and thrown
 * away constantly; a cache inside one dies with it, and the second worktree pays the full build
 * again. A shared, content-addressed cache means the second one costs a directory walk.
 *
 * Nothing here is ever a precondition. Commands that can answer without an index do so, and the
 * ones that cannot bring it up to date themselves rather than telling the caller to run a build
 * step first — the requirement to do that is what stopped the obvious prior art being used at
 * all.
 */
final class Index
{
    private ?SymbolGraph $graph = null;

    private ?Freshness $freshnessChecker = null;

    private ?Ancestry $ancestry = null;

    private function __construct(
        private readonly Project $project,
        private readonly AutoloadMap $map,
        public readonly IndexStore $store,
    ) {}

    public static function open(Project $project, AutoloadMap $map): self
    {
        return new self($project, $map, new IndexStore(self::cachePath()));
    }

    public static function cacheDirectory(): string
    {
        $explicit = getenv('EXOCOMP_CACHE_DIR');

        if (is_string($explicit) && $explicit !== '') {
            return rtrim($explicit, '/');
        }

        $xdg = getenv('XDG_CACHE_HOME');

        if (is_string($xdg) && $xdg !== '') {
            return rtrim($xdg, '/').'/exocomp';
        }

        $home = getenv('HOME');

        return ($home === false || $home === '' ? sys_get_temp_dir() : rtrim($home, '/').'/.cache').'/exocomp';
    }

    public static function cachePath(): string
    {
        return self::cacheDirectory().'/'.IndexSchema::fileName(
            Application::VERSION.self::extractorStamp(),
            PhpVersion::getNewestSupported()->id.'-'.self::parserVersion(),
        );
    }

    /** The source files whose behaviour decides what an index holds. */
    private const array EXTRACTORS = ['Analysis/*.php', 'Index/*.php', 'Inference/DocBlockTypes.php', 'Framework/Laravel/BladeSource.php'];

    private static ?string $extractorStamp = null;

    /**
     * Run from a git checkout, the index is also keyed by the extractor's source, because a
     * change to what `BodyTypes` or `DeclarationCollector` records does not change the version,
     * and an index built before it went on answering from the old extraction (#116). A release
     * installed by Composer has no `.git` and its version is the key; this is empty there.
     */
    private static function extractorStamp(): string
    {
        if (self::$extractorStamp !== null) {
            return self::$extractorStamp;
        }

        $source = dirname(__DIR__);

        if (! is_dir(dirname($source).'/.git')) {
            return self::$extractorStamp = '';
        }

        $files = [];

        foreach (self::EXTRACTORS as $pattern) {
            $files = [...$files, ...(glob($source.'/'.$pattern) ?: [])];
        }

        sort($files);
        $hash = hash_init('xxh32');

        foreach ($files as $file) {
            hash_update($hash, basename($file).@file_get_contents($file));
        }

        return self::$extractorStamp = '-dev'.hash_final($hash);
    }

    public function graph(bool $validate = true, bool $includeVendor = false): SymbolGraph
    {
        return $this->graph ??= new SymbolGraph(
            $this->store,
            $this->project->root,
            $validate ? $this->freshness($includeVendor) : null,
            $this->ancestry(),
        );
    }

    private function ancestry(): Ancestry
    {
        $aliases = new ClassAliases($this->project);

        return $this->ancestry ??= new Ancestry($this->store, $this->project, $this->map, static fn (string $name): ?string => $aliases->of($name)?->fqn);
    }

    public function freshness(bool $includeVendor = false): Freshness
    {
        return $this->freshnessChecker ??= new Freshness(
            $this->store,
            $this->project,
            new Indexer($this->store),
            $this->roots($includeVendor),
        );
    }

    /**
     * @param  bool  $includeVendor  index dependencies too; off by default because nobody needs
     *                               all of them, but the demand for framework internals is real
     *                               and concentrated
     */
    public function sync(bool $includeVendor = false, bool $dropVendor = false): IndexReport
    {
        $report = new Indexer($this->store)->sync($this->project, $this->roots($includeVendor, $dropVendor));

        // The classes the project inherits from outside it are read now, so the first question
        // about a hierarchy does not pay for them.
        $this->ancestry()->forget();
        $this->ancestry()->unreadable();

        return $report;
    }

    /**
     * @return array{files: int, symbols: int, edges: int, blobs: int, failures: int, shared: int}
     */
    public function statistics(): array
    {
        return $this->store->statistics($this->project->root);
    }

    public function isEmpty(): bool
    {
        return $this->statistics()['files'] === 0;
    }

    /**
     * The directories and files a sync reads. Dependencies are among them when asked for, and also once
     * they are indexed: a sync that left them out would delete them as stale, so the next query
     * without `--vendor` undid the `index --warm --vendor` every hint recommends. Only
     * `$dropVendor` (`index --no-vendor`) takes them out again.
     *
     * @return list<string>
     */
    public function roots(bool $includeVendor, bool $dropVendor = false): array
    {
        $roots = $this->map->ownRoots();

        if (! $dropVendor && ($includeVendor || $this->store->holdsPathsUnder($this->project->root, 'vendor/'))) {
            $roots[] = $this->project->path('vendor');
        }

        return array_values(array_filter($roots, file_exists(...)));
    }

    /**
     * php-parser publishes no version constant, so the installed path's own content stands in
     * for one: what matters is only that an upgrade produces a different cache identity.
     */
    private static function parserVersion(): string
    {
        $installed = dirname(__DIR__, 2).'/vendor/composer/installed.php';

        if (! is_file($installed)) {
            return 'unknown';
        }

        $hash = hash_file('xxh128', $installed);

        return $hash === false ? 'unknown' : substr($hash, 0, 12);
    }
}
