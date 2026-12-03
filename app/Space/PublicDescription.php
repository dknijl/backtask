<?php

namespace App\Space;

use App\WorkItems\ProseAttributes;
use DOMDocument;
use Illuminate\Support\Str;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

final class PublicDescription
{
    public static function render(?string $html, string $anchor): string
    {
        if ($html === null || $html === '' || $html === '<p></p>') {
            return '';
        }
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        foreach (['img', 'image-component'] as $tag) {
            foreach (iterator_to_array($document->getElementsByTagName($tag)) as $node) {
                $src = $node->getAttribute('src');
                $id = basename(rtrim(parse_url($src, PHP_URL_PATH) ?: '', '/'));
                $alt = $node->getAttribute('alt');
                if (!Str::isUuid($id)) {
                    $node->replaceWith($document->createTextNode($alt));
                    continue;
                }
                $image = $document->createElement('img');
                $image->setAttribute('src', route('space.asset', ['anchor' => $anchor, 'asset' => $id], false).'/');
                $image->setAttribute('alt', $alt);
                if ($node->hasAttribute('title')) {
                    $image->setAttribute('title', $node->getAttribute('title'));
                }
                $node->replaceWith($image);
            }
        }
        $config = (new HtmlSanitizerConfig())->allowElement('a', ['href', 'title'])->allowLinkSchemes(['http', 'https', 'mailto'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer')->allowRelativeMedias()->allowMediaSchemes([])
            ->allowElement('img', ['src', 'alt','title'])->allowElement('ol', ['start'])->allowElement('td', ['colspan', 'rowspan'])
            ->allowElement('th', ['colspan', 'rowspan'])->blockElement('div')->blockElement('span')->withMaxInputLength(1048576);
        foreach (['p','br','hr','strong','b','em','i','u','s','mark','sub','sup','blockquote','ul','li','pre','code',
            'h1','h2','h3','h4','h5','h6','table','tbody','thead','tr'] as $tag) {
            $config = $config->allowElement($tag);
        }
        $body = $document->getElementsByTagName('body')->item(0);
        $content = '';
        foreach ($body->childNodes as $node) {
            $content .= $document->saveHTML($node);
        }
        return (new HtmlSanitizer(ProseAttributes::allowCodeLanguage($config)))->sanitize($content);
    }
}
