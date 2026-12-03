<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Workspaces;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IssueCreationExtrasTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_staged_upload_ownership_draft_recipient_and_atomic_publication(): void
    {
        $lead = $this->actor('lead@example.test');
        $member = $this->actor('author@example.test');
        $workspace = $this->requestAs($lead,'POST','/api/workspaces/',['name'=>'Handbook','slug'=>'handbook'])->assertCreated()->json('id');
        Workspaces::addMember($workspace,$member[0],15,$lead[0]);
        $base = '/api/workspaces/handbook/';
        $project = $this->requestAs($lead,'POST',$base.'projects/',['name'=>'Docs','identifier'=>'DOC'])->assertCreated()->json('id');
        $projectApi = $base.'projects/'.$project.'/';
        $this->requestAs($lead,'POST',$projectApi.'members/',['members'=>[['member_id'=>$member[0],'role'=>15]]])->assertSuccessful();
        $assets = '/api/assets/v2/workspaces/handbook/projects/'.$project.'/';
        $bytes = "draft with file\n日本語";
        $grant = $this->requestAs($member,'POST',$assets,['entity_type'=>'ISSUE_ATTACHMENT','name'=>'handover.txt','size'=>strlen($bytes),'type'=>'text/plain'])->assertOk();
        $id = $grant->json('asset_id');
        $create=['name'=>'Draft review','attachment_ids'=>[$id],'notify_ids'=>[$lead[0]]];
        $this->requestAs($member,'POST',$projectApi.'issues/',$create)->assertBadRequest();
        $this->assertDatabaseMissing('issues',['name'=>'Draft review']);
        $upload=$grant->json('upload_data');
        $this->call('POST',$upload['url'],$upload['fields'],[],['file'=>UploadedFile::fake()->createWithContent('handover.txt',$bytes)])->assertNoContent();
        $this->requestAs($member,'PATCH',$assets.$id.'/')->assertNoContent();
        $this->requestAs($lead,'POST',$projectApi.'issues/',$create)->assertBadRequest();
        $bad = array_replace($create,['notify_ids'=>[(string)Str::uuid()]]);
        $this->requestAs($member,'POST',$projectApi.'issues/',$bad)->assertBadRequest();
        $this->assertDatabaseMissing('issues',['name'=>'Draft review']);
        $draft=$this->requestAs($member,'POST',$base.'draft-issues/',$create+['project_id'=>$project])->assertCreated()
            ->assertJsonPath('notify_ids.0',$lead[0])->json('id');
        $this->assertDatabaseHas('file_assets',['id'=>$id,'issue_id'=>null,'draft_issue_id'=>$draft]);
        $this->assertDatabaseMissing('notifications',['receiver_id'=>$lead[0]]);
        $this->requestAs($lead,'GET',$base.'draft-issues/'.$draft.'/')->assertNotFound();
        $this->requestAs($member,'GET',$base.'draft-issues/'.$draft.'/')->assertOk()->assertJsonPath('notify_ids.0',$lead[0]);
        $issue=$this->requestAs($member,'POST',$base.'draft-to-issue/'.$draft.'/',[])->assertCreated()->json('id');
        $this->assertDatabaseHas('file_assets',['id'=>$id,'issue_id'=>$issue,'draft_issue_id'=>null,'entity_type'=>'ISSUE_ATTACHMENT']);
        $this->assertDatabaseMissing('native_draft_recipients',['draft_id'=>$draft]);
        $this->assertSame(1,DB::table('notifications')->where('entity_identifier',$issue)->where('receiver_id',$lead[0])->count());
        $this->requestAs($member,'DELETE',$assets.$id.'/?unbound=1')->assertStatus(409);
        $this->requestAs($member,'POST',$projectApi.'issues/',$create)->assertBadRequest();
        $this->assertSame(1,DB::table('issues')->where('name','Draft review')->count());
    }
    public function test_edit_binds_only_the_editors_completed_upload_and_rolls_back_changes_on_failure(): void
    {
        $owner = $this->actor('editor@example.test');
        $peer = $this->actor('peer@example.test');
        $workspace = $this->requestAs($owner,'POST','/api/workspaces/',['name'=>'Edit','slug'=>'edit-test'])->assertCreated()->json('id');
        Workspaces::addMember($workspace,$peer[0],15,$owner[0]);
        $project = $this->requestAs($owner,'POST','/api/workspaces/edit-test/projects/',['name'=>'Edit','identifier'=>'EDT'])->assertCreated()->json('id');
        $projectApi = '/api/workspaces/edit-test/projects/'.$project.'/';
        $this->requestAs($owner,'POST',$projectApi.'members/',['members'=>[['member_id'=>$peer[0],'role'=>15]]])->assertSuccessful();
        $issue = $this->requestAs($owner,'POST',$projectApi.'issues/',['name'=>'Original'])->assertCreated()->json('id');
        $path = $projectApi.'issues/'.$issue.'/';
        $assets = '/api/assets/v2/workspaces/edit-test/projects/'.$project.'/';
        $grant = $this->requestAs($peer,'POST',$assets,['entity_type'=>'ISSUE_ATTACHMENT','name'=>'edit.txt','type'=>'text/plain','size'=>7])->assertOk()->json();
        $id = $grant['asset_id'];
        $patch = ['attachment_ids'=>[$id], 'name'=>'Edited'];
        $this->requestAs($peer,'PATCH',$path,$patch)->assertBadRequest();
        $this->call('POST',$grant['upload_data']['url'],$grant['upload_data']['fields'],[],['file'=>UploadedFile::fake()->createWithContent('edit.txt','editing')])->assertNoContent();
        $this->requestAs($peer,'PATCH',$assets.$id.'/')->assertNoContent();
        $this->requestAs($owner,'PATCH',$path,$patch)->assertBadRequest();
        $this->assertDatabaseHas('issues',['id'=>$issue,'name'=>'Original']);
        $this->requestAs($peer,'PATCH',$path,$patch)->assertNoContent();
        $this->assertDatabaseHas('file_assets',['id'=>$id,'issue_id'=>$issue]);
        $this->requestAs($peer,'PATCH',$path,$patch)->assertNoContent();
        $this->assertSame(1, DB::table('issue_activities')->where('field','attachment')->where('new_identifier',$id)->count());
    }

    public function test_restored_comment_images_across_editor_formats_use_their_scoped_byte_route(): void
    {
        $lead = $this->actor('image-reader@example.test');
        $ws = $this->requestAs($lead,'POST','/api/workspaces/',['name'=>'Manuals','slug'=>'manuals'])->assertCreated()->json('id');
        $base = '/api/workspaces/manuals/projects/';
        $project = $this->requestAs($lead,'POST',$base,['name'=>'Design','identifier'=>'DES'])->assertCreated()->json('id');
        $issue = $this->requestAs($lead,'POST',$base.$project.'/issues/',['name'=>'Image review'])->assertCreated()->json('id');
        $path = $base.$project.'/issues/'.$issue.'/comments/';
        $comment = $this->requestAs($lead,'POST',$path,['comment_html'=>'<p>写真</p>'])->assertCreated()->json('id');
        $assets='/api/assets/v2/workspaces/manuals/projects/'.$project.'/';
        $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a+C8AAAAASUVORK5CYII=');
        $grant=$this->requestAs($lead,'POST',$assets,['entity_type'=>'COMMENT_DESCRIPTION','entity_identifier'=>$comment,'name'=>'pixel.png','type'=>'image/png','size'=>strlen($png)])->assertOk();
        $id=$grant->json('asset_id');
        $upload=$grant->json('upload_data');
        $this->call('POST',$upload['url'],$upload['fields'],[],['file'=>UploadedFile::fake()->createWithContent('pixel.png',$png)])->assertNoContent();
        $this->requestAs($lead,'PATCH',$assets.$id.'/')->assertNoContent();
        $old='<p>写真</p><image-component src="'.$id.'" alt="図"></image-component>';
        DB::table('issue_comments')->where('id',$comment)->update(['comment_html'=>$old]);
        $row=$this->requestAs($lead,'GET',$path.$comment.'/')->assertOk()->assertJsonPath('mayEdit',false)->json();
        $this->assertStringContainsString('src="'.$assets.$id.'/"',$row['comment_html']);
        $this->assertDatabaseHas('issue_comments',['id'=>$comment,'comment_html'=>$old]);
        $this->requestAs($lead,'POST',$path,['comment_html'=>'<p>別の投稿</p><img src="'.$assets.$id.'/">'])->assertBadRequest();
        $this->assertSame(1,DB::table('issue_comments')->where('issue_id',$issue)->count());
    }

}
