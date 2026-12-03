<?php
namespace Tests\Feature\Rewrite;

use App\Workspaces\Workspaces;
use App\Workspaces\Projects;

final class BacktaskTransferTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_copy_move_restore_and_old_keys_recheck_both_project_memberships():void
    {
        $admin=$this->actor('move-admin@example.test');$member=$this->actor('move-member@example.test');
        $workspace=$this->requestAs($admin,'POST','/api/workspaces/',['name'=>'Move','slug'=>'move'])->json('id');
        $base='/api/workspaces/move/';
        $this->requestAs($admin,'PATCH',$base.'backtask-mode/',['enabled'=>true])->assertOk();
        $source=$this->requestAs($admin,'POST',$base.'projects/',['name'=>'Source','identifier'=>'SRC'])->json('id');
        $dest=$this->requestAs($admin,'POST',$base.'projects/',['name'=>'Dest','identifier'=>'DST'])->json('id');
        Workspaces::addMember($workspace,$member[0],15,$admin[0]);Projects::addMember($workspace,$source,$member[0],15,$admin[0]);
        $api=$base.'projects/'.$source.'/';$to=$base.'projects/'.$dest.'/';
        $item=$this->requestAs($admin,'POST',$api.'issues/',['name'=>'搬送','priority'=>'high'])->json();
        $route=$api.'issue-actions/'.$item['id'].'/';
        $bytes = "private fixture\x00\xff";
        $grant = $this->requestAs($admin, 'POST', '/api/assets/v2/workspaces/move/projects/'.$source.'/issues/'.$item['id'].'/attachments/',
            ['name'=>'issue.bin', 'type'=>'application/octet-stream', 'size'=>strlen($bytes)])->assertOk()->json();
        $upload = $grant['upload_data'];
        $this->call('POST', $upload['url'], $upload['fields'], [], ['file'=>\Illuminate\Http\UploadedFile::fake()->createWithContent('issue.bin', $bytes)])->assertNoContent();
        $this->requestAs($admin, 'PATCH', $grant['asset_url'])->assertNoContent();
        $copy=$this->requestAs($member,'POST',$route.'duplicate/',['name'=>'独立コピー'])->assertCreated()->json();
        $this->assertNotSame($item['id'],$copy['id']);
        $copied = $this->requestAs($member,'GET','/api/assets/v2/workspaces/move/projects/'.$source.'/issues/'.$copy['id'].'/attachments/')
            ->assertOk()->assertJsonCount(1)->json('0');
        $this->assertNotSame($copied['id'], $grant['asset_id']);
        $location=$this->requestAs($member,'GET',$copied['asset_url'])->assertRedirect()->headers->get('Location');
        $this->requestAs($member,'GET',$location)->assertOk()->assertStreamedContent($bytes);
        $this->requestAs($admin,'POST',$api.'issues/'.$item['id'].'/comments/',['comment_html'=>'<p>引継ぎ</p>'])->assertCreated();
        $payload=['destination'=>$dest];
        $this->requestAs($member,'POST',$route.'move-preview/',$payload)->assertForbidden();
        $preview=$this->requestAs($admin,'POST',$route.'move-preview/',$payload)->assertOk()->assertJsonPath('comments',1)->assertJsonPath('files',1)->json();
        $this->requestAs($admin,'POST',$route.'move/',$payload+['token'=>$preview['token']])->assertOk()->assertJsonPath('url','/move/browse/DST-1/');
        $this->requestAs($admin,'GET','/move/browse/SRC-1/')->assertRedirect('/move/browse/DST-1');
        $this->requestAs($member,'GET','/move/browse/SRC-1/')->assertForbidden();
        $this->requestAs($member,'GET',$grant['asset_url'])->assertForbidden();
        $original = $this->requestAs($admin,'GET',$grant['asset_url'])->assertRedirect()->headers->get('Location');
        $this->requestAs($admin,'GET',$original)->assertOk()->assertStreamedContent($bytes);
        $this->requestAs($member,'GET',$location)->assertOk()->assertStreamedContent($bytes);
        $this->requestAs($admin,'GET',$to.'issues/'.$item['id'].'/comments/')->assertOk()->assertJsonPath('0.comment_stripped','引継ぎ');
        $this->requestAs($admin,'GET',$api.'issues/'.$item['id'].'/')->assertNotFound();
        $this->requestAs($admin,'DELETE',$to.'issues/'.$item['id'].'/')->assertNoContent();
        $this->requestAs($admin,'GET',$to.'issue-actions/trash/')->assertOk()->assertJsonPath('0.id',$item['id']);
        $this->requestAs($admin,'POST',$to.'issue-actions/'.$item['id'].'/restore/')->assertOk();
        $this->requestAs($admin,'GET',$to.'issues/'.$item['id'].'/')->assertOk()->assertJsonPath('priority','high');
    }
}
