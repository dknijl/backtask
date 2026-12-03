<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class LegacyFileAssetTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_legacy_upload_metadata_private_bytes_delete_restore_and_independent_copy(): void
    {
        $owner=$this->actor('asset-owner@example.test');
        $other=$this->actor('other-owner@example.test');
        $ws=$this->requestAs($owner,'POST','/api/workspaces/',['slug'=>'files','name'=>'Files'])->assertCreated()->json('id');
        $project=$this->requestAs($owner,'POST','/api/workspaces/files/projects/',['name'=>'Project','identifier'=>'FILE'])->assertCreated()->json('id');
        $issue=$this->requestAs($owner,'POST','/api/workspaces/files/projects/'.$project.'/issues/',['name'=>'資料'])->assertCreated()->json('id');
        $data='プライベートな添付資料';
        foreach (['workspace','user','issue'] as $kind) {
            $path=match ($kind) {
                'workspace'=>'/api/workspaces/files/file-assets/',
                'user'=>'/api/users/file-assets/',
                default=>"/api/workspaces/files/projects/$project/issues/$issue/issue-attachments/",
            };
            $this->refreshApplication();
            $rec=$this->call('POST',$path,['project'=>'forged','entity_type'=>'WORKSPACE_LOGO','size'=>10000,'csrfmiddlewaretoken'=>$owner[2],
                'attributes'=>json_encode(['name'=>'資料.txt','type'=>'text/plain'])],$owner[1],
                ['asset'=>UploadedFile::fake()->createWithContent('資料.txt',$data)])->assertCreated()->json();
            $asset=DB::table('file_assets')->find($rec['id']);
            self::assertSame(strlen($data),(int)$asset->size);
            self::assertSame($data,Storage::disk('assets')->get($asset->asset));
            self::assertSame($kind==='issue'?'ISSUE_ATTACHMENT':null,$asset->entity_type);
            if ($kind==='issue') {
                $this->requestAs($owner,'GET',$path)->assertJsonPath('0.id',$asset->id);
                $copy=$this->requestAs($owner,'POST','/api/assets/v2/workspaces/files/duplicate-assets/'.$asset->id.'/',
                    ['entity_type'=>'ISSUE_ATTACHMENT','entity_id'=>$issue,'project_id'=>$project])->assertOk()->json('asset_id');
                $clone=DB::table('file_assets')->find($copy);
                self::assertNotSame($asset->asset,$clone->asset);
                $this->requestAs($owner,'DELETE',$path.$asset->id.'/')->assertNoContent();
                $this->artisan('queue:work',['connection'=>'database','--queue'=>'domain','--stop-when-empty'=>true,'--sleep'=>0,'--memory'=>1024])->assertSuccessful();
                self::assertFalse(Storage::disk('assets')->exists($asset->asset));
                self::assertSame($data,Storage::disk('assets')->get($clone->asset));
            } else {
                $key=rawurlencode(basename($asset->asset));
                $meta=$kind==='user'?"/api/users/file-assets/$key/":"/api/workspaces/file-assets/$ws/$key/";
                $row=$this->requestAs($owner,'GET',$meta)->assertJsonPath('status',true)->json('data.0');
                $this->requestAs($owner,'GET',$row['asset'])->assertStreamedContent($data);
                if ($kind==='workspace') {
                    $this->requestAs($other,'GET',$meta)->assertForbidden();
                    $this->requestAs($owner,'POST',$meta)->assertStatus(405);
                    $this->requestAs($owner,'DELETE',$meta)->assertNoContent();
                    $this->requestAs($owner,'GET',$row['asset'])->assertNotFound();
                    $this->requestAs($owner,'POST',$meta.'restore/')->assertNoContent();
                    $this->requestAs($owner,'GET',$row['asset'])->assertStreamedContent($data);
                } else {
                    $this->requestAs($other,'GET',$meta)->assertJsonPath('status',false);
                    $this->requestAs($owner,'DELETE',$meta)->assertNoContent();
                    $this->requestAs($owner,'GET',$row['asset'])->assertNotFound();
                }
            }
        }
    }
}
