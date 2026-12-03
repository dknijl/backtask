<?php

namespace App\Backtask;

use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemRead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ProjectSummary
{
    public function __invoke(Request $request): JsonResponse
    {
        $scope = ProjectAccess::resolve($request);
        abort_unless(WorkspaceMode::enabled($scope->project->workspace_id), 404);
        $states = WorkItemRead::query($scope)->select('i.state_id')->selectRaw('count(*) as total')
            ->groupBy('i.state_id')->pluck('total', 'state_id');
        return response()->json((object)$states->all());
    }
}
