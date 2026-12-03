<?php

namespace Tests\Feature\Rewrite;

use App\Auth\DjangoPassword;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

final class BacktaskWikiTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    private const PROJECT = '00000000-0000-0000-0000-000000000014';
    private const BASE = '/api/workspaces/rewrite-fixture/projects/'.self::PROJECT.'/wiki/';
    private array $owner;
    private array $guest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done'=>true]);
        DB::table('users')->where('email','guest@example.test')->update(['password'=>DjangoPassword::encode('synthetic-fixture-password')]);
        $this->owner=$this->loginFixtureAccount('owner@example.test');
        $this->guest=$this->loginFixtureAccount('guest@example.test');
    }

    private function send(string $method,string $path,array $fields=[],?array $account=null,array $files=[])
    {
        $this->refreshApplication();
        [$cookies,$token]=$account??$this->owner;
        return $this->call($method,self::BASE.$path,$fields,$cookies,$files,['HTTP_X_CSRFTOKEN'=>$token,'HTTP_ACCEPT'=>'application/json']);
    }

    private function setMode(bool $enabled): void
    {
        $workspace = DB::table('projects')->where('id',self::PROJECT)->value('workspace_id');
        DB::table('backtask_workspace_modes')->updateOrInsert(['workspace_id'=>$workspace],['enabled'=>$enabled]);
    }

    public function test_independent_versioned_pages_search_move_trash_restore_and_project_access(): void
    {
        $this->setMode(false);
        $this->send('GET','')->assertNotFound();
        $this->setMode(true);
        $this->send('GET','')->assertOk()->assertJsonCount(0,'pages');
        $root = $this->send('POST','',['title'=>'運用','body'=>"# 手順\n\n初版",'tags'=>['運用']])->assertCreated()
            ->assertJsonPath('version',1)->assertJsonPath('headings.0.text','手順')->json('id');
        $child = $this->send('POST','',['title'=>'環境','body'=>'環境設定','parent_id'=>$root])->assertCreated()->json('id');
        $private = $this->send('POST','',['title'=>'機密','body'=>'総会資料','visibility'=>'private'])->assertCreated()->json('id');
        $this->send('PATCH',$root.'/', ['base_version'=>1,'parent_id'=>$child])->assertStatus(400);
        $this->send('PATCH',$child.'/', ['base_version'=>1,'parent_id'=>$private])->assertStatus(400);
        $this->send('GET','?q='.urlencode('総会'), [], $this->guest)->assertOk()->assertJsonCount(0,'pages');
        $this->send('GET',$private.'/', [], $this->guest)->assertNotFound();
        $this->refreshApplication();
        $this->withoutVite();
        $this->call('GET','/rewrite-fixture/projects/'.self::PROJECT.'/wiki/'.$private.'/',[],$this->guest[0])
            ->assertNotFound()->assertDontSee('総会資料');
        $this->send('GET',$root.'/', [], $this->guest)->assertOk()->assertJsonPath('may_edit',false);
        $this->send('PATCH',$root.'/', ['base_version'=>1,'title'=>'不可'],$this->guest)->assertForbidden();
        $this->send('PATCH',$root.'/', ['base_version'=>1,'title'=>'運用手順','body'=>"# 手順\n\n第二版"])->assertOk()->assertJsonPath('version',2);
        $this->send('PATCH',$root.'/', ['base_version'=>1,'body'=>'競合'])->assertStatus(409)->assertJsonPath('current_version',2);
        $this->send('GET','?tag='.urlencode('運用'))->assertOk()->assertJsonPath('pages.0.id',$root)->assertJsonCount(1,'pages');
        $this->send('GET',$root.'/versions/')->assertOk()->assertJsonPath('0.version',2)->assertJsonPath('1.title','運用');
        $this->send('GET',$root.'/diff/?from=1&to=2')->assertOk()->assertJsonFragment(['kind'=>'added','text'=>'第二版']);
        $this->send('POST',$root.'/versions/1/restore/',['base_version'=>2])->assertOk()->assertJsonPath('version',3)->assertJsonPath('title','運用');
        $this->send('DELETE',$root.'/', ['base_version'=>3])->assertStatus(409);
        $this->send('PATCH',$child.'/', ['base_version'=>1,'parent_id'=>null])->assertOk();
        $this->send('DELETE',$root.'/', ['base_version'=>3])->assertNoContent();
        $this->send('GET',$root.'/')->assertNotFound();
        $this->send('GET','?deleted=1')->assertJsonPath('pages.0.id',$root);
        $this->send('POST',$root.'/restore/', ['base_version'=>4])->assertOk()->assertJsonPath('version',5);
        $this->send('GET',$root.'/')->assertOk();
        $this->send('GET','')->assertJsonPath('recent.0.id',$root);
        $this->assertSame(0,DB::table('pages')->where('id',$root)->count());
        DB::table('project_members')->where('project_id',self::PROJECT)->where('member_id',DB::table('users')->where('email','guest@example.test')->value('id'))->update(['is_active'=>false]);
        $this->send('GET',$root.'/', [], $this->guest)->assertForbidden();
    }

    public function test_enabling_mode_requires_version_storage_and_keeps_markdown_indentation(): void
    {
        $route='/api/workspaces/rewrite-fixture/backtask-mode/';
        [$cookies,$csrf]=$this->owner;
        $headers=['HTTP_X_CSRFTOKEN'=>$csrf,'HTTP_ACCEPT'=>'application/json'];
        $this->refreshApplication();
        $this->call('PATCH',$route,['enabled'=>true],$cookies,[],$headers)->assertOk();
        $markdown="    echo example

本文  
次行
";
        $this->send('POST','',['title'=>'整形','body'=>$markdown])->assertCreated()->assertJsonPath('body',$markdown);
        $this->call('PATCH',$route,['enabled'=>false],$cookies,[],$headers)->assertOk();
        \Illuminate\Support\Facades\Schema::drop('backtask_wiki_versions');
        $this->call('PATCH',$route,['enabled'=>true],$cookies,[],$headers)->assertStatus(503)->assertJsonPath('error','wiki_history_unavailable');
        $this->assertFalse((bool)DB::table('backtask_workspace_modes')->value('enabled'));
    }

    private function png(): string
    {
        $image=imagecreatetruecolor(5,3);
        imagefill($image,0,0,imagecolorallocate($image,80,120,255));
        ob_start();
        imagepng($image);
        return ob_get_clean();
    }

    public function test_markdown_image_pdf_private_history_and_immediate_revocation(): void
    {
        $this->setMode(true);
        $id=$this->send('POST','',['title'=>'図解','body'=>'組織内のみ','visibility'=>'private'])->assertCreated()->json('id');
        $public=$this->send('POST','',['title'=>'紹介','body'=>'次版'])->assertCreated()->json('id');
        $base='/rewrite-fixture/projects/'.self::PROJECT.'/wiki/';
        $this->send('GET','links/?q='.urlencode('図解'),[],$this->guest)->assertOk()->assertJsonCount(0,'pages');
        $image=$this->png();
        $file=$this->send('POST',$id.'/attachments/',[],null,['file'=>UploadedFile::fake()->createWithContent('案内地図.png',$image)])
            ->assertCreated()->assertJsonPath('size',strlen($image))->assertJsonPath('mime_type','image/png')->json();
        $path=$id.'/attachments/'.$file['id'].'/';
        $this->assertSame($image,$this->send('GET',$path)->assertOk()->assertHeader('Content-Type','image/png')->streamedContent());
        $this->send('GET',$path,[],$this->guest)->assertNotFound();
        $this->send('GET',$public.'/attachments/'.$file['id'].'/')->assertNotFound();
        $issue=DB::table('issues')->where('project_id',self::PROJECT)->where('is_draft',false)->whereNull('deleted_at')->firstOrFail(['id','name']);
        $issueUrl=dirname(rtrim($base,'/')).'/issues/'.$issue->id.'/';
        $link=$this->send('POST','preview/',['body'=>'[参考課題]('.$issueUrl.')'])->assertOk();
        $link->assertJsonPath('links.0.title',$issue->name);
        $body="# 入門\n\n## 用語\n\n![案内](".$file['url'].")\n\n[紹介](".$base.$public."/)\n\n<script>alert(1)</script>";
        $detail=$this->send('PATCH',$id.'/', ['base_version'=>1,'visibility'=>'project','body'=>$body])->assertOk()
            ->assertJsonPath('may_change_visibility',true)->assertJsonPath('links.0.id',$public)->assertJsonPath('headings.1.level',2)->json();
        $this->assertStringNotContainsString('<script',$detail['html']);
        $this->assertStringContainsString('heading-入門',$detail['html']);
        $this->assertStringContainsString($file['url'],$detail['html']);
        $this->send('GET',$id.'/versions/',[],$this->guest)->assertJsonCount(1)->assertJsonMissing(['body'=>'組織内のみ']);
        $this->send('GET',$id.'/versions/1/',[],$this->guest)->assertNotFound();
        $this->send('GET',$id.'/diff/?from=1&to=2',[],$this->guest)->assertNotFound();
        $this->send('GET',$id.'/attachments/',[],$this->guest)->assertOk()->assertJsonPath('0.id',$file['id']);
        $this->assertSame($image,$this->send('GET',$path.'?download=1',[],$this->guest)->assertOk()->streamedContent());
        $pdf=$this->send('GET',$id.'/pdf/',[],$this->guest)->assertOk()->assertHeader('Content-Type','application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-',$pdf);
        $this->assertStringContainsString('/Subtype /Image',$pdf);
        $this->assertStringContainsString('/URI',$pdf);
        $this->send('POST',$id.'/attachments/',[],$this->guest,['file'=>UploadedFile::fake()->createWithContent('x.png',$image)])->assertForbidden();
        $this->send('DELETE',$path,[],$this->guest)->assertForbidden();
        $this->send('DELETE',$path)->assertNoContent();
        $this->send('GET',$path)->assertNotFound();
        $this->send('GET',$id.'/pdf/')->assertUnprocessable();
        $this->send('PATCH',$id.'/', ['base_version'=>2,'body'=>'出版'])->assertOk();
        $this->send('GET',$id.'/pdf/')->assertOk();
        DB::table('workspace_members')->where('member_id',DB::table('users')->where('email','guest@example.test')->value('id'))->update(['is_active'=>false]);
        $this->send('GET',$id.'/pdf/',[],$this->guest)->assertForbidden();
        $this->send('GET',$path,[],$this->guest)->assertForbidden();
    }

    public function test_watching_stars_notification_recipients_and_cancellation_before_delivery(): void
    {
        $this->setMode(true);
        $id=$this->send('POST','',['title'=>'配信','body'=>'お知らせ','notify'=>true])->assertCreated()->json('id');
        $guest=DB::table('users')->where('email','guest@example.test')->value('id');
        $receipt=fn(int $version)=>DB::table('backtask_wiki_deliveries')->where(['page_id'=>$id,'user_id'=>$guest,'version'=>$version])->firstOrFail();
        $first=$receipt(1);
        $message=\App\Backtask\WikiMail::message($first);
        $this->assertSame('guest@example.test',$message['to']);
        $this->assertStringContainsString($id,$message['url']);
        $this->assertSame('queued',$first->state);
        $this->send('PUT',$id.'/preferences/', ['starred'=>true,'watching'=>true],$this->guest)->assertOk()->assertJsonPath('watching',true);
        $this->send('GET','',[],$this->guest)->assertOk()->assertJsonPath('pages.0.starred',true);
        $this->send('GET',$id.'/')->assertJsonPath('starred',false);
        $this->send('PATCH',$id.'/', ['base_version'=>1,'title'=>'更新のお知らせ'])->assertOk();
        $second=$receipt(2);
        $this->assertFalse((bool)$second->explicit);
        $this->send('PUT',$id.'/preferences/', ['starred'=>false,'watching'=>false],$this->guest)->assertOk();
        (new \App\Backtask\SendWikiMail($second->id))->handle();
        $this->assertSame('obsolete',$receipt(2)->state);
        $this->send('PATCH',$id.'/', ['base_version'=>2,'body'=>'第3版'])->assertOk();
        $this->assertFalse(DB::table('backtask_wiki_deliveries')->where(['page_id'=>$id,'version'=>3,'user_id'=>$guest])->exists());
        if ($port=getenv('PLANE_TEST_WIKI_SMTP_PORT')) {
            config(['plane_mail.use_instance_settings'=>false,'plane_mail.defaults.EMAIL_HOST'=>'127.0.0.1',
                'plane_mail.defaults.EMAIL_PORT'=>(int)$port,'plane_mail.defaults.EMAIL_USE_TLS'=>'0','plane_mail.defaults.EMAIL_USE_SSL'=>'0']);
            (new \App\Backtask\SendWikiMail($first->id))->handle();
            $this->assertSame('sent',$receipt(1)->state);
            (new \App\Backtask\SendWikiMail($first->id))->handle();
        }
        $this->send('PATCH',$id.'/', ['base_version'=>3,'visibility'=>'private','notify'=>true])->assertOk();
        $this->assertNull(\App\Backtask\WikiMail::message($first));
        $this->assertFalse(DB::table('backtask_wiki_deliveries')->where(['page_id'=>$id,'version'=>4])->exists());
    }

    public function test_manifest_dry_run_scoped_mapping_partial_failure_replay_and_retry(): void
    {
        $this->setMode(true);
        $manifest=['source'=>'backlog-export','dry_run'=>true,'pages'=>[
            ['source_id'=>'child','parent_source_id'=>'home','title'=>'子','body'=>'[移行前](wiki:home)'],
            ['source_id'=>'home','title'=>'手順','body'=>"![図](attachment:map)\n\n[先](wiki:child)",'tags'=>['説明'],
                'versions'=>[['title'=>'初版','body'=>'過去','created_at'=>'2020-06-01T10:00:00Z','author'=>'元の著者']],
                'attachments'=>[['source_id'=>'map','name'=>'地図.png','content_base64'=>base64_encode($this->png())]]],
            ['source_id'=>'broken','title'=>'要修正','body'=>'[不明](wiki:unavailable)','attachments'=>[['source_id'=>'bad','name'=>'x.bin','content_base64'=>'$$']]],
        ]];
        $this->send('POST','import/',$manifest,$this->guest)->assertForbidden();
        $report=$this->send('POST','import/',$manifest)->assertOk()->assertJsonPath('totals.pages',2)->assertJsonPath('totals.failed',1)
            ->assertJsonPath('totals.images',1)->assertJsonPath('totals.attachments',1)->assertJsonPath('totals.versions',3)->assertJsonPath('totals.links',3)->json();
        $this->assertSame(0,DB::table('backtask_wiki_pages')->count());
        $this->assertSame(0,DB::table('backtask_wiki_versions')->count());
        $planned=collect($report['results'])->keyBy('source_id');
        $manifest['dry_run']=false;
        $actual=collect($this->send('POST','import/',$manifest)->assertOk()->assertJsonPath('totals.failed',1)->json('results'))->keyBy('source_id');
        $this->assertSame($planned['home']['id'],$actual['home']['id']);
        $home=$actual['home']['id'];
        $child=$actual['child']['id'];
        $this->send('GET',$child.'/')->assertOk()->assertJsonPath('parent_id',$home)->assertJsonPath('links.0.id',$home);
        $page=$this->send('GET',$home.'/')->assertOk()->assertJsonPath('links.0.id',$child)->assertJsonPath('version',2)->json();
        $this->assertStringContainsString($page['attachments'][0]['url'],$page['body']);
        $this->send('GET',$home.'/versions/')->assertJsonPath('1.body','過去')->assertJsonPath('1.created_at','2020-06-01T10:00:00.000000Z');
        $this->send('POST','import/',$manifest)->assertOk()->assertJsonFragment(['status'=>'existing']);
        $manifest['pages'][2]['attachments'][0]['content_base64']=base64_encode('recovered');
        $manifest['retry_only']=['broken'];
        $retry=$this->send('POST','import/',$manifest)->assertOk()->assertJsonCount(1,'results')->assertJsonPath('results.0.source_id','broken')
            ->assertJsonPath('results.0.status','imported')->assertJsonPath('totals.failed',0)->json();
        $this->assertNotEmpty($retry['results'][0]['warnings']);
        $this->assertSame(3,DB::table('backtask_wiki_pages')->count());
        $this->assertSame(2,DB::table('backtask_wiki_attachments')->count());
        $manifest['pages']=[['source_id'=>'a','title'=>'a','body'=>'a','parent_source_id'=>'b'],['source_id'=>'b','title'=>'b','body'=>'b','parent_source_id'=>'a']];
        unset($manifest['retry_only']);
        $this->send('POST','import/',$manifest)->assertOk()->assertJsonPath('totals.failed',2);
        $this->assertSame(3,DB::table('backtask_wiki_pages')->count());
    }
}
