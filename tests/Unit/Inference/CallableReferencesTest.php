<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Inference;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * `[SomeClass::class, 'method']` names a method as surely as a call does: a route's action, a
 * `$listen` entry, a callback handed to `array_map()`. The issue's from-scratch reproduction
 * (#160), where both were "0 callers".
 */
final class CallableReferencesTest extends TestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::withFiles([
            'artisan' => '',
            'composer.json' => '{"name":"x/rp50","require":{"laravel/framework":"^12.0"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
            'vendor/composer/autoload_psr4.php' => <<<'PHP'
                <?php
                $vendorDir = dirname(__DIR__);
                $baseDir = dirname($vendorDir);
                return array(
                    'App\\' => array($baseDir . '/app'),
                    'Illuminate\\' => array($vendorDir . '/laravel/framework/src/Illuminate'),
                );
                PHP,
            'vendor/laravel/framework/src/Illuminate/Foundation/Support/Providers/EventServiceProvider.php' => <<<'PHP'
                <?php
                namespace Illuminate\Foundation\Support\Providers;
                class EventServiceProvider
                {
                    protected $listen = [];
                }
                PHP,
            'app/Http/Controllers/ProductController.php' => <<<'PHP'
                <?php
                namespace App\Http\Controllers;
                class ProductController
                {
                    public function sync(): string
                    {
                        return 'ok';
                    }
                }
                PHP,
            'app/Listeners/CustomerListener.php' => <<<'PHP'
                <?php
                namespace App\Listeners;
                class CustomerListener
                {
                    public function afterCreated($customer): void
                    {
                    }
                }
                PHP,
            'app/Providers/EventServiceProvider.php' => <<<'PHP'
                <?php
                namespace App\Providers;
                use App\Listeners\CustomerListener;
                use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
                class EventServiceProvider extends ServiceProvider
                {
                    protected $listen = [
                        'customer.create.after' => [
                            [CustomerListener::class, 'afterCreated'],
                        ],
                    ];
                }
                PHP,
            'bootstrap/providers.php' => <<<'PHP'
                <?php
                return [
                    App\Providers\EventServiceProvider::class,
                ];
                PHP,
            'routes/web.php' => <<<'PHP'
                <?php
                use App\Http\Controllers\ProductController;
                use Illuminate\Support\Facades\Route;

                Route::get('/sync', [ProductController::class, 'sync']);
                Route::get('/other', [ProductController::class, 'other']);
                Route::get('/list', ['sync', ProductController::class]);
                PHP,
        ]);
    }

    protected function tearDown(): void
    {
        $this->project->destroy();
    }

    public function test_a_listener_callable_is_a_reference_and_a_caller(): void
    {
        $references = $this->exocomp(['references-to', 'App\Listeners\CustomerListener::afterCreated', '--json']);

        $this->assertSame(0, $references->exitCode, $references->errors);
        $this->assertSame([
            ['app/Listeners/CustomerListener.php', 5, 'declaration', 'resolved'],
            ['app/Providers/EventServiceProvider.php', 9, 'callable', 'inferred'],
        ], $this->sites($references));

        $callers = $this->exocomp(['callers-of', 'App\Listeners\CustomerListener::afterCreated', '--json']);

        $this->assertSame(0, $callers->exitCode, $callers->errors);
        $this->assertSame([['app/Providers/EventServiceProvider.php', 9, 'callable', 'inferred']], $this->sites($callers));
    }

    public function test_a_route_action_is_a_reference_and_nothing_else_is(): void
    {
        // Only the pair naming `sync`, class first: not `'other'`, not the reversed array.
        $references = $this->exocomp(['references-to', 'App\Http\Controllers\ProductController::sync', '--json']);

        $this->assertSame(0, $references->exitCode, $references->errors);
        $this->assertSame([
            ['app/Http/Controllers/ProductController.php', 5, 'declaration', 'resolved'],
            ['routes/web.php', 5, 'callable', 'inferred'],
        ], $this->sites($references));

        $callers = $this->exocomp(['callers-of', 'App\Http\Controllers\ProductController::sync', '--json']);

        $this->assertSame(0, $callers->exitCode, $callers->errors);
        $this->assertSame([['routes/web.php', 5, 'callable', 'inferred']], $this->sites($callers));
    }

    public function test_a_callable_spread_over_lines_is_placed_at_the_method_name(): void
    {
        // Like a call in a chain (#130), the pair is placed at the name it names, not where the array opens.
        $this->project->write('routes/api.php', "<?php\nuse App\\Http\\Controllers\\ProductController;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/sync', [\n    ProductController::class,\n    'sync',\n]);\n");

        $records = array_values(array_filter(
            array_map(static fn (string $line): mixed => json_decode($line, true), $this->exocomp(['references-to', 'App\Http\Controllers\ProductController::sync', '--json'])->lines()),
            static fn (mixed $record): bool => is_array($record) && ($record['file'] ?? null) === 'routes/api.php',
        ));

        $this->assertSame([[7, 5]], array_map(static fn (array $record): array => [$record['line'], $record['col']], $records));
    }

    /**
     * @param  list<string>  $arguments
     */
    private function exocomp(array $arguments): Run
    {
        return Cli::run([...$arguments, '--project', $this->project->root]);
    }

    /**
     * @return list<array{mixed, mixed, mixed, mixed}>
     */
    private function sites(Run $run): array
    {
        $records = array_filter(
            array_map(static fn (string $line): mixed => json_decode($line, true), $run->lines()),
            static fn (mixed $record): bool => is_array($record) && isset($record['line']),
        );

        return array_values(array_map(static fn (array $record): array => [$record['file'], $record['line'], $record['kind'], $record['confidence']], $records));
    }
}
