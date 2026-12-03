<?php

namespace Tests\Feature\Rewrite;

use App\WorkItems\PublicLinkReader;
use Illuminate\Support\Facades\DB;

final class IssueLinkPreviewTest extends NativeDatabaseTestCase
{
    public function test_the_worker_extracts_the_latest_title_and_icon_and_never_overwrites_a_user_supplied_title(): void
    {
        $this->restoreDomain();
        $base='/api/v1/workspaces/rewrite-fixture/projects/00000000-0000-0000-0000-000000000014/issues/';
        $base.=DB::table('issues')->value('id').'/links/';
        $headers=['X-Api-Key'=>'fixture-key-owner'];
        $first='https://documentation.example.test/old';
        $last='https://documentation.example.test/current';
        $page='https://documentation.example.test/guide/';
        $icon=$page.'mark.png';
        $reader = new class($last,$page,$icon) extends PublicLinkReader {
            public array $calls=[];
            public function __construct(private string $last, private string $page, private string $icon) {}
            public function get(string $url, int $limit, float $deadline): ?array
            {
                $this->calls[] = $url;
                return match ($url) {
                    $this->last => ['url'=>$this->page, 'content_type'=>'text/html', 'body'=>'<html><head><title>公開ガイド &amp; Help</title><link rel="icon" href="mark.png"></head></html>', 'truncated'=>false],
                    $this->icon => ['url'=>$url,'content_type'=>'image/png','body'=>"\x89PNG\r\n\x1a\n",'truncated'=>false],
                    default => null,
                };
            }
        };
        $this->app->instance(PublicLinkReader::class,$reader);
        $id=$this->postJson($base,['url'=>$first,'title'=>'Team guide'],$headers)->assertCreated()->json('id');
        $this->patchJson($base.$id.'/', ['url'=>$last],$headers)->assertOk();
        $this->artisan('queue:work',['connection'=>'database','--queue'=>'domain','--stop-when-empty'=>true,'--sleep'=>0,'--memory'=>1024])->assertSuccessful();
        self::assertSame([$last,$icon],$reader->calls);
        $this->getJson($base.$id.'/',$headers)->assertOk()->assertJsonPath('title','Team guide')
            ->assertJsonPath('metadata.title','公開ガイド & Help')->assertJsonPath('metadata.url',$last)
            ->assertJsonPath('metadata.favicon_url',$icon)->assertJsonPath('metadata.favicon','data:image/png;base64,iVBORw0KGgo=');
    }
}
