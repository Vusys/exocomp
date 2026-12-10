<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Console;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * #172: an anonymous class is named by its file and line, so two of them are never one caller,
 * and the inheritance queries list them.
 */
final class AnonymousClassesTest extends TestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::copyOfLaravel();
        $this->project->write('app/Anonymous/Env.php', <<<'PHP'
            <?php

            namespace App\Anonymous;

            class Env
            {
                public static function isHosted(): bool
                {
                    return false;
                }
            }
            PHP);
        $this->project->write('app/Anonymous/Step.php', <<<'PHP'
            <?php

            namespace App\Anonymous;

            abstract class Step {}
            PHP);
        $this->project->write('app/Anonymous/Counts.php', <<<'PHP'
            <?php

            namespace App\Anonymous;

            trait Counts {}
            PHP);
        $this->project->write('database/migrations/2025_01_01_000000_add_widgets.php', <<<'PHP'
            <?php

            use App\Anonymous\Env;
            use App\Anonymous\Step;

            return new class extends Step
            {
                public function up(): void
                {
                    if (Env::isHosted()) {
                        echo 'widgets';
                    }
                }
            };
            PHP);
        $this->project->write('database/migrations/2025_02_01_000000_add_gadgets.php', <<<'PHP'
            <?php

            use App\Anonymous\Counts;
            use App\Anonymous\Env;
            use App\Anonymous\Step;

            return new class extends Step
            {
                use Counts;

                public function up(): void
                {
                    $hosted = Env::isHosted();
                }
            };
            PHP);
        $this->project->write('database/migrations/2025_03_01_000000_add_gizmos.php', <<<'PHP'
            <?php

            use App\Anonymous\Env;

            return new class
            {
                public function down(): void
                {
                    if (! Env::isHosted()) {
                        echo 'gizmos';
                    }
                }
            };
            PHP);
    }

    protected function tearDown(): void
    {
        $this->project->destroy();
    }

    public function test_callers_in_anonymous_classes_are_each_named_by_file_and_line(): void
    {
        $run = $this->exocomp(['callers-of', 'App\Anonymous\Env::isHosted', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([
            'class@anonymous:database/migrations/2025_01_01_000000_add_widgets.php:6::up',
            'class@anonymous:database/migrations/2025_02_01_000000_add_gadgets.php:7::up',
            'class@anonymous:database/migrations/2025_03_01_000000_add_gizmos.php:5::down',
        ], $this->fqns($run));
    }

    public function test_the_name_is_an_address_show_accepts(): void
    {
        $run = $this->exocomp(['show', 'class@anonymous:database/migrations/2025_02_01_000000_add_gadgets.php:7::up']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertStringContainsString('$hosted = Env::isHosted();', $run->output);
    }

    public function test_subclasses_lists_anonymous_subclasses(): void
    {
        $run = $this->exocomp(['subclasses', 'App\Anonymous\Step', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([
            'class@anonymous:database/migrations/2025_01_01_000000_add_widgets.php:6',
            'class@anonymous:database/migrations/2025_02_01_000000_add_gadgets.php:7',
        ], $this->fqns($run));
    }

    public function test_traits_users_lists_anonymous_users(): void
    {
        $run = $this->exocomp(['traits-users', 'App\Anonymous\Counts', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame(['class@anonymous:database/migrations/2025_02_01_000000_add_gadgets.php:7'], $this->fqns($run));
    }

    /**
     * @return list<mixed>
     */
    private function fqns(Run $run): array
    {
        $records = array_filter(array_map(static fn (string $line): mixed => json_decode($line, true), $run->lines()), static fn (mixed $record): bool => is_array($record) && isset($record['fqn']));
        $fqns = array_values(array_map(static fn (array $record): mixed => $record['fqn'], $records));
        sort($fqns);

        return $fqns;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function exocomp(array $arguments): Run
    {
        return Cli::inProject($this->project, $arguments);
    }
}
