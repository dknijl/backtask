<?php

namespace Tests\Feature\Rewrite;

use App\Auth\DjangoPassword;
use App\Exports\ExportFiles;
use App\Exports\GenerateIssueExport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PharData;

final class IssueExportTest extends NativeDatabaseTestCase
{
    private const BASE = '/api/workspaces/rewrite-fixture/export-issues/';
    private const PROJECT = '00000000-0000-0000-0000-000000000014';
    private const ISSUE = '00000000-0000-0000-0000-00000000001e';
    private const GUEST = '00000000-0000-0000-0000-000000000002';

    private function login(string $email): array
    {
        $this->refreshApplication();
        $csrf = $this->getJson('/auth/get-csrf-token/');
        $cookie = ['plane_form_token' => $csrf->getCookie('plane_form_token', false)->getValue()];
        $proof = ['csrfmiddlewaretoken' => $csrf->json('csrf_token')];
        $signed = $this->call('POST', '/auth/sign-in/', $proof + ['email' => $email, 'password' => 'synthetic-fixture-password'], $cookie);
        $cookie['plane_user_session'] = $signed->getCookie('plane_user_session', false)->getValue();
        return [$cookie, $proof];
    }

    public function test_export_job_history_download_and_revocation(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        DB::table('users')->where('id', self::GUEST)->update(['password' => DjangoPassword::encode('synthetic-fixture-password')]);
        DB::table('issues')->where('id', self::ISSUE)->update(['name' => '=社内,"メモ"']);
        [$owner, $proof] = $this->login('owner@example.test');
        [$guest, $gp] = $this->login('guest@example.test');
        $params = ['project' => [self::PROJECT], 'provider' => 'csv'];
        $this->call('POST', self::BASE, $gp + $params, $guest)->assertForbidden();
        $this->refreshApplication();
        $this->call('POST', self::BASE, $proof + $params, $owner)->assertOk();
        $history = self::BASE.'?per_page=10&cursor=10:0:0';
        $row = $this->call('GET', $history, [], $owner)->assertOk()->json('results.0');
        self::assertSame('queued', $row['status']);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'domain', '--once' => true, '--tries' => 1])->assertSuccessful();
        $row = $this->call('GET', $history, [], $owner)->assertOk()->json('results.0');
        self::assertSame('completed', $row['status']);
        $response = $this->call('GET', $row['url'], [], $owner)->assertOk()->assertHeader('Content-Type', 'application/zip');
        $file = DB::table('exporters')->where('id', $row['id'])->value('key');
        self::assertSame(Storage::disk('assets')->get($file), $response->streamedContent());
        $zip = new PharData(Storage::disk('assets')->path($file));
        $csv = $zip['rewrite-fixture-00000000-0000-0000-0000-00000000000a.csv']->getContent();
        self::assertStringContainsString('REF-1', $csv);
        self::assertStringContainsString("'=社内,", $csv);
        $this->refreshApplication();
        DB::table('workspace_members')->where('member_id', self::GUEST)->update(['role' => 15]);
        $this->call('GET', $history, [], $guest)->assertOk()->assertJsonCount(0, 'results');
        $this->call('GET', $row['url'], [], $guest)->assertNotFound();
        $this->refreshApplication();
        DB::table('project_members')->where('project_id', self::PROJECT)->where('member_id', '00000000-0000-0000-0000-000000000001')->update(['is_active' => false]);
        $this->call('GET', $row['url'], [], $owner)->assertForbidden();
    }

    public function test_restricted_project_guest_scope_and_expiry_use_current_read_permissions(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        DB::table('users')->where('id', self::GUEST)->update(['password' => DjangoPassword::encode('synthetic-fixture-password')]);
        DB::table('workspace_members')->where('member_id', self::GUEST)->update(['role' => 15]);
        $own = (array) DB::table('issues')->where('id', self::ISSUE)->first();
        DB::table('issues')->insert(array_replace($own, ['id' => (string) Str::uuid(), 'sequence_id' => 21,
            'name' => '自分の項目', 'created_by_id' => self::GUEST, 'parent_id' => self::ISSUE]));
        [$guest, $proof] = $this->login('guest@example.test');
        $this->call('GET', self::BASE, [], $guest)->assertStatus(400);
        $this->call('POST', self::BASE, $proof + ['project' => [self::PROJECT], 'provider' => 'csv', 'rich_filters' => ['priority' => 'high']], $guest)->assertStatus(400);
        $this->call('POST', self::BASE, $proof + ['project' => [(string) Str::uuid()], 'provider' => 'json'], $guest)->assertForbidden();
        $this->call('POST', self::BASE, $proof + ['project' => [self::PROJECT], 'provider' => 'json'], $guest)->assertOk();
        $row = DB::table('exporters')->first();
        // A previous worker obtained the delivery and stopped before it published the archive.
        DB::table('exporters')->where('id', $row->id)->update(['status' => 'processing']);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'domain', '--once' => true, '--tries' => 1])->assertSuccessful();
        $url = $this->call('GET', self::BASE.'?per_page=10&cursor=10:0:0', [], $guest)->assertOk()->json('results.0.url');
        $key = ExportFiles::key($row);
        $disk = Storage::disk('assets');
        $zip = new PharData($disk->path($key));
        $exported = json_decode($zip['rewrite-fixture-00000000-0000-0000-0000-00000000000a.json']->getContent(), true);
        self::assertSame(['自分の項目'], array_column($exported, 'name'));
        self::assertSame('', $exported[0]['parent']);
        $bytes = $this->call('GET', $url, [], $guest)->assertOk()->streamedContent();
        (new GenerateIssueExport($row->id, false))->handle();
        self::assertSame($bytes, $disk->get($key));
        DB::table('issues')->where('sequence_id', 21)->update(['created_by_id' => '00000000-0000-0000-0000-000000000001']);
        $this->call('GET', $url, [], $guest)->assertForbidden();
        $this->call('GET', self::BASE.'?per_page=10&cursor=10:0:0', [], $guest)->assertOk()->assertJsonPath('results.0.url', null);
        DB::table('exporters')->where('id', $row->id)->update(['created_at' => now('UTC')->subDays(9)]);
        $this->call('GET', $url, [], $guest)->assertStatus(410);
        ExportFiles::prune();
        ExportFiles::prune();
        self::assertFalse($disk->exists($key));
        self::assertFalse($disk->exists($key.'.scope'));
        $this->assertDatabaseHas('exporters', ['id' => $row->id, 'url' => null]);

        $this->call('POST', self::BASE, $proof + ['project' => [self::PROJECT], 'provider' => 'xlsx'], $guest)->assertOk();
        DB::table('project_members')->where('project_id', self::PROJECT)->where('member_id', self::GUEST)->update(['is_active' => false]);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'domain', '--once' => true, '--tries' => 1])->assertSuccessful();
        $this->assertDatabaseHas('exporters', ['provider' => 'xlsx', 'status' => 'failed', 'url' => null]);
    }
}
