<?php

use App\Addons\Backup\Backup\BackupDumper;
use App\Addons\Backup\Backup\DumpImporter;
use App\Addons\Backup\Models\BackupLog;
use App\Addons\Backup\Models\BackupProvider;
use App\Addons\Backup\Services\BackupService;
use App\Addons\Backup\Services\RestoreService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__.'/Fixtures/LoadsBackupAddon.php';

class BackupDatabaseImportTest extends TestCase
{
    use LoadsBackupAddon;

    // Every mark that ends or opens something for the server, inside a value.
    private const NAME = "It's; a \"name\" -- with # every /* mark */ `and` \\\n; on two lines";

    private const HEAD = "/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;\n/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;\n/*!40101 SET NAMES utf8mb4 */;\n/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;\n/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;\n/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n\n";

    private const TAIL = "/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;\n/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;\n/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;\n/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;\n/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;\n\n";

    private const FAILURE = 'Database restore failed';

    public function test_a_database_restored_from_the_page_is_back_in_the_state_of_its_backup(): void
    {
        $this->withTheRealDumpAndImport();
        $member = $this->member();
        $kept = $this->provider(self::NAME);
        $removed = $this->provider('Removed');
        $configuration = $kept->configuration;
        $identifier = $this->backUpFromThePage($member, $kept);
        $session = $this->connectionState();
        $kept->update(['name' => 'Renamed']);
        $removed->delete();
        $this->provider('Added');
        DB::table('admins')->where('id', $member->id)->update(['email' => 'changed@example.com']);
        Cache::put('settings', 'remembered since the backup');

        $this->restore($member, $identifier)->assertSessionHas('success', __('backup::lang.messages.restore_db_success'));

        $this->assertFalse(Cache::has('settings'));

        $this->assertSame([self::NAME, 'Removed'], BackupProvider::orderBy('id')->pluck('name')->all());
        $this->assertSame($configuration, BackupProvider::find($kept->id)->configuration);
        $this->assertSame($member->email, DB::table('admins')->where('id', $member->id)->value('email'));
        // The journal is the one of the moment of the dump, when this backup was still running.
        $this->assertSame(['running'], BackupLog::pluck('status')->all());
        $this->assertSame($session, $this->connectionState());
        $this->assertSame([], $this->logged(self::FAILURE));
    }

    public function test_an_archive_made_before_a_change_of_structure_is_restored_after_it(): void
    {
        $this->withTheRealDumpAndImport();
        $member = $this->member();
        $provider = $this->provider();
        $columns = Schema::getColumnListing('backup_providers');
        $identifier = $this->backUpFromThePage($member, $provider);
        Schema::table('backup_providers', function (Blueprint $table) {
            $table->string('added_after')->nullable();
            $table->dropColumn('retention_days');
        });
        Schema::create('made_after_the_backup', fn (Blueprint $table) => $table->id());
        DB::table('migrations')->insert(['migration' => 'made_after_the_backup', 'batch' => 99]);

        $this->restore($member, $identifier)->assertSessionHas('success', __('backup::lang.messages.restore_db_success'));

        $this->assertSame($columns, Schema::getColumnListing('backup_providers'));
        $this->assertSame(0, DB::table('migrations')->where('migration', 'made_after_the_backup')->count());
        $this->assertSame([7], BackupProvider::pluck('retention_days')->all());
        // A table the dump does not know is left as it is, unless its removal is asked for.
        $this->assertTrue(Schema::hasTable('made_after_the_backup'));
    }

    public function test_the_rows_of_a_table_are_dumped_in_statements_of_bounded_size_and_all_come_back(): void
    {
        $this->beforeApplicationDestroyed(fn () => RefreshDatabaseState::$migrated = false);
        foreach (['One', 'Two', 'Three'] as $name) {
            $this->provider($name);
        }
        $whole = $this->sandbox.'/whole.sql';
        $split = $this->sandbox.'/split.sql';
        (new BackupDumper)->start($whole, DB::connection()->getPdo());
        (new BackupDumper('', '', '', ['net_buffer_length' => 1]))->start($split, DB::connection()->getPdo());
        BackupProvider::query()->delete();

        $this->assertSame(1, substr_count(file_get_contents($whole), 'INSERT INTO `backup_providers`'));
        $this->assertSame(3, substr_count(file_get_contents($split), 'INSERT INTO `backup_providers`'));
        foreach ([$whole, $split] as $dump) {
            (new DumpImporter(DB::connection()))->import($dump);
            $this->assertSame(['One', 'Two', 'Three'], BackupProvider::orderBy('id')->pluck('name')->all());
        }
    }

    public function test_an_archive_that_holds_rows_only_is_restored_on_the_installation_that_made_it(): void
    {
        $this->withTheRealImport();
        $member = $this->member();
        $kept = $this->provider(self::NAME);
        $removed = $this->provider("Removed's");
        $configuration = $kept->configuration;
        $session = $this->connectionState();
        // As it could be written: a line break left as it is inside a value, a quote doubled, comments.
        $dump = "-- a comment; with a semicolon\n# another; one\n".strtr($this->rowsOnlyDump(['backup_providers', 'jobs']), ['\n' => "\n", "\\'s" => "''s"]);
        $this->assertStringContainsString("\\\\\n; on two lines'", $dump);
        $this->assertStringContainsString("'Removed''s'", $dump);
        $identifier = $this->accepted($kept, $dump);
        $kept->update(['name' => 'Renamed']);
        $removed->delete();
        $this->provider('Added');
        $this->addJob();

        $this->restore($member, $identifier)->assertSessionHas('success', __('backup::lang.messages.restore_db_success'));

        $this->assertSame([self::NAME, "Removed's"], BackupProvider::orderBy('id')->pluck('name')->all());
        $this->assertSame($configuration, BackupProvider::find($kept->id)->configuration);
        // The table was empty when the dump was made.
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame($session, $this->connectionState());
    }

    public function test_an_archive_that_holds_rows_only_and_no_longer_fits_its_table_changes_nothing(): void
    {
        $this->withTheRealImport();
        $member = $this->member();
        $kept = $this->provider('Kept');
        $removed = $this->provider('Removed');
        $session = $this->connectionState();
        $identifier = $this->accepted($kept, $this->rowsOnlyDump(['jobs', 'backup_providers'], fn (array $values) => array_slice($values, 0, -1)));
        $kept->update(['name' => 'Renamed']);
        $removed->delete();
        $this->provider('Added');
        $this->addJob();

        $this->restore($member, $identifier)->assertSessionHas('error', __('backup::lang.messages.restore_import_cancelled'));

        $this->assertSame(['Renamed', 'Added'], BackupProvider::orderBy('id')->pluck('name')->all());
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertSame($session, $this->connectionState());
        $this->assertCount(1, $this->logged(self::FAILURE));
        $this->assertInstanceOf(PDOException::class, $this->logged(self::FAILURE)[0]['exception']->getPrevious());
    }

    public function test_an_import_that_stops_on_the_way_says_so_and_gives_the_connection_back(): void
    {
        $this->beforeApplicationDestroyed(fn () => RefreshDatabaseState::$migrated = false);
        $this->withTheRealImport();
        $member = $this->member();
        $provider = $this->provider();
        $session = $this->connectionState();
        Cache::put('settings', 'remembered since the backup');
        $identifier = $this->accepted($provider, "SET FOREIGN_KEY_CHECKS=0;\nDROP TABLE IF EXISTS `made_by_the_dump`;\nCREATE TABLE `made_by_the_dump` (`id` int);\nLOCK TABLES `made_by_the_dump` WRITE;\nINSERT INTO `made_by_the_dump` VALUES (1);\nINSERT INTO `not_a_table` VALUES (1);\nUNLOCK TABLES;\n");

        $this->restore($member, $identifier)->assertSessionHas('error', __('backup::lang.messages.restore_import_interrupted'));

        $this->assertSame([1], DB::table('made_by_the_dump')->pluck('id')->all());
        $this->assertFalse(Cache::has('settings'));
        // No lock is left on the connection, which reads any table again.
        $this->assertSame(1, BackupProvider::count());
        $this->assertSame($session, $this->connectionState());
        $this->assertCount(1, $this->logged(self::FAILURE));
        $this->assertInstanceOf(PDOException::class, $this->logged(self::FAILURE)[0]['exception']->getPrevious());
    }

    public function test_a_dump_written_for_the_command_line_client_is_refused_before_anything_is_written(): void
    {
        $this->withTheRealImport();
        $member = $this->member();
        $provider = $this->provider();
        $identifier = $this->accepted($provider, "DELETE FROM `backup_providers`;\nDELIMITER ;;\nCREATE TRIGGER `made_by_the_dump` BEFORE INSERT ON `backup_providers` FOR EACH ROW SET NEW.name = 'x';;\nDELIMITER ;\n");

        $this->restore($member, $identifier)->assertSessionHas('error', __('backup::lang.messages.restore_import_cancelled'));

        $this->assertSame(1, BackupProvider::count());
        $this->assertStringContainsString('DELIMITER', (string) $this->logged(self::FAILURE)[0]['exception']->getPrevious()?->getMessage());
    }

    public function test_an_archive_made_before_the_fingerprints_is_restored_and_leaves_the_journal_as_it_is(): void
    {
        $this->withTheRealImport();
        $member = $this->member();
        $kept = $this->provider('Kept');
        $running = BackupLog::create(['provider_id' => $kept->id, 'status' => 'running', 'started_at' => now()]);
        // The journal as those versions wrote it, with one column fewer.
        $dump = $this->rowsOnlyDump(['backup_logs'], fn (array $values) => array_slice($values, 0, -1)).$this->rowsOnlyDump(['backup_providers']);
        $this->assertStringContainsString('INSERT INTO `backup_logs`', $dump);
        $running->delete();
        $identifier = $this->accepted($kept, $dump);
        $kept->update(['name' => 'Renamed']);

        $this->restore($member, $identifier)->assertSessionHas('success', __('backup::lang.messages.restore_db_success'));

        $this->assertSame(['Kept'], BackupProvider::pluck('name')->all());
        $this->assertSame([$identifier], BackupLog::pluck('identifier')->all());
    }

    public function test_an_import_that_loses_its_connection_says_so(): void
    {
        $this->beforeApplicationDestroyed(fn () => RefreshDatabaseState::$migrated = false);
        $this->withTheRealImport();
        $member = $this->member();
        $identifier = $this->accepted($this->provider(), "DROP TABLE IF EXISTS `made_by_the_dump`;\nKILL ".DB::selectOne('SELECT CONNECTION_ID() AS id')->id.";\n");

        $this->restore($member, $identifier)->assertSessionHas('error', __('backup::lang.messages.restore_import_interrupted'));

        $this->assertCount(1, $this->logged(self::FAILURE));
    }

    public function test_the_messages_of_an_import_exist_in_french_and_in_english(): void
    {
        foreach (['restore_import_cancelled', 'restore_import_interrupted'] as $key) {
            foreach (['fr', 'en'] as $locale) {
                $this->assertTrue(trans()->hasForLocale('backup::lang.messages.'.$key, $locale), $key.' in '.$locale);
            }
        }
        $this->assertNotSame(__('backup::lang.messages.restore_import_cancelled'), __('backup::lang.messages.restore_import_interrupted'));
    }

    // The dump and the import are the real ones: they end the transaction that isolates the test, so the database is migrated again afterwards.
    private function withTheRealDumpAndImport(): void
    {
        $this->beforeApplicationDestroyed(fn () => RefreshDatabaseState::$migrated = false);
        $this->app->bind(BackupService::class, fn () => new BackupService);
        $this->withTheRealImport();
    }

    private function withTheRealImport(): void
    {
        $this->app->instance(RestoreService::class, new RestoreService(new BackupService));
    }

    /** @return array<string, mixed> */
    private function connectionState(): array
    {
        return (array) DB::selectOne('SELECT @@SESSION.autocommit AS autocommit, @@SESSION.collation_connection AS collation, @@SESSION.foreign_key_checks AS foreign_keys, @@SESSION.sql_mode AS mode, @@SESSION.unique_checks AS unique_keys');
    }

    // A dump laid out as the versions up to 1.1.0 wrote it: rows only, one statement a row, no column named.
    private function rowsOnlyDump(array $tables, ?callable $shape = null): string
    {
        $dump = self::HEAD;
        foreach ($tables as $table) {
            $dump .= "LOCK TABLES `$table` WRITE;\n/*!40000 ALTER TABLE `$table` DISABLE KEYS */;\n";
            foreach (DB::table($table)->orderBy('id')->get() as $row) {
                $values = array_map(fn ($value) => $value === null ? 'NULL' : DB::getPdo()->quote((string) $value), array_values((array) $row));
                $dump .= "INSERT INTO `$table` VALUES (".implode(',', $shape ? $shape($values) : $values).");\n";
            }
            $dump .= ";\n/*!40000 ALTER TABLE `$table` ENABLE KEYS */;\nUNLOCK TABLES;\n\n";
        }

        return $dump.self::TAIL;
    }

    private function addJob(): void
    {
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
    }

    // An archive on the storage of the provider, with its fingerprint in the journal.
    private function accepted(BackupProvider $provider, string $dump): string
    {
        $identifier = (string) Str::uuid();
        $this->dropArchive($provider, $identifier, $dump);
        BackupLog::create([
            'provider_id' => $provider->id,
            'identifier' => $identifier,
            'checksum' => hash_file('sha256', $this->archivePath($provider, $identifier)),
            'status' => 'success',
            'type' => 'full',
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        return $identifier;
    }
}
