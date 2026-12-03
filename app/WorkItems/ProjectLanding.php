<?php

namespace App\WorkItems;

use App\Auth\MemberSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProjectLanding
{
    public function __invoke(Request $request, MemberSession $session): \Symfony\Component\HttpFoundation\Response
    {
        if (!$session->user()) {
            return redirect('/?'.http_build_query(['next_path' => $request->getRequestUri()]));
        }
        $access = ProjectAccess::resolve($request, allowArchived:true);
        if ($access->project->archived_at) return \App\Backtask\ArchivedProject::screen($request,$access);
        $project = $access->project;
        if (\App\Backtask\WorkspaceMode::enabled($project->workspace_id)) {
            return redirect('/'.rawurlencode($request->route('slug')).'/projects/'.$project->id.'/home/');
        }
        $saved = DB::table('project_user_properties')->where('workspace_id', $project->workspace_id)->where('project_id',$project->id)
            ->where('user_id', $access->actor)->whereNull('deleted_at')->value('preferences');
        $mode = json_decode($saved ?? '{}', true)['navigation']['default_tab'] ?? 'work_items';
        $options = DB::table('projects')->where('id', $project->id)->first(['cycle_view','module_view','page_view','issue_views_view','intake_view']);
        $map = ['pages'=>$options->page_view, 'views'=>$options->issue_views_view, 'cycles'=>$project->role >= 15 && $options->cycle_view,
            'modules'=>$project->role >= 15 && $options->module_view, 'intake'=>$project->role >= 15 && $options->intake_view];
        $path = is_string($mode) && ($map[$mode] ?? false) ? $mode : 'issues';
        return redirect('/'.rawurlencode($request->route('slug')).'/projects/'.$project->id.'/'.$path.'/');
    }
}
