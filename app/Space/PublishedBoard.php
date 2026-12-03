<?php

namespace App\Space;

use App\WorkItems\WorkItemRead;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PublishedBoard
{
    public static function active(): Builder
    {
        return DB::table('deploy_boards as b')->join('projects as p', 'p.id', '=', 'b.entity_identifier')
            ->join('workspaces as w', 'w.id', '=', 'b.workspace_id')->whereColumn('p.workspace_id', 'w.id')
            ->where(fn ($q) => $q->whereNull('b.project_id')->orWhereColumn('b.project_id', 'p.id'))
            ->where('b.entity_name', 'project')->where('b.is_disabled', false)
            ->whereNull('b.deleted_at')->whereNull('p.deleted_at')->whereNull('p.archived_at')->whereNull('w.deleted_at')
            ->select('b.*', 'w.slug', 'w.name as workspace_name', 'w.logo', 'w.logo_asset_id', 'p.name', 'p.identifier',
                'p.intake_view', 'p.description', 'p.icon_prop', 'p.emoji', 'p.cover_image', 'p.logo_props', 'p.cover_image_asset_id');
    }

    public static function byAnchor(string $anchor): object
    {
        return self::active()->where('b.anchor', $anchor)->first() ?? abort(404, 'Project is not published');
    }

    public static function metadata(object $board): array
    {
        return ['id' => $board->entity_identifier, 'identifier' => $board->identifier, 'name' => $board->name,
            'description' => $board->description, 'icon_prop' => json_decode($board->icon_prop ?? 'null'),
            'emoji' => $board->emoji, 'cover_image' => $board->cover_image];
    }

    public static function settings(object $board): array
    {
        $data = array_intersect_key((array) $board, array_flip(['id', 'entity_name', 'entity_identifier', 'anchor',
            'is_comments_enabled', 'is_reactions_enabled', 'is_votes_enabled', 'is_activity_enabled', 'is_disabled',
            'created_at', 'updated_at', 'deleted_at']));
        foreach (['is_comments_enabled', 'is_reactions_enabled', 'is_votes_enabled', 'is_activity_enabled', 'is_disabled'] as $setting) {
            $data[$setting] = (bool) $data[$setting];
        }
        return $data + ['view_props' => json_decode($board->view_props), 'workspace' => $board->workspace_id,
            'project' => $board->entity_identifier, 'intake' => $board->intake_id, 'created_by' => $board->created_by_id,
            'updated_by' => $board->updated_by_id];
    }

    public static function publicSettings(object $board): array
    {
        $settings = self::settings($board);
        if ($board->intake_id && (!$board->intake_view || !DB::table('intakes')->where('id',$board->intake_id)
            ->where('project_id',$board->entity_identifier)->where('workspace_id',$board->workspace_id)->whereNull('deleted_at')->exists())) {
            $settings['intake'] = null;
        }
        return $settings + [
            'project_details' => ['id' => $board->entity_identifier, 'identifier' => $board->identifier, 'name' => $board->name,
                'description' => $board->description, 'logo_props' => json_decode($board->logo_props ?? '{}') ?: (object) [], 'cover_image' => $board->cover_image,
                'cover_image_url' => $board->cover_image_asset_id ? '/api/assets/v2/static/'.$board->cover_image_asset_id.'/' : $board->cover_image],
            'workspace_detail' => ['id' => $board->workspace_id, 'slug' => $board->slug, 'name' => $board->workspace_name,
                'logo_url' => $board->logo_asset_id ? '/api/assets/v2/static/'.$board->logo_asset_id.'/' : $board->logo],
        ];
    }

    public static function items(object $board): Builder
    {
        return WorkItemRead::inProject($board->workspace_id, $board->entity_identifier);
    }

    public static function filter(Builder $query, Request $request): Builder
    {
        foreach (['priority', 'state', 'labels'] as $name) {
            $key = $name === 'state' && $request->filled('states') ? 'states' : $name;
            if (!$request->filled($key)) {
                continue;
            }
            $raw = $request->query($key);
            abort_unless(is_string($raw), 400);
            $values = explode(',', $raw);
            abort_if(count($values) > 100, 400);
            foreach ($values as $value) {
                abort_unless($name === 'priority' ? in_array($value, ['urgent', 'high', 'medium', 'low', 'none'], true) : Str::isUuid($value), 400);
            }
            if ($name === 'labels') {
                $query->whereExists(fn ($q) => $q->selectRaw('1')->from('issue_labels as il')->join('labels as l', 'l.id', '=', 'il.label_id')
                    ->whereColumn('il.issue_id', 'i.id')->whereColumn('il.project_id', 'i.project_id')->whereColumn('il.workspace_id', 'i.workspace_id')
                    ->whereColumn('l.project_id', 'i.project_id')->whereColumn('l.workspace_id', 'i.workspace_id')
                    ->whereNull('il.deleted_at')->whereNull('l.deleted_at')->whereIn('l.id', $values));
            } else {
                $query->whereIn($name === 'state' ? 'i.state_id' : 'i.priority', $values);
            }
        }
        return $query;
    }

    public static function summaries(object $board, Collection $rows): Collection
    {
        $items = $rows->map(self::itemSummary(...));
        foreach (['votes' => 'vote', 'reactions' => 'reaction'] as $feature => $field) {
            $key = $field.'_items';
            $groups = collect();
            if ($board->{'is_'.$feature.'_enabled'} && $rows->isNotEmpty()) {
                $groups = DB::table('issue_'.$feature.' as f')->leftJoin('users as u', 'u.id', '=', 'f.actor_id')
                    ->where('f.workspace_id', $board->workspace_id)->where('f.project_id', $board->entity_identifier)
                    ->whereIn('f.issue_id', $rows->pluck('id'))->whereNull('f.deleted_at')->orderBy('f.created_at')->orderBy('f.id')
                    ->get(['f.issue_id as issue', 'f.actor_id as actor', 'f.'.$field, 'u.display_name'])
                    ->map(function ($row) {
                        $row->actor_details = ['id' => $row->actor, 'display_name' => $row->display_name];
                        unset($row->display_name);
                        return $row;
                    })->groupBy('issue');
            }
            $items = $items->map(fn ($item) => $item + [$key => $groups->get($item['id'], [])]);
        }
        return $items;
    }

    public static function itemSummary(object $item): array
    {
        return ['id' => $item->id, 'name' => $item->name, 'priority' => $item->priority, 'state_id' => $item->state_id,
            'state__group' => $item->state_group, 'sort_order' => $item->sort_order, 'start_date' => $item->start_date,
            'target_date' => $item->target_date, 'sequence_id' => $item->sequence_id, 'project_id' => $item->project_id,
            'estimate_point' => $item->estimate_point_id, 'parent_id' => $item->visible_parent_id, 'cycle_id' => $item->cycle_id,
            'created_by' => $item->created_by_id, 'assignee_ids' => json_decode($item->assignees ?? '[]'),
            'label_ids' => json_decode($item->labels ?? '[]'), 'module_ids' => json_decode($item->module_ids ?? '[]')];
    }
}
