<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class AssetLifecycleTest extends NativeDatabaseTestCase
{
    public function test_upload_confirmation_download_and_revocation(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        $csrf = $this->getJson('/auth/get-csrf-token/')->assertOk();
        $cookies = ['plane_form_token' => $csrf->getCookie('plane_form_token', false)->getValue()];
        $fields = ['csrfmiddlewaretoken' => $csrf->json('csrf_token')];
        $this->refreshApplication();
        $login = $this->call('POST', '/auth/sign-in/', $fields + ['email' => 'owner@example.test', 'password' => 'synthetic-fixture-password'], $cookies);
        $cookies['plane_user_session'] = $login->getCookie('plane_user_session', false)->getValue();
        $this->refreshApplication();
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j908AAAAASUVORK5CYII=');
        $base = '/api/assets/v2/workspaces/rewrite-fixture/projects/00000000-0000-0000-0000-000000000014/';
        $issued = $this->call('POST', $base, $fields + ['name' => 'pixel.png', 'size' => strlen($bytes), 'type' => 'image/png',
            'entity_type' => 'ISSUE_ATTACHMENT', 'entity_identifier' => '00000000-0000-0000-0000-00000000001e'], $cookies)->assertOk();
        $upload = $issued->json('upload_data');
        $url = $issued->json('asset_url');
        $this->refreshApplication();

        $this->call('PATCH', $url, $fields, $cookies)->assertStatus(409);
        $this->call('POST', $upload['url'], $upload['fields'], [], ['file' => UploadedFile::fake()->createWithContent('pixel.png', $bytes)])->assertNoContent();
        self::assertSame($bytes, Storage::disk('assets')->get($upload['fields']['key']));
        Storage::disk('assets')->delete($upload['fields']['key']);
        $this->call('POST', $upload['url'], $upload['fields'], [], ['file' => UploadedFile::fake()->createWithContent('pixel.png', $bytes)])->assertNoContent();
        self::assertSame($bytes, Storage::disk('assets')->get($upload['fields']['key']));
        $this->call('GET', $url, [], $cookies)->assertNotFound();
        $this->call('PATCH', $url, $fields, $cookies)->assertNoContent();
        $this->call('PATCH', $url, $fields, $cookies)->assertNoContent();
        $attachments = $base.'issues/00000000-0000-0000-0000-00000000001e/attachments/';
        $this->call('GET', $attachments, [], $cookies)->assertOk()->assertJsonPath('0.asset_url', $url)
            ->assertJsonPath('0.attributes.name', 'pixel.png');
        $this->assertDatabaseCount('issue_activities', 1);
        $download = $this->call('GET', $url, [], $cookies)->assertRedirect()->headers->get('Location');
        $this->call('GET', $url.'?content=1', [], $cookies)->assertForbidden();
        $this->call('GET', $download, [], $cookies)->assertOk()->assertStreamedContent($bytes);
        $this->get('/api/assets/v2/static/'.$issued->json('asset_id'))->assertStatus(400);
        $this->call('POST', $upload['url'], $upload['fields'], [], ['file' => UploadedFile::fake()->createWithContent('pixel.png', $bytes)])->assertStatus(409);
        DB::table('project_members')->where('member_id', '00000000-0000-0000-0000-000000000001')->update(['is_active' => false]);
        $this->call('GET', $url, [], $cookies)->assertForbidden();
        $this->call('GET', $download, [], $cookies)->assertForbidden();
    }
}
