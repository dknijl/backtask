<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

final class ExternalAssetTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_personal_server_and_client_upload_aliases_confirm_and_delete_only_own_image(): void
    {
        $owner=$this->actor('user-api-profile@example.test');
        $other=$this->actor('other-api-profile@example.test');
        $ownerKey=$this->requestAs($owner,'POST','/api/users/api-tokens/',[])->json('token');
        $otherKey=$this->requestAs($other,'POST','/api/users/api-tokens/',[])->json('token');
        $api='/api/v1/assets/user-assets/';
        $bytes=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j908AAAAASUVORK5CYII=');
        $call=function($key,$method,$path,$data=[]) {
            $this->refreshApplication();
            return $this->call($method,$path,$data,[],[],['HTTP_X_API_KEY'=>$key,'HTTP_ACCEPT'=>'application/json']);
        };
        foreach (['','server/'] as $suffix) {
            $grant=$call($ownerKey,'POST',$api.$suffix,['name'=>'avatar.png','type'=>'image/png','size'=>strlen($bytes),'entity_type'=>'USER_AVATAR'])->assertOk()->json();
            $detail=$api.$grant['asset_id'].'/'.$suffix;
            $call($otherKey,'PATCH',$detail)->assertNotFound();
            $this->call('POST',$grant['upload_data']['url'],$grant['upload_data']['fields'],[],['file'=>UploadedFile::fake()->createWithContent('avatar.png',$bytes)])->assertNoContent();
            $call($ownerKey,'PATCH',$detail)->assertNoContent();
            $url=$this->get($grant['asset_url'])->assertRedirect()->headers->get('Location');
            $this->get($url)->assertHeader('Content-Type','image/png')->assertStreamedContent($bytes);
            $call($otherKey,'DELETE',$detail)->assertNotFound();
            $call($ownerKey,'DELETE',$detail)->assertNoContent();
            $this->get($url)->assertNotFound();
        }
    }

    public function test_both_external_attachment_aliases_generic_dedup_and_token_revocation(): void
    {
        $admin=$this->actor('api-file-owner@example.test');$writer=$this->actor('api-file-writer@example.test');
        $workspace=$this->requestAs($admin,'POST','/api/workspaces/',['slug'=>'api-file','name'=>'API'])->json('id');
        $project=$this->requestAs($admin,'POST','/api/workspaces/api-file/projects/',['name'=>'API','identifier'=>'API'])->json('id');
        Workspaces::addMember($workspace,$writer[0],15,$admin[0]);Projects::addMember($workspace,$project,$writer[0],15,$admin[0]);
        $issue=$this->requestAs($admin,'POST',"/api/workspaces/api-file/projects/$project/issues/",['name'=>'Attachment'])->json('id');
        $key=$this->requestAs($writer,'POST','/api/users/api-tokens/',['label'=>'asset test'])->json();
        $call=function ($method,$url,$data=[]) use ($key) {
            $this->refreshApplication();
            return $this->call($method,$url,$data,[],[],['HTTP_X_API_KEY'=>$key['token'],'HTTP_ACCEPT'=>'application/json']);
        };
        $generic='/api/v1/workspaces/api-file/assets/';
        $attachment="/api/v1/workspaces/api-file/projects/$project/issues/$issue/issue-attachments/";
        $other="/api/v1/workspaces/api-file/projects/$project/work-items/$issue/attachments/";
        $bytes='本物の添付ファイル';$input=['name'=>'memo.txt','type'=>'text/plain','size'=>strlen($bytes),'external_id'=>'item-21','external_source'=>'fixture'];
        foreach ([$generic,$attachment] as $path) {
            $data=$input+['project_id'=>$project];
            $issueFile=$path===$attachment;
            $result=$call('POST',$path,$data)->assertOk()->json();
            $id=$result['asset_id'];
            $call('POST',$path,$data)->assertStatus(409);
            $call('GET',$path.$id.'/')->assertBadRequest();
            $this->call('POST',$result['upload_data']['url'],$result['upload_data']['fields'],[],['file'=>UploadedFile::fake()->createWithContent('memo.txt',$bytes)])->assertNoContent();
            $call('PATCH',$path.$id.'/', ['is_uploaded'=>true])->assertNoContent();
            if ($issueFile) {
                $call('GET',$other)->assertJsonPath('0.id',$id);
                $url=$call('GET',$other.$id.'/')->assertRedirect()->headers->get('Location');
            } else {
                $url=$call('GET',$generic.$id.'/')->assertJsonPath('asset_name','memo.txt')->json('asset_url');
            }
            $this->get($url)->assertOk()->assertStreamedContent($bytes);
            if (!$issueFile) {
                $scoped = "/api/assets/v2/workspaces/api-file/projects/$project/$id/";
                $restore = "/api/assets/v2/workspaces/api-file/restore/$id/";
                $this->requestAs($admin, 'GET', $scoped)->assertForbidden();
                $this->requestAs($admin, 'DELETE', $scoped)->assertNoContent();
                $this->get($url)->assertNotFound();
                $this->requestAs($admin, 'POST', $restore)->assertNoContent();
                $this->get($url)->assertStreamedContent($bytes);
            }
        }
        DB::table('project_members')->where('project_id',$project)->where('member_id',$writer[0])->update(['is_active'=>false]);
        $this->get($url)->assertForbidden();
        $call('DELETE',$other.$id.'/')->assertForbidden();
        DB::table('project_members')->where('project_id',$project)->where('member_id',$writer[0])->update(['is_active'=>true]);
        $this->get($url)->assertOk();
        $this->requestAs($writer,'DELETE','/api/users/api-tokens/'.$key['id'].'/')->assertNoContent();
        $this->get($url)->assertForbidden();
    }
}
