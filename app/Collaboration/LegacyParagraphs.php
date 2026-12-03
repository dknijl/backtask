<?php

namespace App\Collaboration;

use DomainException;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Text;

final class LegacyParagraphs
{
    /** Parse only the HTML shapes covered by the paired editor conversion fixture. */
    public static function fromHtml(string $html): array
    {
        if ($html === '') {
            return [[]];
        }
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        if ($document->head->hasChildNodes()) {
            throw new DomainException('This page contains unsupported HTML metadata.');
        }
        $paragraphs = [];
        foreach ($document->body->childNodes as $block) {
            if ($block instanceof Text && trim($block->data) === '') {
                continue;
            }
            if (!$block instanceof Element || $block->localName !== 'p'
                || ($block->attributes->length !== 0 && !($block->attributes->length === 1 && $block->getAttribute('class') === 'editor-paragraph-block'))) {
                throw new DomainException('This page requires a compatible HTML converter.');
            }
            $runs = [];
            foreach ($block->childNodes as $inline) {
                if ($inline instanceof Text) {
                    $runs[] = ['text' => $inline->data, 'mark' => null];
                    continue;
                }
                if (!$inline instanceof Element || $inline->attributes->length || $inline->childNodes->length !== 1
                    || !$inline->firstChild instanceof Text || !in_array($inline->localName, ['strong', 'em'], true)) {
                    throw new DomainException('Unsupported content in a paragraph.');
                }
                $runs[] = ['text' => $inline->firstChild->data, 'mark' => $inline->localName === 'strong' ? 'bold' : 'italic'];
            }
            $paragraphs[] = $runs;
        }
        if ($paragraphs === []) {
            throw new DomainException('No supported paragraphs.');
        }
        return $paragraphs;
    }
}
