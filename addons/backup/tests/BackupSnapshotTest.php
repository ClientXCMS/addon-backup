<?php

use App\Addons\Backup\Backup\BackupDumper;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__.'/Fixtures/LoadsBackupAddon.php';
require_once __DIR__.'/Fixtures/WatchedPdo.php';

class BackupSnapshotTest extends TestCase
{
    use LoadsBackupAddon;

    public function test_a_row_written_during_the_dump_is_in_none_of_its_tables(): void
    {
        // A write is seen by another connection once it is committed: these rows outlive the transaction that isolates the test.
        $this->beforeApplicationDestroyed(fn () => DB::table('jobs')->delete());
        $this->addJob('before-the-dump');
        DB::connection()->getPdo()->exec('COMMIT');
        $dumping = $this->connection();
        $read = null;
        $dumping->whenReading = function (string $table) use (&$read) {
            $read = $table;
            $this->addJob('during-the-dump');
        };
        $file = $this->sandbox.'/snapshot.sql';

        (new BackupDumper)->start($file, $dumping);

        $this->assertNotNull($read);
        $this->assertNotSame('`jobs`', $read);
        $this->assertSame(2, DB::table('jobs')->count());
        $dump = file_get_contents($file);
        $this->assertStringContainsString('before-the-dump', $dump);
        $this->assertStringNotContainsString('during-the-dump', $dump);
        $this->assertFalse($dumping->inTransaction());
    }

    public function test_a_dump_that_stops_on_the_way_leaves_no_transaction_open(): void
    {
        $dumping = $this->connection();
        $dumping->whenReading = fn () => throw new RuntimeException('stopped on the way');

        $this->assertThrows(fn () => (new BackupDumper)->start($this->sandbox.'/stopped.sql', $dumping), RuntimeException::class, 'stopped on the way');

        $this->assertFalse($dumping->inTransaction());
    }

    private function connection(): WatchedPdo
    {
        $config = DB::connection()->getConfig();

        return new WatchedPdo('mysql:host='.$config['host'].';port='.$config['port'].';dbname='.DB::connection()->getDatabaseName(), $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function addJob(string $queue): void
    {
        DB::table('jobs')->insert(['queue' => $queue, 'payload' => '{}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0]);
    }
}
