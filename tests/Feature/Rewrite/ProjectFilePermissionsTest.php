<?php

namespace Tests\Feature\Rewrite;

use App\Auth\CreateAccount;
use App\Auth\DjangoPassword;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class ProjectFilePermissionsTest extends NativeDatabaseTestCase
{
    private const PROJECT = '00000000-0000-0000-0000-000000000014';
    private const ISSUE = '00000000-0000-0000-0000-00000000001e';
    private const PAGE = '00000000-0000-0000-0000-000000000032';
    private const GUEST = '00000000-0000-0000-0000-000000000002';

    private function login(string $email): array
    {
        $this->refreshApplication();
        $csrf = $this->getJson('/auth/get-csrf-token/')->assertOk();
        $cookies = ['plane_form_token' => $csrf->getCookie('plane_form_token', false)->getValue()];
        $proof = ['csrfmiddlewaretoken' => $csrf->json('csrf_token')];
        $session = $this->call('POST', '/auth/sign-in/', $proof + ['email' => $email, 'password' => 'synthetic-fixture-password'], $cookies);
        $cookies['plane_user_session'] = $session->getCookie('plane_user_session', false)->getValue();
        return [$cookies, $proof];
    }

    public function test_team_scope_guest_visibility_and_revocation_cover_private_files_and_direct_links(): void
    {
        $this->restoreDomain();
        $password = DjangoPassword::encode('synthetic-fixture-password');
        DB::table('instances')->update(['is_setup_done' => true]);
        DB::table('users')->where('id', self::GUEST)->update(['password' => $password]);
        DB::transaction(static fn () => CreateAccount::withPassword('other-team@example.test', $password, 'Other', '', ''));
        [$owner, $ownerProof] = $this->login('owner@example.test');
        [$guest, $guestProof] = $this->login('guest@example.test');
        [$other, $otherProof] = $this->login('other-team@example.test');
        $this->refreshApplication();
        $this->call('POST', '/api/workspaces/', $otherProof + ['name' => 'Other team', 'slug' => 'another-team'], $other)->assertCreated();
        $assetBase = '/api/assets/v2/workspaces/rewrite-fixture/projects/'.self::PROJECT.'/';
        $attachments = $assetBase.'issues/'.self::ISSUE.'/attachments/';
        $project = '/api/workspaces/rewrite-fixture/projects/'.self::PROJECT.'/';
        $bytes = "チーム内限定の添付ファイル\n";
        $this->refreshApplication();
        $issued = $this->call('POST', $attachments, $ownerProof + ['name' => '議事録.txt', 'type' => 'text/plain', 'size' => strlen($bytes)], $owner)
            ->assertOk()->json();
        $file = UploadedFile::fake()->createWithContent('議事録.txt', $bytes);
        $this->call('POST', $issued['upload_data']['url'], $issued['upload_data']['fields'], [], ['file' => $file])->assertNoContent();
        $url = $issued['asset_url'];
        $this->call('PATCH', $url, $ownerProof, $owner)->assertNoContent();
        self::assertSame($bytes, Storage::disk('assets')->get($issued['upload_data']['fields']['key']));
        $download = $this->call('GET', $url, [], $owner)->assertRedirect()->headers->get('Location');
        $this->call('GET', $download, [], $owner)->assertOk()->assertStreamedContent($bytes);
        foreach ([[$other, $otherProof], [$guest, $guestProof]] as [$cookies, $proof]) {
            $this->refreshApplication();
            $this->call('GET', $download, [], $cookies)->assertForbidden()->assertDontSee($bytes);
            $this->call('DELETE', $url, $proof, $cookies)->assertForbidden();
            self::assertContains($this->call('GET', $attachments, [], $cookies)->status(), [403, 404]);
            self::assertContains($this->call('GET', '/rewrite-fixture/browse/REF-1/', [], $cookies)->status(), [403, 404]);
        }
        $this->refreshApplication();
        $this->call('GET', str_replace('rewrite-fixture', 'another-team', $url), [], $other)->assertForbidden();
        $this->call('GET', $url)->assertUnauthorized();
        // An imported stale project-admin row must not promote a workspace guest.
        DB::table('project_members')->where('project_id', self::PROJECT)->where('member_id', self::GUEST)->update(['role' => 20]);
        $this->refreshApplication();
        $this->call('GET', $download, [], $guest)->assertForbidden();
        $this->call('POST', $project.'issues/', $guestProof + ['name' => 'Unexpected promotion'], $guest)->assertForbidden();
        DB::table('projects')->where('id', self::PROJECT)->update(['guest_view_all_features' => true]);
        $this->refreshApplication();
        $this->call('GET', $download, [], $guest)->assertOk()->assertStreamedContent($bytes);
        $this->call('DELETE', $url, $guestProof, $guest)->assertForbidden();
        $pending = $this->call('POST', $attachments, $guestProof + ['name' => 'pending.txt', 'type' => 'text/plain',
            'size' => strlen($bytes)], $guest)->assertOk()->json('upload_data');

        // A restored private page may reference an existing object. Project membership alone cannot read it.
        $asset = (array) DB::table('file_assets')->where('id', $issued['asset_id'])->first();
        $pageFile = (string) Str::uuid();
        DB::table('pages')->where('id', self::PAGE)->update(['access' => 1]);
        DB::table('file_assets')->insert(array_replace($asset, ['id' => $pageFile, 'entity_type' => 'PAGE_DESCRIPTION',
            'issue_id' => null, 'page_id' => self::PAGE]));
        $this->call('GET', $assetBase.$pageFile.'/', [], $guest)->assertForbidden();
        $this->call('GET', $project.'pages/'.self::PAGE, [], $guest)->assertNotFound();
        $workspaceAssets = '/api/assets/v2/workspaces/rewrite-fixture/';
        // The workspace endpoint in the former app could bind a page without copying its project ID.
        $oldFile = (string) Str::uuid();
        DB::table('file_assets')->insert(array_replace($asset, ['id' => $oldFile, 'entity_type' => 'PAGE_DESCRIPTION',
            'issue_id' => null, 'project_id' => null, 'page_id' => self::PAGE]));
        $this->call('GET', $workspaceAssets.'check/'.$oldFile, [], $guest)->assertOk()->assertExactJson(['exists' => false]);
        $this->call('GET', $workspaceAssets.$oldFile, [], $guest)->assertForbidden();
        $this->call('POST', $workspaceAssets.'restore/'.$oldFile, $guestProof, $guest)->assertForbidden();
        $this->refreshApplication();
        $this->call('GET', $workspaceAssets.'check/'.$oldFile, [], $owner)->assertOk()->assertExactJson(['exists' => true]);
        $oldLink = $this->call('GET', $workspaceAssets.$oldFile, [], $owner)->assertRedirect()->headers->get('Location');
        $this->call('GET', $oldLink, [], $owner)->assertOk()->assertStreamedContent($bytes);
        $this->refreshApplication();
        $this->call('GET', '/api/assets/v2/workspaces/another-team/check/'.$oldFile, [], $other)->assertOk()->assertExactJson(['exists' => false]);
        $this->call('POST', '/api/assets/v2/workspaces/another-team/restore/'.$oldFile, $otherProof, $other)->assertNotFound();
        DB::table('project_pages')->where('page_id', self::PAGE)->update(['deleted_at' => now()]);
        $this->refreshApplication();
        $this->call('GET', $oldLink, [], $owner)->assertForbidden();
        DB::table('project_pages')->where('page_id', self::PAGE)->update(['deleted_at' => null]);
        $this->refreshApplication();
        $this->call('GET', $assetBase.$pageFile.'/', [], $owner)->assertRedirect();
        DB::table('workspace_members')->where('member_id', self::GUEST)->update(['is_active' => false]);
        $this->refreshApplication();
        $this->call('GET', $download, [], $guest)->assertForbidden();
        $this->call('GET', $attachments, [], $guest)->assertForbidden();
        $this->call('POST', $pending['url'], $pending['fields'], [], ['file' => UploadedFile::fake()->createWithContent('pending.txt', $bytes)])
            ->assertForbidden();
        self::assertFalse(Storage::disk('assets')->exists($pending['fields']['key']));
        $this->assertDatabaseHas('file_assets', ['id' => $issued['asset_id'], 'is_uploaded' => true, 'is_deleted' => false]);
    }
}
