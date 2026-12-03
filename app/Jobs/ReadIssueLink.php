<?php

namespace App\Jobs;

use App\WorkItems\PublicLinkReader;
use Dom\HTMLDocument;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class ReadIssueLink implements ShouldQueue
{
    private const DEFAULT_ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m8 16 8-8M9 14l-2 2a3 3 0 0 1-4-4l4-4a3 3 0 0 1 4 0m2 2 2-2a3 3 0 0 1 4 4l-4 4a3 3 0 0 1-4 0"/></svg>';
    private const ICON_TYPES = ['image/png','image/x-icon','image/vnd.microsoft.icon','image/jpeg','image/webp','image/gif','image/avif'];

    public function __construct(private array $scope, private string $id, private string $urlHash) {}

    public function handle(PublicLinkReader $reader): void
    {
        $rows = DB::table('issue_links')->where($this->scope)->where('id',$this->id)->whereNull('deleted_at');
        $url = $rows->value('url');
        if (!$url || !hash_equals($this->urlHash,hash('sha256',$url))) return;

        $metadata = ['url'=>$url,'title'=>null,'favicon_url'=>null,'favicon'=>'data:image/svg+xml;base64,'.base64_encode(self::DEFAULT_ICON)];
        $deadline = microtime(true)+10;
        $page = $reader->get($url,1048576,$deadline);
        if ($page && in_array($page['content_type'],['text/html','application/xhtml+xml'],true) && $page['body'] !== '') {
            $doc = HTMLDocument::createFromString($page['body'], LIBXML_NOERROR, 'UTF-8');
            $title = trim((string)$doc->querySelector('title')?->textContent);
            $metadata['title'] = $title === '' ? null : mb_substr($title,0,1024);
            $icon = $doc->querySelector('link[rel~="icon" i],link[rel="apple-touch-icon" i],link[rel="apple-touch-icon-precomposed" i]')?->getAttribute('href');
            try {
                $iconUrl = (string)UriResolver::resolve(new Uri($page['url']),new Uri($icon ?: '/favicon.ico'));
                $image = $reader->get($iconUrl,102400,$deadline);
                if ($image && !$image['truncated'] && $image['body'] !== '' && in_array($image['content_type'],self::ICON_TYPES,true)) {
                    $metadata['favicon_url'] = $image['url'];
                    $metadata['favicon'] = 'data:'.$image['content_type'].';base64,'.base64_encode($image['body']);
                }
            } catch (InvalidArgumentException) {
                // The document title remains usable when its icon URL is malformed.
            }
        }
        $rows->where('url',$url)->update(['metadata'=>json_encode($metadata,JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)]);
    }
}
