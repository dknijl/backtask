<?php

namespace App\Pages;

use App\Collaboration\DocumentCodec;
use DOMDocument;
use DOMElement;
use DOMNode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Projects saved editor HTML into printable elements and page-scoped, verified raster images. */
final class PagePdfContent
{
    private const ELEMENTS = ['p', 'br', 'hr', 'div', 'span', 'strong', 'b', 'i', 'em', 'u', 's', 'del', 'sub', 'sup',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre', 'code', 'blockquote', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'a', 'mark'];
    private array $images = [];
    private int $imageBytes = 0;
    private int $pixels = 0;
    private int $embeddedBytes = 0;

    public function __construct(private readonly object $page, private readonly string $project, private readonly bool $noAssets) {}

    public function html(): string
    {
        $saved = $this->page->description_html;
        if ($this->page->snapshot) {
            try {
                $saved = DocumentCodec::sync(str_replace("\n", '', $this->page->snapshot))->projection->html;
            } catch (\DomainException) {
                // Earlier editor schemas may have a saved HTML preview the current codec cannot derive.
                abort_if(trim($saved) === '', 422, 'Unsupported document content.');
            }
        }
        $source = new DOMDocument();
        $source->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>'.$saved.'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $source->getElementsByTagName('body')->item(0);
        return $body ? $this->children($body) : '';
    }

    private function children(DOMNode $node): string
    {
        $html = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $html .= $this->element($child);
            } elseif ($child->nodeType === XML_TEXT_NODE) {
                $html .= e($child->textContent);
            }
        }
        return $html;
    }

    private function element(DOMElement $node): string
    {
        $tag = strtolower($node->tagName);
        if (in_array($tag, ['script','style','iframe','object','svg','template','video','audio','link','meta'], true)) {
            return '';
        }
        if ($tag === 'img' || $tag === 'image-component') {
            return $this->image($node);
        }
        $body = $this->children($node);
        if (!in_array($tag, self::ELEMENTS, true)) {
            return $body;
        }
        if ($tag === 'br' || $tag === 'hr') {
            return '<'.$tag.'>';
        }
        $attrs = '';
        if ($tag === 'a' && preg_match('~^https?://~i', $node->getAttribute('href'))) {
            $attrs = ' href="'.e($node->getAttribute('href')).'"';
        }
        if ($tag === 'td' || $tag === 'th') {
            foreach (['colspan','rowspan'] as $key) {
                if ($node->hasAttribute($key)) {
                    $attrs .= ' '.$key.'="'.max(1, min(50, (int)$node->getAttribute($key))).'"';
                }
            }
        }
        if ($tag === 'ol' && $node->hasAttribute('start')) {
            $attrs .= ' start="'.(int)$node->getAttribute('start').'"';
        }
        return '<'.$tag.$attrs.'>'.$body.'</'.$tag.'>';
    }

    private function image(DOMElement $node): string
    {
        if ($this->noAssets) {
            return '';
        }
        $src = $node->getAttribute('src');
        $id = Str::isUuid($src) ? $src : basename(rtrim(parse_url($src, PHP_URL_PATH) ?: '', '/'));
        if (!Str::isUuid($id)) {
            return e($node->getAttribute('alt'));
        }
        if (!array_key_exists($id, $this->images)) {
            $this->images[$id] = $this->imageData($id);
        }
        $data = $this->images[$id];
        if (!$data || $this->embeddedBytes + strlen($data) > 24 * 1024 * 1024) {
            return e($node->getAttribute('alt'));
        }
        $this->embeddedBytes += strlen($data);
        $size = $node->getAttribute('width');
        $width = '';
        if (preg_match('/^([0-9]+(?:\.[0-9]+)?)(%|px)?$/D', $size, $match) && (float) $match[1] > 0) {
            $percent = ($match[2] ?? '') === '%';
            $width = ' style="width:'.min($percent ? 100 : 2400, (float) $match[1]).($percent ? '%' : 'px').'"';
        }
        $image = '<img src="'.$data.'" alt="'.e($node->getAttribute('alt')).'"'.$width.'>';
        $align = $node->getAttribute('alignment');
        return in_array($align, ['left','center','right'], true) ? '<div style="text-align:'.$align.'">'.$image.'</div>' : $image;
    }

    private function imageData(string $id): ?string
    {
        $remaining = 16 * 1024 * 1024 - $this->imageBytes;
        if ($remaining < 1 || count($this->images) >= 64) {
            return null;
        }
        $key = DB::table('file_assets')->where('id', $id)->where('entity_type', 'PAGE_DESCRIPTION')
            ->where('page_id', $this->page->id)->where('workspace_id', $this->page->workspace)
            ->whereNull('issue_id')->whereNull('draft_issue_id')->whereNull('comment_id')
            ->where(fn($q) => $q->whereNull('project_id')->orWhere('project_id', $this->project))
            ->where('is_uploaded', true)->where('is_deleted', false)->where('is_archived', false)
            ->whereNull('deleted_at')->value('asset');
        if (!$key || !Storage::disk('assets')->exists($key)) {
            return null;
        }
        $stream = Storage::disk('assets')->readStream($key);
        if (!$stream) {
            return null;
        }
        try {
            $bytes = stream_get_contents($stream, $remaining + 1);
        } finally {
            fclose($stream);
        }
        if ($bytes === false || strlen($bytes) > $remaining) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info['mime'], ['image/jpeg','image/png','image/webp','image/gif'], true)
            || $this->pixels + $info[0] * $info[1] > 16000000) {
            return null;
        }
        $this->pixels += $info[0] * $info[1];
        $this->imageBytes += strlen($bytes);
        return 'data:'.$info['mime'].';base64,'.base64_encode($bytes);
    }
}
