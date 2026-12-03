<?php

namespace Tests\Feature\Rewrite;

use App\AttachmentSearch\DocumentText;
use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Dompdf\Dompdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

final class AttachmentSearchTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_new_and_adopted_files_are_searchable_only_through_their_live_parent_grants(): void
    {
        $owner=$this->actor('search-owner@example.test');
        $guest=$this->actor('restricted@example.test');
        $outsider=$this->actor('outsider@example.test');
        $root='/api/workspaces/archives/';
        $ws=$this->requestAs($owner,'POST','/api/workspaces/',['slug'=>'archives','name'=>'Archives'])->assertCreated()->json('id');
        $project=$this->requestAs($owner,'POST',$root.'projects/',['name'=>'First','identifier'=>'FIRST'])->assertCreated()->json('id');
        $other=$this->requestAs($owner,'POST',$root.'projects/',['name'=>'Other','identifier'=>'OTHER'])->assertCreated()->json('id');
        Workspaces::addMember($ws,$guest[0],5,$owner[0]);
        Projects::addMember($ws,$project,$guest[0],5,$owner[0]);
        DB::table('projects')->where('id',$project)->update(['guest_view_all_features'=>false]);
        $api=$root.'projects/'.$project.'/';
        $issue=$this->requestAs($owner,'POST',$api.'issues/',['name'=>'Parent'])->assertCreated()->json('id');
        $wiki=$this->requestAs($owner,'POST',$api.'wiki/',['title'=>'Owner’s notes','visibility'=>'private'])->assertCreated()->json('id');
        $upload=function($url,$field,$name,$bytes,$data=[]) use($owner) {
            $this->refreshApplication();
            return $this->call('POST',$url,$data,$owner[1],[$field=>UploadedFile::fake()->createWithContent($name,$bytes)],
                ['HTTP_X_CSRFTOKEN'=>$owner[2],'HTTP_ACCEPT'=>'application/json'])->assertCreated()->json('id');
        };
        $body='検索印 桜前線の調査記録';
        $shared=$upload($api.'shared-files/','file','日誌.txt',$body,['kind'=>'file']);
        $item=$upload($api.'issues/'.$issue.'/issue-attachments/','asset','会議記録.txt',$body);
        $private=$upload($api.'wiki/'.$wiki.'/attachments/','file','機密.txt',$body);
        $foreign=$upload($root.'projects/'.$other.'/shared-files/','file','外部.txt',$body,['kind'=>'file']);
        $search=fn($actor,$word)=>$this->requestAs($actor,'GET',$root.'backtask-library/search/?'.http_build_query(['q'=>$word,'kind'=>'file']));
        $quick=fn($actor,$word)=>$this->requestAs($actor,'GET',$root.'search/?'.http_build_query(['search'=>$word,'entities'=>'file','project_id'=>$project]));
        $search($owner,'会議記録')->assertOk()->assertJsonPath('total',1)->assertJsonPath('results.0.id',$item);
        $search($owner,'桜前線')->assertJsonPath('total',0);
        $this->assertDatabaseHas('plane_issue_file_texts',['attachment_id'=>$item,'state'=>'pending']);
        // Simulate an adopted, already-uploaded asset with no derivative or outstanding job.
        DB::table('plane_issue_file_texts')->where('attachment_id',$item)->delete();
        DB::table(config('queue.connections.database.table'))->where('payload','like','%'.$item.'%')->delete();
        $this->artisan('plane:index-attachments')->expectsOutput('Queued 1 attachments.')->assertSuccessful();
        $this->artisan('plane:index-attachments')->expectsOutput('Queued 0 attachments.')->assertSuccessful();
        $this->artisan('queue:work',['connection'=>'database','--queue'=>'domain','--stop-when-empty'=>true,'--sleep'=>0,'--memory'=>1024])->assertSuccessful();
        $search($owner,'桜前線')->assertOk()->assertJsonPath('total',4);
        $results=collect($quick($owner,'桜前線')->assertOk()->assertJsonCount(3,'results.file')->json('results.file'))->keyBy('id');
        self::assertSame($body,$results[$private]['snippet']);
        self::assertStringContainsString('/wiki/'.$wiki.'/',$results[$private]['url']);
        self::assertStringContainsString('/issues/'.$issue.'/',$results[$item]['url']);
        self::assertStringContainsString('file='.$shared,$results[$shared]['url']);
        $search($guest,'桜前線')->assertJsonPath('total',1)->assertJsonPath('results.0.id',$shared)
            ->assertDontSee($private)->assertDontSee($foreign)->assertDontSee($item);
        $quick($guest,'機密')->assertJsonCount(0,'results.file');
        $search($outsider,'桜前線')->assertForbidden()->assertDontSee('検索印')->assertDontSee($shared);
        $this->requestAs($owner,'PATCH',$api.'wiki/'.$wiki.'/', ['base_version'=>1,'visibility'=>'project'])->assertOk();
        $quick($guest,'桜前線')->assertJsonCount(2,'results.file');
        $this->requestAs($owner,'DELETE',$api.'wiki/'.$wiki.'/attachments/'.$private.'/')->assertNoContent();
        $quick($owner,'機密')->assertJsonCount(0,'results.file');
        DB::table('project_members')->where('project_id',$project)->where('member_id',$guest[0])->update(['is_active'=>false]);
        $quick($guest,'桜前線')->assertOk()->assertJsonCount(0,'results.file')->assertDontSee('調査記録');
        $this->requestAs($owner,'PATCH',$root.'backtask-mode/',['enabled'=>false])->assertOk();
        $quick($owner,'桜前線')->assertJsonCount(1,'results.file')->assertJsonPath('results.file.0.id',$item);
        $this->requestAs($owner,'DELETE',$api.'issues/'.$issue.'/issue-attachments/'.$item.'/')->assertNoContent();
        $quick($owner,'桜前線')->assertJsonCount(0,'results.file')->assertDontSee('調査記録');
    }

    public function test_document_attachments_follow_current_page_visibility_and_authorized_project_links_in_both_modes(): void
    {
        $owner=$this->actor('page-search-owner@example.test');
        $member=$this->actor('page-search-member@example.test');
        $guest=$this->actor('page-search-guest@example.test');
        $ws=$this->requestAs($owner,'POST','/api/workspaces/',['slug'=>'manuals','name'=>'Manuals'])->assertCreated()->json('id');
        $root='/api/workspaces/manuals/';
        $make=fn($name)=>$this->requestAs($owner,'POST',$root.'projects/',['name'=>$name,'identifier'=>$name,
            'page_view'=>true,'guest_view_all_features'=>true])->assertCreated()->json('id');
        $first=$make('ONE'); $second=$make('TWO');
        Workspaces::addMember($ws,$member[0],15,$owner[0]);
        Projects::addMember($ws,$first,$member[0],15,$owner[0]);
        Workspaces::addMember($ws,$guest[0],5,$owner[0]);
        Projects::addMember($ws,$second,$guest[0],5,$owner[0]);
        $pages=$root.'projects/'.$first.'/pages/';
        $page=$this->requestAs($owner,'POST',$pages,['name'=>'設計文書','access'=>0])->assertCreated()->json('id');
        $link=(array)DB::table('project_pages')->where('page_id',$page)->sole();
        $link['id']=(string)\Illuminate\Support\Str::uuid(); $link['project_id']=$second;
        DB::table('project_pages')->insert($link);
        $bytes='drafting office phrase';
        $grant=$this->requestAs($owner,'POST','/api/assets/v2/workspaces/manuals/projects/'.$first.'/',
            ['entity_type'=>'PAGE_DESCRIPTION','entity_identifier'=>$page,'name'=>'source.txt','type'=>'text/plain','size'=>strlen($bytes)])
            ->assertOk()->json();
        $this->call('POST',$grant['upload_data']['url'],$grant['upload_data']['fields'],[],['file'=>UploadedFile::fake()->createWithContent('source.txt',$bytes)])->assertNoContent();
        $this->call('PATCH',$grant['asset_url'],['csrfmiddlewaretoken'=>$owner[2]],$owner[1])->assertNoContent();
        $this->artisan('queue:work',['connection'=>'database','--queue'=>'domain','--stop-when-empty'=>true,'--sleep'=>0,'--memory'=>1024])->assertSuccessful();
        $search=fn($actor)=>$this->requestAs($actor,'GET',$root.'search/?search=drafting&entities=file')->assertOk();
        $search($owner)->assertJsonCount(1,'results.file')->assertJsonPath('results.file.0.source','document')
            ->assertJsonPath('results.file.0.url','/manuals/projects/'.$first.'/pages/'.$page.'/');
        $search($member)->assertJsonCount(1,'results.file');
        $search($guest)->assertJsonCount(0,'results.file')->assertDontSee('office phrase');
        $this->requestAs($owner,'PATCH',$root.'backtask-mode/',['enabled'=>false])->assertOk();
        $search($member)->assertJsonCount(1,'results.file');
        // Older workspace uploads have no dedicated project. Choose a link the current reader can actually open.
        $asset=DB::table('file_assets')->where('id',$grant['asset_id']);
        $asset->update(['project_id'=>null]);
        $search($owner)->assertJsonCount(1,'results.file');
        $search($guest)->assertJsonPath('results.file.0.url','/manuals/projects/'.$second.'/pages/'.$page.'/');
        $this->requestAs($owner,'POST',$pages.$page.'/access/', ['access'=>1])->assertSuccessful();
        $search($member)->assertJsonCount(0,'results.file')->assertDontSee('office phrase');
        $search($guest)->assertJsonCount(0,'results.file');
        $this->requestAs($owner,'POST',$pages.$page.'/archive/')->assertSuccessful();
        $search($owner)->assertJsonCount(0,'results.file');
        $this->requestAs($owner,'DELETE',$pages.$page.'/archive/')->assertSuccessful();
        $search($owner)->assertJsonCount(1,'results.file');
        $this->requestAs($owner,'POST',$pages.$page.'/archive/')->assertSuccessful();
        $this->requestAs($owner,'DELETE',$pages.$page.'/')->assertSuccessful();
        $search($owner)->assertJsonCount(0,'results.file');
    }

    public function test_missing_and_unreadable_objects_preserve_name_search_and_can_be_reindexed(): void
    {
        $owner=$this->actor('archive@example.test');
        $this->requestAs($owner,'POST','/api/workspaces/',['slug'=>'reindex','name'=>'Reindex'])->assertCreated();
        $api='/api/workspaces/reindex/';
        $project=$this->requestAs($owner,'POST',$api.'projects/',['identifier'=>'DOC','name'=>'Office'])->assertCreated()->json('id');
        $files=$api.'projects/'.$project.'/shared-files/';
        $id=$this->call('POST',$files,['kind'=>'file'],$owner[1],['file'=>UploadedFile::fake()->createWithContent('draft.pdf','Unrecognised bytes')],
            ['HTTP_X_CSRFTOKEN'=>$owner[2],'HTTP_ACCEPT'=>'application/json'])->assertCreated()->json('id');
        $worker=fn()=>$this->artisan('queue:work',['connection'=>'database','--queue'=>'domain','--stop-when-empty'=>true,'--sleep'=>0,'--memory'=>1024])->assertSuccessful();
        $worker();
        $this->assertDatabaseHas('plane_shared_file_texts',['attachment_id'=>$id,'state'=>'unreadable','body'=>null]);
        $key='backtask/files/'.$project.'/'.$id;
        Storage::disk('assets')->delete($key);
        $this->artisan('plane:index-attachments',['--retry'=>true])->expectsOutput('Queued 1 attachments.')->assertSuccessful();
        $worker();
        $this->assertDatabaseHas('plane_shared_file_texts',['attachment_id'=>$id,'state'=>'missing','body'=>null]);
        $this->requestAs($owner,'GET',$api.'search/?search=draft.pdf&entities=file')->assertOk()
            ->assertJsonPath('results.file.0.id',$id)->assertJsonPath('results.file.0.snippet','');
        $pdf=new Dompdf();
        $pdf->loadHtml('<p>recoverable-report</p>'); $pdf->render();
        Storage::disk('assets')->put($key,$pdf->output());
        $this->artisan('plane:index-attachments',['--retry'=>true])->expectsOutput('Queued 1 attachments.')->assertSuccessful();
        $worker();
        $this->requestAs($owner,'GET',$api.'search/?search=recoverable-report&entities=file')->assertOk()
            ->assertJsonPath('results.file.0.id',$id);
    }

    public function test_office_prefix_upgrade_keeps_old_results_until_the_worker_publishes_the_new_ones(): void
    {
        $owner = $this->actor('prefix@example.test');
        $api = '/api/workspaces/prefix/';
        $this->requestAs($owner, 'POST', '/api/workspaces/', ['slug'=>'prefix','name'=>'Prefix'])->assertCreated();
        $project = $this->requestAs($owner, 'POST', $api.'projects/', ['identifier'=>'DOC','name'=>'Docs'])->assertCreated()->json('id');
        $table = DB::table('plane_shared_file_texts');
        $path = tempnam(sys_get_temp_dir(), 'plane-old-office-');
        try {
            foreach (['xlsx', 'pptx'] as $ext) {
                $zip = new ZipArchive();
                self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
                $zip->addFromString('[Content_Types].xml', '<Types/>');
                $part = $ext === 'pptx' ? 'ppt/slides/slide' : 'xl/worksheets/sheet';
                foreach ([1=>'old'.str_repeat(' ', 270000), 2=>'newword'] as $number=>$text) {
                    $xml = $ext === 'pptx' ? "<slide><p><t>$text</t></p></slide>" : "<sheet><c t='inlineStr'><is><t>$text</t></is></c></sheet>";
                    $zip->addFromString($part.$number.'.xml', $xml);
                }
                $zip->close();
                $this->call('POST', $api.'projects/'.$project.'/shared-files/', ['kind'=>'file'], $owner[1],
                    ['file'=>UploadedFile::fake()->createWithContent('spec.'.strtoupper($ext), file_get_contents($path))],
                    ['HTTP_X_CSRFTOKEN'=>$owner[2], 'HTTP_ACCEPT'=>'application/json'])->assertCreated();
            }
        } finally { unlink($path); }
        $this->artisan('queue:work', ['connection'=>'database','--queue'=>'domain','--stop-when-empty'=>true,'--sleep'=>0])->assertSuccessful();
        $table->update(['state'=>'indexed', 'body'=>'old']);
        $migration = require database_path('native-migrations/2026_12_03_000027_refresh_office_text_prefixes.php');
        $migration->up();
        $this->artisan('plane:index-attachments')->expectsOutput('Queued 2 attachments.')->assertSuccessful();
        $this->artisan('plane:index-attachments')->expectsOutput('Queued 0 attachments.')->assertSuccessful();
        self::assertSame(2, $table->where('state','pending')->where('body','old')->count());
        $this->artisan('queue:work', ['connection'=>'database','--queue'=>'domain','--stop-when-empty'=>true,'--sleep'=>0])->assertSuccessful();
        $this->requestAs($owner, 'GET', $api.'search/?entities=file&search=newword')->assertOk()->assertJsonCount(2, 'results.file');
    }

    public function test_pdf_office_plain_text_and_bounded_output(): void
    {
        $dir=sys_get_temp_dir();
        $path=tempnam($dir,'plane-text-');
        try {
            $pdf=new Dompdf();
            $pdf->loadHtml('<p>Quarterly-report-1234</p>'); $pdf->render(); file_put_contents($path,$pdf->output());
            self::assertStringContainsString('Quarterly-report-1234',DocumentText::extract($path,'pdf'));
            $parts=[
                'docx'=>['word/document.xml'=>'<document><p><r><t>私の</t></r><r><t>設計メモ</t></r></p></document>'],
                'pptx'=>['ppt/slides/slide1.xml'=>'<slide><p><r><t>私の設計メモ</t></r></p></slide>'],
                'xlsx'=>['xl/sharedStrings.xml'=>'<sst><si><t>不要な文字列</t></si><si><t>私の設計メモ</t></si></sst>',
                    'xl/worksheets/sheet1.xml'=>'<worksheet><c t="s"><v>1</v></c></worksheet>'],
            ];
            foreach ($parts as $type=>$xml) {
                $zip=new ZipArchive(); $zip->open($path,ZipArchive::OVERWRITE);
                $zip->addFromString('[Content_Types].xml','<Types/>');
                foreach ($xml as $name=>$bytes) $zip->addFromString($name,$bytes);
                $zip->close();
                self::assertSame('私の設計メモ',DocumentText::extract($path,$type));
            }
            file_put_contents($path,str_repeat('日本語',60000));
            $text=DocumentText::extract($path,'md');
            self::assertLessThanOrEqual(DocumentText::TEXT_LIMIT,strlen($text));
            self::assertTrue(mb_check_encoding($text,'UTF-8'));
        } finally { unlink($path); }
    }
}
