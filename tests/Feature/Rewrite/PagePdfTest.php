<?php

namespace Tests\Feature\Rewrite;

use App\Auth\DjangoPassword;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class PagePdfTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    private const PAGE = '00000000-0000-0000-0000-000000000032';
    private const PROJECT = '00000000-0000-0000-0000-000000000014';
    private const URL = '/live/pdf-export/';
    private const INPUT = ['pageId' => self::PAGE, 'projectId' => self::PROJECT, 'workspaceSlug' => 'rewrite-fixture'];

    public function test_page_image_round_trip_landscape_pdf_and_revoked_access(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        DB::table('users')->where('email', 'guest@example.test')->update(['password' => DjangoPassword::encode('synthetic-fixture-password')]);
        [$owner, $csrf] = $this->loginFixtureAccount('owner@example.test');
        [$guest, $otherCsrf] = $this->loginFixtureAccount('guest@example.test');
        $this->refreshApplication();
        $this->postJson(self::URL, self::INPUT)->assertUnauthorized();
        $this->call('POST', self::URL, ['pageId'=>'invalid'], $owner)->assertBadRequest();
        $this->call('POST', self::URL, self::INPUT, $guest)->assertNotFound();
        $assets = '/api/assets/v2/workspaces/rewrite-fixture/projects/'.self::PROJECT.'/';
        $figure = imagecreatetruecolor(140, 80);
        imagefill($figure, 0, 0, imagecolorallocate($figure, 32, 132, 181));
        ob_start();
        imagepng($figure);
        $image = ob_get_clean();
        $grant = ['entity_type' => 'PAGE_DESCRIPTION', 'entity_identifier' => self::PAGE, 'name' => 'figure.png',
            'type' => 'image/png', 'size' => strlen($image)];
        $this->call('POST', $assets, $grant + ['csrfmiddlewaretoken' => $otherCsrf], $guest)->assertForbidden();
        $created = $this->call('POST', $assets, $grant + ['csrfmiddlewaretoken' => $csrf], $owner)->assertOk()->json();
        $page = DB::table('pages')->where('id', self::PAGE);
        $page->update(['is_locked' => true]);
        $this->call('POST', $created['upload_data']['url'], $created['upload_data']['fields'], [], [
            'file' => UploadedFile::fake()->createWithContent('figure.png', $image),
        ])->assertForbidden();
        $page->update(['is_locked' => false]);
        $this->call('POST', $created['upload_data']['url'], $created['upload_data']['fields'], [], [
            'file' => UploadedFile::fake()->createWithContent('figure.png', $image),
        ])->assertNoContent();
        $page->update(['is_locked' => true]);
        $this->call('PATCH', $assets.$created['asset_id'].'/', ['csrfmiddlewaretoken' => $csrf], $owner)->assertForbidden();
        $page->update(['is_locked' => false]);
        $this->call('PATCH', $assets.$created['asset_id'].'/', ['csrfmiddlewaretoken' => $csrf], $owner)->assertNoContent();
        self::assertSame($image, Storage::disk('assets')->get($created['upload_data']['fields']['key']));
        DB::table('pages')->where('id', self::PAGE)->update(['name' => '仕様', 'description_binary' => null, 'description_html' =>
             '<p>保存した日本語</p><image-component src="'.$created['asset_url'].'" alt="figure.png" width="35%" height="auto" id="'.$created['asset_id'].'" alignment="left" status="uploaded"></image-component>']);
        $input = self::INPUT + ['pageSize' => 'A3', 'pageOrientation' => 'landscape', 'fileName' => '設計図.pdf'];
        $response = $this->call('POST', self::URL, $input, $owner)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', $response->getContent());
        self::assertStringContainsString(rawurlencode('設計図.pdf'), $response->headers->get('content-disposition'));
        self::assertMatchesRegularExpression('~/MediaBox\s*\[\s*0[^ ]*\s+0[^ ]*\s+1190[^ ]*\s+841~', $response->getContent());
        self::assertStringContainsString('/Subtype /Image', $response->getContent());
        $page->update(['description_html' => '<p>通常の画像</p><img src="'.$created['asset_id'].'">']);
        $legacy = $this->call('POST', self::URL, $input, $owner)->assertOk();
        self::assertStringContainsString('/Subtype /Image', $legacy->getContent());
        DB::table('file_assets')->where('id', $created['asset_id'])->update(['page_id' => null]);
        $unassociated = $this->call('POST', self::URL, $input, $owner)->assertOk();
        self::assertStringNotContainsString('/Subtype /Image', $unassociated->getContent());
        DB::table('file_assets')->where('id', $created['asset_id'])->update(['page_id' => self::PAGE]);
        DB::table('file_assets')->where('id', $created['asset_id'])->update(['issue_id' => '00000000-0000-0000-0000-00000000001e']);
        $this->call('GET', $created['asset_url'], [], $owner)->assertForbidden();
        $mixed = $this->call('POST', self::URL, $input, $owner)->assertOk();
        self::assertStringNotContainsString('/Subtype /Image', $mixed->getContent());
        DB::table('file_assets')->where('id', $created['asset_id'])->update(['issue_id' => null]);
        $without = $this->call('POST', '/pdf-export/', $input + ['noAssets' => true], $owner)->assertOk();
        self::assertStringNotContainsString('/Subtype /Image', $without->getContent());
        $inferred = $input;
        unset($inferred['projectId']);
        $this->call('POST', self::URL, $inferred, $owner)->assertOk()->assertHeader('Content-Type','application/pdf');
        foreach (['A2', 'LETTER', 'TABLOID'] as $size) {
            $this->call('POST', self::URL, array_replace($input, ['pageSize' => $size]), $owner)
                ->assertOk()->assertHeader('Content-Type','application/pdf');
        }
        DB::table('project_members')->where('project_id',self::PROJECT)->update(['is_active'=>false]);
        $this->refreshApplication();
        $this->call('POST', self::URL, $input, $owner)->assertForbidden();
        $this->call('GET', $created['asset_url'], [], $owner)->assertForbidden();
    }
}
