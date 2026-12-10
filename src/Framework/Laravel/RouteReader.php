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
use Vusys\Exocomp\Project\LoadedFiles;
use Vusys\Exocomp\Project\Project;
use Vusys\Exocomp\Source\ParseFailure;
use Vusys\Exocomp\Source\SourceFile;
use Vusys\Exocomp\Symbol\Confidence;

/**
 * Reads the route files into route-to-controller-to-action edges.
 *
 * Groups are the reason this is worth a tool. A URI is the concatenation of every enclosing
 * prefix, so `grep "'orders'" routes/` finds the line that declares the route and tells you
 * nothing about the path it actually answers on — and the prefixes are two files and four
 * nesting levels away. The same goes for names, middleware and the controller a
 * `Route::controller()` group applies to everything inside it.
 *
 * A closure route has no controller to point at, and a route registered by a loop or a macro
 * cannot be read at all. Both are reported rather than dropped: the route table is the entry
 * point for reachability, and one silently missing endpoint is a hole in every answer built on
 * top of it.
 */
final class RouteReader
{
    /** @var list<string> */
    private const array VERBS = ['get', 'post', 'put', 'patch', 'delete', 'options', 'any'];

    /**
     * The seven routes `Route::resource()` registers, and the five `apiResource()` does. The
     * framework generates these; nothing in the source lists them, so a reader that reported
     * only the one `resource()` line would be hiding six endpoints.
     *
     * @var array<string, array{string, string}>
     */
    private const array RESOURCE = [
        'index' => ['GET', ''],
        'create' => ['GET', '/create'],
        'store' => ['POST', ''],
        'show' => ['GET', '/{id}'],
        'edit' => ['GET', '/{id}/edit'],
        'update' => ['PUT|PATCH', '/{id}'],
        'destroy' => ['DELETE', '/{id}'],
    ];

    /** The three routes `Route::singleton()` registers: one resource with no key. */
    private const array SINGLETON = [
        'show' => ['GET', ''],
        'edit' => ['GET', '/edit'],
        'update' => ['PUT|PATCH', ''],
    ];

    /**
     * The calls that register a route, as against the attributes chained around them.
     *
     * @var list<string>
     */
    private const array REGISTERS = [...self::VERBS, 'match', 'resource', 'apiresource', 'resources', 'apiresources', 'singleton', 'apisingleton', 'view', 'redirect', 'permanentredirect'];

    /** What `Route::any()` answers to, as `route:list` shows it. */
    private const string ANY = 'GET|HEAD|POST|PUT|PATCH|DELETE|OPTIONS';

    /** Routes with no controller at all, counted so the total can be checked against `route:list`. */
    private int $withoutController = 0;

    /** @var list<string> */
    private const array API_ONLY = ['index', 'store', 'show', 'update', 'destroy'];

    /** @var list<RouteDefinition> */
    private array $routes = [];

    /** @var list<RouteDefinition> */
    private array $declined = [];

    /** @var list<string> */
    private array $notes = [];

    private int $filesRead = 0;

    /** @var array<string, true> the route files read, by absolute path, so none is read twice */
    private array $read = [];

    /** @var list<string> where a route file is loaded from a path that cannot be read off the page */
    private array $unfollowed = [];

    /** The directory of the file being walked, which `__DIR__` names. */
    private string $directory = '';

    private string $root = '';

    /** @var callable(string): string */
    private $displayPath = 'strval';

    /**
     * The arguments of `withRouting()`, in order, for a call that gives them by position.
     *
     * @var list<string>
     */
    private const array WITH_ROUTING = ['using', 'web', 'api', 'commands', 'channels', 'pages', 'health', 'apiPrefix', 'then'];

    /** A group prefix that is computed: one or more segments, matched as such. */
    public const string COMPUTED = '{*}';

    /**
     * @param  ?string  $rootNamespace  what a string-named controller is relative to, read off
     *                                  the application's route provider by {@see RouteNamespace}
     */
    public function __construct(
        private readonly ?string $rootNamespace = null,
        private readonly Analyser $analyser = new Analyser,
    ) {}

    /**
     * The route files, read the way Laravel loads them (#142, #148): from `bootstrap/app.php`'s
     * `withRouting()`, then from every service provider (`->group(<path>)`, `loadRoutesFrom()`
     * and `require`), each under the prefix and name it is loaded with, following what those
     * files `require` in turn. A file in `routes/` that nothing was seen to load is read as it
     * stands, as before.
     */
    public function readProject(Project $project, SymbolGraph $graph): self
    {
        $this->root = $project->root;
        $this->displayPath = $project->displayPath(...);
        $root = new RouteContext(namespace: $this->rootNamespace ?? '');

        $this->readSource($project->path('bootstrap/app.php'), function (array $statements) use ($root): void {
            $this->withRouting($statements, $root);
        });

        foreach ($this->providers($project, $graph) as $provider) {
            $this->readSource($provider, function (array $statements, string $path) use ($root): void {
                $this->walk($statements, $root, $path);
            });
        }

        return $this->readDirectory($project->path('routes'), $project->displayPath(...));
    }

    /**
     * @param  callable(string): string  $displayPath
     */
    public function readDirectory(string $directory, callable $displayPath): self
    {
        if (! is_dir($directory)) {
            $this->notes[] = sprintf('%s is not there, so no routes could be read', $directory);

            return $this;
        }

        $files = glob(rtrim($directory, '/').'/*.php');

        if ($files === false) {
            return $this;
        }

        sort($files);

        foreach ($files as $absolute) {
            if (! isset($this->read[LoadedFiles::normalise($absolute)])) {
                $this->readFile($absolute, $displayPath($absolute), new RouteContext(namespace: $this->rootNamespace ?? ''));
            }
        }

        return $this;
    }

    /**
     * @return list<RouteDefinition>
     */
    public function routes(): array
    {
        return $this->routes;
    }

    /**
     * @return list<RouteDefinition>
     */
    public function declined(): array
    {
        return $this->declined;
    }

    public function filesRead(): int
    {
        return $this->filesRead;
    }

    /**
     * Each place a route file is loaded from that was not followed, and why.
     *
     * @return list<string>
     */
    public function unfollowed(): array
    {
        return $this->unfollowed;
    }

    /**
     * @return list<string>
     */
    public function notes(): array
    {
        if ($this->withoutController > 0) {
            return [...$this->notes, sprintf('%s %s a view or a redirect, with no controller, and %s not listed', Counted::of($this->withoutController, 'route'), $this->withoutController === 1 ? 'is' : 'are', $this->withoutController === 1 ? 'is' : 'are')];
        }

        return $this->notes;
    }

    private function readFile(string $absolute, string $path, RouteContext $context): void
    {
        $this->read[LoadedFiles::normalise($absolute)] = true;

        $this->readSource($absolute, function (array $statements, string $path) use ($context): void {
            $this->filesRead++;
            $this->walk($statements, $context, $path);
        }, $path);
    }

    /**
     * Parses a file and hands its statements on, with `__DIR__` set to its directory for as
     * long as they are walked.
     *
     * @param  callable(array<int, Node>, string): void  $then
     */
    private function readSource(string $absolute, callable $then, ?string $path = null): void
    {
        if (! is_file($absolute)) {
            return;
        }

        $path ??= ($this->displayPath)($absolute);

        try {
            [, $statements] = $this->analyser->analyseWithAst(SourceFile::fromPath($absolute, $path));
        } catch (ParseFailure $failure) {
            $this->notes[] = sprintf('%s:%d could not be parsed, so its routes are missing: %s', $path, $failure->startLine, $failure->getMessage());

            return;
        }

        $directory = $this->directory;
        $this->directory = dirname($absolute);
        $then($statements, $path);
        $this->directory = $directory;
    }

    /**
     * `->withRouting(web: …, api: …, apiPrefix: …, then: fn () => …)` in `bootstrap/app.php`:
     * the web files under the `web` group, the api files under `api` and its prefix, and
     * whatever `using` or `then` registers.
     *
     * @param  array<int, Node>  $statements
     */
    private function withRouting(array $statements, RouteContext $root): void
    {
        foreach (new NodeFinder()->findInstanceOf($statements, Expr\MethodCall::class) as $call) {
            if (! $call->name instanceof Node\Identifier || $call->name->toString() !== 'withRouting') {
                continue;
            }

            $given = [];

            foreach (Analyser::arguments($call) as $position => $argument) {
                $name = $argument->name?->toString() ?? self::WITH_ROUTING[$position] ?? null;

                if ($name !== null) {
                    $given[$name] = $argument->value;
                }
            }

            $prefix = 'api';

            if (isset($given['apiPrefix'])) {
                $literal = LiteralValue::scalar($given['apiPrefix']);
                $prefix = is_string($literal) ? $literal : self::COMPUTED;
            }

            foreach (['web' => $root->with('', '', ['web'], null), 'api' => $root->with($prefix, '', ['api'], null)] as $group => $context) {
                $paths = $given[$group] ?? null;
                $paths = $paths instanceof Expr\Array_ ? array_map(static fn (Node\ArrayItem $item): Expr => $item->value, $paths->items) : ($paths === null ? [] : [$paths]);

                foreach ($paths as $path) {
                    $this->load($path, $context, 'bootstrap/app.php', $call->getStartLine());
                }
            }

            foreach (['using', 'then'] as $callback) {
                $closure = $given[$callback] ?? null;

                if ($closure instanceof Expr\Closure || $closure instanceof Expr\ArrowFunction) {
                    $this->walk([$closure], $root, 'bootstrap/app.php');
                }
            }
        }
    }

    /**
     * The classes that may load route files: every service provider the index can see, and any
     * `bootstrap/providers.php` names that does not extend one it can.
     *
     * @return list<string> absolute paths
     */
    private function providers(Project $project, SymbolGraph $graph): array
    {
        // ponytail: a provider list for routes alone; it belongs on the shared provider reader
        // once there is one.
        $records = [
            ...$graph->subclasses(LaravelProfile::SERVICE_PROVIDER, recursive: true),
            ...$graph->subclasses('Illuminate\Foundation\Support\Providers\RouteServiceProvider', recursive: true),
        ];

        $listed = $project->path('bootstrap/providers.php');

        if (is_file($listed)) {
            try {
                [, $statements] = $this->analyser->analyseWithAst(SourceFile::fromPath($listed, 'bootstrap/providers.php'));
            } catch (ParseFailure) {
                $statements = [];
            }

            foreach (new NodeFinder()->findInstanceOf($statements, Expr\ClassConstFetch::class) as $fetch) {
                $class = LiteralValue::className($fetch);
                $record = $class === null ? null : $graph->classLike($class);

                if ($record instanceof SymbolRecord) {
                    $records[] = $record;
                }
            }
        }

        $paths = array_values(array_unique(array_map(static fn (SymbolRecord $record): string => $project->path($record->path), $records)));
        sort($paths);

        return $paths;
    }

    /**
     * Reads the route file a path names, under the context it is loaded in, or says it could not.
     */
    private function load(Expr $expression, RouteContext $context, string $path, int $line): void
    {
        $target = $this->pathOf($expression);

        if ($target === null) {
            $this->unfollowed[] = sprintf('%s:%d loads a route file from a computed path, which is not followed', $path, $line);

            return;
        }

        // A relative path is found beside the including file, as PHP falls back to.
        if (! str_starts_with($target, '/')) {
            $target = is_file($this->directory.'/'.$target) ? $this->directory.'/'.$target : $this->root.'/'.$target;
        }

        $target = LoadedFiles::normalise($target);

        if (isset($this->read[$target])) {
            return;
        }

        if (! is_file($target)) {
            $this->unfollowed[] = sprintf('%s:%d loads %s, which is not there', $path, $line, ($this->displayPath)($target));

            return;
        }

        $this->readFile($target, ($this->displayPath)($target), $context);
    }

    /**
     * A path written as literals, `__DIR__`, `base_path(…)` and `dirname(…)` joined by `.`.
     */
    private function pathOf(Expr $expression): ?string
    {
        if ($expression instanceof Expr\BinaryOp\Concat) {
            $left = $this->pathOf($expression->left);
            $right = $this->pathOf($expression->right);

            return $left === null || $right === null ? null : $left.$right;
        }

        if ($expression instanceof Node\Scalar\MagicConst\Dir) {
            return $this->directory;
        }

        if ($expression instanceof Node\Scalar\String_) {
            return $expression->value;
        }

        if (! $expression instanceof Expr\FuncCall || ! $expression->name instanceof Node\Name) {
            return null;
        }

        $arguments = Analyser::arguments($expression);
        $first = isset($arguments[0]) ? $this->pathOf($arguments[0]->value) : '';
        $levels = isset($arguments[1]) ? LiteralValue::scalar($arguments[1]->value) : 1;

        return match (strtolower($expression->name->toString())) {
            'base_path' => $first === null ? null : rtrim($this->root.'/'.ltrim($first, '/'), '/'),
            'dirname' => $first === null || $first === '' || ! is_int($levels) || $levels < 1 ? null : dirname($first, $levels),
            default => null,
        };
    }

    /**
     * @param  array<int, Node>  $statements
     */
    private function walk(array $statements, RouteContext $context, string $path): void
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Node\Stmt\Expression) {
                $expression = $statement->expr;

                // `require base_path('routes/web/hardware.php')` and a provider's
                // `$this->loadRoutesFrom(__DIR__.'/../Routes/web.php')`: the file is read here,
                // under the groups around this line.
                if ($expression instanceof Expr\Include_) {
                    $this->load($expression->expr, $context, $path, $expression->getStartLine());

                    continue;
                }

                if ($expression instanceof Expr\MethodCall && $expression->name instanceof Node\Identifier && $expression->name->toString() === 'loadRoutesFrom') {
                    $first = Analyser::arguments($expression)[0] ?? null;

                    if ($first instanceof Node\Arg) {
                        $this->load($first->value, $context, $path, $expression->getStartLine());
                    }

                    continue;
                }

                if ($this->chain($expression) !== []) {
                    $this->registration($expression, $context, $path);

                    continue;
                }

                // Anything else may hold routes in a callback, as `$this->routes(function () {…})`
                // does in a provider, so it is read like any other statement.
            }

            // Routes inside an `if` or a `foreach` are still routes. The condition cannot be
            // evaluated here, so what is inside is read and the uncertainty is not claimed away.
            foreach ($statement->getSubNodeNames() as $name) {
                $value = $statement->{$name};
                $children = array_values(array_filter(is_array($value) ? $value : [$value], static fn (mixed $child): bool => $child instanceof Node));

                if ($children !== []) {
                    $this->walk($children, $context, $path);
                }
            }
        }
    }

    private function registration(Expr $expression, RouteContext $context, string $path): void
    {
        $links = $this->chain($expression);

        foreach ($links as $index => $link) {
            if (strtolower($link['name']) === 'group') {
                $this->group($links, $index, $context, $path);

                return;
            }
        }

        // `Route::middleware('auth')->get(…)`: what the registrar is given before the verb is a
        // group of one route, so the verb need not come first (#163).
        $at = array_find_key($links, fn ($link): bool => in_array(strtolower($link['name']), self::REGISTERS, true));

        if ($at === null) {
            return;
        }

        $context = $this->attributes(array_slice($links, 0, $at), $context);
        [$base, $modifiers] = [$links[$at], array_slice($links, $at + 1)];
        $method = strtolower($base['name']);

        $name = $this->modifierString($modifiers, 'name') ?? '';
        $middleware = $this->modifierList($modifiers, 'middleware');

        if (in_array($method, self::VERBS, true)) {
            $this->verb($base, $method === 'any' ? self::ANY : $method, $context, $name, $middleware, $path);

            return;
        }

        // `Route::match(['get', 'post'], …)`: the methods it lists, so a filter on either finds it.
        if ($method === 'match') {
            $first = $base['args'][0] ?? null;
            $verbs = array_map(strtoupper(...), array_filter($first instanceof Node\Arg ? $this->stringList([$first]) : [], static fn (string $verb): bool => $verb !== ''));
            $this->verb($base, $verbs === [] ? 'MATCH' : implode('|', $verbs), $context, $name, $middleware, $path, offset: 1);

            return;
        }

        if ($method === 'resource' || $method === 'apiresource') {
            $this->resource($base, $modifiers, $method === 'apiresource', $context, $middleware, $path);

            return;
        }

        // `Route::resources(['photos' => PhotoController::class, …])`: one resource per entry.
        if ($method === 'resources' || $method === 'apiresources') {
            $first = $base['args'][0] ?? null;

            foreach ($first instanceof Node\Arg ? LiteralValue::pairs($first->value) : [] as $pair) {
                $this->resource($base, $modifiers, $method === 'apiresources', $context, $middleware, $path, $pair['key'], $pair['value'] ?? '');
            }

            return;
        }

        if ($method === 'singleton' || $method === 'apisingleton') {
            $this->singleton($base, $method === 'apisingleton', $context, $middleware, $path);

            return;
        }

        if (in_array($method, ['view', 'redirect', 'permanentredirect'], true)) {
            $this->withoutController++;
        }
    }

    /**
     * @param  list<array{name: string, args: array<int, Node\Arg>, line: int}>  $links
     */
    private function group(array $links, int $groupIndex, RouteContext $context, string $path): void
    {
        $prefix = '';
        $name = '';
        $namespace = '';
        $middleware = [];
        $body = null;

        $file = null;

        foreach ($links[$groupIndex]['args'] as $argument) {
            if ($argument->value instanceof Expr\Closure || $argument->value instanceof Expr\ArrowFunction) {
                $body = $argument->value;

                continue;
            }

            // `->group(base_path('routes/api.php'))`: a file of routes rather than a callback.
            if (! $argument->value instanceof Expr\Array_) {
                $file = $argument->value;

                continue;
            }

            // `Route::group(['prefix' => 'api', 'as' => 'api.'], …)` — the array form.
            foreach (LiteralValue::pairs($argument->value) as $pair) {
                match ($pair['key']) {
                    'prefix' => $prefix = $pair['value'] ?? self::COMPUTED,
                    'as' => $name = (string) $pair['value'],
                    'namespace' => $namespace = (string) $pair['value'],
                    default => null,
                };
            }

            $middleware = [...$middleware, ...$this->optionList($argument->value, 'middleware')];
        }

        if ($body === null && $file === null) {
            return;
        }

        $attributes = array_values(array_filter($links, static fn (int $index): bool => $index !== $groupIndex, ARRAY_FILTER_USE_KEY));
        $inner = $this->attributes($attributes, $context)->with($prefix, $name, $middleware, null, $namespace);

        if ($file !== null) {
            $this->load($file, $inner, $path, $links[$groupIndex]['line']);
        }

        if ($body === null) {
            return;
        }

        foreach ($body->getStmts() as $statement) {
            $this->walk([$statement], $inner, $path);
        }
    }

    /**
     * What `prefix()`, `name()`, `middleware()`, `controller()` and `namespace()` give the
     * routes they are chained onto, whether a group or the one route after them.
     *
     * @param  list<array{name: string, args: array<int, Node\Arg>, line: int}>  $links
     */
    private function attributes(array $links, RouteContext $context): RouteContext
    {
        if ($links === []) {
            return $context;
        }

        $prefix = '';
        $name = '';
        $namespace = '';
        $middleware = [];
        $controller = null;

        foreach ($links as $link) {
            match (strtolower($link['name'])) {
                'prefix' => $prefix = $this->firstString($link['args']) ?? ($link['args'] === [] ? $prefix : self::COMPUTED),
                'name', 'as' => $name = $this->firstString($link['args']) ?? $name,
                'controller' => $controller = $this->firstClass($link['args']),
                'namespace' => $namespace = $this->firstString($link['args']) ?? $namespace,
                'middleware' => $middleware = [...$middleware, ...$this->stringList($link['args'])],
                default => null,
            };
        }

        return $context->with($prefix, $name, $middleware, $controller, $namespace);
    }

    /**
     * @param  array{name: string, args: array<int, Node\Arg>, line: int}  $base
     * @param  list<string>  $middleware
     */
    private function verb(array $base, string $method, RouteContext $context, string $name, array $middleware, string $path, int $offset = 0): void
    {
        $uri = $this->firstString($base['args'], $offset);

        if ($uri === null) {
            $this->declined[] = new RouteDefinition(strtoupper($method), '?', null, null, null, $middleware, $path, $base['line'], Confidence::Textual, 'the URI is not a literal');

            return;
        }

        $action = $base['args'][$offset + 1]->value ?? null;

        // The options-array form carries the name and the middleware alongside the action, so
        // reading only `uses` loses the name a route is most often looked up by.
        if ($action instanceof Expr\Array_) {
            $name = $this->optionString($action, 'as') ?? $name;
            $middleware = [...$middleware, ...$this->optionList($action, 'middleware')];
        }

        [$controller, $callable, $confidence, $note] = $this->action($action, $context);

        $definition = new RouteDefinition(
            strtoupper($method),
            $context->uri($uri),
            $controller,
            $callable,
            $this->fullName($context, $name),
            [...$context->middleware, ...$middleware],
            $path,
            $base['line'],
            $confidence,
            $note,
        );

        if ($controller === null && $callable === null) {
            $this->declined[] = $definition;

            return;
        }

        $this->routes[] = $definition;
    }

    /**
     * @return array{?string, ?string, Confidence, ?string}
     */
    private function action(?Expr $action, RouteContext $context): array
    {
        if (! $action instanceof Expr) {
            return [$context->controller, null, Confidence::Inferred, 'no action given; the group names the controller'];
        }

        if ($action instanceof Expr\Closure || $action instanceof Expr\ArrowFunction) {
            return [null, 'closure', Confidence::Resolved, 'answered by a closure, so there is no controller to point at'];
        }

        // `['uses' => 'FilterController', 'as' => …]` — the options-array form, where the
        // action is one entry among several. Reading it as a callable pair finds nothing.
        if ($action instanceof Expr\Array_) {
            foreach ($action->items as $item) {
                if ($item->key instanceof Expr && LiteralValue::scalar($item->key) === 'uses') {
                    return $this->action($item->value, $context);
                }
            }
        }

        // `[Controller::class, 'method']`
        if ($action instanceof Expr\Array_ && count($action->items) === 2) {
            $class = LiteralValue::className($action->items[0]->value);
            $method = LiteralValue::scalar($action->items[1]->value);

            if ($class !== null && is_string($method)) {
                return [$class, $method, Confidence::Resolved, null];
            }
        }

        $literal = LiteralValue::scalar($action);

        // `'Controller@method'` — the spelling the framework used before callable arrays.
        if (is_string($literal) && str_contains($literal, '@')) {
            [$class, $method] = explode('@', $literal, 2);

            return str_starts_with($class, '\\')
                ? [$context->qualify($class), $method, Confidence::Resolved, null]
                : [$context->qualify($class), $method, Confidence::Inferred, 'named by a string, so it is relative to the route namespace rather than fully qualified'];
        }

        $class = LiteralValue::className($action);

        if ($class !== null) {
            return [$class, '__invoke', Confidence::Resolved, 'a single-action controller'];
        }

        if ($context->controller !== null && is_string($literal)) {
            return [$context->controller, $literal, Confidence::Inferred, 'the method is named by the group\'s controller'];
        }

        // A bare name inside a `'namespace' => …` group: a single-action controller, written
        // the way the framework wanted before callable arrays. Reporting it as unreadable would
        // hide a whole route file's worth of endpoints.
        if (is_string($literal) && $literal !== '') {
            return str_starts_with($literal, '\\')
                ? [$context->qualify($literal), '__invoke', Confidence::Resolved, null]
                : [$context->qualify($literal), '__invoke', Confidence::Inferred, 'named by a string, so it is relative to the route namespace rather than fully qualified'];
        }

        return [null, null, Confidence::Textual, 'the action is not readable from the source'];
    }

    /**
     * The parameter Laravel names a resource's key after: the singular of its last segment,
     * with dashes as underscores. `orders` is `{order}`, `bulk-orders` `{bulk_order}`.
     */
    private function parameterOf(string $name): string
    {
        $last = (string) array_slice(explode('.', $name), -1)[0];
        $last = (string) array_slice(explode('/', $last), -1)[0];

        $singular = match (true) {
            str_ends_with($last, 'ies') => mb_substr($last, 0, -3).'y',
            (bool) preg_match('/(ss|x|ch|sh|zz)es$/', $last) => mb_substr($last, 0, -2),
            str_ends_with($last, 's') && ! str_ends_with($last, 'ss') => mb_substr($last, 0, -1),
            default => $last,
        };

        return str_replace('-', '_', $singular);
    }

    /**
     * A nested resource, `photos.comments`, is `photos/{photo}/comments`.
     */
    private function resourcePath(string $name): string
    {
        $segments = explode('.', $name);
        $last = array_pop($segments);
        $path = '';

        foreach ($segments as $segment) {
            $path .= $segment.'/{'.$this->parameterOf($segment).'}/';
        }

        return $path.$last;
    }

    /**
     * @param  array{name: string, args: array<int, Node\Arg>, line: int}  $base
     * @param  list<string>  $middleware
     */
    private function singleton(array $base, bool $api, RouteContext $context, array $middleware, string $path): void
    {
        $name = $this->firstString($base['args']);
        $controller = $this->firstClass(array_slice($base['args'], 1));

        if ($name === null || $controller === null) {
            $this->declined[] = new RouteDefinition('SINGLETON', $name ?? '?', $controller, null, null, $middleware, $path, $base['line'], Confidence::Textual, 'the singleton name or its controller is not a literal');

            return;
        }

        foreach (self::SINGLETON as $action => [$verb, $suffix]) {
            if ($api && $action === 'edit') {
                continue;
            }

            $this->routes[] = new RouteDefinition(
                $verb,
                $context->uri($this->resourcePath($name).$suffix),
                $controller,
                $action,
                $this->fullName($context, $name.'.'.$action),
                [...$context->middleware, ...$middleware],
                $path,
                $base['line'],
                Confidence::Resolved,
                'generated by '.($api ? 'apiSingleton()' : 'singleton()'),
            );
        }
    }

    /**
     * @param  array{name: string, args: array<int, Node\Arg>, line: int}  $base
     * @param  list<array{name: string, args: array<int, Node\Arg>, line: int}>  $modifiers
     * @param  list<string>  $middleware
     */
    private function resource(array $base, array $modifiers, bool $api, RouteContext $context, array $middleware, string $path, ?string $name = null, ?string $controller = null): void
    {
        $name ??= $this->firstString($base['args']);
        $controller ??= $this->firstClass(array_slice($base['args'], 1));

        if ($name === null || $controller === null) {
            $this->declined[] = new RouteDefinition('RESOURCE', $name ?? '?', $controller, null, null, $middleware, $path, $base['line'], Confidence::Textual, 'the resource name or its controller is not a literal');

            return;
        }

        $actions = $api ? self::API_ONLY : array_keys(self::RESOURCE);
        $only = $this->modifierList($modifiers, 'only');
        $except = $this->modifierList($modifiers, 'except');

        if ($only !== []) {
            $actions = array_values(array_intersect($actions, $only));
        }

        foreach (array_diff($actions, $except) as $action) {
            [$verb, $suffix] = self::RESOURCE[$action];

            $this->routes[] = new RouteDefinition(
                $verb,
                $context->uri($this->resourcePath($name).str_replace('{id}', '{'.$this->parameterOf($name).'}', $suffix)),
                $controller,
                $action,
                $this->fullName($context, $name.'.'.$action),
                [...$context->middleware, ...$middleware],
                $path,
                $base['line'],
                Confidence::Resolved,
                'generated by '.($api ? 'apiResource()' : 'resource()'),
            );
        }
    }

    private function fullName(RouteContext $context, string $name): ?string
    {
        $full = $context->name.$name;

        return $full === '' ? null : $full;
    }

    /**
     * Peels a chained registration into its links, base first. `Route::` is the only entry
     * point that counts — an unrelated static call with a `group()` in it is not a route.
     *
     * @return list<array{name: string, args: array<int, Node\Arg>, line: int}>
     */
    private function chain(Expr $expression): array
    {
        $links = [];
        $current = $expression;

        while ($current instanceof Expr\MethodCall) {
            if (! $current->name instanceof Node\Identifier) {
                return [];
            }

            array_unshift($links, ['name' => $current->name->toString(), 'args' => Analyser::arguments($current), 'line' => $current->getStartLine()]);
            $current = $current->var;
        }

        if (! $current instanceof Expr\StaticCall || ! $current->class instanceof Node\Name || ! $current->name instanceof Node\Identifier) {
            return [];
        }

        $class = Analyser::resolvedName($current->class);

        if (! str_ends_with($class, '\\Route') && $class !== 'Route') {
            return [];
        }

        array_unshift($links, ['name' => $current->name->toString(), 'args' => Analyser::arguments($current), 'line' => $current->getStartLine()]);

        return $links;
    }

    /**
     * @param  list<array{name: string, args: array<int, Node\Arg>, line: int}>  $modifiers
     */
    private function modifierString(array $modifiers, string $name): ?string
    {
        foreach ($modifiers as $link) {
            if (strcasecmp($link['name'], $name) === 0) {
                return $this->firstString($link['args']);
            }
        }

        return null;
    }

    /**
     * @param  list<array{name: string, args: array<int, Node\Arg>, line: int}>  $modifiers
     * @return list<string>
     */
    private function modifierList(array $modifiers, string $name): array
    {
        foreach ($modifiers as $link) {
            if (strcasecmp($link['name'], $name) === 0) {
                return $this->stringList($link['args']);
            }
        }

        return [];
    }

    /**
     * @param  array<int, Node\Arg>  $arguments
     * @return list<string>
     */
    private function stringList(array $arguments): array
    {
        $values = [];

        foreach ($arguments as $argument) {
            if ($argument->value instanceof Expr\Array_) {
                foreach (LiteralValue::items($argument->value) as $item) {
                    if (is_string($item['value'])) {
                        $values[] = $item['value'];
                    }
                }

                continue;
            }

            $value = LiteralValue::scalar($argument->value);

            if (is_string($value)) {
                $values[] = $value;
            }
        }

        return $values;
    }

    private function optionString(Expr $expression, string $key): ?string
    {
        if (! $expression instanceof Expr\Array_) {
            return null;
        }

        foreach ($expression->items as $item) {
            if ($item->key instanceof Expr && LiteralValue::scalar($item->key) === $key) {
                $value = LiteralValue::scalar($item->value);

                return is_string($value) ? $value : null;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function optionList(Expr $expression, string $key): array
    {
        if (! $expression instanceof Expr\Array_) {
            return [];
        }

        foreach ($expression->items as $item) {
            if ($item->key instanceof Expr && LiteralValue::scalar($item->key) === $key) {
                if ($item->value instanceof Expr\Array_) {
                    return array_values(array_filter(array_column(LiteralValue::items($item->value), 'value'), is_string(...)));
                }

                $single = LiteralValue::scalar($item->value);

                return is_string($single) ? [$single] : [];
            }
        }

        return [];
    }

    /**
     * @param  array<int, Node\Arg>  $arguments
     */
    private function firstString(array $arguments, int $offset = 0): ?string
    {
        $argument = array_values($arguments)[$offset] ?? null;
        $value = $argument === null ? null : LiteralValue::scalar($argument->value);

        return is_string($value) ? $value : null;
    }

    /**
     * @param  array<int, Node\Arg>  $arguments
     */
    private function firstClass(array $arguments): ?string
    {
        $argument = array_values($arguments)[0] ?? null;

        return $argument === null ? null : LiteralValue::className($argument->value);
    }
}
