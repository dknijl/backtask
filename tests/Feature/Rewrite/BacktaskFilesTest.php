<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class BacktaskFilesTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_folder_collision_moves_bytes_and_revocation(): void
    {
        $owner = $this->actor('file-owner@example.test');
        $guest = $this->actor('file-reader@example.test');
        $ws = $this->requestAs($owner,'POST','/api/workspaces/',['name'=>'Files','slug'=>'files-test'])->assertCreated()->json('id');
        $prefix = '/api/workspaces/files-test/';
        $project = $this->requestAs($owner,'POST',$prefix.'projects/',['name'=>'Files','identifier'=>'FILE'])->assertCreated()->json('id');
        $other = $this->requestAs($owner,'POST',$prefix.'projects/',['name'=>'Other','identifier'=>'OTHER'])->assertCreated()->json('id');
        $base = $prefix.'projects/'.$project.'/shared-files/';
        $this->requestAs($owner,'PATCH',$prefix.'backtask-mode/',['enabled'=>false])->assertOk();
        $this->requestAs($owner,'GET',$base)->assertNotFound();
        $this->requestAs($owner,'PATCH',$prefix.'backtask-mode/',['enabled'=>true])->assertOk();
        Workspaces::addMember($ws,$guest[0],5,$owner[0]);
        Projects::addMember($ws,$project,$guest[0],20,$owner[0]);
        $this->requestAs($guest,'POST',$base,['kind'=>'folder','name'=>'no'])->assertForbidden();
        $root = $this->requestAs($owner,'POST',$base,['kind'=>'folder','name'=>'資料'])->assertCreated()->json('id');
        $child = $this->requestAs($owner,'POST',$base,['kind'=>'folder','name'=>'Sub','parent'=>$root])->assertCreated()->json('id');
        $this->requestAs($owner,'POST',$base,['kind'=>'folder','name'=>'sub','parent'=>$root])->assertConflict();
        $this->requestAs($owner,'PATCH',$base.$root,['parent'=>$child])->assertConflict();
        $foreign = $this->requestAs($owner,'POST',$prefix.'projects/'.$other.'/shared-files/',['kind'=>'folder','name'=>'Other'])->assertCreated()->json('id');
        $this->requestAs($owner,'PATCH',$base.$root,['parent'=>$foreign])->assertNotFound();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jGN0AAAAASUVORK5CYII=');
        $file = UploadedFile::fake()->createWithContent('図.png',$png);
        $this->refreshApplication();
        $id = $this->call('POST',$base,['kind'=>'file','parent'=>$child],$owner[1],['file'=>$file],['HTTP_X_CSRFTOKEN'=>$owner[2],'HTTP_ACCEPT'=>'application/json'])->assertCreated()->json('id');
        $this->requestAs($owner,'GET',$base.'?parent='.$child.'&q='.rawurlencode('図'))->assertJsonPath('items.0.name','図.png')->assertJsonPath('used_bytes',strlen($png))->assertJsonPath('breadcrumbs.1.id',$child);
        $issue = $this->requestAs($owner,'POST',$prefix.'projects/'.$project.'/issues/',['name'=>'Member-only work'])->assertCreated()->json('id');
        $this->requestAs($owner,'PATCH',$base.$id,['issue'=>$issue])->assertOk();
        $this->requestAs($owner,'GET',$base.'?parent='.$child)->assertJsonPath('items.0.issue.name','Member-only work');
        DB::table('projects')->where('id',$project)->update(['guest_view_all_features'=>false]);
        $this->requestAs($guest,'GET',$base.'?parent='.$child)->assertJsonPath('items.0.issue',null)->assertDontSee($issue);
        $download = $this->requestAs($guest,'GET',$base.$id.'/content/')->assertOk()->assertHeader('content-type','image/png');
        self::assertSame($png,$download->streamedContent());
        $this->requestAs($owner,'PATCH',$base.$id,['parent'=>$root,'name'=>'Photo.png'])->assertOk();
        $this->requestAs($owner,'DELETE',$base.$root)->assertConflict();
        DB::table('project_members')->where('project_id',$project)->where('member_id',$guest[0])->update(['is_active'=>false]);
        $this->requestAs($guest,'GET',$base.$id.'/content/')->assertForbidden();
        $this->requestAs($owner,'DELETE',$base.$root.'?recursive=1')->assertNoContent();
        $this->requestAs($owner,'GET',$base.$id.'/content/')->assertNotFound();
        $this->artisan('queue:work',['connection'=>'database','--queue'=>'domain','--stop-when-empty'=>true,'--sleep'=>0,'--memory'=>512])->assertSuccessful();
        self::assertFalse(Storage::disk('assets')->exists('backtask/files/'.$project.'/'.$id));
    }
}
