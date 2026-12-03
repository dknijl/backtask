<?php

namespace App\Backtask;

use App\WorkItems\WorkItemRead;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\CommonMark\GithubFlavoredMarkdownConverter;

final class WikiMarkdown
{
    private array $links = [];
    private array $warnings = [];
    private int $imageBytes = 0;
    private int $imagePixels = 0;

    public function __construct(private readonly WikiScope $scope, private readonly ?string $page) {}

    public function render(string $body, bool $pdf = false): array
    {
        $project=$this->scope->access->project;
        if (WorkspacePreferences::format($project->workspace_id,$project->id)==='backlog') $body=BacklogMarkup::markdown($body);
        $parser = new GithubFlavoredMarkdownConverter(['html_input'=>'strip','allow_unsafe_links'=>false,'max_nesting_level'=>40,
            'max_delimiters_per_line'=>500]);
        $doc = new DOMDocument('1.0','UTF-8');
        $doc->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body><div id="wiki-body">'.$parser->convert($body).'</div></body></html>',
            LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
        $root = $doc->getElementById('wiki-body');
        $xpath = new DOMXPath($doc);
        $headings = [];
        $seen = [];
        foreach ($xpath->query('.//h1|.//h2|.//h3|.//h4|.//h5|.//h6',$root) as $heading) {
            $text = trim($heading->textContent);
            $slug = trim(preg_replace('/[^\p{L}\p{N}_-]+/u','-',mb_strtolower($text))??'','-') ?: 'heading';
            $seen[$slug] = ($seen[$slug]??0)+1;
            $id = 'heading-'.$slug.($seen[$slug]>1 ? '-'.$seen[$slug] : '');
            $heading->setAttribute('id',$id);
            $headings[] = ['id'=>$id,'text'=>$text,'level'=>(int)substr($heading->tagName,1)];
        }
        foreach ($xpath->query('.//a',$root) as $anchor) {
            $this->link($anchor);
            if ($pdf && str_starts_with($anchor->getAttribute('href'),'/')) {
                $anchor->setAttribute('href', rtrim(config('membership_mail.origin'),'/').$anchor->getAttribute('href'));
            }
        }
        $images=iterator_to_array($xpath->query('.//img',$root));
        $embed=!$images||ProjectDisplay::get($this->scope->access->project->id)['wiki_images'];
        foreach ($images as $image) {
            if ($embed) {
                $this->image($image,$pdf);
            } elseif ($row=$this->attachment($image->getAttribute('src'))) {
                $link=$doc->createElement('a');
                $url=$this->scope->base(true).$row->page_id.'/attachments/'.$row->id.'/?download=1';
                $link->setAttribute('href',($pdf?rtrim(config('membership_mail.origin'),'/'):'').$url);
                $link->appendChild($doc->createTextNode($row->name));
                $image->replaceWith($link);
            } else {
                $this->unavailable($image,$pdf);
            }
        }
        $html = '';
        foreach ($root->childNodes as $child) {
            $html .= $doc->saveHTML($child);
        }
        return ['html'=>$html,'headings'=>$headings,'links'=>array_values($this->links),'warnings'=>$this->warnings];
    }

    private function link(DOMElement $anchor): void
    {
        $url = $anchor->getAttribute('href');
        if (str_starts_with($url,'#')) {
            return;
        }
        if (preg_match('~^https?://~i',$url) || str_starts_with(strtolower($url),'mailto:')) {
            $anchor->setAttribute('rel','noopener noreferrer nofollow');
            return;
        }
        $path = parse_url($url,PHP_URL_PATH);
        $wiki = $this->scope->base();
        $issues = dirname(rtrim($wiki,'/')).'/issues/';
        foreach (['wiki'=>$wiki,'issue'=>$issues] as $type=>$prefix) {
            if (!is_string($path) || !str_starts_with($path,$prefix)) {
                continue;
            }
            $id = trim(substr($path,strlen($prefix)),'/');
            if (!Str::isUuid($id)) {
                break;
            }
            $title = $type === 'wiki'
                ? $this->scope->pages()->where('id',$id)->value('title')
                : WorkItemRead::query($this->scope->access)->where('i.id',$id)->select('i.name')->value('i.name');
            if ($title!==null) {
                $this->links[$type.'/'.$id]=['type'=>$type,'id'=>$id,'title'=>$title,'url'=>$prefix.$id.'/'];
                return;
            }
        }
        // Download links are kept only for attachments of this page.
        if ($this->attachment($url)) {
            return;
        }
        $anchor->removeAttribute('href');
    }

    private function attachment(string $url): ?object
    {
        if (!$this->page || !str_starts_with($url, $this->scope->base(true).$this->page.'/attachments/')) {
            return null;
        }
        $prefix = $this->scope->base(true).$this->page.'/attachments/';
        $path = parse_url($url,PHP_URL_PATH);
        $id = is_string($path) ? trim(substr($path,strlen($prefix)),'/') : '';
        return Str::isUuid($id) ? DB::table('backtask_wiki_attachments')->where('page_id',$this->page)
            ->where('id',$id)->whereNull('deleted_at')->first() : null;
    }

    private function image(DOMElement $image, bool $pdf): void
    {
        $row = $this->attachment($image->getAttribute('src'));
        if (!$row || !WikiAttachments::image($row->mime_type)) {
            $this->unavailable($image,$pdf);
            return;
        }
        if (!$pdf) {
            $image->setAttribute('loading','lazy');
            return;
        }
        $disk = Storage::disk('assets');
        $key = WikiAttachments::key($this->scope,$this->page,$row->id);
        $this->imageBytes += (int)$row->size;
        if ($this->imageBytes > 16*1024*1024 || !$disk->exists($key)) {
            $this->unavailable($image,true);
            return;
        }
        $bytes = $disk->get($key);
        $size = @getimagesizefromstring($bytes);
        $this->imagePixels += $size ? $size[0]*$size[1] : 0;
        if (!$size || $this->imagePixels>24000000) {
            $this->unavailable($image,true);
            return;
        }
        $image->setAttribute('src','data:'.$row->mime_type.';base64,'.base64_encode($bytes));
    }

    private function unavailable(DOMElement $image, bool $pdf): void
    {
        $label = trim($image->getAttribute('alt')) ?: '画像';
        if ($pdf) {
            abort(422,'PDF に画像を含められません。添付と画像サイズを確認してください。');
        }
        $this->warnings[] = $label;
        $image->replaceWith($image->ownerDocument->createTextNode('［'.$label.'］'));
    }
}
