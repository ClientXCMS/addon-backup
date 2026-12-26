<?php

namespace App\Addons\Backup\Backup;

use App\Addons\Backup\Exceptions\BackupException;
use Generator;
use Illuminate\Database\Connection;
use PDO;
use Throwable;

// Replays a dump through the connection of the application: no external client is needed.
class DumpImporter
{
    private const TABLE = '`(?:[^`]|``)+`';

    // The statements of a dump that holds rows and no structure, as the versions up to 1.1.0 wrote it.
    private const ROWS_ONLY = '~^(?:INSERT |LOCK TABLES '.self::TABLE.' WRITE$|UNLOCK TABLES$|/\*!\d+ (?:SET |ALTER TABLE '.self::TABLE.' (?:DIS|EN)ABLE KEYS ))~';

    // What a dump sets for its own replay, given back to the connection whatever the outcome.
    private const SESSION = ['autocommit', 'character_set_client', 'character_set_results', 'collation_connection', 'foreign_key_checks', 'sql_mode', 'sql_notes', 'time_zone', 'unique_checks'];

    public function __construct(private Connection $connection) {}

    /**
     * The tables created after a complete dump, dropped on demand only. Null when the dump does not say it is complete.
     *
     * @return ?list<string>
     */
    public function import(string $path, bool $dropNewerTables = false): ?array
    {
        $rowsOnly = $this->holdsRowsOnly($path);
        $pdo = $this->connection->getPdo();
        $session = $pdo->query('SELECT @@SESSION.'.implode(', @@SESSION.', self::SESSION))->fetch(PDO::FETCH_NUM);

        try {
            if ($rowsOnly) {
                $this->connection->transaction(fn () => $this->replaceRows($path));

                return null;
            }
            $newer = $this->newerTables($path, $this->replay($path));
            if ($dropNewerTables && $newer) {
                $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
                $pdo->exec('DROP TABLE '.implode(', ', array_map(fn (string $table) => '`'.str_replace('`', '``', $table).'`', $newer)));
            }

            return $newer;
        } catch (Throwable $exception) {
            throw new BackupException(__('backup::lang.messages.'.($rowsOnly ? 'restore_import_cancelled' : 'restore_import_interrupted')), 0, $exception);
        } finally {
            // A connection lost on the way has no session left to give back.
            rescue(fn () => $pdo->exec('SET '.implode(', ', array_map(
                fn (string $name, $value) => '@@SESSION.'.$name.' = '.(is_numeric($value) ? $value : $pdo->quote((string) $value)),
                self::SESSION,
                $session
            ))), report: false);
        }
    }

    private function holdsRowsOnly(string $path): bool
    {
        $rowsOnly = true;
        foreach ($this->statements($path) as $statement) {
            // A command of the command-line client, which no server understands: refused before anything is written.
            if (str_starts_with($statement, 'DELIMITER')) {
                throw new BackupException(__('backup::lang.messages.restore_import_cancelled'), 0, new BackupException('The dump holds a DELIMITER command, which only the command-line client understands.'));
            }
            $rowsOnly = $rowsOnly && preg_match(self::ROWS_ONLY, $statement) === 1;
        }

        return $rowsOnly;
    }

    // Rows without their structure fit the tables as they are, or not at all: each table is emptied then filled in one transaction.
    private function replaceRows(string $path): void
    {
        $pdo = $this->connection->getPdo();
        foreach ($this->statements($path) as $statement) {
            // The journal has gained a column since those versions and names the archives stored today: it is left as it is.
            if (preg_match('~^(?:LOCK TABLES|INSERT INTO) `backup_logs` ~', $statement) === 1) {
                continue;
            }
            if (preg_match('~^LOCK TABLES ('.self::TABLE.') WRITE$~', $statement, $table)) {
                $pdo->exec('DELETE FROM '.$table[1]);
            } elseif (preg_match('~^(?:UNLOCK TABLES$|/\*!\d+ ALTER TABLE )~', $statement) !== 1) {
                $pdo->exec($statement);
            }
        }
    }

    /** @return list<string> the tables the dump created */
    private function replay(string $path): array
    {
        $pdo = $this->connection->getPdo();
        $created = [];
        try {
            foreach ($this->statements($path) as $statement) {
                $pdo->exec($statement);
                if (preg_match('~^CREATE TABLE ('.self::TABLE.')~', $statement, $table)) {
                    $created[] = str_replace('``', '`', substr($table[1], 1, -1));
                }
            }
        } finally {
            $pdo->exec('UNLOCK TABLES');
        }

        return $created;
    }

    /**
     * @param  list<string>  $created
     * @return ?list<string>
     */
    private function newerTables(string $path, array $created): ?array
    {
        $leftOut = $this->tablesLeftOut($path);
        if ($leftOut === null || $created === []) {
            return null;
        }

        $known = array_map(strtolower(...), [...$created, ...$leftOut]);
        $tables = $this->connection->getPdo()
            ->query("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_TYPE = 'BASE TABLE' AND TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME")
            ->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_filter($tables, fn (string $table) => ! in_array(strtolower($table), $known, true)));
    }

    /** @return ?list<string> what the last line of a complete dump names */
    private function tablesLeftOut(string $path): ?array
    {
        $end = rtrim((string) file_get_contents($path, offset: max(0, filesize($path) - 65536)));
        $line = substr($end, (int) strrpos("\n".$end, "\n"));
        if (! str_starts_with($line, BackupDumper::COMPLETE)) {
            return null;
        }
        $tables = json_decode(substr($line, strlen(BackupDumper::COMPLETE)), true);

        return is_array($tables) ? array_values(array_filter($tables, is_string(...))) : null;
    }

    /**
     * The statements of the file, split as the server reads them: a semicolon ends one outside a string, a quoted name and a comment.
     *
     * @return Generator<int, string>
     */
    private function statements(string $path): Generator
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw BackupException::missingArtifact(basename($path));
        }

        try {
            $statement = '';
            $open = null;
            while (($line = fgets($handle)) !== false) {
                $length = strlen($line);
                $at = 0;
                while ($at < $length) {
                    if ($open !== null) {
                        $end = $this->closing($line, $at, $open);
                        $statement .= substr($line, $at, ($end ?? $length) - $at);
                        $open = $end === null ? $open : null;
                        $at = $end ?? $length;

                        continue;
                    }
                    $next = $at + strcspn($line, '\'"`;#-/', $at);
                    $statement .= substr($line, $at, $next - $at);
                    if ($next === $length) {
                        break;
                    }
                    $two = substr($line, $next, 2);
                    if ($line[$next] === ';') {
                        if (trim($statement) !== '') {
                            yield trim($statement);
                        }
                        $statement = '';
                        $at = $next + 1;
                    } elseif ($line[$next] === '#' || ($two === '--' && ctype_space($line[$next + 2] ?? "\n"))) {
                        $statement .= "\n";
                        break;
                    } elseif ($two === '/*') {
                        $statement .= $two;
                        $open = '*/';
                        $at = $next + 2;
                    } else {
                        $statement .= $line[$next];
                        $open = in_array($line[$next], ['-', '/'], true) ? null : $line[$next];
                        $at = $next + 1;
                    }
                }
            }
            if (trim($statement) !== '') {
                yield trim($statement);
            }
        } finally {
            fclose($handle);
        }
    }

    // Where the string, the quoted name or the comment opened earlier ends on this line, if it does.
    private function closing(string $line, int $from, string $open): ?int
    {
        if ($open === '*/' || $open === '`') {
            $end = strpos($line, $open, $from);

            return $end === false ? null : $end + strlen($open);
        }

        $length = strlen($line);
        for ($at = $from + strcspn($line, '\\'.$open, $from); $at < $length; $at += strcspn($line, '\\'.$open, $at)) {
            if ($line[$at] === $open) {
                return $at + 1;
            }
            // A backslash escapes the character that follows it, a quote included.
            $at = min($at + 2, $length);
        }

        return null;
    }
}
