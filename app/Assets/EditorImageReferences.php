<?php

namespace App\Assets;

use DOMDocument;
use DOMElement;
use Illuminate\Support\Str;

/** Rewrites editor image attributes and explicitly selected download links. */
final class EditorImageReferences
{
    private DOMDocument $document;
    private DOMElement $body;

    public function __construct(private readonly string $html)
    {
        $this->document = new DOMDocument();
        $this->document->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $this->body = $this->document->getElementsByTagName('body')->item(0);
    }

    private static function identifier(string $src): ?string
    {
        $id = basename(rtrim(parse_url($src, PHP_URL_PATH) ?: '', '/'));
        return Str::isUuid($id) ? $id : null;
    }

    private function images(): iterable
    {
        foreach (['img', 'image-component'] as $tag) {
            yield from $this->body->getElementsByTagName($tag);
        }
    }

    public function ids(): array
    {
        $ids = [];
        foreach ($this->images() as $image) {
            if ($id = self::identifier($image->getAttribute('src'))) {
                $ids[$id] = true;
            }
        }
        return array_keys($ids);
    }

    public function hrefs(): array
    {
        $hrefs = [];
        foreach ($this->body->getElementsByTagName('a') as $anchor) {
            $hrefs[] = $anchor->getAttribute('href');
        }
        return array_unique($hrefs);
    }

    public function html(array $map, array $links = []): string
    {
        if (!$map && !$links) {
            return $this->html;
        }
        foreach ($this->images() as $image) {
            $replacement = $map[self::identifier($image->getAttribute('src'))] ?? null;
            if ($replacement) {
                $image->setAttribute('src', $replacement['url']);
                if ($image->hasAttribute('id')) {
                    $image->setAttribute('id', $replacement['id']);
                }
            }
        }
        foreach ($this->body->getElementsByTagName('a') as $anchor) {
            $replacement = $links[$anchor->getAttribute('href')] ?? null;
            if ($replacement !== null) {
                $anchor->setAttribute('href', $replacement);
            }
        }
        $html = '';
        foreach ($this->body->childNodes as $node) {
            $html .= $this->document->saveHTML($node);
        }
        return $html;
    }

    public static function json(object $node, array $map, array $links = []): void
    {
        if (in_array($node->type ?? null, ['image', 'imageComponent'], true) && is_string($node->attrs->src ?? null)) {
            $replacement = $map[self::identifier($node->attrs->src)] ?? null;
            if ($replacement) {
                $node->attrs->src = $replacement['url'];
                if (property_exists($node->attrs, 'id')) {
                    $node->attrs->id = $replacement['id'];
                }
            }
        }
        foreach ($node->marks ?? [] as $mark) {
            if (($mark->type ?? null) === 'link' && is_string($mark->attrs->href ?? null) && isset($links[$mark->attrs->href])) {
                $mark->attrs->href = $links[$mark->attrs->href];
            }
        }
        foreach ($node->content ?? [] as $child) {
            if (is_object($child)) {
                self::json($child, $map, $links);
            }
        }
    }
}
