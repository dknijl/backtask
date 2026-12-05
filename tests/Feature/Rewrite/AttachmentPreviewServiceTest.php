<?php

namespace Tests\Feature\Rewrite;

use App\Assets\AttachmentPreview;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use ZipArchive;

final class AttachmentPreviewServiceTest extends TestCase
{
    public function test_pdf_uses_original_private_bytes_even_without_the_office_worker(): void
    {
        $disk = Storage::fake('assets');
        $document = new Dompdf();
        $document->loadHtml('<p>Original PDF</p>');
        $document->render();
        $pdf = $document->output();
        $disk->put('object', $pdf);
        $response = (new AttachmentPreview())->response('object', '文書.PDF');

        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertStringContainsString('inline', $response->headers->get('Content-Disposition'));
        ob_start();
        $response->sendContent();
        self::assertSame($pdf, ob_get_clean());
    }

    public function test_unsupported_files_and_disguised_pdf_content_are_rejected(): void
    {
        Storage::fake('assets')->put('object', '<script>invalid</script>');
        foreach (['fake.pdf', 'unknown.bin'] as $name) {
            try {
                (new AttachmentPreview())->response('object', $name);
                self::fail('Expected an unsupported format response');
            } catch (HttpExceptionInterface $error) {
                self::assertSame(415, $error->getStatusCode());
            }
        }
    }

    public function test_mime_supplies_the_format_for_names_without_a_recognized_extension(): void
    {
        foreach (['application/pdf', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.presentationml.presentation'] as $mime) {
            self::assertTrue(AttachmentPreview::supports('予定表', $mime));
        }
        self::assertFalse(AttachmentPreview::supports('予定表', 'application/octet-stream'));
        $pdf = '%PDF-1.7 example';
        Storage::fake('assets')->put('object', $pdf);
        $response = (new AttachmentPreview())->response('object', '予定表', 'application/pdf');
        ob_start();
        $response->sendContent();
        self::assertSame($pdf, ob_get_clean());
    }

    public function test_a_mislabeled_office_package_is_rejected_before_publication_and_cleaned_up(): void
    {
        $spool = sys_get_temp_dir().'/plane-preview-'.bin2hex(random_bytes(16));
        mkdir($spool, 0700);
        try {
            touch($spool.'/.heartbeat');
            config(['preview.spool' => $spool]);
            $fixture = $spool.'/test.zip';
            $zip = new ZipArchive();
            self::assertTrue($zip->open($fixture, ZipArchive::CREATE));
            $zip->addFromString('[Content_Types].xml', '<Types/>');
            $zip->addFromString('word/document.xml', '<document/>');
            $zip->close();
            Storage::fake('assets')->put('object', file_get_contents($fixture));
            unlink($fixture);
            try {
                (new AttachmentPreview())->response('object', 'not-a-spreadsheet.xlsx');
                self::fail('Expected mismatched Office package to be rejected');
            } catch (HttpExceptionInterface $error) {
                self::assertSame(415, $error->getStatusCode());
            }
            self::assertSame(['.', '..', '.heartbeat'], scandir($spool));
        } finally {
            File::deleteDirectory($spool);
        }
    }

    public function test_word_text_preview_reads_the_private_docx_when_conversion_is_unavailable(): void
    {
        $disk = Storage::fake('assets');
        $zip = new ZipArchive();
        self::assertTrue($zip->open($disk->path('document'), ZipArchive::CREATE));
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('word/document.xml', '<document><p><t>議事録</t></p><p><t>第二段落</t></p></document>');
        $zip->close();

        $response = (new AttachmentPreview())->response('document', '議事録.docx', null, true);
        self::assertSame("議事録\n第二段落", $response->getContent());
        self::assertSame('text/plain; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_an_offline_office_worker_returns_service_unavailable(): void
    {
        config(['preview.spool' => storage_path('framework/testing/missing-'.bin2hex(random_bytes(12)))]);
        Storage::fake('assets')->put('object', "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1".str_repeat("\0", 512));
        try {
            (new AttachmentPreview())->response('object', 'book.xls');
            self::fail('Expected an unavailable worker response');
        } catch (HttpExceptionInterface $error) {
            self::assertSame(503, $error->getStatusCode());
        }
    }
}
