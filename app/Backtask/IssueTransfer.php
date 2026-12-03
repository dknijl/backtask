<?php
namespace App\Backtask;

use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemRead;
use App\WorkItems\WorkItemWrite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class IssueTransfer
{
    private const CARRY = ['issue_comments','issue_attachments','issue_links','issue_reactions','issue_votes','issue_description_versions','issue_versions','issue_activities'];
    private const LOCAL = ['cycle_issues','module_issues','issue_labels','issue_assignees','issue_subscribers','issue_mentions'];

    public function duplicate(Request $request):JsonResponse
    {
        $copies=[];
        try {
            return DB::transaction(function() use($request,&$copies){
            $scope=ProjectAttributes::access($request,true);
            abort_unless($scope->project->role>=15,403);
            $row=WorkItemRead::one($scope,'id',$request->route('issue'));
            $data=WorkItemRead::resource($row,false);
            $input=$request->validate(['name'=>'required|string|max:255']);
            $body=$input+array_intersect_key($data,array_flip(['state_id','priority','start_date','target_date','parent_id','assignee_ids','label_ids','category_ids','version_ids','milestone_ids']));
            if($row->type_id)$body['type_id']=$row->type_id;
            $body['custom_fields']=(array)$data['custom_fields'];
            $write=clone $request;$route=clone $request->route();$route->forgetParameter('issue');
            $write->setRouteResolver(fn()=>$route);$write->setJson(new \Symfony\Component\HttpFoundation\InputBag($body));$write->replace($body);
            $created=app(WorkItemWrite::class)->save($write);
            $assets = DB::table('file_assets')->where('workspace_id', $scope->project->workspace_id)->where('project_id', $scope->project->id)
                ->where('issue_id', $row->id)->whereNull('deleted_at')->whereNull('comment_id')->whereNull('page_id')->whereNull('draft_issue_id')
                ->where('is_deleted', false)->where('is_uploaded', true)->whereIn('entity_type', ['ISSUE_ATTACHMENT', 'ISSUE_DESCRIPTION'])->get();
            $images = [];
            foreach ($assets as $asset) {
                $newId = (string) Str::uuid();
                $key = $scope->project->workspace_id.'/'.$newId.'/'.basename($asset->asset);
                $copies[] = $key;
                abort_unless(Storage::disk('assets')->copy($asset->asset, $key), 503);
                DB::table('file_assets')->insert(array_replace((array)$asset, ['id'=>$newId, 'asset'=>$key, 'issue_id'=>$created->id,
                    'entity_identifier'=>$created->id, 'created_at'=>now(), 'updated_at'=>now(), 'created_by_id'=>$scope->actor,
                    'updated_by_id'=>$scope->actor, 'external_id'=>null]));
                if ($asset->entity_type === 'ISSUE_DESCRIPTION') {
                    $images[$asset->id] = ['id'=>$newId, 'url'=>route('assets.project.read', [
                        'slug'=>$request->route('slug'), 'project'=>$scope->project->id, 'asset'=>$newId], false).'/'];
                }
            }
            $this->copyDescription($row, $data['description_binary'], $created->id, $input['name'], $images);
            return response()->json(['id'=>$created->id,'url'=>$this->url($request,$scope,$created->sequence_id)],201);
            });
        } catch(\Throwable $failure){
            if($copies)Storage::disk('assets')->delete($copies);
            throw $failure;
        }
    }

    private function copyDescription(object $original, ?string $snapshot, string $copy, string $title, array $images): void
    {
        $html = $original->description_html ?? '';
        $json = $original->description_json;
        if ($images && $snapshot) {
            try {
                $current = \App\Collaboration\DocumentCodec::sync($snapshot)->projection;
                abort_unless($current->html === $html && $current->json == json_decode($json ?? '{}'), 409,
                    'Reconcile the saved issue description before duplication.');
                $doc = \App\Collaboration\DocumentCodec::duplicate($snapshot, $images, $title);
            } catch (\DomainException) {
                abort(409, 'This description cannot be duplicated without losing content.');
            }
            $snapshot = $doc->snapshot;
            $html = $doc->projection->html;
            $json = json_encode($doc->projection->json, JSON_THROW_ON_ERROR);
        } elseif ($images) {
            $html = (new \App\Assets\EditorImageReferences($html))->html($images);
            $tree = json_decode($json ?? 'null');
            if (is_object($tree)) {
                \App\Assets\EditorImageReferences::json($tree, $images);
                $json = json_encode($tree, JSON_THROW_ON_ERROR);
            }
        }
        DB::table('issues')->where('id', $copy)->update(['description_html'=>$html, 'description_json'=>$json,
            'description_stripped'=>$original->description_stripped]);
        if ($snapshot !== null) {
            $binary = DB::connection()->getDriverName() === 'sqlite' ? "CAST(decode(?, 'base64') AS BLOB)" : "decode(?, 'base64')";
            DB::update("UPDATE issues SET description_binary=$binary WHERE id=?", [$snapshot, $copy]);
        }
    }

    private function url(Request $request,ProjectAccess $access,int $sequence):string
    {
        return '/'.rawurlencode($request->route('slug')).'/browse/'.rawurlencode($access->project->identifier).'-'.$sequence.'/';
    }

    private function mapping(ProjectAccess $source,ProjectAccess $dest,object $row):array
    {
        $state=DB::table('states')->where('id',$row->state_id)->firstOrFail();
        $states=DB::table('states')->where('project_id',$dest->project->id)->whereNull('deleted_at')->where('group','!=','triage')->orderBy('sequence')->get();
        $target=$states->firstWhere('name',$state->name) ?? $states->firstWhere('group',$state->group) ?? $states->firstWhere('default',true) ?? $states->first();
        abort_unless($target,422);
        $sourceTypes=ProjectAttributes::types($source)->get()->keyBy('id');$types=ProjectAttributes::types($dest)->get();
        $type=$types->firstWhere('name',$sourceTypes->get($row->type_id)?->name) ?? $types->firstWhere('is_default',true);
        $issue=WorkItemRead::resource($row,false);$mapped=[];
        foreach(['category_ids'=>'categories','version_ids'=>'versions','milestone_ids'=>'versions','label_ids'=>'labels'] as $field=>$catalog){
            $table=$catalog==='labels'?'labels':'backtask_'.$catalog;
            $names=DB::table($table)->where('project_id',$source->project->id)->whereIn('id',$issue[$field])->pluck('name');
            $mapped[$field]=DB::table($table)->where('project_id',$dest->project->id)->whereIn('name',$names)
                ->when($catalog==='versions',fn($q)=>$q->where('archived',false))->when($catalog==='labels',fn($q)=>$q->whereNull('deleted_at'))->orderBy('id')->pluck('id')->all();
        }
        $mapped['assignee_ids']=DB::table('project_members as pm')->join('workspace_members as wm',fn($j)=>$j->on('wm.member_id','=','pm.member_id')->on('wm.workspace_id','=','pm.workspace_id'))
            ->where('pm.project_id',$dest->project->id)->whereIn('pm.member_id',$issue['assignee_ids'])->whereNull('pm.deleted_at')->whereNull('wm.deleted_at')
            ->where('pm.is_active',true)->where('wm.is_active',true)->orderBy('pm.member_id')->pluck('pm.member_id')->all();
        $fields=collect(CustomFields::catalog($source->project->id))->keyBy('id');
        $targetFields=collect(CustomFields::catalog($dest->project->id));
        $mapped['custom_fields']=[];
        foreach((array)$issue['custom_fields'] as $id=>$value){
            $definition=$fields->get($id);
            $match=$targetFields->first(fn($f)=>$definition && $f->name===$definition->name && $f->kind===$definition->kind && (!$f->type_ids || in_array($type?->id,$f->type_ids,true)));
            if($match)$mapped['custom_fields'][$match->id]=$value;
        }
        return ['state_id'=>$target->id,'state_name'=>$target->name,'type_id'=>$type?->id,'fields'=>$mapped];
    }

    public function move(Request $request):JsonResponse
    {
        return DB::transaction(function() use($request){
            $source=ProjectAttributes::access($request,true);
            abort_unless($source->project->role===20,403);
            $input=$request->validate(['destination'=>'required|uuid','token'=>'sometimes|string']);
            abort_if($source->project->id===$input['destination'],422);
            $dest=ProjectAccess::resolve($request,true,projectId:$input['destination']);
            abort_unless($dest->project->role===20,403);
            $id=$request->route('issue');$row=WorkItemRead::one($source,'id',$id);
            $project=$source->project->id;$target=$dest->project->id;
            $in=fn($table)=>DB::table($table)->where('project_id',$project)->where('issue_id',$id);
            $map=$this->mapping($source,$dest,$row);
            $comments=$in('issue_comments')->whereNull('deleted_at')->orderBy('id')->get(['id','updated_at']);
            $assets=DB::table('file_assets')->where('project_id',$project)->where(function($q) use($id,$in){
                $q->where('issue_id',$id)->orWhereIn('comment_id',$in('issue_comments')->select('id'));
            });
            $files=(clone $assets)->whereNull('deleted_at')->where('is_uploaded',true)->where('is_deleted',false)->orderBy('id')->get(['id','updated_at']);
            $summary=['source'=>$source->project->name,'destination'=>$dest->project->name,'state'=>$map['state_name'],'comments'=>$comments->count(),'files'=>$files->count()];
            $summary['token']=hash_hmac('sha256',json_encode([$source->actor,$project,$target,$id,$row->updated_at,$row->sequence_id,$map,$summary,$comments,$files],JSON_THROW_ON_ERROR),config('app.key'));
            if($request->routeIs('backtask.move-preview'))return response()->json($summary);
            abort_unless(hash_equals($summary['token'],$input['token']??''),409);
            abort_if($in('github_issue_syncs')->whereNull('deleted_at')->exists() || $in('intake_issues')->whereNull('deleted_at')->exists(),409);
            $sequence=\App\WorkItems\IssueCreation::nextSequence($target);
            $stamp=['created_at'=>now(),'updated_at'=>now(),'workspace_id'=>$source->project->workspace_id];
            DB::table('issue_sequences')->insert($stamp+['id'=>(string)Str::uuid(),'project_id'=>$target,'issue_id'=>$id,'sequence'=>$sequence,'deleted'=>false]);
            $descriptionIds=$in('issue_comments')->whereNotNull('description_id')->pluck('description_id');
            abort_if(DB::table('issue_comments')->where('project_id',$project)->where('issue_id','!=',$id)
                ->whereIn('description_id',$descriptionIds)->exists(),409,'A comment body is shared with another issue.');
            DB::table('descriptions')->where('project_id',$project)->whereIn('id',$descriptionIds)->update(['project_id'=>$target]);
            $assets->update(['project_id'=>$target]);
            foreach(self::CARRY as $table)$in($table)->update(['project_id'=>$target]);
            foreach(self::LOCAL as $table)$in($table)->whereNull('deleted_at')->update(['deleted_at'=>now(),'updated_at'=>now(),'updated_by_id'=>$source->actor]);
            DB::table('issue_relations')->where('project_id',$project)->where(fn($q)=>$q->where('issue_id',$id)->orWhere('related_issue_id',$id))->whereNull('deleted_at')->update(['deleted_at'=>now()]);
            DB::table('issues')->where('project_id',$project)->where('parent_id',$id)->update(['parent_id'=>null,'updated_at'=>now()]);
            foreach(['user_favorites'=>'entity_type','user_recent_visits'=>'entity_name'] as $table=>$field) DB::table($table)->where('project_id',$project)->where('entity_identifier',$id)->where($field,'issue')->delete();
            foreach(['backtask_issue_categories','backtask_issue_versions','backtask_custom_issue_values'] as $table)DB::table($table)->where('issue_id',$id)->delete();
            DB::table('backtask_shared_files')->where('project_id',$project)->where('issue_id',$id)->update(['issue_id'=>null]);
            DB::table('issues')->where('id',$id)->update(['project_id'=>$target,'parent_id'=>null,'estimate_point_id'=>null,'state_id'=>$map['state_id'],'type_id'=>$map['type_id'],'sequence_id'=>$sequence,'updated_at'=>now(),'updated_by_id'=>$source->actor,
                'completed_at'=>DB::table('states')->where('id',$map['state_id'])->value('group')==='completed'?($row->completed_at??now()):null]);
            $write=clone $request;$route=clone $request->route();$route->setParameter('project',$target);$write->setRouteResolver(fn()=>$route);
            $write->setJson(new \Symfony\Component\HttpFoundation\InputBag($map['fields']));$write->replace($map['fields']);
            app(WorkItemWrite::class)->save($write);
            CustomFields::assign($dest,'issue',$id,$map['type_id'],$map['fields']['custom_fields'],true);
            return response()->json(['id'=>$id,'url'=>$this->url($request,$dest,$sequence)]);
        },3);
    }

    public static function oldDestination(Request $request, ProjectAccess $source,int $sequence):?string
    {
        $row=DB::table('issue_sequences as seq')->join('issues as i','i.id','=','seq.issue_id')->where('seq.project_id',$source->project->id)
            ->where('seq.workspace_id',$source->project->workspace_id)->whereColumn('i.workspace_id','seq.workspace_id')
            ->where('seq.sequence',$sequence)->whereColumn('i.project_id','!=','seq.project_id')->whereNull('seq.deleted_at')->whereNull('i.deleted_at')
            ->first(['i.id','i.project_id','i.sequence_id']);
        if(!$row)return null;
        $dest=ProjectAccess::resolve($request,projectId:$row->project_id);
        WorkItemRead::one($dest,'id',$row->id);
        return route('web.browse',['slug'=>$request->route('slug'),'identifier'=>$dest->project->identifier,'sequence'=>$row->sequence_id],false);
    }
}
