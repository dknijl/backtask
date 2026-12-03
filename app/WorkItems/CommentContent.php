<?php

namespace App\WorkItems;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

final class CommentContent
{
    private HtmlSanitizer $sanitizer;
    private HtmlSanitizer $withImages;

    public function __construct()
    {
        $config = (new HtmlSanitizerConfig())->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks()->allowElement('ol', ['start'])->allowElement('a', ['href', 'title', 'target'])->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->blockElement('div')->blockElement('span')->withMaxInputLength(1048576);
        foreach (['p', 'br', 'hr', 'strong', 'b', 'em', 'i', 'u', 's', 'blockquote', 'ul', 'li', 'pre', 'code',
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6'] as $tag) {
            $config = $config->allowElement($tag);
        }
        $config = ProseAttributes::configure($config);
        $this->sanitizer = new HtmlSanitizer($config);
        $this->withImages = new HtmlSanitizer($config->allowElement('img',['src','alt','title'])->allowRelativeMedias()->allowMediaSchemes([]));
    }

    public function render(string $input, ?CommentThread $thread = null, ?string $comment = null): array
    {
        $html = $thread?->workspaceSlug && (stripos($input,'<img') !== false || stripos($input,'<image-component') !== false)
            ? $this->withImages->sanitize(CommentImages::localHtml($input, $thread, $comment)) : $this->sanitizer->sanitize($input);
        $lines = preg_replace('~</(?:p|li|blockquote|h[1-6])>|<br\s*/?>~i', "\n", $html);
        $text = trim(html_entity_decode(strip_tags($lines), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return ['comment_html' => $html, 'comment_stripped' => $text];
    }
}
