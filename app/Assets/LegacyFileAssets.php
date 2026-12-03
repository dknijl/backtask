<?php

namespace App\Assets;

use App\Auth\MemberSession;
use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemRead;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class LegacyFileAssets
{
    public function resource(object $asset, ?string $slug=null): array
    {
        $url=$asset->workspace_id?'assets.legacy.workspace':'assets.legacy.user';
        $params=['key'=>basename($asset->asset)]+($asset->workspace_id?['workspace'=>$asset->workspace_id]:[]);
        $signed=URL::temporarySignedRoute($url,now()->addMinutes(10),$params+['content'=>1],absolute:false);
        $data=(array)$asset;
        $data['asset']=$signed;
        foreach (['workspace','user','issue','project','page','comment','draft_issue','created_by','updated_by'] as $key) {
            $data[$key]=$data[$key.'_id'];unset($data[$key.'_id']);
        }
        foreach (['is_deleted','is_uploaded','is_archived'] as $key) $data[$key]=(bool)$data[$key];
        $data['attributes']=json_decode($asset->attributes);
        $data['storage_metadata']=json_decode($asset->storage_metadata??'{}');
        if ($asset->issue_id && $asset->project_id && $slug) {
            $data['asset_url']=route('assets.attachments.read',['slug'=>$slug,'project'=>$asset->project_id,'issue'=>$asset->issue_id,'asset'=>$asset->id],false).'/';
        }
        return $data;
    }

    public function create(Request $request): Response
    {
        $file=$request->file('asset');
        $key=null;
        try {
            return DB::transaction(function () use ($request,$file,&$key) {
                $user=app(MemberSession::class)->lockedUser()??abort(401);
                $workspace=null;$scope=[];
                if ($slug=$request->route('slug')) {
                    $workspace=AssetPolicy::membership($user->id,$slug,null,true);
                    $scope['workspace_id']=$workspace->id;
                }
                if ($issue=$request->route('issue')) {
                    $access=ProjectAccess::resolve($request,true);
                    WorkItemRead::conversationIssue($access,$issue);
                    $scope+=['project_id'=>$access->project->id,'issue_id'=>$issue,'entity_type'=>'ISSUE_ATTACHMENT'];
                }
                abort_unless($file && $file->isValid() && $file->getSize()>0 && $file->getSize()<=config('instance.file_size_limit')
                    && in_array($file->getClientMimeType(),config('attachment_types'),true),400);
                $attrs=$request->input('attributes',[]);
                if (is_string($attrs)) $attrs=json_decode($attrs,true);
                abort_unless(is_array($attrs),400);
                $name=AssetController::fileName($file->getClientOriginalName());
                $id=(string)Str::uuid();
                $key=($workspace?$workspace->id.'/':'user-').$id.'-'.$name;
                $attrs['name']=AssetController::fileName(is_string($attrs['name']??null)?$attrs['name']:$name);
                $attrs['type']=$file->getClientMimeType();
                $attrs['size']=$file->getSize();
                $stream=fopen($file->getPathname(),'rb');
                try { Storage::disk('assets')->put($key,$stream); } finally { fclose($stream); }
                DB::table('file_assets')->insert($scope+['id'=>$id,'asset'=>$key,'created_by_id'=>$user->id,'updated_by_id'=>$user->id,
                    'created_at'=>now(),'updated_at'=>now(),'is_deleted'=>false,'is_archived'=>false,'is_uploaded'=>true,
                    'attributes'=>json_encode($attrs,JSON_THROW_ON_ERROR),'size'=>$file->getSize(),'storage_metadata'=>'{}']);
                $asset=DB::table('file_assets')->find($id);
                if ($issue) {
                    AssetController::attachmentActivity($asset,$user->id,false);
                    \App\AttachmentSearch\IndexAttachment::enqueue('issue',$asset->id);
                }
                return response()->json($this->resource($asset,$slug),201);
            });
        } catch (\Throwable $e) {
            if ($key) Storage::disk('assets')->delete($key);
            throw $e;
        }
    }

    public function metadata(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $write=!$request->isMethodSafe();
            $session=app(MemberSession::class);
            $user=($write?$session->lockedUser():$session->user())??abort(401);
            $workspace=$request->route('workspace');
            $key=$request->route('key');
            $rows=DB::table('file_assets')->where('asset',($workspace?$workspace.'/':'').$key)->whereNull('deleted_at');
            if ($workspace) {
                $scope=AssetPolicy::membership($user->id,null,$workspace,$write);
                $rows->where('workspace_id',$workspace);
            } else {
                $rows->whereNull('workspace_id')->where('created_by_id',$user->id);
            }
            if ($write) $rows->lockForUpdate();
            $assets=$rows->get();
            $allowed=$assets->filter(fn($asset)=>!$workspace || AssetPolicy::allowed($asset,$user->id,$scope,$write));
            if ($write) {
                abort_if($assets->isEmpty(),404);
                abort_unless($allowed->count()===$assets->count(),403);
                DB::table('file_assets')->whereIn('id',$allowed->pluck('id'))->update(['is_deleted'=>$request->isMethod('DELETE'),'updated_at'=>now(),'updated_by_id'=>$user->id]);
                return response()->noContent();
            }
            $visible=$allowed->reject(fn($asset)=>(bool)$asset->is_deleted);
            if ($request->query->has('content')) {
                $asset=$visible->first()??abort(404);
                return AssetController::delivery($request,$asset,false);
            }
            return response()->json($visible->isEmpty()?['status'=>false,'error'=>'Asset key does not exist']:
                ['status'=>true,'data'=>$visible->map(fn($row)=>$this->resource($row))->values()]);
        });
    }

    public function removeAttachment(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $row=DB::table('file_assets')->where('id',$request->route('asset'))->whereNull('deleted_at')->where('is_deleted',false)->lockForUpdate()->first()??abort(404);
            AssetPolicy::visible($request,$row,true);
            $actor=app(MemberSession::class)->lockedUser()->id;
            $meta=json_decode($row->storage_metadata??'{}',true)?:[];
            $meta['legacy_purge']=true;
            DB::table('file_assets')->where('id',$row->id)->update(['deleted_at'=>now(),'is_deleted'=>true,'updated_by_id'=>$actor,
                'updated_at'=>now(),'storage_metadata'=>json_encode($meta,JSON_THROW_ON_ERROR)]);
            AssetController::attachmentActivity($row,$actor,true);
            Queue::connection('database')->pushOn('domain',new PurgeLegacyAttachment($row->id));
            return response()->noContent();
        });
    }

    public function duplicate(Request $request): Response
    {
        $key=null;
        try {
            return DB::transaction(function () use ($request,&$key) {
                $actor=app(MemberSession::class)->lockedUser()?->id??abort(401);
                $workspace=AssetPolicy::membership($actor,$request->route('slug'),null,true);
                $asset=DB::table('file_assets')->where('workspace_id',$workspace->id)->where('id',$request->route('asset'))
                    ->whereNull('deleted_at')->where('is_deleted',false)->where('is_uploaded',true)->lockForUpdate()->first()??abort(404);
                abort_unless(AssetPolicy::allowed($asset,$actor,$workspace,false),403);
                $kind=$request->input('entity_type');$target=$request->input('entity_id');$project=$request->input('project_id')?:$asset->project_id;
                abort_unless(is_string($kind) && in_array($kind,[...AssetPolicy::PUBLIC_IMAGES,...array_keys(AssetPolicy::TARGETS)],true),400);
                abort_unless(!$target || Str::isUuid($target),400);
                if ($kind==='PROJECT_COVER') $project=$target;
                if ($project) {
                    abort_unless(Str::isUuid($project),400);
                    ProjectAccess::resolve($request,true,slug:$request->route('slug'),projectId:$project);
                }
                $values=['workspace_id'=>$workspace->id,'project_id'=>$project,'created_by_id'=>$actor,'entity_type'=>$kind];
                if ($field=AssetPolicy::TARGETS[$kind]??null) $values[$field]=$target?:null;
                if (in_array($kind,AssetPolicy::PROFILE,true)) {abort_unless($target===$actor,403);$values['user_id']=$actor;}
                abort_unless(AssetPolicy::allowed((object)$values,$actor,$workspace,true),403);
                $disk=Storage::disk('assets');
                abort_unless($disk->exists($asset->asset),404);
                $attrs=json_decode($asset->attributes,true);
                if (in_array($kind,AssetPolicy::PUBLIC_IMAGES,true)) {
                    $stream=$disk->readStream($asset->asset);
                    try {$type=(new \finfo(FILEINFO_MIME_TYPE))->buffer(fread($stream,8192));}finally{fclose($stream);}
                    abort_unless(in_array($type,['image/jpeg','image/png','image/gif','image/webp'],true),415);
                }
                $id=(string)Str::uuid();$key=$workspace->id.'/'.$id.'-'.AssetController::fileName($attrs['name']??'unnamed');
                $disk->copy($asset->asset,$key);
                DB::table('file_assets')->insert($values+['id'=>$id,'asset'=>$key,'created_at'=>now(),'updated_at'=>now(),
                    'is_uploaded'=>true,'is_deleted'=>false,'is_archived'=>false,'attributes'=>$asset->attributes,'size'=>$asset->size,'storage_metadata'=>$asset->storage_metadata]);
                return response()->json(['asset_id'=>$id]);
            });
        } catch (\Throwable $e) {
            if ($key) Storage::disk('assets')->delete($key);
            throw $e;
        }
    }
}
