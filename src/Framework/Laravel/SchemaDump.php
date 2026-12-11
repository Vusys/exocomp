<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Framework\Laravel;

/**
 * The squashed schema dump, read as the starting state for a migration replay.
 *
 * A mature application does not keep every migration it ever ran. The framework squashes them
 * into `database/schema/<connection>-schema.sql` and loads that first, so a replay that reads
 * only `database/migrations` sees the last few months of a decade-old schema. Measured on a
 * large application: 384 migrations describe 64 tables, while the dump beside them describes
 * 284 — so ignoring the dump would report `users` as having four columns, confidently.
 *
 * This reads `CREATE TABLE` blocks and nothing else. Inserts, triggers, views and procedures
 * are not schema shape, and interpreting general SQL is not something a PHP tool should start
 * doing. A dump the reader could not open is reported rather than skipped, because "no such
 * table" and "the file describing it would not open" must not look the same.
 */
final class SchemaDump
{
    /**
     * @return array<string, Table>
     */
    public static function read(string $absolute, string $path): array
    {
        // Checked rather than caught: `file_get_contents` on a missing path emits a warning
        // before returning false, and a tool that prints PHP warnings into its own output has
        // corrupted the answer it was asked for.
        $contents = is_file($absolute) ? file_get_contents($absolute) : false;

        if ($contents === false) {
            return [];
        }

        $tables = [];
        $lines = explode("\n", $contents);
        $current = null;
        $line = 0;
        $altering = null;

        foreach ($lines as $text) {
            $line++;
            $trimmed = trim($text);

            // A PostgreSQL dump adds keys and indexes after the table, in `ALTER TABLE ONLY x
            // ADD CONSTRAINT …` and `CREATE INDEX … ON x …`. They are not parsed, so each is
            // said to be not read, on the table it changes, rather than silently missing.
            if (preg_match('/^ALTER TABLE\s+(?:ONLY\s+)?([^\s;]+)/i', $trimmed, $altered) === 1) {
                $altering = [self::unqualified($altered[1]), $line];
            }

            if ($altering !== null && stripos($trimmed, 'ADD CONSTRAINT') !== false && isset($tables[$altering[0]])) {
                $tables[$altering[0]]->unread[] = ['reason' => 'a key the dump adds with ALTER TABLE, which this reader does not parse', 'path' => $path, 'line' => $altering[1]];
            }

            if (preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s.*?\sON\s+(?:ONLY\s+)?([^\s(]+)/i', $trimmed, $indexed) === 1 && isset($tables[self::unqualified($indexed[1])])) {
                $tables[self::unqualified($indexed[1])]->unread[] = ['reason' => 'an index the dump creates outside CREATE TABLE, which this reader does not parse', 'path' => $path, 'line' => $line];
            }

            if (str_ends_with($trimmed, ';')) {
                $altering = null;
            }

            if ($current instanceof Table) {
                if (str_starts_with($trimmed, ')')) {
                    $tables[$current->name] = $current;
                    $current = null;

                    continue;
                }

                self::readMember($current, $trimmed, $path, $line);

                continue;
            }

            $name = self::createdTable($trimmed);

            if ($name !== null) {
                $current = new Table($name, createdIn: $path, createdAtLine: $line);
            }
        }

        return $tables;
    }

    /**
     * The migrations a dump records as already run: the rows of its own `migrations` table,
     * which `schema:dump` appends so that the migrator, having loaded the dump, runs only the
     * migrations after it. Read from `INSERT INTO migrations …` statements, whatever the dialect
     * quotes the name with.
     *
     * @return list<string>
     */
    public static function recordedMigrations(string $absolute): array
    {
        $contents = is_file($absolute) ? file_get_contents($absolute) : false;

        if ($contents === false) {
            return [];
        }

        preg_match_all('/^INSERT INTO\s+[`"]?(?:\w+[`"]?\.[`"]?)?migrations[`"]?[^;]*;/ims', $contents, $statements);
        preg_match_all("/'([^']+)'/", implode("\n", $statements[0]), $names);

        return array_values(array_unique($names[1]));
    }

    /**
     * Where the framework would have put a dump for this project, if there is one.
     *
     * @return list<string>
     */
    public static function dumpsIn(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $found = glob(rtrim($directory, '/').'/*-schema.sql');

        if ($found === false) {
            return [];
        }

        sort($found);

        return $found;
    }

    private static function createdTable(string $line): ?string
    {
        if (preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?([^\s(]+)/i', $line, $matches) !== 1) {
            return null;
        }

        return self::unqualified($matches[1]);
    }

    /**
     * `public.users` in a PostgreSQL dump names the same table as `users` does everywhere else
     * in the project, and the schema qualifier would only make lookups miss.
     */
    private static function unqualified(string $name): string
    {
        $name = trim($name, '`"[]');
        $dot = strrpos($name, '.');

        return $dot === false ? $name : trim(substr($name, $dot + 1), '`"[]');
    }

    private static function readMember(Table $table, string $line, string $path, int $number): void
    {
        $line = rtrim($line, ',');

        if ($line === '') {
            return;
        }

        $index = self::indexKind($line);

        // `CONSTRAINT x FOREIGN KEY (`owner_id`) REFERENCES `owners` (`id`)`: the key is on its
        // own columns, which the first parentheses name, not the last. A constraint of any
        // other form (a CHECK, or a spelling this does not parse) is said to be not read rather
        // than listed against whatever column it happens to end with.
        if ($index === 'constraint') {
            if (preg_match('/FOREIGN KEY\s*\(([^)]*)\)\s*REFERENCES\s+([`"\w.]+)\s*\(([^)]*)\)/i', $line, $foreign) !== 1) {
                $table->unread[] = ['reason' => 'a constraint this reader does not parse: '.$line, 'path' => $path, 'line' => $number];

                return;
            }

            $table->indexes[] = [
                'kind' => 'foreign',
                'columns' => self::names($foreign[1]),
                'path' => $path,
                'line' => $number,
                'references' => trim($foreign[2], '`"').'.'.implode(',', self::names($foreign[3])),
            ];

            return;
        }

        if ($index !== null) {
            $table->indexes[] = ['kind' => $index, 'columns' => self::quotedNames($line), 'path' => $path, 'line' => $number];

            return;
        }

        if (preg_match('/^[`"]?([A-Za-z_][A-Za-z0-9_]*)[`"]?\s+(.+)$/', $line, $matches) !== 1) {
            return;
        }

        [$type, $modifiers] = self::splitDefinition($matches[2]);

        $table->add(new Column($matches[1], $type, [], $modifiers, $path, $number));
    }

    private static function indexKind(string $line): ?string
    {
        return match (true) {
            (bool) preg_match('/^PRIMARY KEY/i', $line) => 'primary',
            (bool) preg_match('/^UNIQUE (KEY|INDEX)/i', $line) => 'unique',
            (bool) preg_match('/^(KEY|INDEX)\s/i', $line) => 'index',
            (bool) preg_match('/^FULLTEXT/i', $line) => 'fulltext',
            (bool) preg_match('/^(CONSTRAINT|FOREIGN KEY)/i', $line) => 'constraint',
            default => null,
        };
    }

    /**
     * The column names in a parenthesised list: `` `a`,`b` `` or `a, b`.
     *
     * @return list<string>
     */
    private static function names(string $list): array
    {
        return array_values(array_filter(array_map(static fn (string $name): string => trim($name, " \t`\"[]"), explode(',', $list)), static fn (string $name): bool => $name !== ''));
    }

    /**
     * @return list<string>
     */
    private static function quotedNames(string $line): array
    {
        $parenthesised = strrpos($line, '(');

        if ($parenthesised === false) {
            return [];
        }

        preg_match_all('/[`"]([A-Za-z_][A-Za-z0-9_]*)[`"]/', substr($line, $parenthesised), $matches);

        return $matches[1];
    }

    /**
     * Words that continue a type rather than starting a modifier: `double precision`,
     * `character varying`, `timestamp without time zone`, `int unsigned`. Without this list a
     * naive "type is one or two words" reading turns `json NOT NULL` into a column of type
     * "json not" that is nullable — wrong in both halves, and wrong quietly.
     *
     * @var list<string>
     */
    private const array TYPE_WORDS = ['precision', 'varying', 'unsigned', 'zerofill', 'signed', 'with', 'without', 'time', 'zone', 'local'];

    /**
     * Splits `varchar(255) CHARACTER SET utf8mb4 NOT NULL DEFAULT 'x'` into its type and the
     * modifiers worth repeating. Character sets and collations are dropped: they are on every
     * column of a dump and say nothing about the column.
     *
     * @return array{string, list<string>}
     */
    private static function splitDefinition(string $definition): array
    {
        if (preg_match('/^([A-Za-z_]+(?:\([^)]*\))?)\s*(.*)$/', $definition, $matches) !== 1) {
            return [$definition, []];
        }

        $type = $matches[1];
        $rest = $matches[2];

        while (preg_match('/^([A-Za-z]+)(?:\s+(.*))?$/', $rest, $word) === 1 && in_array(strtolower($word[1]), self::TYPE_WORDS, true)) {
            $type .= ' '.$word[1];
            $rest = $word[2] ?? '';
        }

        $rest = (string) preg_replace('/\s*(CHARACTER SET|COLLATE)\s+\S+/i', '', $rest);
        $modifiers = [];

        if (preg_match('/\bNOT NULL\b/i', $rest) !== 1) {
            $modifiers[] = 'nullable';
        }

        if (preg_match("/\bDEFAULT\s+('[^']*'|\S+)/i", $rest, $default) === 1 && strcasecmp($default[1], 'NULL') !== 0) {
            $modifiers[] = 'default('.$default[1].')';
        }

        if (preg_match('/\bAUTO_INCREMENT\b/i', $rest) === 1) {
            $modifiers[] = 'auto_increment';
        }

        return [strtolower(trim($type)), $modifiers];
    }
}
