<?php

namespace App\WorkItems;

use App\Assets\EditorImageReferences;
use DOMDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CommentImages
{
    /** Private comments may embed images from their project's authenticated asset endpoint. */
    public static function localHtml(string $html, CommentThread $thread, ?string $comment = null): string
    {
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $prefix = '/api/assets/v2/workspaces/'.rawurlencode($thread->workspaceSlug).'/projects/'.$thread->project.'/';
        $nodes = [...iterator_to_array($doc->getElementsByTagName('img')), ...iterator_to_array($doc->getElementsByTagName('image-component'))];
        $stored = $comment ? DB::table('file_assets')->where('workspace_id',$thread->workspace)->where('project_id',$thread->project)
            ->where('entity_type','COMMENT_DESCRIPTION')->where('comment_id',$comment)->whereNull('issue_id')->whereNull('page_id')->whereNull('draft_issue_id')
            ->whereNull('deleted_at')->where('is_uploaded',true)->where('is_deleted',false)->where('is_archived',false)->pluck('id')->flip() : null;
        foreach ($nodes as $image) {
            $src = $image->getAttribute('src');
            $id = basename(rtrim(parse_url($src,PHP_URL_PATH) ?: '', '/'));
            // Old editor nodes and public-board comments can point at a different URL for this same file.
            if (!Str::isUuid($id) || ($stored ? !$stored->has($id) : $src !== $prefix.$id.'/')) {
                $image->replaceWith($doc->createTextNode($image->getAttribute('alt')));
                continue;
            }
            if ($image->tagName !== 'img' || $src !== $prefix.$id.'/') {
                $local = $doc->createElement('img');
                $local->setAttribute('src',$prefix.$id.'/');
                foreach (['alt','title'] as $attr) {
                    if ($image->hasAttribute($attr)) $local->setAttribute($attr,$image->getAttribute($attr));
                }
                $image->replaceWith($local);
            }
        }
        $result = '';
        foreach ($doc->getElementsByTagName('body')->item(0)->childNodes as $child) {
            $result .= $doc->saveHTML($child);
        }
        return $result;
    }

    public static function bind(string $html, CommentThread $thread, string $comment): void
    {
        if (!str_contains($html, '<img')) return;
        $ids = (new EditorImageReferences($html))->ids();
        $rows = DB::table('file_assets')->whereIn('id',$ids)->where('entity_type','COMMENT_DESCRIPTION')
            ->where('workspace_id',$thread->workspace)->where('project_id',$thread->project)
            ->whereNull('issue_id')->whereNull('page_id')->whereNull('draft_issue_id')->whereNull('user_id')
            ->whereNull('deleted_at')->where('is_uploaded',true)->where('is_deleted',false)->where('is_archived',false)
            ->where(fn($query)=>$query->where('comment_id',$comment)->orWhere(fn($q)=>$q->whereNull('comment_id')->where('created_by_id',$thread->actor)));
        if ((clone $rows)->orderBy('id')->lockForUpdate()->pluck('id')->count() !== count($ids)) {
            ProjectAccess::reject(['comment_html'=>['A referenced comment image is unavailable.']],400);
        }
        $rows->whereNull('comment_id')->update(['comment_id'=>$comment,'updated_by_id'=>$thread->actor,'updated_at'=>now()]);
    }
}
