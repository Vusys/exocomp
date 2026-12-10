<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Console;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * #138, #164: the project's own `autoload.files`, `autoload.psr-0` and `autoload.classmap`
 * entries are source roots, like its PSR-4 directories, and so are the files an autoloaded
 * file requires.
 */
final class AutoloadSectionsTest extends TestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->destroy();
    }

    public function test_a_function_in_a_file_listed_in_autoload_files_is_located(): void
    {
        $this->helpers();

        $run = $this->exocomp(['locate', 'direct_helper', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([['bootstrap/direct.php', 2]], $this->places($run));
    }

    public function test_a_function_in_a_file_required_through_a_glob_is_located(): void
    {
        $this->helpers();

        $run = $this->exocomp(['locate', 'run_remote', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([['bootstrap/helpers/remote.php', 4]], $this->places($run));
    }

    public function test_a_glob_written_in_the_loop_is_followed(): void
    {
        $this->helpers();

        $run = $this->exocomp(['locate', 'globbed_helper', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([['bootstrap/globbed/listed.php', 2]], $this->places($run));
    }

    public function test_a_literal_require_is_followed(): void
    {
        $this->helpers();

        $run = $this->exocomp(['locate', 'required_helper', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([['bootstrap/more/required.php', 2]], $this->places($run));
    }

    public function test_a_call_from_a_helper_is_a_caller(): void
    {
        $this->helpers();

        $run = $this->exocomp(['callers-of', 'App\Shell::exec', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([['bootstrap/helpers/remote.php', 6]], $this->places($run));
    }

    public function test_a_loader_it_cannot_follow_is_reported(): void
    {
        $this->helpers();
        $this->project->write('bootstrap/direct.php', "<?php\nfunction direct_helper(): int\n{\n    return 1;\n}\nrequire base_path('bootstrap/elsewhere.php');\n");

        $status = $this->records($this->exocomp(['index', '--status', '--json']));

        $this->assertContains(['file' => 'bootstrap/direct.php', 'line' => 6], array_map(
            static fn (array $record): array => ['file' => $record['file'] ?? null, 'line' => $record['line'] ?? null],
            array_values(array_filter($status, static fn (array $record): bool => ($record['kind'] ?? null) === 'unfollowed')),
        ));
    }

    public function test_a_class_under_a_psr0_directory_is_located(): void
    {
        $this->psr0();

        $run = $this->exocomp(['locate', 'Legacy_Transport_Smtp', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([['lib/Legacy/Transport/Smtp.php', 2]], $this->places($run));
    }

    public function test_subclasses_under_a_psr0_directory_are_listed(): void
    {
        $this->psr0();

        $run = $this->exocomp(['subclasses', 'Legacy_Transport', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([['lib/Legacy/Transport/Smtp.php', 2]], $this->places($run));
    }

    public function test_a_class_in_a_file_listed_in_autoload_classmap_is_located(): void
    {
        $this->project = TemporaryProject::withFiles([
            'composer.json' => '{"name":"x/rpc","autoload":{"psr-4":{"App\\\\":"app/"},"classmap":["legacy/Gateway.php"]}}',
            'app/Thing.php' => "<?php\nnamespace App;\nclass Thing {}\n",
            'legacy/Gateway.php' => "<?php\nclass LegacyGateway {}\n",
        ]);

        $run = $this->exocomp(['locate', 'LegacyGateway', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([['legacy/Gateway.php', 2]], $this->places($run));
    }

    private function helpers(): void
    {
        $this->project = TemporaryProject::withFiles([
            'composer.json' => '{"name":"x/rpf","autoload":{"psr-4":{"App\\\\":"app/"},"files":["bootstrap/includeHelpers.php","bootstrap/direct.php"]}}',
            'bootstrap/includeHelpers.php' => "<?php\n\$files = glob(__DIR__.'/helpers/*.php');\nforeach (\$files as \$file) {\n    require \$file;\n}\nforeach (glob(__DIR__.'/globbed/*.php') as \$file) {\n    require \$file;\n}\nrequire_once __DIR__.'/more/required.php';\n",
            'bootstrap/globbed/listed.php' => "<?php\nfunction globbed_helper(): int\n{\n    return 3;\n}\n",
            'bootstrap/direct.php' => "<?php\nfunction direct_helper(): int\n{\n    return 1;\n}\n",
            'bootstrap/more/required.php' => "<?php\nfunction required_helper(): int\n{\n    return 2;\n}\n",
            'bootstrap/helpers/remote.php' => "<?php\nuse App\\Shell;\n\nfunction run_remote(string \$command): string\n{\n    return Shell::exec(\$command);\n}\n",
            'app/Shell.php' => "<?php\nnamespace App;\nclass Shell\n{\n    public static function exec(string \$command): string\n    {\n        return \$command;\n    }\n}\n",
            'app/Deployer.php' => "<?php\nnamespace App;\nclass Deployer\n{\n    public function deploy(): string\n    {\n        direct_helper();\n        return run_remote('ls');\n    }\n}\n",
        ]);
    }

    private function psr0(): void
    {
        $this->project = TemporaryProject::withFiles([
            'composer.json' => '{"name":"x/rp0","autoload":{"psr-0":{"Legacy_":"lib/"},"psr-4":{"App\\\\":"app/"}}}',
            'lib/Legacy/Transport.php' => "<?php\nclass Legacy_Transport\n{\n    public function send(\$message) { return true; }\n}\n",
            'lib/Legacy/Transport/Smtp.php' => "<?php\nclass Legacy_Transport_Smtp extends Legacy_Transport\n{\n}\n",
            'app/Mailer.php' => "<?php\nnamespace App;\nclass Mailer\n{\n    public function deliver(\\Legacy_Transport \$transport): bool\n    {\n        return \$transport->send('hello');\n    }\n}\n",
        ]);
    }

    /**
     * @return list<array{mixed, mixed}>
     */
    private function places(Run $run): array
    {
        return array_values(array_map(
            static fn (array $record): array => [$record['file'], $record['line'] ?? null],
            array_filter($this->records($run), static fn (array $record): bool => isset($record['fqn'], $record['file']) && $record['file'] !== ''),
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
