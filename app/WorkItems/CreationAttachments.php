<?php

namespace App\WorkItems;

use App\Assets\AssetController;
use Illuminate\Support\Facades\DB;

final class CreationAttachments
{
    /** The containing issue/draft write also owns the transaction and project membership lock. */
    public static function bind(ProjectAccess $access,string $target,array $ids,bool $draft=false): void
    {
        if (!$ids) return;
        $rows=DB::table('file_assets')->whereIn('id',$ids)->where('entity_type','ISSUE_ATTACHMENT')
            ->where('workspace_id',$access->project->workspace_id)->where('project_id',$access->project->id)->where('created_by_id',$access->actor)
            ->where(fn ($scope) => $scope->whereNull('issue_id')->when(!$draft, fn ($q) => $q->orWhere('issue_id',$target)))
            ->whereNull('draft_issue_id')->whereNull('comment_id')->whereNull('page_id')
            ->whereNull('deleted_at')->where('is_deleted',false)->where('is_archived',false)->where('is_uploaded',true);
        $assets=(clone $rows)->orderBy('id')->lockForUpdate()->get();
        if($assets->count()!==count($ids)) ProjectAccess::reject(['attachment_ids'=>['Choose completed uploads from this project.']],400);
        $new = $assets->whereNull('issue_id');
        if ($new->isEmpty()) return;
        $rows->whereNull('issue_id')->update(($draft?['entity_type'=>'DRAFT_ISSUE_ATTACHMENT','draft_issue_id'=>$target]:['issue_id'=>$target])+['updated_at'=>now(),'updated_by_id'=>$access->actor]);
        if(!$draft) foreach($new as $asset) {
            $asset->issue_id=$target;
            AssetController::attachmentActivity($asset,$access->actor,false);
            \App\AttachmentSearch\IndexAttachment::enqueue('issue',$asset->id);
        }
    }
}
