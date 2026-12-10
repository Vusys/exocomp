<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * Answers that looked complete and were not: a negative for a class that does not exist,
 * closures collapsed into one caller, a vendor index thrown away by the next query, a symlinked
 * package treated as missing, and lookups that ignored what the index already knew.
 */
final class TrustworthyAnswersTest extends TestCase
{
    /** @var list<TemporaryProject> */
    private array $projects = [];

    protected function tearDown(): void
    {
        foreach ($this->projects as $project) {
            $project->destroy();
        }
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function unknownAddresses(): iterable
    {
        yield 'callers-of' => [['callers-of', 'App\Nowhere\Missing::refund']];
        yield 'references-to' => [['references-to', 'App\Nowhere\Missing']];
        yield 'reaches from' => [['reaches', 'App\Nowhere\Missing::a', 'App\Inference\Gateway::refund']];
        yield 'reaches to' => [['reaches', 'App\Inference\LegacyService::refund', 'App\Nowhere\Missing::refund']];
    }

    /**
     * @param  list<string>  $arguments
     */
    #[DataProvider('unknownAddresses')]
    public function test_an_unknown_class_is_an_error_not_an_empty_answer(array $arguments): void
    {
        $run = Cli::inLaravel($arguments);

        $this->assertSame(1, $run->exitCode);
        $this->assertStringContainsString('nothing is declared as "App\Nowhere\Missing"', $run->errors);
        $this->assertStringNotContainsString('no path', $run->output);
    }

    public function test_reaches_from_a_member_the_class_does_not_declare_is_an_error(): void
    {
        $run = Cli::inLaravel(['reaches', 'App\Inference\LegacyService::nope', 'App\Inference\Gateway']);

        $this->assertSame(1, $run->exitCode);
        $this->assertStringContainsString('declares no member "nope"', $run->errors);
    }

    public function test_a_guessed_namespace_is_corrected_and_said_so(): void
    {
        $run = Cli::inLaravel(['callers-of', 'App\Wrong\Holder::make']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertStringContainsString('callers of App\Inference\Holder::make', $run->output);
        $this->assertStringContainsString('answered App\Inference\Holder instead', $run->output);
    }

    public function test_implementors_of_a_class_says_what_kind_it_is(): void
    {
        $run = Cli::inLaravel(['implementors', 'App\Inference\Gateway']);

        $this->assertSame(1, $run->exitCode);
        $this->assertStringContainsString('is a class, not an interface', $run->errors);
        $this->assertStringContainsString('exocomp subclasses', $run->errors);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function shortNameOfTheWrongKind(): iterable
    {
        yield 'implementors' => ['implementors', 'exocomp implementors: App\Inference\Gateway is a class, not an interface — for the classes that extend it: exocomp subclasses \'App\Inference\Gateway\''];
        yield 'traits-users' => ['traits-users', 'exocomp traits-users: App\Inference\Gateway is a class, not a trait — for the classes that extend it: exocomp subclasses \'App\Inference\Gateway\'; for an interface: exocomp implementors \'App\Inference\Gateway\''];
    }

    #[DataProvider('shortNameOfTheWrongKind')]
    public function test_a_short_name_is_held_to_the_same_kind_check(string $command, string $error): void
    {
        // The short name is corrected to the indexed class, and then answered exactly as the
        // full name is: not as "1 implementor" or "0 users" of something that is neither (#156).
        $run = Cli::inLaravel([$command, 'Gateway']);

        $this->assertSame(1, $run->exitCode);
        $this->assertSame($error, explode("\n", $run->errors)[0]);
        $this->assertStringNotContainsString('outside the indexed source roots', $run->errors);
    }

    public function test_a_corrected_short_name_is_not_said_to_be_outside_the_index(): void
    {
        // `src/` is an indexed root: the class was found there, not through Composer (#156).
        $run = Cli::inCorpus(['subclasses', 'AbstractBase']);

        $this->assertSame(0, $run->exitCode);
        $this->assertSame([
            '2 subclasses of Fixtures\TierA\AbstractBase',
            'note: nothing is declared as "AbstractBase" — answered Fixtures\TierA\AbstractBase instead',
        ], array_slice($run->lines(), 0, 2));
        $this->assertStringNotContainsString('outside the indexed source roots', $run->output);
    }

    public function test_every_closure_is_its_own_caller(): void
    {
        $output = Cli::inLaravel(['callers-of', 'App\Inference\Gateway::refund', '--max-tokens', '0'])->output;

        $this->assertStringContainsString('App\Inference\ClosureCallers::{closure:first():14}', $output);
        $this->assertStringContainsString('App\Inference\ClosureCallers::{closure:second():19}', $output);
        $this->assertStringContainsString('{closure:app/Inference/helpers.php:8}', $output);
        $this->assertStringContainsString('{closure:app/Inference/helpers.php:9}', $output);
    }

    public function test_members_after_a_namespace_correction_lists_inherited_members(): void
    {
        $right = Cli::inLaravel(['members', 'App\Inference\GatewayFailed'])->output;
        $guessed = Cli::inLaravel(['members', 'App\Wrong\GatewayFailed'])->output;

        $this->assertStringContainsString('answered App\Inference\GatewayFailed instead', $guessed);
        $this->assertStringNotContainsString('--own', $guessed);
        $this->assertSame(strtok($right, "\n"), strtok($guessed, "\n"));
    }

    public function test_locate_places_a_vendor_class_by_its_full_name(): void
    {
        $run = Cli::inLaravel(['locate', 'Illuminate\Database\Eloquent\Model']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertStringContainsString('vendor/illuminate/', $run->output);
        $this->assertStringContainsString("placed through Composer's autoload map", $run->output);
    }

    public function test_a_vendor_index_survives_a_query_without_vendor(): void
    {
        $project = $this->project();
        $project->write('vendor/acme/lib/src/Thing.php', "<?php\nnamespace Acme;\nclass Thing { public function go(): void {} }\n");

        Cli::run(['index', '--warm', '--vendor', '--project', $project->root]);
        $this->assertNotSame(2, Cli::run(['callers-of', 'Fixtures\TierA\AbstractBase::describe', '--project', $project->root])->exitCode);

        $this->assertStringContainsString('Acme\Thing', Cli::run(['locate', 'Thing', '--no-sync', '--project', $project->root])->output);

        Cli::run(['index', '--no-vendor', '--project', $project->root]);

        $this->assertSame(1, Cli::run(['locate', 'Thing', '--no-sync', '--project', $project->root])->exitCode);
    }

    public function test_a_symlinked_vendor_package_is_indexed_under_its_vendor_path(): void
    {
        $project = $this->project();
        $outside = $this->project();
        $outside->write('src/Linked.php', "<?php\nnamespace Acme;\nclass Linked { public function go(): void {} }\n");
        mkdir($project->path('vendor/acme'), 0o777, true);
        symlink($outside->path('src'), $project->path('vendor/acme/linked'));

        Cli::run(['index', '--warm', '--vendor', '--project', $project->root]);

        $this->assertStringContainsString('vendor/acme/linked/Linked.php', Cli::run(['locate', 'Linked', '--no-sync', '--project', $project->root])->output);
    }

    public function test_calls_from_a_class_written_since_the_last_index(): void
    {
        $project = $this->project();
        Cli::run(['index', '--warm', '--project', $project->root]);
        $project->write('src/Fresh/Runner.php', "<?php\nnamespace Fixtures\\Fresh;\nclass Gateway { public function refund(): void {} }\nclass Runner { public function __construct(private Gateway \$g) {} public function a(): void { \$this->g->refund(); } }\n");

        $output = Cli::run(['calls-from', 'Fixtures\Fresh\Runner::a', '--project', $project->root])->output;

        $this->assertStringContainsString('Fixtures\Fresh\Gateway::refund', $output);
    }

    public function test_show_finds_a_class_that_shares_a_file_through_the_index(): void
    {
        $project = $this->project();
        $project->write('src/Shared/First.php', "<?php\nnamespace Fixtures\\Shared;\nclass First {}\nclass Second { public function go(): void {} }\n");
        Cli::run(['index', '--warm', '--project', $project->root]);

        $run = Cli::run(['show', 'Fixtures\Shared\Second::go', '--project', $project->root]);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertStringContainsString('src/Shared/First.php', $run->output);
    }

    public function test_strings_are_only_string_literals_and_show_the_literal(): void
    {
        // `function resync()` is a declaration and `'unresync'` another word; only the two
        // literals naming it are hits, each shown as written at its own position (#161).
        $project = $this->project();
        $project->write('src/Strings/Product.php', "<?php\nnamespace Fixtures\\Strings;\nclass Product\n{\n    public function resync(): string { return 'unresync'; }\n}\n");
        $project->write('src/Strings/Routes.php', "<?php\nnamespace Fixtures\\Strings;\n// resync, in a comment\nfunction routes(): array\n{\n    return ['/resync' => [Product::class, 'resync']];\n}\n");

        $run = Cli::run(['references-to', 'Fixtures\Strings\Product::resync', '--strings', '--json', '--project', $project->root]);
        $strings = array_values(array_filter(
            array_map(static fn (string $line): mixed => json_decode($line, true), $run->lines()),
            static fn (mixed $record): bool => is_array($record) && ($record['kind'] ?? null) === 'string',
        ));

        $this->assertSame(0, $run->exitCode);
        $this->assertSame([
            "src/Strings/Routes.php:6:15  '/resync'",
            "src/Strings/Routes.php:6:44  'resync'",
        ], array_map(static fn (array $record): mixed => $record['text'] ?? null, $strings));
    }

    private function project(): TemporaryProject
    {
        return $this->projects[] = TemporaryProject::copyOfCorpus();
    }
}
