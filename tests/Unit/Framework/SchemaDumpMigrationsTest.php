<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Framework;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * A schema dump lists the migrations it already contains in its `migrations` table, and Laravel
 * runs only the others on top of it (#170). Its foreign keys are on their own columns, and a
 * constraint the reader does not parse is said to be not read rather than misreported.
 */
final class SchemaDumpMigrationsTest extends TestCase
{
    private const string DUMP = <<<'SQL'
        DROP TABLE IF EXISTS `widgets`;
        CREATE TABLE `widgets` (
          `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
          `owner_id` int(10) unsigned NOT NULL,
          `name` varchar(191) NOT NULL,
          PRIMARY KEY (`id`),
          KEY `widgets_owner_id_index` (`owner_id`),
          CONSTRAINT `widgets_owner_id_foreign` FOREIGN KEY (`owner_id`) REFERENCES `owners` (`id`) ON DELETE CASCADE,
          CONSTRAINT `widgets_name_check` CHECK ((`name` <> _utf8mb4''))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        DROP TABLE IF EXISTS `migrations`;
        CREATE TABLE `migrations` (
          `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
          `migration` varchar(191) NOT NULL,
          `batch` int(11) NOT NULL,
          PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (1,'2020_01_01_000000_create_widgets_table',1);

        SQL;

    private ?TemporaryProject $project = null;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::withFiles([
            'artisan' => '',
            'composer.json' => '{"name":"acme/schema-repro","require":{"laravel/framework":"^11.0"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
            'app/.gitkeep' => '',
            'database/schema/mysql-schema.sql' => self::DUMP,
            'database/migrations/2020_01_01_000000_create_widgets_table.php' => $this->migration("Schema::create('widgets', function (Blueprint \$table) {\n            \$table->increments('id');\n            \$table->unsignedInteger('owner_id')->index();\n            \$table->string('name');\n            \$table->foreign('owner_id')->references('id')->on('owners')->onDelete('cascade');\n        });"),
            'database/migrations/2021_01_01_000000_add_colour_to_widgets.php' => $this->migration("Schema::table('widgets', function (Blueprint \$table) {\n            \$table->string('colour')->index();\n        });"),
        ]);
    }

    protected function tearDown(): void
    {
        $this->project?->destroy();
    }

    public function test_only_migrations_the_dump_does_not_record_are_replayed(): void
    {
        $run = Cli::run(['schema', 'widgets', '--json', '--project', (string) $this->project?->root]);
        $records = $this->records($run);

        $this->assertSame(0, $run->exitCode, $run->output);
        $this->assertSame(
            [
                ['database/schema/mysql-schema.sql', 3, 'id'],
                ['database/schema/mysql-schema.sql', 4, 'owner_id'],
                ['database/schema/mysql-schema.sql', 5, 'name'],
                ['database/migrations/2021_01_01_000000_add_colour_to_widgets.php', 10, 'colour'],
            ],
            array_map(static fn (array $record): array => [$record['file'], $record['line'], $record['column']], array_values(array_filter($records, static fn (array $record): bool => $record['kind'] === 'column'))),
        );
        $this->assertSame(
            [
                ['database/schema/mysql-schema.sql', 6, 'primary', 'id', null],
                ['database/schema/mysql-schema.sql', 7, 'index', 'owner_id', null],
                ['database/schema/mysql-schema.sql', 8, 'foreign', 'owner_id', 'owners.id'],
                ['database/migrations/2021_01_01_000000_add_colour_to_widgets.php', 10, 'index', 'colour', null],
            ],
            array_map(static fn (array $record): array => [$record['file'], $record['line'], $record['index'], $record['columns'], $record['references'] ?? null], array_values(array_filter($records, static fn (array $record): bool => $record['kind'] === 'index'))),
        );
        $this->assertSame(
            [['database/schema/mysql-schema.sql', 9, 'a constraint this reader does not parse: CONSTRAINT `widgets_name_check` CHECK ((`name` <> _utf8mb4\'\'))']],
            array_map(static fn (array $record): array => [$record['file'], $record['line'], $record['note']], array_values(array_filter($records, static fn (array $record): bool => ($record['unresolved'] ?? false) === true))),
        );
        $this->assertContains(
            'reconstructed from database/schema/mysql-schema.sql then 1 migrations, skipping the 1 the dump records as run; this is the source\'s account of the schema, not the database\'s',
            array_column(array_filter(array_map(static fn (string $line): mixed => json_decode($line, true), $run->lines()), is_array(...)), 'note'),
        );
    }

    public function test_keys_a_postgres_dump_adds_after_the_table_are_not_read(): void
    {
        $this->project?->delete('database/schema/mysql-schema.sql');
        $this->project?->write('database/schema/pgsql-schema.sql', <<<'SQL'
            CREATE TABLE public.widgets (
                id integer NOT NULL,
                owner_id integer NOT NULL,
                name character varying(191) NOT NULL
            );
            ALTER TABLE ONLY public.widgets
                ADD CONSTRAINT widgets_pkey PRIMARY KEY (id);
            CREATE INDEX widgets_owner_id_index ON public.widgets USING btree (owner_id);
            ALTER TABLE ONLY public.widgets
                ADD CONSTRAINT widgets_owner_id_foreign FOREIGN KEY (owner_id) REFERENCES public.owners(id) ON DELETE CASCADE;
            INSERT INTO public.migrations VALUES (1, '2020_01_01_000000_create_widgets_table', 1);

            SQL);

        $run = Cli::run(['schema', 'widgets', '--json', '--project', (string) $this->project?->root]);
        $records = $this->records($run);

        $this->assertSame(0, $run->exitCode, $run->output);
        $this->assertSame(
            [['database/migrations/2021_01_01_000000_add_colour_to_widgets.php', 10, 'index', 'colour']],
            array_map(static fn (array $record): array => [$record['file'], $record['line'], $record['index'], $record['columns']], array_values(array_filter($records, static fn (array $record): bool => $record['kind'] === 'index'))),
        );
        $this->assertSame(
            [
                ['database/schema/pgsql-schema.sql', 6, 'a key the dump adds with ALTER TABLE, which this reader does not parse'],
                ['database/schema/pgsql-schema.sql', 8, 'an index the dump creates outside CREATE TABLE, which this reader does not parse'],
                ['database/schema/pgsql-schema.sql', 9, 'a key the dump adds with ALTER TABLE, which this reader does not parse'],
            ],
            array_map(static fn (array $record): array => [$record['file'], $record['line'], $record['note']], array_values(array_filter($records, static fn (array $record): bool => ($record['unresolved'] ?? false) === true))),
        );
    }

    private function migration(string $body): string
    {
        return <<<PHP
            <?php
            use Illuminate\\Database\\Migrations\\Migration;
            use Illuminate\\Database\\Schema\\Blueprint;
            use Illuminate\\Support\\Facades\\Schema;
            return new class extends Migration
            {
                public function up(): void
                {
                    {$body}
                }
            };
            PHP;
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function records(Run $run): array
    {
        return array_values(array_filter(
            array_map(static fn (string $line): mixed => json_decode($line, true), $run->lines()),
            static fn (mixed $record): bool => is_array($record) && isset($record['file']),
        ));
    }
}
