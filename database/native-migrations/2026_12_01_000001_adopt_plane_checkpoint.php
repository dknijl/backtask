<?php

use App\Database\DatabaseCheckpoint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $state = (new DatabaseCheckpoint())->authorizeMigration($db);
        if ($state === 'fresh') {
            $sql = $db->getDriverName() === 'sqlite' ? 'sqlite.sql' : 'fresh.sql';
            $db->transaction(fn () => $db->unprepared(file_get_contents(database_path('baseline/'.$sql))));
        }
    }

    public function down(): void
    {
        throw new RuntimeException('This checkpoint owns existing Plane data. Restore the retained backup to roll back.');
    }
};
