<?php

namespace App\Space;

use App\WorkItems\ProjectAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class BoardManagementController
{
    public function show(Request $request): Response
    {
        $access = ProjectAccess::resolve($request);
        $query = $this->boards($access);
        if ($id = $request->route('board')) {
            $query->where('id', $id);
        }
        $board = $query->first();
        if (!$board && $id) {
            abort(404);
        }
        return response()->json($board ? PublishedBoard::settings($board) : (object) []);
    }

    public function write(Request $request): Response
    {
        return DB::transaction(function () use ($request): Response {
            $access = ProjectAccess::resolve($request, true);
            if ($access->project->role !== 20 && $access->project->workspace_role !== 20) {
                ProjectAccess::denied();
            }
            $query = $this->boards($access);
            if ($id = $request->route('board')) {
                $query->where('id', $id);
            }
            $board = $query->lockForUpdate()->first();
            if ($id && !$board) {
                abort(404);
            }
            if ($request->isMethod('delete')) {
                $query->update(['deleted_at' => now(), 'updated_at' => now(), 'updated_by_id' => $access->actor]);
                return response()->noContent();
            }
            $rules = ['is_disabled' => 'boolean', 'is_comments_enabled' => 'boolean', 'is_reactions_enabled' => 'boolean',
                'is_votes_enabled' => 'boolean', 'is_activity_enabled' => 'boolean', 'intake' => ['nullable', 'uuid'],
                'view_props' => 'array', 'views' => 'array'];
            $validator = Validator::make($request->all(), $rules);
            if ($validator->fails()) {
                return response()->json($validator->errors(), 400);
            }
            $input = $validator->validated();
            if (isset($input['intake']) && !DB::table('intakes')->where('id', $input['intake'])
                ->where('project_id', $access->project->id)->where('workspace_id',$access->project->workspace_id)->whereNull('deleted_at')
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('projects')->whereColumn('projects.id','intakes.project_id')->where('projects.intake_view',true))->exists()) {
                return response()->json(['error' => 'Intake is not valid'], 400);
            }
            $values = array_intersect_key($input, array_flip(['is_disabled', 'is_comments_enabled', 'is_reactions_enabled',
                'is_votes_enabled', 'is_activity_enabled']));
            if (array_key_exists('intake', $input)) {
                $values['intake_id'] = $input['intake'];
            }
            if (isset($input['views']) || isset($input['view_props'])) {
                $values['view_props'] = json_encode((object) ($input['views'] ?? $input['view_props']), JSON_THROW_ON_ERROR);
            }
            $now = now();
            $values += ['updated_at' => $now, 'updated_by_id' => $access->actor];
            if (!$board) {
                $id = (string) Str::uuid();
                DB::table('deploy_boards')->insert($values + ['id' => $id, 'entity_name' => 'project', 'entity_identifier' => $access->project->id,
                    'project_id' => $access->project->id, 'workspace_id' => $access->project->workspace_id, 'anchor' => bin2hex(random_bytes(16)),
                    'view_props' => json_encode(array_fill_keys(['list', 'kanban', 'calendar', 'gantt', 'spreadsheet'], true)),
                    'is_disabled' => false, 'is_comments_enabled' => false, 'is_reactions_enabled' => false,
                    'is_votes_enabled' => false, 'is_activity_enabled' => true, 'created_at' => $now, 'created_by_id' => $access->actor]);
            } else {
                $id = $board->id;
                $query->update($values);
            }
            return response()->json(PublishedBoard::settings($this->boards($access)->where('id', $id)->first()));
        });
    }

    private function boards(ProjectAccess $access): Builder
    {
        return DB::table('deploy_boards')->where('entity_name', 'project')
            ->where('workspace_id', $access->project->workspace_id)->where('project_id', $access->project->id)
            ->where('entity_identifier', $access->project->id)->whereNull('deleted_at');
    }
}
