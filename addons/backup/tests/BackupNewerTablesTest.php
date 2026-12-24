<?php

use App\Addons\Backup\Backup\BackupDumper;
use App\Addons\Backup\Backup\DumpImporter;
use App\Addons\Backup\Services\BackupService;
use App\Addons\Backup\Services\RestoreService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

require_once __DIR__.'/Fixtures/LoadsBackupAddon.php';

class BackupNewerTablesTest extends TestCase
{
    use LoadsBackupAddon;

    // Two tables linked to each other and to a table of the backup, as an update of the application adds them.
    private const UPDATE = <<<'PHP'
        <?php

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration
        {
            public function up(): void
            {
                Schema::create('newer_orders', function (Blueprint $table) {
                    $table->id();
                    $table->foreignId('provider_id')->constrained('backup_providers');
                });
                Schema::create('newer_rows', function (Blueprint $table) {
                    $table->id();
                    $table->foreignId('order_id')->constrained('newer_orders');
                });
            }
        };
        PHP;

    private const NEWER = ['newer_orders', 'newer_rows'];

    public function test_the_migrations_run_again_once_the_newer_tables_are_dropped_with_the_restoration(): void
    {
        $this->withTheRealDumpAndImport();
        $member = $this->member();
        $identifier = $this->backUpFromThePage($member, $this->provider());
        $this->update();
        $foreignKeys = DB::selectOne('SELECT @@SESSION.foreign_key_checks AS checks')->checks;

        $this->be($member, 'admin')->post(route('admin.backups.restore.db', $identifier), ['drop_newer_tables' => '1'])
            ->assertSessionHas('success', __('backup::lang.messages.restore_db_success'))
            ->assertSessionMissing('warning');

        $this->assertSame([], $this->newerTables());
        $this->assertSame([['level' => 'notice', 'tables' => self::NEWER, 'admin_id' => $member->id]], $this->logged('Tables created after the backup dropped'));
        $this->assertSame($foreignKeys, DB::selectOne('SELECT @@SESSION.foreign_key_checks AS checks')->checks);
        $this->update();
        $this->assertSame(self::NEWER, $this->newerTables());
    }

    public function test_the_newer_tables_are_left_in_place_and_named_unless_their_removal_is_asked_for(): void
    {
        $this->withTheRealDumpAndImport();
        $member = $this->member();
        $identifier = $this->backUpFromThePage($member, $this->provider());
        $this->update();

        $this->restore($member, $identifier)
            ->assertSessionHas('success', __('backup::lang.messages.restore_db_success'))
            ->assertSessionHas('warning', __('backup::lang.messages.restore_tables_left', ['tables' => implode(', ', self::NEWER)]));

        $this->assertSame(self::NEWER, $this->newerTables());
        $this->assertSame([], $this->logged('Tables created after the backup dropped'));
        $this->assertThrows(fn () => $this->update(), QueryException::class);
    }

    public function test_a_dump_that_does_not_say_it_is_complete_drops_no_other_table(): void
    {
        $this->migrateAgainAfterwards();
        $tables = $this->tables();
        $table = "DROP TABLE IF EXISTS `jobs`;\nCREATE TABLE `jobs` (`id` int);\n";
        $dumps = [
            'a dump of one table' => $table,
            'a dump that stopped before its end' => $table."-- Complete dump\n",
            'a dump that says it is complete before its end' => BackupDumper::COMPLETE."[]\n".$table,
            'a dump that does not name the tables it leaves out' => $table.BackupDumper::COMPLETE."none\n",
            'a dump without a table' => "SET FOREIGN_KEY_CHECKS=0;\nDELETE FROM `jobs`;\n".BackupDumper::COMPLETE."[]\n",
            'rows only' => "LOCK TABLES `jobs` WRITE;\nUNLOCK TABLES;\n".BackupDumper::COMPLETE."[]\n",
        ];

        foreach ($dumps as $case => $dump) {
            File::put($this->sandbox.'/other.sql', $dump);
            $this->assertNull((new DumpImporter(DB::connection()))->import($this->sandbox.'/other.sql', true), $case);
            $this->assertSame($tables, $this->tables(), $case);
        }
    }

    public function test_the_page_says_when_an_archive_does_not_tell_which_tables_are_newer(): void
    {
        $this->app->instance(RestoreService::class, new class(new BackupService) extends RestoreService
        {
            protected function importDatabase(string $filePath, bool $dropNewerTables = false): ?array
            {
                return null;
            }
        });
        $member = $this->member();
        $identifier = $this->backUpFromThePage($member, $this->provider());

        $this->restore($member, $identifier)->assertSessionMissing('warning');
        $this->be($member, 'admin')->post(route('admin.backups.restore.all', $identifier), ['drop_newer_tables' => '1'])
            ->assertSessionHas('warning', __('backup::lang.messages.restore_tables_unknown'));
    }

    public function test_a_table_left_out_of_the_dump_is_not_a_newer_one(): void
    {
        $this->migrateAgainAfterwards();
        $file = $this->sandbox.'/complete.sql';
        (new BackupDumper('', '', '', ['exclude-tables' => ['jobs', 'not_a_table']]))->start($file, DB::connection()->getPdo());
        $this->assertStringEndsWith("\n".BackupDumper::COMPLETE."[\"jobs\"]\n", file_get_contents($file));
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
        $tables = $this->tables();

        $this->assertSame([], (new DumpImporter(DB::connection()))->import($file, true));

        $this->assertSame($tables, $this->tables());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_the_removal_of_the_newer_tables_is_a_box_left_unticked(): void
    {
        $member = $this->member();
        $identifier = $this->backUpFromThePage($member, $this->provider());

        $page = $this->be($member, 'admin')->get(route('admin.backups.index'))->assertOk();

        preg_match_all('~<input[^>]*name="drop_newer_tables"[^>]*>~', $page->getContent(), $boxes);
        $this->assertCount(2, $boxes[0]);
        $this->assertStringNotContainsString('checked', implode('', $boxes[0]));
        $page->assertSee(__('backup::lang.index.drop_newer_tables'));

        $this->be($member, 'admin')->post(route('admin.backups.restore.db', $identifier));
        $this->be($member, 'admin')->post(route('admin.backups.restore.all', $identifier));
        $this->be($member, 'admin')->post(route('admin.backups.restore.all', $identifier), ['drop_newer_tables' => '1']);
        $this->assertSame([false, false, true], $this->restorer->dropNewerTables);
    }

    public function test_the_texts_about_the_newer_tables_exist_in_french_and_in_english(): void
    {
        foreach (['index.drop_newer_tables', 'messages.restore_tables_left', 'messages.restore_tables_unknown'] as $key) {
            foreach (['fr', 'en'] as $locale) {
                $this->assertTrue(trans()->hasForLocale('backup::lang.'.$key, $locale), $key.' in '.$locale);
            }
        }
    }

    // The dump, the import and the changes of structure end the transaction that isolates the test.
    private function migrateAgainAfterwards(): void
    {
        $this->beforeApplicationDestroyed(fn () => RefreshDatabaseState::$migrated = false);
    }

    private function withTheRealDumpAndImport(): void
    {
        $this->migrateAgainAfterwards();
        $this->app->bind(BackupService::class, fn () => new BackupService);
        $this->app->instance(RestoreService::class, new RestoreService(new BackupService));
    }

    private function update(): void
    {
        File::ensureDirectoryExists($this->sandbox.'/migrations');
        File::put($this->sandbox.'/migrations/2030_01_01_000000_create_newer_tables.php', self::UPDATE);
        $this->artisan('migrate', ['--path' => $this->sandbox.'/migrations', '--realpath' => true])->assertSuccessful()->run();
    }

    /** @return list<string> */
    private function newerTables(): array
    {
        return array_values(array_filter(self::NEWER, fn (string $table) => Schema::hasTable($table)));
    }

    /** @return list<string> */
    private function tables(): array
    {
        return DB::table('information_schema.tables')->whereRaw('table_schema = DATABASE()')->orderBy('table_name')->pluck('table_name')->all();
    }
}
