<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Dompdf\Dompdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

final class AttachmentPreviewAccessTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_file_search_links_preview_only_documents_readable_under_the_current_parent_grant(): void
    {
        $owner = $this->actor('preview-owner@example.test');
        $reader = $this->actor('preview-reader@example.test');
        $outsider = $this->actor('preview-outsider@example.test');
        $root = '/api/workspaces/previews/';
        $workspace = $this->requestAs($owner, 'POST', '/api/workspaces/', ['slug'=>'previews', 'name'=>'Previews'])->assertCreated()->json('id');
        $project = $this->requestAs($owner, 'POST', $root.'projects/', ['name'=>'Files', 'identifier'=>'FILES', 'page_view'=>true])->assertCreated()->json('id');
        Workspaces::addMember($workspace, $reader[0], 15, $owner[0]);
        Projects::addMember($workspace, $project, $reader[0], 15, $owner[0]);
        $api = $root.'projects/'.$project.'/';
        $issue = $this->requestAs($owner, 'POST', $api.'issues/', ['name'=>'Receipts'])->assertCreated()->json('id');
        $wiki = $this->requestAs($owner, 'POST', $api.'wiki/', ['title'=>'Receipts'])->assertCreated()->json('id');
        $page = $this->requestAs($owner, 'POST', $api.'pages/', ['name'=>'Receipts', 'access'=>0])->assertCreated()->json('id');
        $pdf = new Dompdf();
        $pdf->loadHtml('<p>Private quarterly receipt</p>');
        $pdf->render();
        $bytes = $pdf->output();
        $file = fn () => UploadedFile::fake()->createWithContent('四半期.pdf', $bytes);
        $headers = ['HTTP_X_CSRFTOKEN'=>$owner[2], 'HTTP_ACCEPT'=>'application/json'];
        foreach ([
            [$api.'shared-files/', 'file', ['kind'=>'file']],
            [$api.'issues/'.$issue.'/issue-attachments/', 'asset', []],
            [$api.'wiki/'.$wiki.'/attachments/', 'file', []],
        ] as [$url, $field, $data]) {
            $this->refreshApplication();
            $this->call('POST', $url, $data, $owner[1], [$field=>$file()], $headers)->assertCreated();
        }
        $grant = $this->requestAs($owner, 'POST', '/api/assets/v2/workspaces/previews/projects/'.$project.'/', [
            'entity_type'=>'PAGE_DESCRIPTION', 'entity_identifier'=>$page, 'name'=>'四半期.pdf', 'type'=>'application/pdf', 'size'=>strlen($bytes),
        ])->assertOk()->json();
        $this->call('POST', $grant['upload_data']['url'], $grant['upload_data']['fields'], [], ['file'=>$file()])->assertNoContent();
        $this->call('PATCH', $grant['asset_url'], ['csrfmiddlewaretoken'=>$owner[2]], $owner[1])->assertNoContent();

        $sharedId = DB::table('backtask_shared_files')->where('project_id', $project)->where('kind', 'file')->sole()->id;
        $this->requestAs($owner, 'PATCH', $api.'shared-files/'.$sharedId.'/', ['name'=>'四半期'])->assertOk();
        $search = $root.'search/?search='.rawurlencode('四半期').'&entities=file';
        $rows = $this->requestAs($reader, 'GET', $search)->assertOk()->assertJsonCount(4, 'results.file')->json('results.file');
        $advanced = $this->requestAs($reader, 'GET', $root.'backtask-library/search/?q='.rawurlencode('四半期').'&kind=file')
            ->assertOk()->assertJsonPath('total', 4)->json('results');
        $links = [];
        foreach ($rows as $row) {
            $url = $row['preview_url'] ?? null;
            self::assertIsString($url, $row['source'].' must expose its protected preview');
            self::assertSame(collect($advanced)->firstWhere('id',$row['id'])['preview_url'], $url);
            $this->requestAs($outsider, 'GET', $url)->assertForbidden();
            $response = $this->requestAs($reader, 'GET', $url);
            if ($response->isRedirect()) {
                $url = $response->headers->get('Location');
                self::assertStringStartsWith('/api/', $url);
                $response = $this->requestAs($reader, 'GET', $url);
            }
            $response->assertOk()->assertHeader('Content-Type', 'application/pdf')
                ->assertHeader('X-Content-Type-Options', 'nosniff')->assertStreamedContent($bytes);
            $original = $this->requestAs($reader, 'GET', $row['download_url']);
            if ($original->isRedirect()) $original = $this->requestAs($reader, 'GET', $original->headers->get('Location'));
            $original->assertOk()->assertStreamedContent($bytes);
            self::assertStringStartsWith('attachment', $original->headers->get('Content-Disposition'));
            self::assertStringStartsWith('inline', $response->headers->get('Content-Disposition'));
            self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $links[$row['source']] = $url;
        }
        $this->requestAs($reader, 'GET', $links['issue'].'&extra=1')->assertForbidden();
        $this->requestAs($reader, 'GET', $links['document'].'&extra=1')->assertForbidden();
        $this->requestAs($owner, 'PATCH', $api.'wiki/'.$wiki.'/', ['base_version'=>1,'visibility'=>'private'])->assertOk();
        $this->requestAs($reader, 'GET', $links['wiki'])->assertNotFound();
        $this->requestAs($owner, 'POST', $api.'pages/'.$page.'/access/', ['access'=>1])->assertSuccessful();
        $this->requestAs($reader, 'GET', $links['document'])->assertForbidden();
        DB::table('project_members')->where('project_id', $project)->where('member_id', $reader[0])->update(['is_active'=>false]);
        foreach ($links as $url) {
            $this->requestAs($reader, 'GET', $url)->assertForbidden();
        }
        $this->requestAs($reader, 'GET', $search)->assertOk()->assertJsonCount(0, 'results.file');
    }
}
