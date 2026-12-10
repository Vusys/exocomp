<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Framework;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * #142, #148: a route is placed at its line in whichever file declares it, read the way Laravel
 * loads it — `bootstrap/app.php`'s `withRouting()`, a provider's `group(<path>)` or
 * `loadRoutesFrom()`, or a `require` — with the prefix it is loaded under.
 */
final class RouteFilesTest extends TestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->destroy();
    }

    public function test_routes_in_the_api_file_carry_the_api_prefix_with_routing_gives_them(): void
    {
        $this->project = $this->app([
            'bootstrap/app.php' => <<<'PHP'
                <?php
                use Illuminate\Foundation\Application;
                return Application::configure(basePath: dirname(__DIR__))
                    ->withRouting(
                        web: __DIR__."/../routes/web.php",
                        api: __DIR__.'/../routes/api.php',
                    )
                    ->create();
                PHP,
            'routes/api.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\ServerController;
                use Illuminate\Support\Facades\Route;

                Route::group(['prefix' => 'v1'], function () {
                    Route::get('/servers', [ServerController::class, 'index']);
                });
                Route::prefix('v2')->group(function () {
                    Route::get('/servers/{uuid}', [ServerController::class, 'show']);
                });
                Route::get('/plain', [ServerController::class, 'index']);
                PHP,
            'routes/web.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\ServerController;
                use Illuminate\Support\Facades\Route;

                Route::get('/web-plain', [ServerController::class, 'index']);
                Route::group(['prefix' => 'admin'], function () {
                    Route::get('/servers', [ServerController::class, 'show']);
                });
                PHP,
            'exocomp-routes.json' => <<<'JSON'
                [{"domain": null, "method": "GET|HEAD", "uri": "api/v1/servers", "name": null, "action": "App\\Http\\Controllers\\ServerController@index", "middleware": ["api"]}, {"domain": null, "method": "GET|HEAD", "uri": "api/v2/servers/{uuid}", "name": null, "action": "App\\Http\\Controllers\\ServerController@show", "middleware": ["api"]}, {"domain": null, "method": "GET|HEAD", "uri": "api/plain", "name": null, "action": "App\\Http\\Controllers\\ServerController@index", "middleware": ["api"]}, {"domain": null, "method": "GET|HEAD", "uri": "web-plain", "name": null, "action": "App\\Http\\Controllers\\ServerController@index", "middleware": ["web"]}, {"domain": null, "method": "GET|HEAD", "uri": "admin/servers", "name": null, "action": "App\\Http\\Controllers\\ServerController@show", "middleware": ["web"]}]
                JSON,
        ]);

        $run = $this->exocomp(['routes', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([
            ['/api/v1/servers', 'routes/api.php', 6],
            ['/api/v2/servers/{uuid}', 'routes/api.php', 9],
            ['/api/plain', 'routes/api.php', 11],
            ['/web-plain', 'routes/web.php', 5],
            ['/admin/servers', 'routes/web.php', 7],
        ], $this->places($run));
        $this->assertSame(['routes read from exocomp-routes.json'], $this->notes($run));
    }

    public function test_the_api_prefix_given_to_with_routing_is_applied(): void
    {
        $this->project = $this->app([
            'bootstrap/app.php' => <<<'PHP'
                <?php
                use Illuminate\Foundation\Application;
                return Application::configure(basePath: dirname(__DIR__))
                    ->withRouting(api: __DIR__.'/../routes/api.php', apiPrefix: 'api/admin')
                    ->create();
                PHP,
            'routes/api.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\ServerController;
                use Illuminate\Support\Facades\Route;

                Route::get('/servers', [ServerController::class, 'index']);
                PHP,
            'exocomp-routes.json' => <<<'JSON'
                [{"domain":null,"method":"GET|HEAD","uri":"api/admin/servers","name":null,"action":"App\\Http\\Controllers\\ServerController@index","middleware":["api"]}]
                JSON,
        ]);

        $this->assertSame([['/api/admin/servers', 'routes/api.php', 5]], $this->places($this->exocomp(['routes', '--json'])));
    }

    public function test_a_file_the_then_callback_loads_is_read_under_its_group(): void
    {
        $this->project = $this->app([
            'bootstrap/app.php' => <<<'PHP'
                <?php
                use Illuminate\Foundation\Application;
                use Illuminate\Support\Facades\Route;
                return Application::configure(basePath: dirname(__DIR__))
                    ->withRouting(
                        web: __DIR__.'/../routes/web.php',
                        then: function () {
                            Route::middleware('web')->prefix('admin')->name('admin.')->group(base_path('routes/admin.php'));
                        },
                    )
                    ->create();
                PHP,
            'routes/web.php' => "<?php\n",
            'routes/admin.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\ServerController;
                use Illuminate\Support\Facades\Route;

                Route::get('/servers', [ServerController::class, 'index'])->name('servers');
                PHP,
            'exocomp-routes.json' => <<<'JSON'
                [{"domain":null,"method":"GET|HEAD","uri":"admin/servers","name":"admin.servers","action":"App\\Http\\Controllers\\ServerController@index","middleware":["web"]}]
                JSON,
        ]);

        $this->assertSame([['/admin/servers', 'routes/admin.php', 5]], $this->places($this->exocomp(['routes', '--json'])));
    }

    public function test_a_route_provider_s_prefix_is_applied_to_the_file_it_groups(): void
    {
        // Coolify's `RouteServiceProvider::boot()`, as Laravel 10 and earlier write it.
        $this->project = $this->app([
            'app/Providers/RouteServiceProvider.php' => <<<'PHP'
                <?php
                namespace App\Providers;
                use App\Http\Controllers\ServerController;
                use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
                use Illuminate\Support\Facades\Route;
                class RouteServiceProvider extends ServiceProvider
                {
                    public function boot(): void
                    {
                        $this->routes(function () {
                            Route::middleware('api')
                                ->prefix('api')
                                ->group(base_path('routes/api.php'));

                            Route::get('/sprite.svg', [ServerController::class, 'index']);

                            Route::middleware('web')
                                ->group(base_path('routes/web.php'));
                        });
                    }
                }
                PHP,
            'routes/api.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\ServerController;
                use Illuminate\Support\Facades\Route;

                Route::get('/version', [ServerController::class, 'index']);
                PHP,
            'routes/web.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\ServerController;
                use Illuminate\Support\Facades\Route;

                Route::get('/version', [ServerController::class, 'show']);
                PHP,
            'exocomp-routes.json' => <<<'JSON'
                [
                {"domain":null,"method":"GET|HEAD","uri":"api/version","name":null,"action":"App\\Http\\Controllers\\ServerController@index","middleware":["api"]},
                {"domain":null,"method":"GET|HEAD","uri":"sprite.svg","name":null,"action":"App\\Http\\Controllers\\ServerController@index","middleware":[]},
                {"domain":null,"method":"GET|HEAD","uri":"version","name":null,"action":"App\\Http\\Controllers\\ServerController@show","middleware":["web"]}
                ]
                JSON,
        ]);

        $this->assertSame([
            ['/api/version', 'routes/api.php', 5],
            ['/sprite.svg', 'app/Providers/RouteServiceProvider.php', 15],
            ['/version', 'routes/web.php', 5],
        ], $this->places($this->exocomp(['routes', '--json'])));
    }

    public function test_files_required_from_a_provider_and_from_a_route_file_are_read(): void
    {
        // #148's reproduction of Snipe-IT's `mapWebRoutes()`.
        $this->project = $this->app([
            'bootstrap/providers.php' => <<<'PHP'
                <?php
                return [
                    App\Providers\RouteServiceProvider::class,
                ];
                PHP,
            'app/Providers/RouteServiceProvider.php' => <<<'PHP'
                <?php
                namespace App\Providers;
                use Illuminate\Support\Facades\Route;
                class RouteServiceProvider
                {
                    public function boot(): void
                    {
                        Route::group(['middleware' => 'web'], function () {
                            require base_path('routes/web/hardware.php');
                            require base_path('routes/web.php');
                        });
                    }
                }
                PHP,
            'routes/web/hardware.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\ServerController;
                use Illuminate\Support\Facades\Route;

                Route::group(['prefix' => 'hardware'], function () {
                    Route::get('{asset}/audit', [ServerController::class, 'show']);
                });
                PHP,
            'routes/web.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\ServerController;
                use Illuminate\Support\Facades\Route;

                Route::get('dashboard', [ServerController::class, 'index']);
                require __DIR__.'/web/extra.php';
                PHP,
            'routes/web/extra.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\ServerController;
                use Illuminate\Support\Facades\Route;

                Route::get('extra/{asset}', [ServerController::class, 'show']);
                PHP,
            'exocomp-routes.json' => <<<'JSON'
                [{"domain":null,"method":"GET|HEAD","uri":"hardware/{asset}/audit","name":null,"action":"App\\Http\\Controllers\\ServerController@show","middleware":["web"]},{"domain":null,"method":"GET|HEAD","uri":"dashboard","name":null,"action":"App\\Http\\Controllers\\ServerController@index","middleware":["web"]},{"domain":null,"method":"GET|HEAD","uri":"extra/{asset}","name":null,"action":"App\\Http\\Controllers\\ServerController@show","middleware":["web"]}]
                JSON,
        ]);

        $run = $this->exocomp(['routes', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([
            ['/hardware/{asset}/audit', 'routes/web/hardware.php', 6],
            ['/dashboard', 'routes/web.php', 5],
            ['/extra/{asset}', 'routes/web/extra.php', 5],
        ], $this->places($run));
    }

    public function test_a_package_s_route_files_are_read_under_a_computed_prefix(): void
    {
        // Bagisto's shape: the provider groups a file by path or loads it, the file requires
        // others relative to itself, and the admin prefix comes from config.
        $this->project = $this->app([
            'composer.json' => '{"name":"x/rp48","require":{"laravel/framework":"^12.0"},"autoload":{"psr-4":{"App\\\\":"app/","Acme\\\\Shop\\\\":"packages/Shop/src"}}}',
            'vendor/composer/autoload_psr4.php' => <<<'PHP'
                <?php
                $vendorDir = dirname(__DIR__);
                $baseDir = dirname($vendorDir);
                return array(
                    'App\\' => array($baseDir . '/app'),
                    'Acme\\Shop\\' => array($baseDir . '/packages/Shop/src'),
                    'Illuminate\\' => array($vendorDir . '/laravel/framework/src/Illuminate'),
                );
                PHP,
            'vendor/laravel/framework/src/Illuminate/Support/ServiceProvider.php' => "<?php\nnamespace Illuminate\\Support;\nabstract class ServiceProvider {}\n",
            'packages/Shop/src/Http/Controllers/ProductController.php' => <<<'PHP'
                <?php
                namespace Acme\Shop\Http\Controllers;
                class ProductController
                {
                    public function index(): string { return 'ok'; }
                    public function sync(): string { return 'ok'; }
                }
                PHP,
            'packages/Shop/src/Providers/ShopServiceProvider.php' => <<<'PHP'
                <?php
                namespace Acme\Shop\Providers;
                use Illuminate\Support\Facades\Route;
                use Illuminate\Support\ServiceProvider;
                class ShopServiceProvider extends ServiceProvider
                {
                    public function boot(): void
                    {
                        Route::middleware(['web'])->group(__DIR__.'/../Routes/web.php');
                        $this->loadRoutesFrom(__DIR__.'/../Routes/admin.php');
                    }
                }
                PHP,
            'packages/Shop/src/Routes/web.php' => <<<'PHP'
                <?php
                use Acme\Shop\Http\Controllers\ProductController;
                use Illuminate\Support\Facades\Route;

                Route::get('/products', [ProductController::class, 'index'])->name('shop.products.index');
                PHP,
            'packages/Shop/src/Routes/admin.php' => <<<'PHP'
                <?php
                use Illuminate\Support\Facades\Route;

                Route::group(['middleware' => ['admin'], 'prefix' => config('app.admin_url')], function () {
                    require 'admin/catalog-routes.php';
                });
                PHP,
            'packages/Shop/src/Routes/admin/catalog-routes.php' => <<<'PHP'
                <?php
                use Acme\Shop\Http\Controllers\ProductController;
                use Illuminate\Support\Facades\Route;

                Route::prefix('catalog')->group(function () {
                    Route::get('/sync', [ProductController::class, 'sync']);
                });
                PHP,
            'exocomp-routes.json' => <<<'JSON'
                [
                {"domain":null,"method":"GET|HEAD","uri":"products","name":"shop.products.index","action":"Acme\\Shop\\Http\\Controllers\\ProductController@index","middleware":["web"]},
                {"domain":null,"method":"GET|HEAD","uri":"admin/catalog/sync","name":null,"action":"Acme\\Shop\\Http\\Controllers\\ProductController@sync","middleware":["admin"]}
                ]
                JSON,
        ]);

        $this->assertSame([
            ['/products', 'packages/Shop/src/Routes/web.php', 5],
            ['/admin/catalog/sync', 'packages/Shop/src/Routes/admin/catalog-routes.php', 6],
        ], $this->places($this->exocomp(['routes', '--json'])));
    }

    public function test_an_include_from_a_computed_path_is_listed_as_not_followed(): void
    {
        $this->project = $this->app([
            'routes/web.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\ServerController;
                use Illuminate\Support\Facades\Route;

                Route::get('dashboard', [ServerController::class, 'index']);
                require $file;
                PHP,
            'exocomp-routes.json' => <<<'JSON'
                [{"domain":null,"method":"GET|HEAD","uri":"dashboard","name":null,"action":"App\\Http\\Controllers\\ServerController@index","middleware":["web"]},{"domain":null,"method":"GET|HEAD","uri":"elsewhere","name":null,"action":"App\\Http\\Controllers\\ServerController@show","middleware":["web"]}]
                JSON,
        ]);

        $run = $this->exocomp(['routes', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([
            ['/dashboard', 'routes/web.php', 5],
            ['/elsewhere', 'exocomp-routes.json', 0],
        ], $this->places($run));
        $this->assertSame([
            'routes read from exocomp-routes.json',
            '1 route is declared in no route file read, so it is shown at exocomp-routes.json',
            'routes/web.php:6 loads a route file from a computed path, which is not followed',
        ], $this->notes($run));
    }

    /**
     * A Laravel application with one controller, and the files given.
     *
     * @param  array<string, string>  $files
     */
    private function app(array $files): TemporaryProject
    {
        return TemporaryProject::withFiles([
            'artisan' => '',
            'composer.json' => '{"name":"x/rpr","autoload":{"psr-4":{"App\\\\":"app/"}}}',
            'vendor/composer/autoload_psr4.php' => <<<'PHP'
                <?php
                $vendorDir = dirname(__DIR__);
                $baseDir = dirname($vendorDir);
                return array('App\\' => array($baseDir . '/app'));
                PHP,
            'app/Http/Controllers/ServerController.php' => <<<'PHP'
                <?php
                namespace App\Http\Controllers;
                class ServerController
                {
                    public function index() { return []; }
                    public function show() { return []; }
                }
                PHP,
            ...$files,
        ]);
    }

    /**
     * @return list<array{mixed, mixed, mixed}>
     */
    private function places(Run $run): array
    {
        return array_map(
            static fn (array $record): array => [$record['uri'], $record['file'] ?? null, $record['line'] ?? null],
            array_values(array_filter($this->records($run), static fn (array $record): bool => isset($record['uri']))),
        );
    }

    /**
     * @return list<mixed>
     */
    private function notes(Run $run): array
    {
        // What the index did on the way is not part of the answer.
        return array_values(array_filter(
            array_column($this->records($run), 'note'),
            static fn (mixed $note): bool => ! is_string($note) || ! str_starts_with($note, 'index updated'),
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function records(Run $run): array
    {
        $records = [];

        foreach ($run->lines() as $line) {
            $record = json_decode($line, true);

            if (is_array($record)) {
                /** @var array<string, mixed> $record */
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function exocomp(array $arguments): Run
    {
        $this->assertInstanceOf(TemporaryProject::class, $this->project);

        return Cli::inProject($this->project, $arguments);
    }
}
