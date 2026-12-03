<?php

namespace App\Pages;

use App\Collaboration\DocumentCodec;
use App\WorkItems\ProjectAccess;
use DomainException;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ProjectPages
{
    public static function visible(ProjectAccess $access): Builder
    {
        $labels = DB::connection()->getDriverName() === 'sqlite' ? 'json_group_array(label_id)' : 'json_agg(label_id)';
        $query = DB::table('pages as p')->join('project_pages as link', 'link.page_id', '=', 'p.id')
            ->whereColumn('link.workspace_id', 'p.workspace_id')->where('p.workspace_id', $access->project->workspace_id)
            ->where('link.project_id', $access->project->id)->whereNull('link.deleted_at')->whereNull('p.deleted_at');
        return $query->where(function ($visibility) use ($access): void {
            $visibility->where('p.owned_by_id', $access->actor);
            if ($access->project->role > 5 || $access->project->guest_view_all_features) {
                $visibility->orWhere('p.access', 0);
            }
        })->select('p.id', 'p.name', 'p.owned_by_id as owned_by', 'p.access', 'p.sort_order', 'p.color', 'p.parent_id as parent',
            'p.is_locked', 'p.archived_at', 'p.workspace_id as workspace', 'p.created_at', 'p.updated_at', 'p.created_by_id as created_by',
            'p.updated_by_id as updated_by', 'p.view_props', 'p.logo_props')
            ->selectSub(DB::table('user_favorites')->selectRaw('true')->where('user_id', $access->actor)
                ->where('entity_type', 'page')->whereColumn('entity_identifier', 'p.id')->whereNull('deleted_at')->limit(1), 'is_favorite')
            ->selectSub(DB::table('page_labels')->selectRaw($labels)->whereColumn('page_id', 'p.id')->whereNull('deleted_at'), 'label_ids');
    }

    public static function one(ProjectAccess $access, string $id, bool $lock = false): object
    {
        $q = self::visible($access)->where('p.id', $id)->addSelect('p.description_html', 'p.description_json')
            ->selectRaw("encode(p.description_binary, 'base64') as snapshot");
        return ($lock ? $q->lock('for update of p, link') : $q)->first() ?? abort(404);
    }

    public static function resource(ProjectAccess $access, object $row): array
    {
        $data = (array) $row;
        $owner = $row->owned_by === $access->actor;
        $admin = $access->project->role === 20;
        $data['is_locked'] = (bool) $row->is_locked;
        $data['mayOrganize'] = self::editable($access, $row);
        $data['mayChangeAccess'] = $owner;
        $data['mayDuplicate'] = $owner || $access->project->role >= 15;
        $data['mayArchive'] = $owner || $admin;
        $data['mayToggleLock'] = $row->is_locked ? ($owner || $admin) : ($owner || $access->project->role >= 15);
        $data['project_ids'] = [$access->project->id];
        $data['is_favorite'] = (bool) $row->is_favorite;
        $data['label_ids'] = json_decode($row->label_ids ?? '[]');
        $data['view_props'] = json_decode($row->view_props);
        $data['logo_props'] = json_decode($row->logo_props);
        if (property_exists($row, 'snapshot')) {
            $data['canonicalReady'] = self::canonical($row);
            $data['mayWrite'] = $data['canonicalReady'] && self::editable($access, $row);
            $data['description_json'] = json_decode($row->description_json);
            unset($data['snapshot']);
        }
        return $data;
    }

    public static function editable(ProjectAccess $access, object $row): bool
    {
        return !$row->is_locked && !$row->archived_at && ($access->project->role >= 15 || $row->owned_by === $access->actor);
    }

    public static function archive(ProjectAccess $access, object $page, ?DateTimeInterface $date): void
    {
        if ($date) {
            DB::table('user_favorites')->where('entity_type', 'page')->where('entity_identifier', $page->id)
                ->where('workspace_id', $page->workspace)->where('project_id', $access->project->id)->whereNull('deleted_at')
                ->update(['deleted_at' => $date]);
        } elseif ($page->parent && DB::table('pages')->where('id', $page->parent)->where('workspace_id', $page->workspace)
            ->whereNotNull('archived_at')->exists()) {
            DB::table('pages')->where('id', $page->id)->update(['parent_id' => null]);
        }
        DB::update('WITH RECURSIVE descendants(id) AS (
            SELECT id FROM pages WHERE id = ?
            UNION
            SELECT p.id FROM pages p JOIN descendants d ON p.parent_id = d.id
            JOIN project_pages link ON link.page_id = p.id AND link.workspace_id = p.workspace_id
            WHERE p.workspace_id = ? AND link.project_id = ? AND link.deleted_at IS NULL AND p.deleted_at IS NULL
        ) UPDATE pages SET archived_at = ?, updated_by_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id IN (SELECT id FROM descendants)',
            [$page->id, $page->workspace, $access->project->id, $date, $access->actor]);
    }

    private static function canonical(object $row): bool
    {
        if (!is_executable(config('document.codec'))) {
            return false;
        }
        try {
            DocumentCodec::saved($row);
            return true;
        } catch (DomainException) {
            return false;
        }
    }
}
