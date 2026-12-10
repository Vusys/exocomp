<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Framework;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * Laravel registrations that were read wrongly or not at all: route shapes, a capped sweep,
 * Blueprint helpers with implied names, a morph map keyed by constants, bindings built by a
 * container lookup, dispatch shapes and listener registrations, and the model's own attributes.
 */
final class LaravelWiringTest extends TestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::copyOfLaravel();
    }

    protected function tearDown(): void
    {
        $this->project->destroy();
    }

    public function test_routes_are_the_table_laravel_lists(): void
    {
        $this->project->write('exocomp-routes.json', (string) json_encode([
            ['method' => 'GET|HEAD|POST', 'uri' => 'both', 'name' => null, 'action' => 'App\Http\Controllers\OrderController@store', 'middleware' => ['web'], 'path' => null],
            ['method' => 'GET|HEAD', 'uri' => 'admin/reports', 'name' => 'admin.reports', 'action' => 'App\Modules\Admin\ReportController@index', 'middleware' => ['web', 'auth'], 'path' => null],
            ['method' => 'GET|HEAD', 'uri' => 'ping', 'name' => null, 'action' => 'Closure', 'middleware' => ['web'], 'path' => 'app/Modules/Admin/routes.php:7'],
        ]));

        $all = $this->exocomp(['routes', '--max-tokens', '0'])->output;

        // A route a provider loads, with the prefix and namespace it wraps the file in, is
        // in the table as the framework registered it.
        $this->assertStringContainsString('/admin/reports', $all);
        $this->assertStringContainsString('App\Modules\Admin\ReportController::index', $all);
        $this->assertStringContainsString('app/Modules/Admin/routes.php:7', $all);
        $this->assertStringContainsString('/both', $this->exocomp(['routes', '--method', 'POST'])->output);
        $this->assertStringNotContainsString('none matches', $this->exocomp(['reaches', 'route:POST /both', '::neverCalledAnywhere'])->errors);
    }

    public function test_the_route_cache_is_read_without_running_it(): void
    {
        // A real `php artisan route:cache` of these route files (tests/Fixtures/route-tables).
        @unlink($this->project->path('exocomp-routes.json'));
        $this->project->write('bootstrap/cache/routes-v7.php', (string) file_get_contents(__DIR__.'/../../Fixtures/route-tables/routes-v7.php'));

        $output = $this->exocomp(['routes'])->output;

        $this->assertStringContainsString('routes read from bootstrap/cache/routes-v7.php', $output);
        $this->assertMatchesRegularExpression('#routes/web\.php:18\s+POST\s+/orders\s+App\\\\Http\\\\Controllers\\\\OrderController::store#', $output);
        $this->assertMatchesRegularExpression('#/\s+closure#', $output);

        // `uses` keeps a name written absolute as it was written; the leading backslash goes.
        $this->assertMatchesRegularExpression('#/exports\s+App\\\\Http#', $output);
    }

    public function test_a_package_route_is_shown_from_vendor(): void
    {
        // `route:list` leaves a package's closure at its absolute path, less the leading slash.
        $this->assertStringContainsString('vendor/acme/widgets/src/WidgetServiceProvider.php:40', $this->exocomp(['routes', 'widgets'])->output);
    }

    public function test_without_a_route_table_the_route_commands_refuse(): void
    {
        @unlink($this->project->path('exocomp-routes.json'));

        $run = $this->exocomp(['routes']);

        $this->assertSame(2, $run->exitCode);
        $this->assertStringContainsString('php artisan route:list --json > exocomp-routes.json', $run->errors);
        $this->assertSame(2, $this->exocomp(['reaches', 'route:*', '::neverCalledAnywhere'])->exitCode);
    }

    /**
     * #168: `route:list --json` arrived in Laravel 5.8.25 and `routes-v7.php` in 7, so older
     * versions are told what they can actually do.
     *
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function oldLaravel(): iterable
    {
        yield 'Laravel 5.5' => ['5.5.*', ['Laravel 5.5.* has no `route:list --json`', '--routes'], ['routes-v7.php', 'run `php artisan']];
        yield 'Laravel 6' => ['^6.0', ['run `php artisan route:list --json > exocomp-routes.json`', 'serialised'], ['routes-v7.php']];
    }

    /**
     * @param  list<string>  $says
     * @param  list<string>  $doesNotSay
     */
    #[DataProvider('oldLaravel')]
    public function test_without_a_route_table_an_older_laravel_is_told_what_it_can_run(string $constraint, array $says, array $doesNotSay): void
    {
        @unlink($this->project->path('exocomp-routes.json'));
        $this->project->write('composer.json', (string) json_encode(['require' => ['laravel/framework' => $constraint], 'autoload' => ['psr-4' => ['App\\' => 'app/']]]));

        foreach ([['routes'], ['reaches', 'route:*', '::neverCalledAnywhere']] as $arguments) {
            $run = $this->exocomp($arguments);

            $this->assertSame(2, $run->exitCode);

            foreach ($says as $text) {
                $this->assertStringContainsString($text, $run->errors);
            }

            foreach ($doesNotSay as $text) {
                $this->assertStringNotContainsString($text, $run->errors);
            }
        }
    }

    public function test_a_table_older_than_the_route_files_says_so(): void
    {
        touch($this->project->path('exocomp-routes.json'), time() - 3600);
        touch($this->project->path('routes/web.php'), time());

        $this->assertStringContainsString('may be out of date', $this->exocomp(['routes'])->output);
    }

    public function test_a_fresh_checkout_is_not_called_stale(): void
    {
        // A clone writes the table a moment before the route files: that is no change.
        touch($this->project->path('exocomp-routes.json'), time() - 20);
        touch($this->project->path('routes/web.php'), time());

        $this->assertStringNotContainsString('out of date', $this->exocomp(['routes'])->output);
    }

    public function test_a_route_file_changed_since_the_table_was_seen_says_so(): void
    {
        touch($this->project->path('exocomp-routes.json'), time() - 20);
        $this->exocomp(['routes']);

        file_put_contents($this->project->path('routes/web.php'), "\n// a route added later\n", FILE_APPEND);

        $this->assertStringContainsString('the route files have changed since exocomp-routes.json was written', $this->exocomp(['routes'])->output);
    }

    public function test_a_capped_sweep_says_how_many_routes_it_did_not_walk(): void
    {
        $output = $this->exocomp(['reaches', 'route:*', '::neverCalledAnywhere', '--max-routes', '1'])->output;

        $this->assertMatchesRegularExpression('/0 of 1 starting point reach ::neverCalledAnywhere; \d+ more matched and were not walked/', $output);
    }

    public function test_blueprint_helpers_with_implied_names_and_index_names(): void
    {
        $this->project->write('database/migrations/2025_01_01_000000_create_widgets.php', <<<'PHP'
            <?php

            use App\Models\Customer;
            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Database\Schema\Blueprint;
            use Illuminate\Support\Facades\Schema;

            return new class extends Migration {
                public function up(): void
                {
                    Schema::create('widgets', function (Blueprint $table) {
                        $table->id();
                        $table->uuid()->unique();
                        $table->ulid();
                        $table->ipAddress();
                        $table->macAddress();
                        $table->foreignIdFor(Customer::class);
                        $table->morphs('owner');
                        $table->softDeletes();
                        $table->timestamps();
                        $table->index(['id', 'ulid'], 'widgets_lookup');
                    });

                    Schema::table('widgets', function (Blueprint $table) {
                        $table->dropSoftDeletes();
                        $table->dropTimestamps();
                    });
                }
            };
            PHP);

        $output = $this->exocomp(['schema', 'widgets', '--max-tokens', '0'])->output;

        foreach (['uuid', 'ulid', 'ip_address', 'mac_address', 'customer_id', 'owner_type'] as $column) {
            $this->assertMatchesRegularExpression('/\s'.$column.'\s/', $output, $column);
        }

        foreach (['deleted_at', 'created_at', 'App\Models\Customer'] as $gone) {
            $this->assertStringNotContainsString($gone, $output, $gone);
        }

        $this->assertMatchesRegularExpression('/index\s+id, ulid\s+widgets_lookup/', $output);
        $this->assertMatchesRegularExpression('/unique\s+uuid/', $output);
        $this->assertMatchesRegularExpression('/index\s+owner_type, owner_id/', $output);
    }

    public function test_a_morph_map_key_written_as_a_class_constant_is_read(): void
    {
        $this->project->write('config/morph-map.php', <<<'PHP'
            <?php

            use App\Models\Comment;
            use App\Models\Order;

            return [
                'order' => Order::class,
                Comment::MORPH_KEY => Comment::class,
            ];
            PHP);
        $comment = (string) file_get_contents($this->project->path('app/Models/Comment.php'));
        $this->project->write('app/Models/Comment.php', (string) preg_replace('/(class Comment[^{]*\{)/', "$1\n    public const MORPH_KEY = 'note';\n", $comment, 1));

        $output = $this->exocomp(['morph-map'])->output;

        $this->assertStringContainsString('2 morph map entries', $output);
        $this->assertMatchesRegularExpression('/note\s+App\\\\Models\\\\Comment/', $output);
    }

    public function test_bindings_built_by_a_lookup_by_a_constant_or_as_an_instance(): void
    {
        $this->project->write('app/Providers/WiringServiceProvider.php', <<<'PHP'
            <?php

            namespace App\Providers;

            use App\Services\CsvReportWriter;
            use Illuminate\Support\ServiceProvider;

            final class WiringServiceProvider extends ServiceProvider
            {
                public const KEY = 'reports.writer';

                public function register(): void
                {
                    $this->app->singleton('reports', fn ($app) => $app->make(CsvReportWriter::class));
                    $this->app->bind(self::KEY, CsvReportWriter::class);
                    $this->app->instance('reports.instance', new CsvReportWriter);
                }
            }
            PHP);

        $output = $this->exocomp(['bindings', '--max-tokens', '0'])->output;

        $this->assertMatchesRegularExpression('/reports\s+→\s+App\\\\Services\\\\CsvReportWriter\s+the factory resolves it from the container/', $output);
        $this->assertMatchesRegularExpression('/reports\.writer\s+→\s+App\\\\Services\\\\CsvReportWriter/', $output);
        $this->assertMatchesRegularExpression('/reports\.instance\s+→\s+App\\\\Services\\\\CsvReportWriter/', $output);
    }

    public function test_column_order_follows_after_first_and_renames_in_place(): void
    {
        $this->project->write('database/migrations/2030_01_01_000000_create_widgets.php', <<<'PHP'
            <?php

            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Database\Schema\Blueprint;
            use Illuminate\Support\Facades\Schema;

            return new class extends Migration
            {
                public function up(): void
                {
                    Schema::create('widgets', function (Blueprint $table) {
                        $table->id();
                        $table->string('a');
                        $table->string('b');
                    });
                    Schema::table('widgets', function (Blueprint $table) {
                        $table->renameColumn('a', 'a2');
                        $table->string('x')->after('id');
                        $table->string('f')->first();
                    });
                }
            };
            PHP);

        $run = $this->exocomp(['schema', 'widgets', '--json']);
        $names = [];

        foreach (explode("\n", trim($run->output)) as $line) {
            $record = json_decode($line, true);

            if (is_array($record) && ($record['kind'] ?? null) === 'column' && is_string($record['column'] ?? null)) {
                $names[] = $record['column'];
            }
        }

        $this->assertSame(['f', 'id', 'x', 'a2', 'b'], $names, $run->output);
    }

    public function test_a_send_of_an_undecided_type_is_listed_as_not_decided(): void
    {
        $this->project->write('app/Wiring/Relay.php', <<<'PHP'
            <?php

            namespace App\Wiring;

            use App\Jobs\ProcessOrder;

            final class Relay
            {
                public function typed(ProcessOrder $job): void { dispatch($job); }
                public function opaque(object $thing): void { dispatch($thing); }
                public function named(): void { event('order.placed'); }
            }
            PHP);

        $run = $this->exocomp(['dispatches', 'App\Jobs\ProcessOrder', '--max-tokens', '0']);

        // A typed parameter decides the send; an `object` does not; a string event is no class.
        $this->assertMatchesRegularExpression('/app\/Wiring\/Relay\.php:9\s+dispatch\(\)/', $run->output);
        $this->assertStringContainsString('not decided', $run->output);
        $this->assertMatchesRegularExpression('/app\/Wiring\/Relay\.php:10\s+dispatch\(\) sends something whose type is not known/', $run->output);
        $this->assertStringNotContainsString('Relay.php:11', $run->output);

        // A model is never sent, so the opaque send says nothing about it: a plain miss.
        $this->assertSame(1, $this->exocomp(['dispatches', 'App\Models\Customer'])->exitCode);

        // A job nothing sends by name still handles itself, and the opaque send may be it.
        $this->project->write('app/Jobs/RebuildIndex.php', "<?php\n\nnamespace App\\Jobs;\n\nfinal class RebuildIndex\n{\n    public function handle(): void {}\n}\n");
        $this->assertStringContainsString('not decided', $this->exocomp(['dispatches', 'App\Jobs\RebuildIndex'])->output);

        // So might an event that carries no marker, by where it lives.
        $this->project->write('app/Events/IndexRebuilt.php', "<?php\n\nnamespace App\\Events;\n\nfinal class IndexRebuilt {}\n");
        $this->assertSame(3, $this->exocomp(['dispatches', 'App\Events\IndexRebuilt'])->exitCode);
    }

    public function test_dispatch_shapes_and_listener_registrations(): void
    {
        $this->project->write('app/Wiring/Sends.php', <<<'PHP'
            <?php

            namespace App\Wiring;

            use App\Jobs\ProcessOrder;
            use Illuminate\Support\Facades\Bus;
            use Illuminate\Support\Facades\Queue;

            final class Sends
            {
                public function chain(): void { Bus::chain([new ProcessOrder, new ProcessOrder])->dispatch(); }
                public function batch(): void { Bus::batch([new ProcessOrder])->dispatch(); }
                public function queue(): void { Queue::push(new ProcessOrder); }
                public function variable(): void { $job = new ProcessOrder; dispatch($job); }
            }
            PHP);

        $output = $this->exocomp(['dispatches', 'App\Jobs\ProcessOrder', '--max-tokens', '0'])->output;

        foreach (['Bus::chain()', 'Bus::batch()', 'Queue::push()'] as $sender) {
            $this->assertStringContainsString($sender, $output, $sender);
        }

        $this->assertMatchesRegularExpression('#app/Wiring/Sends\.php:\d+\s+dispatch\(\)#', $output);
    }

    public function test_the_model_lists_local_scopes_and_its_table_attribute(): void
    {
        $this->project->write('app/Wiring/Ledgered.php', <<<'PHP'
            <?php

            namespace App\Wiring;

            use Illuminate\Database\Eloquent\Attributes\Scope;
            use Illuminate\Database\Eloquent\Attributes\Table;
            use Illuminate\Database\Eloquent\Model;

            #[Table('legacy_ledgers')]
            final class Ledgered extends Model
            {
                #[Scope]
                protected function open($query): void {}

                public function scopeClosed($query): void {}
            }
            PHP);

        $output = $this->exocomp(['model', 'App\Wiring\Ledgered'])->output;

        $this->assertMatchesRegularExpression('/table\s+legacy_ledgers\s+#\[Table\]/', $output);
        $this->assertStringContainsString('#[Scope] open()', $output);
        $this->assertStringContainsString('scopeClosed()', $output);
    }

    public function test_a_method_returning_a_collection_is_not_a_relation(): void
    {
        // Eloquent's Collection uses a trait from the relations namespace; that does not make it a relation (#132).
        $this->project->write('vendor/illuminate/src/Database/Eloquent/Relations/Concerns/InteractsWithDictionary.php', "<?php\n\nnamespace Illuminate\\Database\\Eloquent\\Relations\\Concerns;\n\ntrait InteractsWithDictionary {}\n");
        $this->project->write('vendor/illuminate/src/Database/Eloquent/Collection.php', "<?php\n\nnamespace Illuminate\\Database\\Eloquent;\n\nuse Illuminate\\Database\\Eloquent\\Relations\\Concerns\\InteractsWithDictionary;\n\nclass Collection { use InteractsWithDictionary; }\n");
        $this->project->write('app/Wiring/Post.php', <<<'PHP'
            <?php

            namespace App\Wiring;

            use Illuminate\Database\Eloquent\Collection;
            use Illuminate\Database\Eloquent\Model;

            final class Post extends Model
            {
                public function publishedComments(): Collection
                {
                    return new Collection;
                }
            }
            PHP);

        $run = $this->exocomp(['model', 'App\Wiring\Post', '--json']);
        $names = array_column($this->records($run), 'name');

        $this->assertSame(0, $run->exitCode);
        $this->assertContains('table', $names);
        $this->assertNotContains('publishedComments', $names);
    }

    public function test_soft_deletes_adds_a_datetime_cast_unless_the_model_casts_the_column(): void
    {
        // SoftDeletes::initializeSoftDeletes() casts the deleted-at column, named by DELETED_AT if declared (#133).
        $this->project->write('vendor/illuminate/src/Database/Eloquent/SoftDeletes.php', "<?php\n\nnamespace Illuminate\\Database\\Eloquent;\n\ntrait SoftDeletes {}\n");

        foreach (['Invoiced' => '', 'Archived' => "const DELETED_AT = 'archived_at';", 'Overridden' => "protected \$casts = ['deleted_at' => 'immutable_datetime'];"] as $class => $body) {
            $this->project->write("app/Wiring/{$class}.php", "<?php\n\nnamespace App\\Wiring;\n\nuse Illuminate\\Database\\Eloquent\\Model;\nuse Illuminate\\Database\\Eloquent\\SoftDeletes;\n\nfinal class {$class} extends Model\n{\n    use SoftDeletes;\n\n    {$body}\n}\n");
        }

        $casts = fn (string $class): array => array_column(array_filter($this->records($this->exocomp(['model', 'App\\Wiring\\'.$class, '--only', 'casts', '--json'])), static fn (array $record): bool => isset($record['name'])), 'value', 'name');

        $this->assertSame(['deleted_at' => 'datetime'], $casts('Invoiced'));
        $this->assertSame(['archived_at' => 'datetime'], $casts('Archived'));
        $this->assertSame(['deleted_at' => 'immutable_datetime'], $casts('Overridden'));
    }

    public function test_a_pivot_model_derives_a_singular_table_name(): void
    {
        // AsPivot::getTable() uses the singular snake name, not the plural a model gets (#173).
        $this->project->write('vendor/illuminate/src/Database/Eloquent/Relations/Pivot.php', "<?php\n\nnamespace Illuminate\\Database\\Eloquent\\Relations;\n\nuse Illuminate\\Database\\Eloquent\\Model;\n\nclass Pivot extends Model {}\n");
        $this->project->write('app/Wiring/TeamMember.php', "<?php\n\nnamespace App\\Wiring;\n\nuse Illuminate\\Database\\Eloquent\\Relations\\Pivot;\n\nfinal class TeamMember extends Pivot {}\n");
        $this->project->write('database/migrations/2025_01_01_000000_create_team_member.php', <<<'PHP'
            <?php

            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Database\Schema\Blueprint;
            use Illuminate\Support\Facades\Schema;

            return new class extends Migration
            {
                public function up(): void
                {
                    Schema::create('team_member', function (Blueprint $table) {
                        $table->unsignedInteger('team_id');
                    });
                }
            };
            PHP);

        $table = array_values(array_filter($this->records($this->exocomp(['model', 'App\Wiring\TeamMember', '--only', 'attribute', '--json'])), static fn (array $record): bool => ($record['name'] ?? null) === 'table'));

        $this->assertCount(1, $table);
        $this->assertSame('team_member', $table[0]['value']);
        $this->assertSame('inferred', $table[0]['confidence']);
        $this->assertSame('derived from the class name (a pivot, so singular), and the migrations do create this table', $table[0]['note']);
    }

    public function test_a_static_dispatch_sends_its_receiver_and_never_its_arguments(): void
    {
        // `X::dispatch($args)` sends an X; its arguments are X's constructor's (#131, #139).
        $this->project->write('app/Jobs/CheckServer.php', "<?php\n\nnamespace App\\Jobs;\n\nuse App\\Models\\Customer;\n\nfinal class CheckServer\n{\n    public function __construct(public Customer \$customer) {}\n\n    public function handle(): void {}\n}\n");
        $this->project->write('app/Events/ServerChecked.php', "<?php\n\nnamespace App\\Events;\n\nfinal class ServerChecked\n{\n    public function __construct(public int \$id) {}\n}\n");
        $this->project->write('app/Events/ServerLost.php', "<?php\n\nnamespace App\\Events;\n\nfinal class ServerLost {}\n");
        $this->project->write('app/Actions/RestartProxy.php', <<<'PHP'
            <?php

            namespace App\Actions;

            use App\Events\ServerChecked;
            use App\Jobs\CheckServer;
            use App\Models\Customer;

            final class RestartProxy
            {
                public function handle(Customer $customer, int $id): void
                {
                    CheckServer::dispatch($customer);
                    ServerChecked::dispatch($id);
                }
            }
            PHP);

        $job = $this->exocomp(['dispatches', 'App\Jobs\CheckServer', '--json']);
        $sent = array_values(array_filter($this->records($job), static fn (array $record): bool => ($record['kind'] ?? null) === 'sent'));

        $this->assertSame(0, $job->exitCode);
        $this->assertSame([['app/Actions/RestartProxy.php', 13, 'resolved']], array_map(static fn (array $record): array => [$record['file'], $record['line'], $record['confidence']], $sent));
        $this->assertSame([], array_filter($this->records($job), static fn (array $record): bool => ($record['kind'] ?? null) === 'undecided'));

        // A model passed to a job is not dispatched, and a class taking it in `handle()` outside a listener directory is no listener.
        $this->assertSame(1, $this->exocomp(['dispatches', 'App\Models\Customer'])->exitCode);

        // An event nothing sends is a plain miss: `ServerChecked::dispatch($id)` can only send a ServerChecked.
        $this->assertSame(1, $this->exocomp(['dispatches', 'App\Events\ServerLost'])->exitCode);
    }

    public function test_a_listener_registered_by_a_quoted_class_name_is_read(): void
    {
        // Laravel 5's stub wrote `$listen` with quoted names; they are literals like `::class` (#166).
        $this->project->write('app/Events/UserReplied.php', "<?php\n\nnamespace App\\Events;\n\nfinal class UserReplied {}\n");
        $this->project->write('app/Providers/QuotedEventProvider.php', <<<'PHP'
            <?php

            namespace App\Providers;

            use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

            final class QuotedEventProvider extends ServiceProvider
            {
                protected $listen = [
                    'App\Events\UserReplied' => [
                        'App\Listeners\NotifyCustomer',
                    ],
                ];
            }
            PHP);

        $run = $this->exocomp(['dispatches', 'App\Events\UserReplied', '--json']);
        $listeners = array_values(array_filter($this->records($run), static fn (array $record): bool => ($record['kind'] ?? null) === 'listener'));

        $this->assertSame(0, $run->exitCode);
        $this->assertSame([['app/Providers/QuotedEventProvider.php', 10, 'App\Listeners\NotifyCustomer', 'resolved']], array_map(static fn (array $record): array => [$record['file'], $record['line'], $record['counterpart'], $record['confidence']], $listeners));
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function records(Run $run): array
    {
        return array_values(array_filter(array_map(static fn (string $line): mixed => json_decode($line, true), $run->lines()), is_array(...)));
    }

    /**
     * @param  list<string>  $arguments
     */
    private function exocomp(array $arguments): Run
    {
        return Cli::run([...$arguments, '--project', $this->project->root]);
    }
}
