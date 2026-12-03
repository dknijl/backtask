<?php

namespace App\Pages;

use App\Backtask\WikiAttachments;
use App\Backtask\WikiMarkdown;
use App\Backtask\WikiScope;
use App\Collaboration\DocumentCodec;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Throwable;

final class WikiToDocument
{
    private static function destination(string $wiki): string
    {
        return Uuid::uuid5($wiki,'backtask:project-document')->toString();
    }

    public function __invoke(Request $request): JsonResponse
    {
        $input=$request->validate(['dry_run'=>'required|boolean','proof'=>'nullable|string|size:64']);
        $preview=(bool)$input['dry_run'];
        $written=[];
        try {
            return DB::transaction(function() use ($request,$preview,$input,&$written) {
                $scope=WikiScope::resolve($request,true);
                $scope->writer();
                $page=$scope->page($request->route('page'));
                $project=$scope->access->project;
                abort_unless(DB::table('projects')->where('id',$project->id)->value('page_view'),409,'Enable project documents first.');
                $id=self::destination($page->id);
                $root=dirname(rtrim($scope->base(),'/')).'/pages/';
                $url=$root.$id.'/';
                $existing=DB::table('pages')->where('id',$id)->exists();
                if ($existing) {
                    $visible=ProjectPages::visible($scope->access)->where('p.id',$id)->whereNull('p.archived_at')->exists();
                    abort_unless($visible,409,'The destination was archived, deleted or made private.');
                    return response()->json(['state'=>'existing','url'=>$url,'document_id'=>$id]);
                }
                $source=(new WikiMarkdown($scope,$page->id))->render($page->body);
                $urls=[];$files=[];$copies=[];$links=[];
                $disk=Storage::disk('assets');
                foreach (WikiAttachments::listFor($scope,$page->id) as $attachment) {
                    $assetId=Uuid::uuid5($id,$attachment['id'])->toString();
                    $route=WikiAttachments::image($attachment['mime_type'])?'assets.project.read':'assets.project.download';
                    $destination=rtrim(route($route,['slug'=>$scope->slug,'project'=>$project->id,'asset'=>$assetId],false),'/').'/';
                    $sourceKey=WikiAttachments::key($scope,$page->id,$attachment['id']);
                    abort_unless($disk->exists($sourceKey),409,'A Wiki attachment is unavailable.');
                    $copies[]=['id'=>$assetId,'source'=>$sourceKey,'key'=>$project->workspace_id.'/'.$assetId.'/wiki-file','file'=>$attachment];
                    $files[$attachment['url']]=['name'=>$attachment['name'],'url'=>$destination,'embedded'=>false];
                    $urls[$attachment['url']]=$destination;
                    $urls[$attachment['download_url']]=$destination;
                }
                $visible=ProjectPages::visible($scope->access)->whereNull('p.archived_at')->select('p.id');
                foreach ($source['links'] as $link) {
                    $target=$link['url'];
                    if ($link['type']==='wiki') {
                        $copy=self::destination($link['id']);
                        if ($link['id']===$page->id || (clone $visible)->where('p.id',$copy)->exists()) $target=$root.$copy.'/';
                    }
                    $urls[$link['url']]=$target;
                    $links[]=['title'=>$link['title'],'source'=>$link['url'],'destination'=>$target];
                }
                $converter=new WikiDocumentContent($urls,$files,$scope->base().$page->id.'/');
                $body=$converter->convert($source['html']);
                $parent=$page->parent_id?self::destination($page->parent_id):null;
                if ($parent && !(clone $visible)->where('p.id',$parent)->where('p.access',$page->visibility==='private'?1:0)->exists()) $parent=null;
                $report=['state'=>'preview','url'=>$url,'document_id'=>$id,'source_version'=>(int)$page->version,
                    'links'=>$links,'attachments'=>array_map(fn($entry)=>['name'=>$entry['file']['name'],'source'=>$entry['file']['url'],'destination'=>$urls[$entry['file']['url']]],$copies),
                    'warnings'=>array_values(array_unique(array_merge($source['warnings'],$converter->warnings))),'parent_id'=>$parent];
                $report['proof']=hash_hmac('sha256',json_encode([$scope->access->actor,$page->id,$report,$body],JSON_THROW_ON_ERROR),config('app.key'));
                try {
                    $doc=DocumentCodec::fromBody($page->title,$body);
                } catch (DomainException) {
                    abort(422,'This page cannot be converted to the installed document format.');
                }
                if ($preview) return response()->json($report);
                abort_unless(isset($input['proof']) && hash_equals($report['proof'],$input['proof']),409,'Preview the current version before copying.');
                $actor=$scope->access->actor;
                $stamp=['workspace_id'=>$project->workspace_id,'created_by_id'=>$actor,'updated_by_id'=>$actor,'created_at'=>now(),'updated_at'=>now()];
                DB::table('pages')->insert($stamp+['id'=>$id,'name'=>$page->title,'owned_by_id'=>$actor,'access'=>$page->visibility==='private'?1:0,
                    'description_html'=>$doc->projection->html,'description_json'=>json_encode($doc->projection->json,JSON_THROW_ON_ERROR),
                    'description_stripped'=>html_entity_decode(strip_tags($doc->projection->html),ENT_QUOTES|ENT_HTML5,'UTF-8'),
                    'is_locked'=>false,'is_global'=>false,'color'=>'','parent_id'=>$parent,'view_props'=>'{}','logo_props'=>'{}','sort_order'=>$page->position]);
                $binary=DB::connection()->getDriverName()==='sqlite'?"CAST(decode(?, 'base64') AS BLOB)":"decode(?, 'base64')";
                DB::update("UPDATE pages SET description_binary=$binary WHERE id=?",[$doc->snapshot,$id]);
                DB::table('project_pages')->insert($stamp+['id'=>(string)Str::uuid(),'page_id'=>$id,'project_id'=>$project->id]);
                foreach ($copies as $copy) {
                    $file=$copy['file'];
                    $written[]=$copy['key'];
                    abort_unless($disk->copy($copy['source'],$copy['key']),500,'The attachment copy failed.');
                    DB::table('file_assets')->insert($stamp+['id'=>$copy['id'],'asset'=>$copy['key'],'entity_type'=>'PAGE_DESCRIPTION','page_id'=>$id,
                        'project_id'=>$project->id,'attributes'=>json_encode(['name'=>$file['name'],'size'=>$file['size'],'type'=>$file['mime_type']],JSON_THROW_ON_ERROR),
                        'size'=>$file['size'],'storage_metadata'=>'{}','is_deleted'=>false,'is_uploaded'=>true,'is_archived'=>false]);
                }
                $report['state']='copied';
                return response()->json($report,201);
            });
        } catch (Throwable $error) {
            foreach ($written as $key) Storage::disk('assets')->delete($key);
            throw $error;
        }
    }
}
