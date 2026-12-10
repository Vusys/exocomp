<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Index;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * #171: one huge file killed `index --vendor` at PHP's memory limit, kept nothing it had
 * indexed, and killed every later run the same way.
 */
final class OversizedFileTest extends TestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::withFiles([
            'composer.json' => '{"name":"acme/big","autoload":{"psr-4":{"App\\\\":"app/","Big\\\\":"big/"}}}',
            'app/Thing.php' => "<?php\n\nnamespace App;\n\nclass Thing\n{\n}\n",
        ]);
    }

    protected function tearDown(): void
    {
        $this->project->destroy();
    }

    public function test_a_file_over_the_size_limit_is_recorded_rather_than_parsed(): void
    {
        // Padding a comment makes the file big without making it expensive to build, and the
        // limit is on bytes, so the parser never sees it.
        $this->project->write('big/Map.php', "<?php\n\nnamespace Big;\n\nclass Map\n{\n}\n/*".str_repeat('x', 4_200_000)."*/\n");

        $warm = Cli::inProject($this->project, ['index', '--warm']);

        $this->assertSame(0, $warm->exitCode, $warm->errors);
        $this->assertSame(['big/Map.php'], array_column($this->failures(), 'file'));
        $this->assertSame(0, Cli::inProject($this->project, ['locate', 'Thing'])->exitCode);
    }

    public function test_outline_of_an_oversized_file_is_an_error_that_names_it(): void
    {
        $this->project->write('big/Map.php', "<?php\n\nnamespace Big;\n\nclass Map\n{\n}\n/*".str_repeat('x', 4_200_000)."*/\n");

        $run = Cli::inProject($this->project, ['outline', 'big/Map.php']);

        $this->assertSame(2, $run->exitCode);
        $this->assertStringContainsString('big/Map.php', $run->errors);
    }

    public function test_a_run_that_dies_part_way_keeps_its_work_and_the_next_run_skips_the_file(): void
    {
        // Under the size limit, but dense enough to need far more memory than the process is
        // given: the shape of a font table or a generated map.
        $this->project->write('big/Table.php', "<?php\n\nnamespace Big;\n\nclass Table\n{\n    public const array CODES = [".implode(',', range(1, 220_000))."];\n}\n");

        $first = $this->outOfProcess();

        $this->assertNotSame(0, $first['exit'], $first['output']);
        $this->assertSame(1, $this->statistic('files'));

        $second = $this->outOfProcess();

        $this->assertSame(0, $second['exit'], $second['output']);
        $this->assertSame(['big/Table.php'], array_column($this->failures(), 'file'));
    }

    /**
     * @return array{exit: int, output: string}
     */
    private function outOfProcess(): array
    {
        $command = array_map(escapeshellarg(...), [PHP_BINARY, '-d', 'memory_limit=48M', dirname(__DIR__, 3).'/bin/exocomp', 'index', '--warm', '--project', $this->project->root]);
        exec(implode(' ', $command).' 2>&1', $lines, $exit);

        return ['exit' => $exit, 'output' => implode("\n", $lines)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function failures(): array
    {
        return array_values(array_filter(
            $this->records(Cli::inProject($this->project, ['index', '--status', '--json'])),
            static fn (array $record): bool => ($record['kind'] ?? null) === 'unparsed',
        ));
    }

    private function statistic(string $label): int
    {
        foreach ($this->records(Cli::inProject($this->project, ['index', '--status', '--json'])) as $record) {
            if (isset($record[$label]) && is_numeric($record[$label])) {
                return (int) $record[$label];
            }
        }

        $this->fail("index --status gave no {$label}");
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
}
