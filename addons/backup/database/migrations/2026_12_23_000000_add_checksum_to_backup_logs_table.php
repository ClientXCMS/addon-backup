<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('backup_logs', 'checksum')) {
            return;
        }

        Schema::table('backup_logs', function (Blueprint $table) {
            $table->string('checksum', 64)->nullable()->after('identifier');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('backup_logs', 'checksum')) {
            return;
        }

        Schema::table('backup_logs', function (Blueprint $table) {
            $table->dropColumn('checksum');
        });
    }
};
