<?php

namespace App\Backtask;

use App\WorkItems\ProjectAccess;
use App\Workspaces\WorkspaceAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class WorkspacePreferences
{
    public static function get(string $workspace): array
    {
        return (array) (DB::table('backtask_workspace_preferences')->where('workspace_id',$workspace)
            ->first(['default_language','project_creation_role','text_format']) ?? ['default_language'=>'ja','project_creation_role'=>15,'text_format'=>'markdown']);
    }

    public static function createRole(string $workspace): int
    {
        return WorkspaceMode::enabled($workspace) ? (int) self::get($workspace)['project_creation_role'] : 15;
    }

    public static function format(string $workspace,string $project): string
    {
        return DB::table('backtask_project_text_rules')->where('project_id',$project)->value('text_format') ?? self::get($workspace)['text_format'];
    }

    public function settings(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $write=!$request->isMethodSafe();
            $scope=WorkspaceAccess::resolve($request,$write)->workspace;
            abort_unless(WorkspaceMode::enabled($scope->id),404);
            if ($write) {
                abort_unless($scope->role===20,403);
                $data=$request->validate(['default_language'=>'sometimes|in:en,fr,es,ja,zh-CN,zh-TW,ru,it,cs,sk,de,ua,pl,ko,pt-BR,id,ro,vi-VN,tr-TR,ka-ge,nl,bg',
                    'project_creation_role'=>'sometimes|integer|in:15,20','text_format'=>'sometimes|in:markdown,backlog']);
                if ($data) DB::table('backtask_workspace_preferences')->upsert(['workspace_id'=>$scope->id]+$data,'workspace_id',array_keys($data));
            }
            return response()->json(self::get($scope->id));
        },3);
    }

    public function project(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $write=!$request->isMethodSafe();
            $scope=ProjectAccess::resolve($request,$write)->project;
            abort_unless(WorkspaceMode::enabled($scope->workspace_id),404);
            $rows=DB::table('backtask_project_text_rules')->where('project_id',$scope->id);
            if ($write) {
                abort_unless($scope->role===20 || $scope->workspace_role===20,403);
                $value=$request->validate(['text_format'=>'required|in:inherit,markdown,backlog'])['text_format'];
                if ($value==='inherit') $rows->delete();
                else DB::table('backtask_project_text_rules')->upsert(['project_id'=>$scope->id,'text_format'=>$value],'project_id',['text_format']);
            }
            return response()->json(['text_format'=>$rows->value('text_format') ?? 'inherit','effective'=>self::format($scope->workspace_id,$scope->id)]);
        },3);
    }

    /** Apply an organization default only to a newly created, untouched profile joining its first workspace. */
    public static function firstMembership(string $workspace,string $person): void
    {
        if (!WorkspaceMode::enabled($workspace) || DB::table('workspace_members')->where('member_id',$person)->exists()) return;
        $language=self::get($workspace)['default_language'];
        if ($language!=='ja') DB::table('profiles')->where('user_id',$person)->where('is_onboarded',false)
            ->where('language','ja')->whereColumn('created_at','updated_at')->update(['language'=>$language,'updated_at'=>now()]);
    }
}
