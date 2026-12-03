<?php

namespace App\WorkItems;

use Illuminate\Support\Facades\DB;

final class IssueParent
{
    /** The caller holds the project's write lock for the entire hierarchy change. */
    public static function validate(ProjectAccess $access, ?string $parent, array $children): void
    {
        if ($access->project->role < 15) {
            ProjectAccess::denied();
        }
        if ($parent === null) {
            return;
        }
        if (\App\Backtask\WorkspaceMode::enabled($access->project->workspace_id) && !\App\Backtask\ProjectDisplay::get($access->project->id)['parent_issues']) {
            ProjectAccess::reject(['error'=>'parent_issues_disabled'],409);
        }
        if (!WorkItemRead::query($access)->where('i.id', $parent)->exists()) {
            ProjectAccess::reject(['parent' => ['Choose an active work item in this project.']], 400);
        }
        $seen = array_fill_keys($children, true);
        $rows = DB::table('issues')->where('workspace_id', $access->project->workspace_id)->where('project_id', $access->project->id);
        while ($parent !== null) {
            if (isset($seen[$parent])) {
                ProjectAccess::reject(['parent' => ['A work item cannot be its own ancestor.']], 400);
            }
            $seen[$parent] = true;
            $parent = (clone $rows)->where('id', $parent)->value('parent_id');
        }
    }
}
