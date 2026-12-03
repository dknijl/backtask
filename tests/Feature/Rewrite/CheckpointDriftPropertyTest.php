<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;

final class CheckpointDriftPropertyTest extends NativeDatabaseTestCase
{
    public function test_preflight_rejects_schema_and_ledger_drift_without_modifying_the_installation(): void
    {
        $this->restoreDomain();
        $ledger = DB::table('laravel_admin_migrations');
        $history = $ledger->orderBy('id')->pluck('migration')->all();
        $original = DB::table('issues')->value('name');
        $tables = ['issues', 'projects', 'pages', 'backtask_wiki_pages', 'plane_document_file_texts'];
        $cases = array_map(static fn ($table) => static fn () =>
            DB::statement("ALTER TABLE $table ADD COLUMN fixture_drift INTEGER"), $tables);
        foreach ([$history[0], $history[array_key_last($history)], 'unknown_fixture_migration'] as $name) {
            $cases[] = static fn () => $ledger->insert(['migration'=>$name, 'batch'=>1]);
        }
        foreach ($cases as $case => $drift) {
            DB::beginTransaction();
            try {
                $drift();
                $changed = $ledger->orderBy('id')->pluck('migration')->all();
                $this->artisan('plane:database-preflight')->assertFailed();
                self::assertSame($changed, $ledger->orderBy('id')->pluck('migration')->all(), "ledger, case $case");
                self::assertSame($original, DB::table('issues')->value('name'), "domain data, case $case");
            } finally {
                DB::rollBack();
            }
            $this->artisan('plane:database-preflight')->assertSuccessful();
            self::assertSame($history, $ledger->orderBy('id')->pluck('migration')->all());
        }
    }
}
