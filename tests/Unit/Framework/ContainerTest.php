<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Framework;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * Tier E — the container: bindings, facades and the morph map.
 *
 * These are the edges a language-only call graph is missing. Every one of them is decided in a
 * file the call site never mentions, which is exactly why following them by hand was worth 700
 * measured searches — and why guessing at them would be worse than declining.
 */
final class ContainerTest extends TestCase
{
    public function test_an_interface_binding_names_its_concrete_class(): void
    {
        $run = Cli::inLaravel(['bindings']);

        $this->assertSame(0, $run->exitCode);
        $this->assertStringContainsString('App\Contracts\ReportWriter  →  App\Services\CsvReportWriter', $run->output);
    }

    public function test_a_closure_returning_one_new_is_followed_exactly_one_step(): void
    {
        $this->assertStringContainsString(
            'reporting  →  App\Services\ReportBuilder',
            Cli::inLaravel(['bindings'])->output,
        );
    }

    public function test_a_factory_that_builds_more_than_one_class_is_declined(): void
    {
        $output = Cli::inLaravel(['bindings'])->output;

        $this->assertStringContainsString('report.writer.chosen', $output);
        $this->assertStringContainsString('more than construct one class', $output);
    }

    public function test_a_contextual_binding_says_who_it_applies_to(): void
    {
        $this->assertStringContainsString(
            'when resolved for App\Http\Controllers\OrderController',
            Cli::inLaravel(['bindings'])->output,
        );
    }

    public function test_bindings_can_be_filtered(): void
    {
        $output = Cli::inLaravel(['bindings', 'ReportWriter'])->output;

        $this->assertStringContainsString('ReportWriter', $output);
        $this->assertStringNotContainsString('report.builder', $output);
    }

    public function test_a_facade_resolves_through_the_container_to_a_class(): void
    {
        $run = Cli::inLaravel(['facade', 'Reporting']);

        $this->assertSame(0, $run->exitCode);
        $this->assertStringContainsString('App\Services\ReportBuilder', $run->output);
        $this->assertStringContainsString('bound to "reporting"', $run->output);
    }

    public function test_a_facade_that_names_its_class_is_resolved_rather_than_inferred(): void
    {
        $run = Cli::inLaravel(['facade', 'Direct', '--json']);
        $first = json_decode((string) strtok($run->output, "\n"), true);

        $this->assertIsArray($first);
        $this->assertSame('resolved', $first['confidence']);
    }

    public function test_a_facade_reached_through_the_container_is_inferred(): void
    {
        $run = Cli::inLaravel(['facade', 'Reporting', '--json']);
        $first = json_decode((string) strtok($run->output, "\n"), true);

        $this->assertIsArray($first);
        $this->assertSame('inferred', $first['confidence'], 'a container hop is not a declaration');
    }

    public function test_a_facade_method_is_placed_on_the_concrete_class(): void
    {
        $output = Cli::inLaravel(['facade', 'Direct::build'])->output;

        $this->assertStringContainsString('app/Services/ReportBuilder.php', $output);
        $this->assertStringContainsString('ReportBuilder::build()', $output);
    }

    public function test_a_method_the_concrete_class_does_not_declare_is_reported_as_such(): void
    {
        $output = Cli::inLaravel(['facade', 'Direct::nowhere'])->output;

        $this->assertStringContainsString('not resolved', $output);
        $this->assertStringContainsString('forwarded, macroed, or handled by __call', $output);
    }

    public function test_a_method_that_is_not_placed_is_an_incomplete_answer_at_the_concrete_class(): void
    {
        // #137: the method was not found, so the answer is not a found one. #144: the record's
        // `file` is the concrete class's file, not its name.
        $run = Cli::inLaravel(['facade', 'Direct::nowhere', '--json']);
        $records = array_map(static fn (string $line): mixed => json_decode($line, true), explode("\n", trim($run->output)));
        $method = array_values(array_filter($records, static fn (mixed $record): bool => is_array($record) && ($record['unresolved'] ?? false) === true));

        $this->assertSame(3, $run->exitCode);
        $this->assertIsArray($records[0]);
        $this->assertFalse($records[0]['found']);
        $this->assertFalse($records[0]['complete']);
        $this->assertCount(1, $method);
        $this->assertSame('app/Services/ReportBuilder.php', $method[0]['file']);
        $this->assertSame('App\Services\ReportBuilder', $method[0]['fqn']);
        $this->assertSame('App\Services\ReportBuilder::nowhere', $method[0]['text']);
    }

    public function test_a_facade_whose_concrete_class_is_unknown_is_an_incomplete_answer(): void
    {
        $project = TemporaryProject::copyOfLaravel();

        try {
            $project->write('app/Facades/Panel.php', <<<'PHP'
                <?php
                namespace App\Facades;
                use Illuminate\Support\Facades\Facade;
                class Panel extends Facade
                {
                    protected static function getFacadeAccessor(): string { return 'panel'; }
                }
                PHP);

            $method = Cli::inProject($project, ['facade', 'App\Facades\Panel::current']);
            $this->assertSame(3, $method->exitCode, $method->errors);
            $this->assertStringContainsString('current   the concrete class is unknown, so the method cannot be placed', $method->output);

            $this->assertSame(3, Cli::inProject($project, ['facade', 'App\Facades\Panel'])->exitCode);
        } finally {
            $project->destroy();
        }
    }

    public function test_a_method_the_facade_itself_declares_is_found_on_the_facade(): void
    {
        $output = Cli::inLaravel(['facade', 'Direct::fake'])->output;

        $this->assertStringContainsString('app/Facades/Direct.php', $output);
        $this->assertStringNotContainsString('forwarded, macroed', $output);
    }

    public function test_something_that_is_not_a_facade_is_refused(): void
    {
        $run = Cli::inLaravel(['facade', 'Order']);

        $this->assertSame(1, $run->exitCode);
        $this->assertStringContainsString('is not a facade', $run->errors);
    }

    public function test_a_facade_sharing_its_short_name_with_its_class_is_found_whichever_sorts_first(): void
    {
        // `app/Basket/Basket.php` sorts before `app/Facades/Basket.php`, and only the first was
        // tried, so the facade was "not a facade" (#157).
        $project = TemporaryProject::copyOfLaravel();

        try {
            $project->write('app/Basket/Basket.php', "<?php\nnamespace App\\Basket;\nclass Basket\n{\n    public function recalculate(): self { return \$this; }\n}\n");
            $project->write('app/Facades/Basket.php', "<?php\nnamespace App\\Facades;\nuse Illuminate\\Support\\Facades\\Facade;\nuse App\\Basket\\Basket as BaseBasket;\nclass Basket extends Facade\n{\n    protected static function getFacadeAccessor() { return BaseBasket::class; }\n}\n");

            $run = Cli::inProject($project, ['facade', 'Basket::recalculate']);

            $this->assertSame(0, $run->exitCode);
            $this->assertSame('App\Facades\Basket names its class directly', $run->lines()[0]);
            $this->assertStringContainsString('app/Facades/Basket.php:5  App\Facades\Basket  →  App\Basket\Basket', $run->output);
            $this->assertStringContainsString('App\Basket\Basket::recalculate()', $run->output);
        } finally {
            $project->destroy();
        }
    }

    public function test_a_package_facade_is_found_by_the_short_name_the_project_imports(): void
    {
        // The facade is in `vendor/`, which is not indexed; the project's `use` of it is how a
        // short name reaches it (#136).
        $project = TemporaryProject::copyOfLaravel();

        try {
            $project->write('vendor/composer/autoload_psr4.php', "<?php\nreturn [\n    'Illuminate\\\\' => [__DIR__.'/../illuminate/src'],\n    'Acme\\\\Panel\\\\' => [__DIR__.'/../acme/panel/src'],\n];\n");
            $project->write('vendor/acme/panel/src/Facades/Panel.php', "<?php\nnamespace Acme\\Panel\\Facades;\nuse Illuminate\\Support\\Facades\\Facade;\nclass Panel extends Facade\n{\n    protected static function getFacadeAccessor(): string { return 'panel'; }\n}\n");
            $project->write('app/Http/Home.php', "<?php\nnamespace App\\Http;\nuse Acme\\Panel\\Facades\\Panel;\nclass Home { public function show() { return Panel::current(); } }\n");

            $run = Cli::inProject($project, ['facade', 'Panel']);

            // Found, but the key "panel" is bound by nothing exocomp reads, so what runs is not known (#137).
            $this->assertSame(3, $run->exitCode);
            $this->assertSame('Acme\Panel\Facades\Panel resolves through the container key "panel"', $run->lines()[0]);
        } finally {
            $project->destroy();
        }
    }

    public function test_the_morph_map_is_followed_into_the_config_file_it_lives_in(): void
    {
        // `Relation::morphMap(config('morph-map'))`. Declining this would leave the map empty on
        // exactly the applications with enough polymorphic relations to need one.
        $run = Cli::inLaravel(['morph-map']);

        $this->assertSame(0, $run->exitCode);
        $this->assertStringContainsString('order', $run->output);
        $this->assertStringContainsString('App\Models\Order', $run->output);
        $this->assertStringContainsString('config/morph-map.php', $run->output);
    }

    public function test_the_morph_map_says_that_its_keys_are_in_the_database(): void
    {
        $this->assertStringContainsString(
            'stored in the database',
            Cli::inLaravel(['morph-map'])->output,
        );
    }

    public function test_the_morph_map_can_be_looked_up_by_class(): void
    {
        $output = Cli::inLaravel(['morph-map', 'App\Models\Comment'])->output;

        $this->assertStringContainsString('comment', $output);
        $this->assertStringNotContainsString('App\Models\Order', $output);
    }
}
