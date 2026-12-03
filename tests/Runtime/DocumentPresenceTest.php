<?php

namespace Tests\Runtime;

use App\Collaboration\DocumentFrame;
use App\Collaboration\DocumentPresence;
use App\Collaboration\LegacyParagraphs;
use DomainException;
use PHPUnit\Framework\TestCase;

final class DocumentPresenceTest extends TestCase
{
    public function test_only_the_source_connection_revises_a_cursor_until_disconnect(): void
    {
        $presence = new DocumentPresence();
        $data = DocumentFrame::encode(1, 334, 1, '{"name":"メンバー"}');
        $frame = DocumentFrame::encode('page', 1, $data);
        self::assertSame($frame, $presence->update('page', 17, $data));
        self::assertSame($frame, $presence->snapshot('page'));
        self::assertNull($presence->update('page', 25, DocumentFrame::encode(1, 334, 2, '{}')));
        self::assertSame(DocumentFrame::encode('page', 1, DocumentFrame::encode(1, 334, 2, 'null')), $presence->remove('page', 17));
        self::assertSame(DocumentFrame::encode('page', 1, DocumentFrame::encode(0)), $presence->snapshot('page'));
    }

    public function test_html_import_preserves_inlines_and_refuses_unrecognized_embeds(): void
    {
        self::assertSame([[['text' => 'Saved as ', 'mark' => null], ['text' => 'HTML', 'mark' => 'bold']]],
            LegacyParagraphs::fromHtml('<p>Saved as <strong>HTML</strong></p>'));
        $this->expectException(DomainException::class);
        LegacyParagraphs::fromHtml('<p><img src="/attachment"/></p>');
    }
}
