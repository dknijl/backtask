<?php

namespace Tests\Feature\Rewrite;

use App\Auth\DjangoPassword;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

final class WikiDocumentTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;
    private const PROJECT='00000000-0000-0000-0000-000000000014';
    private const WIKI='/api/workspaces/rewrite-fixture/projects/'.self::PROJECT.'/wiki/';
    private const DOCS='/api/workspaces/rewrite-fixture/projects/'.self::PROJECT.'/pages/';

    public function test_private_wiki_copy_requires_current_preview_and_copies_bytes_content_and_identity(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done'=>true]);
        DB::table('projects')->where('id',self::PROJECT)->update(['page_view'=>true]);
        DB::table('backtask_workspace_modes')->insert(['workspace_id'=>DB::table('projects')->where('id',self::PROJECT)->value('workspace_id'),'enabled'=>true]);
        DB::table('users')->where('email','guest@example.test')->update(['password'=>DjangoPassword::encode('synthetic-fixture-password')]);
        $owner=$this->loginFixtureAccount('owner@example.test');
        $guest=$this->loginFixtureAccount('guest@example.test');
        $send=function(string $method,string $path,array $data=[],?array $session=null,array $files=[]) use($owner){
            $this->refreshApplication();[$cookies,$csrf]=$session??$owner;
            return $this->call($method,$path,$data,$cookies,$files,['HTTP_X_CSRFTOKEN'=>$csrf,'HTTP_ACCEPT'=>'application/json']);
        };
        $page=$send('POST',self::WIKI,['title'=>'テスト手順','body'=>'# 準備','visibility'=>'private'])->assertCreated()->json('id');
        $url=self::WIKI.$page.'/copy-document/';
        $preview=$send('POST',$url,['dry_run'=>true])->assertOk()->assertJsonPath('state','preview')->json();
        $this->assertDatabaseMissing('pages',['id'=>$preview['document_id']]);
        $send('POST',$url,['dry_run'=>true],$guest)->assertForbidden();
        $asset=$send('POST',self::WIKI.$page.'/attachments/',[],null,['file'=>UploadedFile::fake()->createWithContent('添付.txt','資料の内容')])->assertCreated()->json();
        $send('POST',$url,['dry_run'=>false,'proof'=>$preview['proof']])->assertConflict();
        $send('PATCH',self::WIKI.$page.'/', ['base_version'=>1,'body'=>"# 準備\n\n**試験**\n\n- 明細\n\n[添付](".$asset['url'].")"])->assertOk();
        $plan=$send('POST',$url,['dry_run'=>true])->assertOk()->assertJsonCount(1,'attachments')->json();
        $copy=$send('POST',$url,['dry_run'=>false,'proof'=>$plan['proof']])->assertCreated()->assertJsonPath('state','copied')->json('document_id');
        $doc=$send('GET',self::DOCS.$copy)->assertOk()->assertJsonPath('canonicalReady',true)->assertJsonPath('access',1)->json();
        $this->assertStringContainsString('<strong>試験</strong>',$doc['description_html']);
        $this->assertStringContainsString('添付',$doc['description_html']);
        $this->assertStringNotContainsString('/wiki/',$doc['description_html']);
        $send('GET',self::DOCS.$copy,[],$guest)->assertNotFound();
        $send('POST',$url,['dry_run'=>false,'proof'=>$plan['proof']])->assertOk()->assertJsonPath('state','existing')->assertJsonPath('document_id',$copy);
        $send('DELETE',self::WIKI.$page.'/attachments/'.$asset['id'].'/')->assertNoContent();
        $stored=DB::table('file_assets')->where('page_id',$copy)->firstOrFail();
        $this->assertSame('資料の内容',\Illuminate\Support\Facades\Storage::disk('assets')->get($stored->asset));
        $send('GET',self::WIKI.$page.'/')->assertOk()->assertJsonPath('version',2);
    }
}
