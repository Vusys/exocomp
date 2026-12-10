<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Inference;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * `callers-of`, `references-to`, `calls-from` and `reaches` give one answer about what a call
 * site calls. Each case is an issue's from-scratch reproduction, where one command saw an edge
 * the others did not: a local scope further along a builder chain (#145), a call through a
 * project facade (#152), and a relation read as a property (#135).
 */
final class CallSiteAgreementTest extends TestCase
{
    private const string PSR4 = <<<'PHP'
        <?php
        $vendorDir = dirname(__DIR__);
        $baseDir = dirname($vendorDir);
        return array(
            'App\\' => array($baseDir . '/app'),
            'Illuminate\\' => array($vendorDir . '/laravel/framework/src/Illuminate'),
        );
        PHP;

    private const string FRAMEWORK = 'vendor/laravel/framework/src/Illuminate/';

    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->destroy();
    }

    public function test_a_local_scope_further_along_a_builder_chain_is_a_caller(): void
    {
        $this->project([
            self::FRAMEWORK.'Database/Eloquent/Builder.php' => <<<'PHP'
                <?php
                namespace Illuminate\Database\Eloquent;
                class Builder
                {
                    public function whereNotNull($column) { return $this; }
                    public function get() { return []; }
                    public function __call($method, $parameters) { return $this; }
                }
                PHP,
            self::FRAMEWORK.'Database/Eloquent/Model.php' => <<<'PHP'
                <?php
                namespace Illuminate\Database\Eloquent;
                abstract class Model
                {
                    public static function query() { return new Builder(); }
                    public static function __callStatic($method, $parameters) { return (new static)->$method(...$parameters); }
                    public function __call($method, $parameters) { return new Builder(); }
                }
                PHP,
            'app/Models/Server.php' => <<<'PHP'
                <?php
                namespace App\Models;
                use Illuminate\Database\Eloquent\Builder;
                use Illuminate\Database\Eloquent\Model;
                class Server extends Model
                {
                    public function scopeWhereProxyType(Builder $query, string $type): Builder
                    {
                        return $query;
                    }
                }
                PHP,
            'app/Jobs/CheckProxyVersions.php' => <<<'PHP'
                <?php
                namespace App\Jobs;
                use App\Models\Server;
                class CheckProxyVersions
                {
                    public function traefik(): void
                    {
                        Server::whereNotNull('proxy')->whereProxyType('traefik')->get();
                    }

                    public function caddy(): void
                    {
                        Server::query()->whereProxyType('caddy')->get();
                    }

                    public function nginx(): void
                    {
                        Server::whereProxyType('nginx')->get();
                    }
                }
                PHP,
        ]);

        $callers = $this->exocomp(['callers-of', 'App\Models\Server::scopeWhereProxyType', '--json']);

        $this->assertSame(0, $callers->exitCode, $callers->errors);
        $this->assertSame([
            ['App\Jobs\CheckProxyVersions::traefik', 8, 'inferred'],
            ['App\Jobs\CheckProxyVersions::caddy', 13, 'inferred'],
            ['App\Jobs\CheckProxyVersions::nginx', 18, 'inferred'],
        ], $this->sites($callers));

        $references = $this->exocomp(['references-to', 'App\Models\Server::scopeWhereProxyType', '--json']);

        $this->assertSame([
            ['App\Models\Server::scopeWhereProxyType', 7, 'resolved'],
            ['App\Jobs\CheckProxyVersions::traefik', 8, 'inferred'],
            ['App\Jobs\CheckProxyVersions::caddy', 13, 'inferred'],
            ['App\Jobs\CheckProxyVersions::nginx', 18, 'inferred'],
        ], $this->sites($references, 'context'));
    }

    public function test_a_call_through_a_project_facade_lands_on_the_class_behind_it(): void
    {
        $this->project([
            self::FRAMEWORK.'Support/Facades/Facade.php' => <<<'PHP'
                <?php
                namespace Illuminate\Support\Facades;
                abstract class Facade
                {
                    public static function __callStatic($method, $args)
                    {
                        return static::getFacadeRoot()->$method(...$args);
                    }
                }
                PHP,
            'app/Facades/Basket.php' => <<<'PHP'
                <?php
                namespace App\Facades;
                use Illuminate\Support\Facades\Facade;
                use App\Services\Basket as BaseBasket;
                class Basket extends Facade
                {
                    protected static function getFacadeAccessor()
                    {
                        return BaseBasket::class;
                    }
                }
                PHP,
            'app/Http/Controllers/CheckoutController.php' => <<<'PHP'
                <?php
                namespace App\Http\Controllers;
                use App\Facades\Basket;
                class CheckoutController
                {
                    public function store(): void
                    {
                        Basket::recalculate();
                    }

                    public function coupon(): void
                    {
                        Basket::applyCoupon('X')->recalculate();
                    }
                }
                PHP,
            'app/Services/Basket.php' => <<<'PHP'
                <?php
                namespace App\Services;
                class Basket
                {
                    public function applyCoupon(string $code): self
                    {
                        return $this;
                    }

                    public function recalculate(): self
                    {
                        return $this;
                    }
                }
                PHP,
        ]);

        $callers = $this->exocomp(['callers-of', 'App\Services\Basket::recalculate', '--json']);

        $this->assertSame(0, $callers->exitCode, $callers->errors);
        $this->assertSame([
            ['App\Http\Controllers\CheckoutController::store', 8, 'resolved'],
            ['App\Http\Controllers\CheckoutController::coupon', 13, 'resolved'],
        ], $this->sites($callers));

        $references = $this->exocomp(['references-to', 'App\Services\Basket::recalculate', '--json']);

        $this->assertSame([
            ['App\Http\Controllers\CheckoutController::store', 8, 'resolved'],
            ['App\Http\Controllers\CheckoutController::coupon', 13, 'resolved'],
            ['App\Services\Basket::recalculate', 10, 'resolved'],
        ], $this->sites($references, 'context'));

        $calls = $this->exocomp(['calls-from', 'App\Http\Controllers\CheckoutController::coupon', '--json']);

        $this->assertSame(0, $calls->exitCode, $calls->errors);
        $this->assertSame([
            ['App\Services\Basket::recalculate', null, 'resolved'],
            ['App\Facades\Basket::applyCoupon', 'App\Services\Basket::applyCoupon', 'resolved'],
        ], array_map(static fn (array $record): array => [$record['fqn'], $record['lands'] ?? null, $record['confidence']], $this->records($calls)));

        $reaches = $this->exocomp(['reaches', 'App\Http\Controllers\CheckoutController::coupon', 'App\Services\Basket::recalculate', '--json']);

        $this->assertSame(0, $reaches->exitCode, $reaches->output);

        // The facade's own edge is the one shown, not the call as written to the facade.
        $reaches = $this->exocomp(['reaches', 'App\Http\Controllers\CheckoutController::store', 'App\Services\Basket::recalculate', '--json']);

        $this->assertSame(0, $reaches->exitCode, $reaches->output);
        $this->assertSame([['App\Services\Basket::recalculate', 'facade', 8]], array_map(static fn (array $record): array => [$record['fqn'], $record['kind'], $record['line']], $this->records($reaches)));
    }

    public function test_a_relation_read_as_a_property_is_a_call_in_every_direction(): void
    {
        $this->project([
            self::FRAMEWORK.'Database/Eloquent/Model.php' => <<<'PHP'
                <?php
                namespace Illuminate\Database\Eloquent;
                abstract class Model
                {
                    public function belongsTo($related, $foreignKey = null) { return new Relations\BelongsTo(); }
                    public function __get($key) { return null; }
                }
                PHP,
            self::FRAMEWORK.'Database/Eloquent/Relations/BelongsTo.php' => <<<'PHP'
                <?php
                namespace Illuminate\Database\Eloquent\Relations;
                class BelongsTo {}
                PHP,
            'app/Models/Customer.php' => <<<'PHP'
                <?php
                namespace App\Models;
                use Illuminate\Database\Eloquent\Model;
                class Customer extends Model {}
                PHP,
            'app/Models/Order.php' => <<<'PHP'
                <?php
                namespace App\Models;
                use Illuminate\Database\Eloquent\Model;
                use Illuminate\Database\Eloquent\Relations\BelongsTo;
                class Order extends Model
                {
                    public function customer(): BelongsTo
                    {
                        return $this->belongsTo(Customer::class);
                    }
                }
                PHP,
            'app/Services/Receipt.php' => <<<'PHP'
                <?php
                namespace App\Services;
                use App\Models\Order;
                class Receipt
                {
                    public function heading(Order $order): string
                    {
                        return 'Receipt for ' . $order->customer->name;
                    }
                }
                PHP,
        ]);

        $callers = $this->exocomp(['callers-of', 'App\Models\Order::customer', '--json']);

        $this->assertSame([['App\Services\Receipt::heading', 8, 'inferred']], $this->sites($callers));

        $calls = $this->exocomp(['calls-from', 'App\Services\Receipt::heading', '--json']);

        $this->assertSame(0, $calls->exitCode, $calls->errors);
        $this->assertSame([
            ['App\Models\Order::customer', 'property fetch', 8, 'inferred'],
        ], array_map(static fn (array $record): array => [$record['fqn'], $record['kind'], $record['line'], $record['confidence']], $this->records($calls)));

        foreach (['App\Models\Order::customer', 'App\Models\Order'] as $destination) {
            $reaches = $this->exocomp(['reaches', 'App\Services\Receipt::heading', $destination, '--json']);

            $this->assertSame(0, $reaches->exitCode, $reaches->output);
            $this->assertSame([['App\Models\Order::customer', 'property fetch', 8]], array_map(static fn (array $record): array => [$record['fqn'], $record['kind'], $record['line']], $this->records($reaches)));
        }
    }

    /**
     * @param  array<string, string>  $files
     */
    private function project(array $files): void
    {
        $this->project = TemporaryProject::withFiles([
            'artisan' => '',
            'composer.json' => '{"name":"x/repro","require":{"laravel/framework":"^12.0"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
            'vendor/composer/autoload_psr4.php' => self::PSR4,
            ...$files,
        ]);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function exocomp(array $arguments): Run
    {
        return Cli::run([...$arguments, '--project', (string) $this->project?->root]);
    }

    /**
     * Each record's declaration, line and confidence: where the call is and how sure.
     *
     * @return list<array{mixed, mixed, mixed}>
     */
    private function sites(Run $run, string $declaration = 'fqn'): array
    {
        return array_map(static fn (array $record): array => [$record[$declaration], $record['line'], $record['confidence']], $this->records($run));
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function records(Run $run): array
    {
        return array_values(array_filter(
            array_map(static fn (string $line): mixed => json_decode($line, true), $run->lines()),
            static fn (mixed $record): bool => is_array($record) && isset($record['line']),
        ));
    }
}
