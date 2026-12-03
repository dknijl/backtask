<?php

namespace Tests\Feature\Rewrite;

use App\AttachmentSearch\DocumentText;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class DocumentTextPropertyTest extends TestCase
{
    public function test_slide_boundaries_and_whitespace_do_not_change_the_searchable_utf8_prefix(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'plane-presentation-');
        try {
            foreach ([1, 1000, 2 * DocumentText::TEXT_LIMIT + 1] as $padding) {
                foreach ([' ', "\t", "　"] as $separator) {
                    $parts = ['予定', str_repeat($separator, $padding), '受け入れ', str_repeat('日🚀', 20000)];
                    foreach ([[$parts], [array_slice($parts, 0, 2), array_slice($parts, 2)]] as $slides) {
                        $zip = new ZipArchive();
                        self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
                        $zip->addFromString('[Content_Types].xml', '<Types/>');
                        foreach ($slides as $i=>$paragraphs) {
                            $xml = '<slide>';
                            foreach ($paragraphs as $text) $xml .= '<p><t>'.$text.'</t></p>';
                            $zip->addFromString('ppt/slides/slide'.($i+1).'.xml', $xml.'</slide>');
                        }
                        $zip->close();
                        clearstatcache(true, $path);
                        $expected = mb_strcut('予定 受け入れ '.end($parts), 0, DocumentText::TEXT_LIMIT, 'UTF-8');
                        $actual = DocumentText::extract($path, 'pptx');
                        self::assertSame(hash('sha256', $expected), hash('sha256', $actual), "padding=$padding slides=".count($slides));
                        self::assertTrue(mb_check_encoding($actual, 'UTF-8'));
                    }
                }
            }
        } finally {
            unlink($path);
        }
    }
}
