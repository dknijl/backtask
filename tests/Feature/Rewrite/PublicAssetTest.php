<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;
use App\Auth\CreateAccount;
use App\Auth\DjangoPassword;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class PublicAssetTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    public function test_public_visitor_uploads_binds_reads_and_restores_only_their_own_comment_image(): void
    {
        $this->restoreDomain();
        $project = '00000000-0000-0000-0000-000000000014';
        $issue = '00000000-0000-0000-0000-00000000001e';
        $anchor = 'rewrite-public-fixture';
        $board = DB::table('deploy_boards')->where('anchor', $anchor);
        $board->update(['entity_identifier'=>$project, 'project_id'=>$project,'is_comments_enabled'=>true,'is_reactions_enabled'=>true]);
        $visitor = DB::transaction(fn () => CreateAccount::withPassword('asset-visitor@example.test',
            DjangoPassword::encode('synthetic-fixture-password'), '', '', ''));
        DB::table('instances')->update(['is_setup_done'=>true]);
        [$cookies, $csrf]=$this->loginFixtureAccount($visitor->email);
        [$other, $proof]=$this->loginFixtureAccount('owner@example.test');
        $this->refreshApplication();
        $root='/api/public/assets/v2/anchor/'.$anchor.'/';
        $comments='/api/public/anchor/'.$anchor.'/issues/'.$issue.'/comments/';
        $form=['csrfmiddlewaretoken'=>$csrf];
        $otherForm=['csrfmiddlewaretoken'=>$proof];
        $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jQZkAAAAASUVORK5CYII=');
        $grant = $this->call('POST',$root,$form+['entity_type'=>'COMMENT_DESCRIPTION','type'=>'image/png','size'=>strlen($png),'name'=>'写真.png'], $cookies)->assertOk()->json();
        $board->update(['is_comments_enabled'=>false]);
        $upload = fn () => $this->call('POST',$grant['upload_data']['url'],$grant['upload_data']['fields'],[],[
            'file'=>UploadedFile::fake()->createWithContent('image.png',$png)]);
        $upload()->assertBadRequest();
        $board->update(['is_comments_enabled'=>true]);
        $upload()->assertNoContent();
        $url=$grant['asset_url'];
        $this->call('PATCH',$url,$otherForm,$other)->assertNotFound();
        $this->call('PATCH',$url,$form,$cookies)->assertNoContent();
        $this->get($url)->assertNotFound();
        $body=['comment_html'=>'<img src="'.$url.'" alt="Photo">'];
        $old=DB::table('issue_comments')->count();
        $this->call('POST',$comments,$otherForm+$body,$other)->assertNotFound();
        self::assertSame($old,DB::table('issue_comments')->count());
        $comment=$this->call('POST',$comments,$form+$body,$cookies)->assertCreated()->json();
        self::assertStringContainsString($url,$comment['comment_html']);
        $this->assertDatabaseHas('file_assets',['id'=>$grant['asset_id'],'comment_id'=>$comment['id']]);
        $signed=$this->get($url)->assertRedirect()->headers->get('location');
        self::assertSame($png,$this->get($signed)->assertOk()->streamedContent());
        $this->call('POST',$root.$comment['id'].'/bulk/',$otherForm+['asset_ids'=>[$grant['asset_id']]],$other)->assertNotFound();
        $this->call('POST',$root.$comment['id'].'/bulk/',$form+['asset_ids'=>[$grant['asset_id']]],$cookies)->assertNoContent();
        $this->call('DELETE',$url,$form,$cookies)->assertNoContent();
        $this->get($signed)->assertNotFound();
        $this->call('POST',$root.'restore/'.$grant['asset_id'].'/',$otherForm,$other)->assertNotFound();
        $this->call('POST',$root.'restore/'.$grant['asset_id'].'/',$form,$cookies)->assertNoContent();
        $this->get($signed)->assertOk();
        $reaction='/api/public/anchor/'.$anchor.'/comments/'.$comment['id'].'/reactions/';
        $this->call('POST',$reaction,$form+['reaction'=>'128077'],$cookies)->assertCreated();
        $this->getJson($comments.$comment['id'].'/')->assertJsonPath('comment_reactions.0.reaction','128077');
        DB::table('issue_comments')->where('id',$comment['id'])->update(['access'=>'INTERNAL']);
        $this->get($signed)->assertNotFound();
        $this->assertDatabaseMissing('project_members',['member_id'=>$visitor->id]);
    }

    public function test_public_issue_images_preserve_markup_and_require_a_still_published_image_parent(): void
    {
        $this->restoreDomain();
        $project = '00000000-0000-0000-0000-000000000014';
        $issue = '00000000-0000-0000-0000-00000000001e';
        $board = DB::table('deploy_boards')->where('anchor', 'rewrite-public-fixture');
        $board->update(['entity_identifier'=>$project, 'project_id'=>$project]);
        $id = (string) Str::uuid();
        $workspace = $board->value('workspace_id');
        $key = $workspace.'/'.$id;
        $row = DB::table('file_assets')->where('id', $id);
        DB::table('file_assets')->insert(['id'=>$id,'asset'=>$key,'workspace_id'=>$workspace,'project_id'=>$project,'entity_type'=>'ISSUE_DESCRIPTION',
            'issue_id'=>$issue,'attributes'=>'{"name":"example.png","type":"image/png"}','is_uploaded'=>true,'is_deleted'=>false,'is_archived'=>false,
            'size'=>68,'created_at'=>now(),'updated_at'=>now()]);
        $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jQZkAAAAASUVORK5CYII=');
        Storage::disk('assets')->put($key,$png);
        $item = DB::table('issues')->where('id',$issue);
        $item->update(['description_html'=>'<h2>公開仕様</h2><ul><li><strong>項目</strong></li></ul><image-component src="'.$id.'" alt="添付"></image-component><script>discard()</script>']);
        $path = '/api/public/assets/v2/anchor/rewrite-public-fixture/'.$id.'/';
        $rendered = $this->getJson('/api/public/anchor/rewrite-public-fixture/issues/'.$issue.'/')->assertOk()->json('description_rendered');
        self::assertStringContainsString('<strong>項目</strong>', $rendered);
        self::assertStringContainsString($path, $rendered);
        self::assertStringNotContainsString('discard', $rendered);
        $signed = $this->get($path)->assertRedirect()->headers->get('location');
        self::assertSame($png,$this->get($signed)->assertOk()->assertHeader('Content-Type','image/png')->streamedContent());
        $item->update(['is_draft'=>true]);
        $this->get($signed)->assertNotFound();
        $item->update(['is_draft'=>false]);
        $row->update(['page_id'=>'00000000-0000-0000-0000-000000000032']);
        $this->get($signed)->assertNotFound();
        $row->update(['page_id'=>null]);
        $board->update(['is_disabled'=>true]);
        $this->get($signed)->assertNotFound();
    }
}
