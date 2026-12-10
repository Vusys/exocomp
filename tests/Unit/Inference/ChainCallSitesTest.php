<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Inference;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * #130: each call in a multi-line chain is located at its own method name, not at the start of
 * the whole expression, in every command that reports a call site.
 */
final class ChainCallSitesTest extends TestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::copyOfCorpus();
        $this->project->write('src/Chain/Notice.php', <<<'PHP'
            <?php
            namespace Fixtures\Chain;
            class Notice
            {
                public static function make(): static { return new static(); }
                public function title(string $t): static { return $this; }
                public function announce(): void {}
            }
            PHP);
        $this->project->write('src/Chain/Shop.php', <<<'PHP'
            <?php
            namespace Fixtures\Chain;
            class Shop
            {
                public function checkout(): void
                {
                    Notice::make()
                        ->title('Thanks')
                        ->announce();
                }
            }
            PHP);
    }

    protected function tearDown(): void
    {
        $this->project->destroy();
    }

    public function test_calls_from_places_each_call_at_its_name(): void
    {
        $run = $this->exocomp(['calls-from', 'Fixtures\Chain\Shop::checkout', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([
            ['Fixtures\Chain\Notice::announce', 9, 15],
            ['Fixtures\Chain\Notice::make', 7, 17],
            ['Fixtures\Chain\Notice::title', 8, 15],
        ], $this->sites($run, 'fqn'));
    }

    public function test_callers_of_places_the_call_at_its_name(): void
    {
        $run = $this->exocomp(['callers-of', 'Fixtures\Chain\Notice::announce', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([['Fixtures\Chain\Shop::checkout', 9, 15]], $this->sites($run, 'fqn'));
    }

    public function test_references_to_places_the_call_at_its_name(): void
    {
        $run = $this->exocomp(['references-to', 'Fixtures\Chain\Notice::title', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([
            ['src/Chain/Notice.php', 6, 5],
            ['src/Chain/Shop.php', 8, 15],
        ], $this->sites($run, 'file'));
    }

    public function test_query_places_a_matched_call_at_its_name(): void
    {
        $run = $this->exocomp(['query', '$X->announce()', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([['src/Chain/Shop.php', 9, 15]], $this->sites($run, 'file'));
    }

    public function test_reaches_places_each_step_at_its_name(): void
    {
        $run = $this->exocomp(['reaches', 'Fixtures\Chain\Shop::checkout', 'Fixtures\Chain\Notice::announce', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $steps = array_values(array_filter($this->records($run), static fn (array $record): bool => ($record['file'] ?? null) === 'src/Chain/Shop.php'));
        $this->assertSame([[9, 15]], array_map(static fn (array $record): array => [$record['line'], $record['col']], $steps));
    }

    /**
     * @return list<list<mixed>>
     */
    private function sites(Run $run, string $key): array
    {
        $sites = array_map(static fn (array $record): array => [$record[$key], $record['line'], $record['col']], array_values(array_filter($this->records($run), static fn (array $record): bool => isset($record['line']))));
        sort($sites);

        return $sites;
    }

    /**
     * @return list<array<mixed>>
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
        return Cli::inProject($this->project, $arguments);
    }
}
