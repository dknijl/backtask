<?php

namespace App\Backtask;

use App\Assets\AttachmentPreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class WikiAttachments
{
    public static function listFor(WikiScope $scope, string $page): array
    {
        return DB::table('backtask_wiki_attachments')->where('page_id',$page)->whereNull('deleted_at')
            ->orderBy('created_at')->get()->map(fn($row)=>self::resource($scope,$row))->all();
    }

    private static function resource(WikiScope $scope, object $row): array
    {
        $url = $scope->base(true).$row->page_id.'/attachments/'.$row->id.'/';
        return ['id'=>$row->id,'name'=>$row->name,'size'=>(int)$row->size,'mime_type'=>$row->mime_type,
            'url'=>$url,'download_url'=>$url.'?download=1'];
    }

    public static function key(WikiScope $scope, string $page, string $id): string
    {
        return 'backtask-wiki/'.$scope->access->project->workspace_id.'/'.$scope->access->project->id.'/'.$page.'/'.$id;
    }

    public static function image(string $mime): bool
    {
        return in_array($mime,['image/png','image/jpeg','image/gif','image/webp'],true);
    }

    public static function inspect(string $name,string $bytes): array
    {
        $name = trim(preg_replace('/[\x00-\x1F\x7F]/u','',basename(str_replace('\\','/',$name)))??'');
        abort_if($name==='' || mb_strlen($name)>240 || strlen($bytes)>20*1024*1024,422,'Invalid attachment name or file size.');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream';
        if (self::image($mime)) {
            $dimensions = @getimagesizefromstring($bytes);
            abort_if(!$dimensions || $dimensions[0]*$dimensions[1]>16000000,422,'Invalid image or image too large.');
        }
        return ['name'=>$name,'size'=>strlen($bytes),'mime_type'=>$mime];
    }

    /** Caller inserts inside a transaction and cleans its newly allocated object on rollback. */
    public static function store(WikiScope $scope,string $page,string $id,array $metadata,string $bytes): object
    {
        $row = $metadata + ['id'=>$id,'page_id'=>$page,'created_by'=>$scope->access->actor,'created_at'=>now()];
        DB::table('backtask_wiki_attachments')->insert($row);
        Storage::disk('assets')->put(self::key($scope,$page,$id),$bytes);
        \App\AttachmentSearch\IndexAttachment::enqueue('wiki',$id);
        return (object)$row;
    }

    public function index(Request $request): JsonResponse
    {
        $scope=WikiScope::resolve($request);
        return response()->json(self::listFor($scope,$scope->page($request->route('page'))->id));
    }

    public function upload(Request $request): JsonResponse
    {
        $scope=WikiScope::resolve($request);
        $scope->writer();
        $page=$scope->page($request->route('page'))->id;
        $file=$request->file('file');
        abort_unless($file instanceof UploadedFile && $file->isValid() && $file->getSize()<=20*1024*1024,422,'Invalid upload.');
        $bytes=$file->getContent();
        $metadata=self::inspect($file->getClientOriginalName(),$bytes);
        $id=(string)Str::uuid();
        try {
            return DB::transaction(function() use($request,$id,$page,$bytes,$metadata) {
                $scope=WikiScope::resolve($request,true);
                $scope->writer();
                $scope->page($page);
                $row=self::store($scope,$page,$id,$metadata,$bytes);
                return response()->json(self::resource($scope,$row),201);
            });
        } catch (\Throwable $failure) {
            Storage::disk('assets')->delete(self::key($scope,$page,$id));
            throw $failure;
        }
    }

    public function download(Request $request): HttpResponse
    {
        $scope=WikiScope::resolve($request);
        $page=$scope->page($request->route('page'));
        $row=DB::table('backtask_wiki_attachments')->where('page_id',$page->id)->where('id',$request->route('asset'))->whereNull('deleted_at')->firstOrFail();
        $key=self::key($scope,$page->id,$row->id);
        $disk=Storage::disk('assets');
        abort_unless($disk->exists($key),404);
        if ($request->boolean('preview')) return app(AttachmentPreview::class)->response($key, $row->name, $row->mime_type, $request->header('Accept') === 'text/plain');
        $inline=!$request->boolean('download') && self::image($row->mime_type);
        $disposition=HeaderUtils::makeDisposition($inline?'inline':'attachment',$row->name,'wiki-attachment');
        return response()->stream(function() use($disk,$key){
            $stream=$disk->readStream($key);
            try {fpassthru($stream);} finally {fclose($stream);}
        },200,['Content-Disposition'=>$disposition,'Content-Type'=>$inline?$row->mime_type:'application/octet-stream',
            'Content-Length'=>(string)$row->size,'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff',
            'Content-Security-Policy'=>"sandbox; default-src 'none'"]);
    }

    public function remove(Request $request): Response
    {
        return DB::transaction(function() use($request) {
            $scope=WikiScope::resolve($request,true);
            $scope->writer();
            $page=$scope->page($request->route('page'))->id;
            $id=$request->route('asset');
            $changed=DB::table('backtask_wiki_attachments')->where('page_id',$page)->where('id',$id)->whereNull('deleted_at')->update(['deleted_at'=>now()]);
            abort_unless($changed,404);
            DB::afterCommit(fn()=>Storage::disk('assets')->delete(self::key($scope,$page,$id)));
            return response()->noContent();
        });
    }
}
