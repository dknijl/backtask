<?php

namespace Tests\Feature\Rewrite;

use App\Auth\DjangoPassword;
use App\Collaboration\DocumentCodec;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class PageDuplicateTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    private const PAGE = '00000000-0000-0000-0000-000000000032';
    private const PROJECT = '00000000-0000-0000-0000-000000000014';
    private const PAGES = '/api/workspaces/rewrite-fixture/projects/'.self::PROJECT.'/pages/';
    private const ASSETS = '/api/assets/v2/workspaces/rewrite-fixture/projects/'.self::PROJECT.'/';

    public function test_duplicate_copies_only_referenced_downloads_from_the_original_page_in_both_editor_formats(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        DB::table('projects')->where('id', self::PROJECT)->update(['guest_view_all_features' => true, 'page_view' => true]);
        DB::table('users')->where('email', 'guest@example.test')
            ->update(['password' => DjangoPassword::encode('synthetic-fixture-password')]);
        [$owner, $csrf] = $this->loginFixtureAccount('owner@example.test');
        [$guest] = $this->loginFixtureAccount('guest@example.test');
        $this->refreshApplication();

        $other = $this->call('POST', self::PAGES, ['name' => 'Other document', 'csrfmiddlewaretoken' => $csrf], $owner)
            ->assertCreated()->json('id');
        $upload = function (string $page, string $name, string $bytes) use ($owner, $csrf): array {
            $grant = $this->call('POST', self::ASSETS, [
                'csrfmiddlewaretoken' => $csrf, 'entity_type' => 'PAGE_DESCRIPTION', 'entity_identifier' => $page,
                'name' => $name, 'type' => 'text/plain', 'size' => strlen($bytes),
            ], $owner)->assertOk()->json();
            $this->call('POST', $grant['upload_data']['url'], $grant['upload_data']['fields'], [], [
                'file' => UploadedFile::fake()->createWithContent($name, $bytes),
            ])->assertNoContent();
            $this->call('PATCH', $grant['asset_url'], ['csrfmiddlewaretoken' => $csrf], $owner)->assertNoContent();
            return $grant;
        };
        $bytes = 'Persistent copy number 17';
        $original = $upload(self::PAGE, 'reference.txt', $bytes);
        $foreign = $upload($other, 'separate.txt', 'Other page owns this file.');
        $upload(self::PAGE, 'unreferenced.txt', 'Not in the body.');
        $href = self::ASSETS.'download/'.$original['asset_id'].'/';
        $foreignHref = self::ASSETS.'download/'.$foreign['asset_id'].'/';
        $externalHref = 'https://other.example.test'.$href;
        $title = 'Source document';
        $runs = [];
        foreach (['report' => $href, 'again' => $href, 'other file' => $foreignHref, 'external' => $externalHref] as $text => $url) {
            $runs[] = ['type' => 'text', 'text' => $text, 'marks' => [['type' => 'link', 'attrs' => ['href' => $url]]]];
            $runs[] = ['type' => 'text', 'text' => ' '];
        }
        $state = DocumentCodec::fromBody($title, ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $runs]]]);
        DB::table('pages')->where('id', self::PAGE)->update([
            'name' => $title, 'access' => 0, 'is_locked' => false, 'description_html' => $state->projection->html,
            'description_json' => json_encode($state->projection->json), 'description_binary' => null,
        ]);

        $downloads = [];
        foreach ([false, true] as $canonical) {
            if ($canonical) {
                $binary = DB::getDriverName() === 'sqlite' ? "CAST(decode(?, 'base64') AS BLOB)" : "decode(?, 'base64')";
                DB::update("UPDATE pages SET description_binary=$binary WHERE id=?", [$state->snapshot, self::PAGE]);
            }
            $copy = $this->call('POST', self::PAGES.self::PAGE.'/duplicate/', ['csrfmiddlewaretoken' => $csrf], $owner)
                ->assertCreated()->json();
            $cloned = DB::table('file_assets')->where('page_id', $copy['id'])->sole();
            $url = self::ASSETS.'download/'.$cloned->id.'/';
            $downloads[] = $url;
            self::assertSame(2, substr_count($copy['description_html'], $url));
            self::assertStringContainsString($foreignHref, $copy['description_html']);
            self::assertStringContainsString($externalHref, $copy['description_html']);
            self::assertSame(2, substr_count(json_encode($copy['description_json'], JSON_UNESCAPED_SLASHES), $url));
            if ($canonical) {
                $snapshot = $this->call('GET', self::PAGES.$copy['id'].'/description/', [], $owner)->assertOk()->getContent();
                self::assertSame($copy['description_html'], DocumentCodec::sync(base64_encode($snapshot))->projection->html);
            }
        }
        self::assertNotSame($downloads[0], $downloads[1]);

        $this->call('POST', self::PAGES.self::PAGE.'/access/', ['csrfmiddlewaretoken' => $csrf, 'access' => 1], $owner)->assertSuccessful();
        $this->refreshApplication();
        $this->call('GET', $href, [], $guest)->assertForbidden();
        foreach ($downloads as $download) {
            $this->call('GET', $download, [], $guest)->assertRedirect();
        }
        $this->refreshApplication();
        $this->call('POST', self::PAGES.self::PAGE.'/archive/', ['csrfmiddlewaretoken' => $csrf], $owner)->assertSuccessful();
        $this->call('DELETE', self::PAGES.self::PAGE.'/', ['csrfmiddlewaretoken' => $csrf], $owner)->assertSuccessful();
        Storage::disk('assets')->delete($original['upload_data']['fields']['key']);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'domain',
            '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 1024])->assertSuccessful();
        $this->refreshApplication();
        foreach ($downloads as $download) {
            $signed = $this->call('GET', $download, [], $guest)->assertRedirect()->headers->get('location');
            self::assertSame($bytes, $this->call('GET', $signed, [], $guest)->assertOk()->streamedContent());
        }
        $this->call('GET', '/api/workspaces/rewrite-fixture/search/?entities=file&search=Persistent', [], $guest)
            ->assertOk()->assertJsonCount(2, 'results.file')->assertDontSee($original['asset_id']);
    }

    public function test_duplicate_remaps_private_page_images_and_preserves_the_original(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        DB::table('users')->where('email', 'guest@example.test')->update(['password' => DjangoPassword::encode('synthetic-fixture-password')]);
        [$owner, $csrf] = $this->loginFixtureAccount('owner@example.test');
        [$guest, $other] = $this->loginFixtureAccount('guest@example.test');
        $this->refreshApplication();
        $page = DB::table('pages')->where('id', self::PAGE);
        $endpoint = self::PAGES.self::PAGE.'/duplicate/';
        $page->update(['access' => 1]);
        $this->call('POST', $endpoint, ['csrfmiddlewaretoken' => $other], $guest)->assertNotFound();
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jQZkAAAAASUVORK5CYII=');
        $grant = $this->call('POST', self::ASSETS, ['csrfmiddlewaretoken' => $csrf, 'entity_type' => 'PAGE_DESCRIPTION',
            'entity_identifier' => self::PAGE, 'name' => 'test.png', 'type' => 'image/png', 'size' => strlen($image)], $owner)->assertOk()->json();
        $this->call('POST', $grant['upload_data']['url'], $grant['upload_data']['fields'], [], [
            'file' => UploadedFile::fake()->createWithContent('test.png', $image),
        ])->assertNoContent();
        $this->call('PATCH', $grant['asset_url'], ['csrfmiddlewaretoken' => $csrf], $owner)->assertNoContent();
        $html = '<p>原稿</p><image-component src="'.$grant['asset_url'].'" id="'.$grant['asset_id'].'"></image-component>';
        $page->update(['name' => '古いページ', 'description_binary' => null, 'description_html' => $html, 'description_json' => '{}']);
        $copy = $this->call('POST', $endpoint, ['csrfmiddlewaretoken' => $csrf], $owner)->assertCreated()->assertJsonPath('name', '古いページ (Copy)')->json();
        self::assertNotSame(self::PAGE, $copy['id']);
        $cloned = DB::table('file_assets')->where('page_id', $copy['id'])->sole();
        self::assertStringContainsString($cloned->id, $copy['description_html']);
        self::assertStringNotContainsString($grant['asset_id'], $copy['description_html']);
        self::assertSame($html, $page->value('description_html'));
        self::assertSame(1, $copy['access']);
        self::assertSame($image, Storage::disk('assets')->get($cloned->asset));
        $read = self::ASSETS.$cloned->id.'/';
        $this->call('GET', $read, [], $guest)->assertForbidden();
        Storage::disk('assets')->delete($grant['upload_data']['fields']['key']);
        $signed = $this->call('GET', $read, [], $owner)->assertRedirect()->headers->get('location');
        self::assertSame($image, $this->call('GET', $signed, [], $owner)->assertOk()->streamedContent());
        $before = DB::table('pages')->count();
        $this->call('POST', $endpoint, ['csrfmiddlewaretoken' => $csrf], $owner)->assertConflict();
        self::assertSame($before, DB::table('pages')->count());
        $doc = DocumentCodec::blank('共同編集中');
        $page->update(['name' => '共同編集中', 'description_json' => json_encode($doc->projection->json), 'description_html' => $doc->projection->html]);
        $binary = DB::connection()->getDriverName() === 'sqlite' ? "CAST(decode(?, 'base64') AS BLOB)" : "decode(?, 'base64')";
        DB::update("UPDATE pages SET description_binary=$binary WHERE id=?", [$doc->snapshot,self::PAGE]);
        $copy = $this->call('POST', $endpoint, ['csrfmiddlewaretoken' => $csrf], $owner)->assertCreated()->assertJsonPath('canonicalReady', true)->json();
        $bytes = $this->call('GET', self::PAGES.$copy['id'].'/description/', [], $owner)->assertOk()->getContent();
        self::assertSame('共同編集中 (Copy)', DocumentCodec::sync(base64_encode($bytes))->projection->title);
    }
}
