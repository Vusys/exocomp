<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Framework;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * #163: a route written `Route::middleware(…)->get(…)`, with a registrar attribute before the
 * verb, is placed at its line like one written verb-first, and the prefix or name written
 * before the verb is part of the URI and name it is matched by.
 */
final class RouteRegistrarFirstTest extends TestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->destroy();
    }

    public function test_a_route_with_an_attribute_before_the_verb_is_placed_at_its_line(): void
    {
        $this->project = TemporaryProject::withFiles([
            'artisan' => '',
            'composer.json' => '{"name":"x/rp49","require":{"laravel/framework":"^12.0"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
            'vendor/composer/autoload_psr4.php' => <<<'PHP'
                <?php
                $vendorDir = dirname(__DIR__);
                $baseDir = dirname($vendorDir);
                return array('App\\' => array($baseDir . '/app'));
                PHP,
            'app/Http/Controllers/ProductController.php' => <<<'PHP'
                <?php
                namespace App\Http\Controllers;
                class ProductController
                {
                    public function index(): string { return 'i'; }
                    public function edit(): string { return 'e'; }
                    public function sync(): string { return 's'; }
                    public function show(): string { return 'sh'; }
                    public function store(): string { return 'st'; }
                }
                PHP,
            'routes/web.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\ProductController;
                use Illuminate\Support\Facades\Route;

                Route::get('/show', [ProductController::class, 'show'])->middleware('auth');

                Route::middleware('auth')->get('/sync', [ProductController::class, 'sync']);

                Route::prefix('admin')->get('/edit', [ProductController::class, 'edit']);

                Route::name('products.index')->get('/products', [ProductController::class, 'index']);

                Route::prefix('shop')->name('shop.')->middleware(['auth'])->post('/products', [ProductController::class, 'store'])->name('store');
                PHP,
            'exocomp-routes.json' => <<<'JSON'
                [
                {"domain":null,"method":"GET|HEAD","uri":"show","name":null,"action":"App\\Http\\Controllers\\ProductController@show","middleware":["web","auth"]},
                {"domain":null,"method":"GET|HEAD","uri":"sync","name":null,"action":"App\\Http\\Controllers\\ProductController@sync","middleware":["web","auth"]},
                {"domain":null,"method":"GET|HEAD","uri":"admin/edit","name":null,"action":"App\\Http\\Controllers\\ProductController@edit","middleware":["web"]},
                {"domain":null,"method":"GET|HEAD","uri":"products","name":"products.index","action":"App\\Http\\Controllers\\ProductController@index","middleware":["web"]},
                {"domain":null,"method":"POST","uri":"shop/products","name":"shop.store","action":"App\\Http\\Controllers\\ProductController@store","middleware":["web","auth"]}
                ]
                JSON,
        ]);

        $run = Cli::inProject($this->project, ['routes', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([
            ['/show', 'routes/web.php', 5],
            ['/sync', 'routes/web.php', 7],
            ['/admin/edit', 'routes/web.php', 9],
            ['/products', 'routes/web.php', 11],
            ['/shop/products', 'routes/web.php', 13],
        ], $this->places($run));
    }

    /**
     * @return list<array{mixed, mixed, mixed}>
     */
    private function places(Run $run): array
    {
        $places = [];

        foreach ($run->lines() as $line) {
            $record = json_decode($line, true);

            if (is_array($record) && isset($record['uri'])) {
                $places[] = [$record['uri'], $record['file'] ?? null, $record['line'] ?? null];
            }
        }

        return $places;
    }
}
