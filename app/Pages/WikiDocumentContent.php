<?php

namespace App\Pages;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/** Convert server-rendered Wiki Markdown to the document editor's supported nodes. */
final class WikiDocumentContent
{
    public array $warnings = [];

    public function __construct(private array $urls, private array $files, private string $sourceUrl) {}

    public function convert(string $html): array
    {
        $dom = new DOMDocument('1.0','UTF-8');
        $dom->loadHTML('<html><head><meta charset="utf-8"></head><body><div id="source">'.$html.'</div></body></html>', LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
        $blocks = $this->blocks($dom->getElementById('source'));
        // Keep even attachments which weren't embedded in the Wiki Markdown.
        foreach ($this->files as $file) {
            if ($file['embedded']) continue;
            $blocks[] = $this->paragraph([['type'=>'text','text'=>$file['name'],'marks'=>[['type'=>'link','attrs'=>['href'=>$file['url']]]]]]);
        }
        return ['type'=>'doc','content'=>$blocks ?: [$this->paragraph([])]];
    }

    private function paragraph(array $content): array
    {
        return ['type'=>'paragraph','content'=>$content];
    }

    private function blocks(DOMNode $root): array
    {
        $blocks=[]; $line=[];
        $flush=function() use (&$line,&$blocks): void {
            if ($line) { $blocks[]=$this->paragraph($line); $line=[]; }
        };
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMText && !trim($child->textContent)) continue;
            $tag=$child->nodeName;
            if (in_array($tag,['p','ul','ol','blockquote','table','pre','hr','h1','h2','h3','h4','h5','h6'],true)) {
                $flush();
                array_push($blocks,...$this->block($child));
            } else {
                foreach ($this->inline($child) as $node) {
                    if ($node['type']==='image') {$flush();$blocks[]=$node;} else $line[]=$node;
                }
            }
        }
        $flush();
        return $blocks;
    }

    private function block(DOMElement $node): array
    {
        $tag=$node->tagName;
        if ($tag==='hr') return [['type'=>'horizontalRule']];
        if ($tag==='pre') {
            $text=rtrim($node->textContent,"\n");
            return [['type'=>'codeBlock','content'=>$text===''?[]:[['type'=>'text','text'=>$text]]]];
        }
        if ($tag==='blockquote') return [['type'=>'blockquote','content'=>$this->blocks($node) ?: [$this->paragraph([])]]];
        if ($tag==='ul' || $tag==='ol') {
            $items=[];$tasks=$tag==='ul' && $node->getElementsByTagName('input')->length>0;
            foreach ($node->childNodes as $item) {
                if (!$item instanceof DOMElement || $item->tagName!=='li') continue;
                $body=$this->blocks($item);
                if (($body[0]['type']??null)!=='paragraph') array_unshift($body,$this->paragraph([]));
                $entry=['type'=>$tasks?'taskItem':'listItem','content'=>$body];
                if ($tasks) $entry['attrs']=['checked'=>$item->getElementsByTagName('input')->item(0)?->hasAttribute('checked')??false];
                $items[]=$entry;
            }
            $list=['type'=>$tasks?'taskList':($tag==='ol'?'orderedList':'bulletList'),'content'=>$items];
            if ($tag==='ol') $list['attrs']=['start'=>max(1,(int)($node->getAttribute('start') ?: 1))];
            return $items ? [$list] : [];
        }
        if ($tag==='table') {
            $rows=[];
            foreach ($node->getElementsByTagName('tr') as $row) {
                $cells=[];
                foreach ($row->childNodes as $cell) if ($cell instanceof DOMElement && in_array($cell->tagName,['td','th'],true)) {
                    $cells[]=['type'=>$cell->tagName==='td'?'tableCell':'tableHeader','content'=>$this->blocks($cell) ?: [$this->paragraph([])]];
                }
                if ($cells) $rows[]=['type'=>'tableRow','content'=>$cells];
            }
            return $rows ? [['type'=>'table','content'=>$rows]] : [];
        }
        $paragraph=$tag==='p' ? ['type'=>'paragraph'] : ['type'=>'heading','attrs'=>['level'=>(int)substr($tag,1)]];
        $blocks=[];$runs=[];
        foreach ($node->childNodes as $child) foreach ($this->inline($child) as $run) {
            if ($run['type']==='image') {
                if ($runs) { $blocks[]=$paragraph+['content'=>$runs];$runs=[]; }
                $blocks[]=$run;
            } else $runs[]=$run;
        }
        if ($runs || !$blocks) $blocks[]=$paragraph+['content'=>$runs];
        return $blocks;
    }

    private function inline(DOMNode $node,array $marks=[]): array
    {
        if ($node instanceof DOMText) return $node->data==='' ? [] : [['type'=>'text','text'=>$node->data,'marks'=>$marks]];
        if (!$node instanceof DOMElement || $node->tagName==='input') return [];
        if ($node->tagName==='br') return [['type'=>'hardBreak']];
        if ($node->tagName==='img') {
            $src=$node->getAttribute('src');
            if (!isset($this->files[$src])) { $this->warnings[]=$node->getAttribute('alt') ?: $src;return []; }
            $this->files[$src]['embedded']=true;
            return [['type'=>'image','attrs'=>['src'=>$this->files[$src]['url'],'alt'=>$node->getAttribute('alt'),'title'=>$node->getAttribute('title') ?: null]]];
        }
        $mark=['strong'=>'bold','em'=>'italic','del'=>'strike','code'=>'code'][$node->tagName]??null;
        if ($mark) $marks[]=['type'=>$mark];
        if ($node->tagName==='a') {
            $href=$node->getAttribute('href');
            if (isset($this->files[$href])) $this->files[$href]['embedded']=true;
            if ($href!=='') $marks[]=['type'=>'link','attrs'=>['href'=>str_starts_with($href,'#')?$this->sourceUrl.$href:($this->urls[$href]??$href)]];
            else $this->warnings[]=trim($node->textContent);
        }
        $runs=[];
        foreach ($node->childNodes as $child) array_push($runs,...$this->inline($child,$marks));
        return $runs;
    }
}
