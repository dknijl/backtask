<?php

namespace Tests\Feature\Rewrite;

use App\Database\DatabaseCheckpoint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class DatabaseCheckpointTest extends NativeDatabaseTestCase
{
    protected function initializeDatabase(): void
    {
        // Each case starts before Artisan has created its migration repository.
    }

    public function test_opt_in_preserves_restored_rows_and_refuses_schema_drift_before_writing(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            self::markTestSkipped('Legacy adoption requires a PostgreSQL source database.');
        }
        DB::unprepared(file_get_contents(database_path('baseline/fresh.sql')));
        $this->restoreDomain();
        $this->artisan('plane:database-preflight')->expectsOutput('Database checkpoint: legacy')->assertSuccessful();
        try {
            $this->artisan('migrate', ['--force' => true])->run();
            self::fail('Adoption must require explicit opt-in.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('PLANE_ADOPT_DATABASE', $error->getMessage());
        }
        self::assertFalse(Schema::hasTable('migrations'));
        config(['plane.adopt_database' => true]);
        DB::statement('alter table issues add column fixture_drift integer');
        $this->artisan('plane:database-preflight')->assertFailed();
        try {
            $this->artisan('migrate', ['--force' => true])->run();
            self::fail('Opt-in cannot accept a changed schema.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('issues', $error->getMessage());
        }
        self::assertFalse(Schema::hasTable('migrations'));
        DB::statement('alter table issues drop column fixture_drift');
        $this->artisan('migrate', ['--force' => true, '--seed' => true])->assertSuccessful();
        $this->assertDatabaseHas('issues', ['name' => 'Restored work item', 'sequence_id' => 1]);
        $this->assertDatabaseHas('api_tokens', ['token' => 'fixture-key-owner']);
        $this->artisan('plane:database-preflight')->expectsOutput('Database checkpoint: native')->assertSuccessful();
    }

    public function test_a_native_install_can_resume_between_historical_migrations(): void
    {
        $this->artisan('migrate', ['--force' => true, '--path' => 'database/native-migrations/'.DatabaseCheckpoint::MIGRATION.'.php'])
            ->assertSuccessful();
        $files = glob(database_path('migrations/*.php'));
        foreach (array_slice($files, 0, 3) as $file) {
            $this->artisan('migrate', ['--force' => true, '--realpath' => true, '--path' => $file])->assertSuccessful();
        }
        self::assertFalse(Schema::hasColumn('laravel_password_reset_tokens', 'pending_nonce'));
        $this->artisan('migrate', ['--force' => true, '--seed' => true])->assertSuccessful();
        self::assertTrue(Schema::hasColumn('laravel_password_reset_tokens', 'pending_nonce'));
        $this->artisan('plane:database-preflight')->expectsOutput('Database checkpoint: native')->assertSuccessful();
    }

    public function test_a_populated_native_checkpoint_upgrades_without_replacing_its_wiki_or_domain_records(): void
    {
        $paths = array_filter(array_merge(glob(database_path('migrations/*.php')),glob(database_path('native-migrations/*.php'))),
            static fn ($file) => basename($file) < '2026_12_03_000022');
        $this->artisan('migrate',['--force'=>true,'--realpath'=>true,'--path'=>array_values($paths)])->assertSuccessful();
        self::assertFalse(Schema::hasTable('native_draft_recipients'));
        if (DB::getDriverName() === 'sqlite') {
            // Install the original five inline Wiki FKs before populating the previous release.
            $index = DB::table('sqlite_schema')->where('tbl_name','backtask_wiki_pages')->where('type','index')->whereNotNull('sql')->value('sql');
            DB::statement('drop table backtask_wiki_pages');
            DB::unprepared(file_get_contents(base_path('tests/rewrite/fixtures/prior-wiki-pages.sql')));
            DB::statement($index);
        }
        $this->restoreDomain();
        $issue = DB::table('issues')->first();
        $page = (string)\Illuminate\Support\Str::uuid();
        $account = DB::table('users')->where('email','owner@example.test')->value('id');
        DB::table('backtask_wiki_pages')->insert(['id'=>$page,'workspace_id'=>$issue->workspace_id,'project_id'=>$issue->project_id,
            'title'=>'Earlier wiki','body'=>'Authored Markdown','tags'=>'[]','visibility'=>'project','version'=>1,'created_by'=>$account,'updated_by'=>$account,
            'created_at'=>now(),'updated_at'=>now()]);
        DB::table('backtask_wiki_versions')->insert(['page_id'=>$page,'version'=>1,'created_by'=>$account,'snapshot'=>'{}','created_at'=>now()]);
        $this->artisan('plane:database-preflight')->expectsOutput('Database checkpoint: native')->assertSuccessful();
        $this->artisan('migrate',['--force'=>true,'--seed'=>true])->assertSuccessful();
        self::assertTrue(Schema::hasTable('native_draft_recipients'));
        $this->assertDatabaseHas('backtask_wiki_versions',['page_id'=>$page,'version'=>1]);
        $this->assertDatabaseHas('backtask_wiki_pages',['id'=>$page,'body'=>'Authored Markdown']);
        $this->assertDatabaseHas('issues',['id'=>$issue->id,'name'=>'Restored work item']);
        $this->artisan('plane:database-preflight')->expectsOutput('Database checkpoint: native')->assertSuccessful();
    }

    public function test_existing_attachment_index_upgrades_to_include_plane_documents(): void
    {
        $paths=array_filter(array_merge(glob(database_path('migrations/*.php')),glob(database_path('native-migrations/*.php'))),
            static fn($file)=>basename($file)<'2026_12_03_000025');
        $this->artisan('migrate',['--force'=>true,'--realpath'=>true,'--path'=>array_values($paths)])->assertSuccessful();
        $this->restoreDomain();
        $id=(string)\Illuminate\Support\Str::uuid();
        DB::table('backtask_shared_files')->insert(['id'=>$id,'project_id'=>DB::table('projects')->value('id'),
            'parent_id'=>'00000000-0000-0000-0000-000000000000','kind'=>'file','name'=>'plan.txt','name_key'=>'plan.txt',
            'created_by_id'=>DB::table('users')->value('id'),'created_at'=>now(),'updated_at'=>now()]);
        DB::table('plane_shared_file_texts')->insert(['attachment_id'=>$id,'state'=>'indexed','body'=>'Previous index']);
        self::assertFalse(Schema::hasTable('plane_document_file_texts'));
        $this->artisan('plane:database-preflight')->expectsOutput('Database checkpoint: native')->assertSuccessful();
        $this->artisan('migrate',['--force'=>true])->assertSuccessful();
        self::assertTrue(Schema::hasTable('plane_document_file_texts'));
        $this->assertDatabaseHas('plane_shared_file_texts',['attachment_id'=>$id,'body'=>'Previous index']);
        $this->artisan('plane:database-preflight')->expectsOutput('Database checkpoint: native')->assertSuccessful();
    }

    public function test_upgrade_keeps_the_history_of_an_existing_installation(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $history = DB::table('migrations')->orderBy('id')->get()->all();
        Schema::rename('migrations', 'laravel_admin_migrations');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE laravel_admin_migrations RENAME CONSTRAINT migrations_pkey TO laravel_admin_migrations_pkey');
            DB::statement('ALTER SEQUENCE migrations_id_seq RENAME TO laravel_admin_migrations_id_seq');
        }
        $this->artisan('plane:database-preflight')->expectsOutput('Database checkpoint: native')->assertSuccessful();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        self::assertFalse(Schema::hasTable('laravel_admin_migrations'));
        self::assertEquals($history, DB::table('migrations')->orderBy('id')->get()->all());
        $this->artisan('plane:database-preflight')->expectsOutput('Database checkpoint: native')->assertSuccessful();
    }

    public function test_sqlite_refuses_unrelated_migration_histories_and_incomplete_domain_schemas(): void
    {
        config(['database.connections.checkpoint_test' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        $db = DB::connection('checkpoint_test');
        $check = new DatabaseCheckpoint();
        $db->statement('CREATE TABLE migrations (id INTEGER PRIMARY KEY, migration TEXT NOT NULL, batch INTEGER NOT NULL)');
        self::assertSame('fresh', $check->inspect($db));
        foreach (['unrelated_application', DatabaseCheckpoint::MIGRATION] as $migration) {
            $db->table('migrations')->delete();
            $db->table('migrations')->insert(['migration' => $migration, 'batch' => 1]);
            try {
                $check->inspect($db);
                self::fail('A nonempty ledger must match its installed schema.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('SQLite', $error->getMessage());
            }
        }
    }
}
