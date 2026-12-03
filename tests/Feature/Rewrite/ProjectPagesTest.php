<?php

namespace Tests\Feature\Rewrite;

use App\Collaboration\DocumentCodec;
use Illuminate\Support\Facades\DB;

final class ProjectPagesTest extends NativeDatabaseTestCase
{
    private const PAGES = '/api/workspaces/rewrite-fixture/projects/00000000-0000-0000-0000-000000000014/pages/';

    public function test_restored_page_and_native_descendants_preserve_bytes_and_visibility(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        $csrf = $this->getJson('/auth/get-csrf-token/')->assertOk();
        $cookies = ['plane_form_token' => $csrf->getCookie('plane_form_token', false)->getValue()];
        $proof = ['csrfmiddlewaretoken' => $csrf->json('csrf_token')];
        $login = $this->call('POST', '/auth/sign-in/', $proof + ['email' => 'owner@example.test', 'password' => 'synthetic-fixture-password'], $cookies);
        $cookies['plane_user_session'] = $login->getCookie('plane_user_session', false)->getValue();
        $this->refreshApplication();
        $parent = '00000000-0000-0000-0000-000000000032';
        $this->call('GET', self::PAGES, [], $cookies)->assertOk()->assertJsonPath('0.id', $parent);
        $this->call('GET', self::PAGES.$parent, [], $cookies)->assertOk()->assertJsonPath('description_html', '<p>Before adoption</p>')
            ->assertJsonPath('canonicalReady', true);
        $this->assertNull(DB::table('pages')->where('id', $parent)->value('description_binary'));
        $state = DocumentCodec::fromHtml('共同編集', '<p><strong>本文</strong></p>');
        $child = $this->call('POST', self::PAGES, $proof + ['description_binary' => $state->snapshot, 'parent' => $parent, 'access' => 1], $cookies)
            ->assertCreated()->assertJsonPath('name', '共同編集')->assertJsonPath('canonicalReady', true)->json('id');
        $this->call('GET', self::PAGES.'?include_nested=1&q='.rawurlencode('本文'), [], $cookies)->assertOk()->assertJsonCount(1)->assertJsonPath('0.id',$child);
        $this->call('PATCH', self::PAGES.$child, $proof+['parent'=>null,'sort_order'=>17], $cookies)
            ->assertOk()->assertJsonPath('sort_order',17)->assertJsonPath('parent',null);
        $this->call('PATCH', self::PAGES.$child, $proof+['parent'=>$parent], $cookies)->assertOk();
        $this->call('PATCH', self::PAGES.$parent, $proof+['parent'=>$child], $cookies)->assertBadRequest();
        $this->call('GET', self::PAGES.$child.'/description/', [], $cookies)->assertOk()->assertContent(base64_decode($state->snapshot));
        $this->call('PATCH', self::PAGES.$child.'/description/', $proof + ['description_binary' => $state->snapshot, 'description_html' => $state->projection->html,
            'description_json' => json_decode(json_encode($state->projection->json), true)], $cookies)->assertOk()->assertJsonPath('message', 'Updated successfully');
        $this->call('PATCH', self::PAGES.$child.'/description/', $proof + ['description_binary' => $state->snapshot, 'description_html' => '<p>different</p>'], $cookies)->assertBadRequest();
        $this->call('PATCH', self::PAGES.$child, $proof + ['name' => '変更'], $cookies)->assertStatus(409);
        $this->call('POST', self::PAGES.$parent.'/archive/', $proof, $cookies)->assertOk();
        $this->assertNotNull(DB::table('pages')->where('id', $child)->value('archived_at'));
        $this->call('DELETE', self::PAGES.$child.'/archive/', $proof, $cookies)->assertNoContent();
        $this->assertDatabaseHas('pages', ['id' => $child, 'parent_id' => null, 'archived_at' => null]);
        $this->call('POST', self::PAGES.$child.'/lock/', $proof, $cookies)->assertNoContent();
        $this->call('GET', self::PAGES.$child, [], $cookies)->assertOk()->assertJsonPath('mayWrite', false);
        $this->call('PATCH', self::PAGES.$child.'/description/', $proof + ['description_binary' => $state->snapshot], $cookies)
            ->assertBadRequest()->assertJsonPath('error_code', 4701);
        DB::table('project_pages')->where('page_id', $child)->update(['deleted_at' => now()]);
        $this->call('GET', self::PAGES.$child.'/description/', [], $cookies)->assertNotFound();
    }
}
