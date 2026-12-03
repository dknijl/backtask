<?php

namespace Tests\Feature\Rewrite;

use App\Auth\DjangoPassword;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class WorkspaceAssetTest extends NativeDatabaseTestCase
{
    private const BASE = '/api/assets/v2/workspaces/rewrite-fixture/';
    private const PROJECT = '00000000-0000-0000-0000-000000000014';
    private const OWNER = '00000000-0000-0000-0000-000000000001';
    private const GUEST = '00000000-0000-0000-0000-000000000002';
    private const PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j908AAAAASUVORK5CYII=';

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

    public function test_logo_storage_replacement_restore_and_admin_grants(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        DB::table('users')->where('id', self::GUEST)->update(['password' => DjangoPassword::encode('synthetic-fixture-password')]);
        [$owner, $proof] = $this->login('owner@example.test');
        [$guest, $guestProof] = $this->login('guest@example.test');
        $bytes = base64_decode(self::PIXEL);
        $logo = ['name' => 'チーム.png', 'type' => 'image/png', 'size' => strlen($bytes), 'entity_type' => 'WORKSPACE_LOGO',
            'entity_identifier' => (string) Str::uuid()];
        $this->refreshApplication();
        $this->call('POST', self::BASE, $guestProof + $logo, $guest)->assertForbidden();
        $this->refreshApplication();
        foreach ([1, 2] as $index) {
            $asset = $this->call('POST', self::BASE, $proof + $logo, $owner)->assertOk()->json();
            $id = $asset['asset_id'];
            $this->get($asset['asset_url'])->assertNotFound();
            $this->call('GET', self::BASE."check/$id/", [], $owner)->assertOk()->assertExactJson(['exists' => true]);
            $this->call('PATCH', self::BASE.$id, $proof, $owner)->assertStatus(409);
            $this->call('POST', $asset['upload_data']['url'], $asset['upload_data']['fields'], [],
                ['file' => UploadedFile::fake()->createWithContent('logo.png', $bytes)])->assertNoContent();
            $this->call('PATCH', self::BASE.$id, $proof, $owner)->assertNoContent();
            $this->call('PATCH', self::BASE.$id, $proof, $owner)->assertNoContent();
            $signed = $this->get($asset['asset_url'])->assertRedirect()->headers->get('Location');
            $this->get($signed)->assertOk()->assertHeader('Content-Type', 'image/png')->assertStreamedContent($bytes);
            $this->assertDatabaseHas('workspaces', ['slug' => 'rewrite-fixture', 'logo_asset_id' => $id, 'logo' => '']);
            if ($index === 1) {
                $first = $id;
                $firstUrl = $signed;
            }
        }
        $this->get($firstUrl)->assertNotFound();
        $this->call('GET', self::BASE."check/$first/", [], $owner)->assertOk()->assertExactJson(['exists' => false]);
        $this->refreshApplication();
        $this->call('POST', self::BASE."restore/$first/", $guestProof, $guest)->assertForbidden();
        $this->refreshApplication();
        $this->call('POST', self::BASE."restore/$first/", $proof, $owner)->assertNoContent();
        $this->call('GET', self::BASE."check/$first/", [], $owner)->assertOk()->assertExactJson(['exists' => true]);
        $this->call('DELETE', self::BASE.$first, $proof, $owner)->assertNoContent();
        $this->assertDatabaseHas('workspaces', ['slug' => 'rewrite-fixture', 'logo_asset_id' => $id]);
        $this->call('DELETE', self::BASE.$id, $proof, $owner)->assertNoContent();
        $this->assertDatabaseHas('workspaces', ['slug' => 'rewrite-fixture', 'logo_asset_id' => null]);

        $pending = $this->call('POST', self::BASE, $proof + $logo, $owner)->assertOk()->json('upload_data');
        DB::table('workspace_members')->where('member_id', self::OWNER)->update(['role' => 15]);
        $this->call('POST', $pending['url'], $pending['fields'], [],
            ['file' => UploadedFile::fake()->createWithContent('logo.png', $bytes)])->assertForbidden();
        $this->call('POST', self::BASE."restore/$id/", $proof, $owner)->assertForbidden();
    }

    public function test_bound_and_precreation_project_covers_use_project_admin_and_uploader_scope(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        DB::table('users')->where('id', self::GUEST)->update(['password' => DjangoPassword::encode('synthetic-fixture-password')]);
        [$owner, $proof] = $this->login('owner@example.test');
        [$guest, $guestProof] = $this->login('guest@example.test');
        $bytes = base64_decode(self::PIXEL);
        $cover = ['entity_type' => 'PROJECT_COVER', 'name' => 'cover.png', 'size' => strlen($bytes), 'type' => 'image/png'];
        $bind = self::BASE.'projects/'.self::PROJECT.'/'.self::PROJECT.'/bulk/';
        DB::table('project_members')->where('member_id', self::GUEST)->update(['role' => 20]);
        $this->refreshApplication();
        $this->call('POST', self::BASE, $guestProof + $cover + ['entity_identifier' => self::PROJECT], $guest)->assertForbidden();
        $this->refreshApplication();
        $this->call('POST', self::BASE, $proof + $cover + ['entity_identifier' => (string) Str::uuid()], $owner)->assertForbidden();
        $bound = $this->call('POST', self::BASE, $proof + $cover + ['entity_identifier' => self::PROJECT], $owner)->assertOk()->json();
        $this->call('POST', $bound['upload_data']['url'], $bound['upload_data']['fields'], [],
            ['file' => UploadedFile::fake()->createWithContent('image.png', $bytes)])->assertNoContent();
        $this->call('PATCH', self::BASE.$bound['asset_id'], $proof, $owner)->assertNoContent();
        $this->assertDatabaseHas('projects', ['id' => self::PROJECT, 'cover_image_asset_id' => $bound['asset_id']]);
        $unbound = $this->call('POST', self::BASE, $proof + $cover + ['entity_identifier' => ''], $owner)->assertOk()->json();
        $id = $unbound['asset_id'];
        self::assertSame("/api/assets/v2/static/$id/", $unbound['asset_url']);
        $this->call('POST', $bind, $proof + ['asset_ids' => [$id]], $owner)->assertNotFound();
        $this->call('POST', $unbound['upload_data']['url'], $unbound['upload_data']['fields'], [],
            ['file' => UploadedFile::fake()->createWithContent('bad.png', '<html>invalid image</html>')])->assertStatus(415);
        $this->call('POST', $unbound['upload_data']['url'], $unbound['upload_data']['fields'], [],
            ['file' => UploadedFile::fake()->createWithContent('image.png', $bytes)])->assertNoContent();
        $this->call('PATCH', self::BASE.$id, $proof + ['attributes' => ['name' => '../final.png', 'type' => 'text/html', 'size' => 0]], $owner)->assertNoContent();
        $this->assertDatabaseHas('file_assets', ['id' => $id, 'project_id' => null]);
        $attrs = json_decode(DB::table('file_assets')->where('id', $id)->value('attributes'), true);
        self::assertSame('final.png', $attrs['name']);
        self::assertSame('image/png', $attrs['type']);
        self::assertSame(strlen($bytes), $attrs['size']);
        $this->refreshApplication();
        $this->call('POST', $bind, $guestProof + ['asset_ids' => [$id]], $guest)->assertNotFound();
        $this->call('GET', self::BASE."check/$id", [], $guest)->assertOk()->assertExactJson(['exists' => false]);
        $this->refreshApplication();
        $this->call('POST', $bind, $proof + ['asset_ids' => [$id, (string) Str::uuid()]], $owner)->assertNotFound();
        $this->assertDatabaseHas('file_assets', ['id' => $id, 'project_id' => null]);
        $this->call('POST', $bind, $proof + ['asset_ids' => [$id]], $owner)->assertNoContent();
        $this->call('POST', $bind, $proof + ['asset_ids' => [$id]], $owner)->assertNoContent();
        $this->assertDatabaseHas('projects', ['id' => self::PROJECT, 'cover_image_asset_id' => $id]);
        $this->assertDatabaseHas('file_assets', ['id' => $id, 'project_id' => self::PROJECT]);
        $this->get($bound['asset_url'])->assertNotFound();
        $signed = $this->get($unbound['asset_url'])->assertRedirect()->headers->get('Location');
        $this->get($signed)->assertOk()->assertHeader('Content-Type', 'image/png')->assertStreamedContent($bytes);
        // A legacy object may have only a MIME declaration. Its bytes determine inline eligibility.
        Storage::disk('assets')->put($unbound['upload_data']['fields']['key'], '<html>old object</html>');
        $legacy = $this->get($signed)->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        self::assertStringStartsWith('attachment;', $legacy->headers->get('Content-Disposition'));
    }
}
