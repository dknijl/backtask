<?php

namespace App\Maintenance;

use App\Jobs\PurgeExpiredObjects;
use Carbon\CarbonImmutable;
use PDOException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

/** Keep the native issue and Wiki recovery windows aligned with the scheduled collector. */
final class TrashRetention
{
    public static function recoverableUntil(string $removed): CarbonImmutable
    {
        return CarbonImmutable::parse($removed, 'UTC')->addDays(config('plane.trash_days'))->utc();
    }

    public static function recoveryFields(string $removed): array
    {
        $until = self::recoverableUntil($removed);
        return ['recoverable_until'=>$until->toISOString(), 'may_restore'=>CarbonImmutable::now('UTC')->lte($until)];
    }

    /** @return array{eligible:int,purged:int,deferred:int} */
    public function sweep(bool $preview): array
    {
        $rules = json_decode(file_get_contents(database_path('baseline/deletion-rules.json')), true, flags: JSON_THROW_ON_ERROR);
        $rules['backtask_wiki_pages'] = [];
        $rules['backtask_wiki_attachments'] = [];
        $now = CarbonImmutable::now('UTC');
        $cutoff = $now->subDays(config('plane.trash_days'));
        $result = ['eligible'=>0, 'purged'=>0, 'deferred'=>0];
        foreach ($rules as $table => $_) {
            $query = DB::table($table)->whereNotNull('deleted_at')->select('id','deleted_at');
            if (DB::getDriverName() === 'sqlite') {
                // SQLite permits TEXT timestamps with different offsets. Recheck their full precision below.
                $query->whereRaw("julianday(case when length(deleted_at) > 16 and substr(deleted_at,-3) glob '[+-][0-9][0-9]' then deleted_at || ':00' else deleted_at end) <= julianday(?)", [$cutoff->toISOString()]);
            } else {
                $query->where('deleted_at', '<', $cutoff->format('Y-m-d H:i:s.uP'));
            }
            foreach ($query->lazyById(100) as $candidate) {
                if ($now->lte(self::recoverableUntil($candidate->deleted_at))) continue;
                $result['eligible']++;
                if ($preview) continue;
                try {
                    $result['purged'] += DB::transaction(function () use ($table, $candidate, $rules, $now) {
                        $row = DB::table($table)->where('id',$candidate->id)->lockForUpdate()->first();
                        if (!$row?->deleted_at || $now->lte(self::recoverableUntil($row->deleted_at))) return 0;
                        $seen = $objects = [];
                        $this->remove($table, $row, $rules, $now, $seen, $objects);
                        foreach (array_chunk($objects,100) as $batch) Queue::connection('database')->pushOn('domain', new PurgeExpiredObjects($batch));
                        return 1;
                    },3);
                } catch (RecoveryWindowOpen) {
                    $result['deferred']++;
                } catch (PDOException $error) {
                    // A previously unknown FK (e.g. an extension) protects its owner without blocking other tenants.
                    $foreignKey = $error->getCode() === '23503' || ((($error->errorInfo[1] ?? 0) & 255) === 19
                        && str_contains($error->getMessage(), 'FOREIGN KEY constraint failed'));
                    if (!$foreignKey) throw $error;
                    Log::notice('Foreign key deferred trash collection', ['table'=>$table,'id'=>$candidate->id]);
                    $result['deferred']++;
                }
            }
        }
        return $result;
    }

    private function remove(string $table, object $row, array $rules, CarbonImmutable $now, array &$seen, array &$objects): void
    {
        $key = $table.'.'.$row->id;
        if (isset($seen[$key])) return;
        $seen[$key] = true;
        foreach ($rules[$table] as [$child,$column,$action]) {
            $rows = DB::table($child)->where($column,$row->id);
            // Activity retains its audit entry. The Django DO_NOTHING columns are nullable foreign keys.
            if ($action === 'SET_NULL' || $action === 'DO_NOTHING') {
                $rows->update([$column=>null]);
                continue;
            }
            foreach ($rows->lazyById(100) as $candidate) {
                $related = DB::table($child)->where('id',$candidate->id)->where($column,$row->id)->lockForUpdate()->first();
                if (!$related) continue;
                $workspace = $table === 'workspaces' ? $row->id : ($row->workspace_id ?? null);
                if ($workspace && isset($related->workspace_id) && $workspace !== $related->workspace_id) throw new RecoveryWindowOpen;
                $project = $table === 'projects' ? $row->id : ($row->project_id ?? null);
                if ($project && isset($related->project_id) && $project !== $related->project_id) throw new RecoveryWindowOpen;
                if ($related->deleted_at && $now->lte(self::recoverableUntil($related->deleted_at))) throw new RecoveryWindowOpen;
                if ($column === 'parent_id' && !$related->deleted_at) {
                    // Native child issues/pages survive normal deletion of their parent.
                    DB::table($child)->where('id',$related->id)->update([$column=>null]);
                    continue;
                }
                $retiringProject = isset($seen['projects.'.($related->project_id ?? '')]) || isset($seen['workspaces.'.($related->workspace_id ?? '')]);
                if (!$retiringProject && !$related->deleted_at && (($table === 'states' && in_array($child,['issues','draft_issues'],true))
                    || ($table === 'descriptions' && $child === 'issue_comments'))) {
                    throw new RecoveryWindowOpen;
                }
                $this->remove($child, $related, $rules, $now, $seen, $objects);
            }
        }
        $this->nativeRelations($table, $row, $now, $objects);
        DB::table($table)->where('id',$row->id)->delete();
    }

    private function nativeRelations(string $table, object $row, CarbonImmutable $now, array &$objects): void
    {
        if ($table === 'issues' || $table === 'pages') {
            $column = $table === 'issues' ? 'issue_id' : 'page_id';
            DB::table('backtask_shared_files')->whereIn('project_id',DB::table('projects')->where('workspace_id',$row->workspace_id)->select('id'))
                ->where($column,$row->id)->update([$column=>null]);
        }
        if ($table === 'issue_attachments' || $table === 'file_assets') {
            $key = $row->asset;
            if ((!$row->workspace_id && basename($key) === $key) || ($row->workspace_id && str_starts_with($key,$row->workspace_id.'/'))) {
                $objects[] = ['kind'=>'legacy','key'=>$key];
            }
        }
        if ($table === 'project_issue_types') {
            DB::table('backtask_type_settings')->where('project_type_id',$row->id)->delete();
        }
        if ($table === 'backtask_wiki_attachments') {
            $page = DB::table('backtask_wiki_pages')->where('id',$row->page_id)->first();
            if ($page) $objects[] = ['kind'=>'wiki','key'=>'backtask-wiki/'.$page->workspace_id.'/'.$page->project_id.'/'.$page->id.'/'.$row->id, 'id'=>$row->id];
        }
        if ($table === 'backtask_wiki_pages') $this->wiki($row, $now, $objects);
        if ($table !== 'projects') return;

        foreach (DB::table('backtask_wiki_pages')->where('project_id',$row->id)->lazyById(100) as $page) {
            if ($page->workspace_id !== $row->workspace_id || ($page->deleted_at && $now->lte(self::recoverableUntil($page->deleted_at)))) throw new RecoveryWindowOpen;
            $this->wiki($page, $now, $objects);
            DB::table('backtask_wiki_pages')->where('id',$page->id)->delete();
        }
        foreach (DB::table('backtask_shared_files')->where('project_id',$row->id)->where('kind','file')->lazyById(100) as $file) {
            $objects[] = ['kind'=>'shared','key'=>'backtask/files/'.$row->id.'/'.$file->id,'id'=>$file->id];
        }
        foreach (['backtask_categories','backtask_versions','backtask_custom_fields','backtask_project_display','backtask_project_config_backups'] as $name) {
            DB::table($name)->where('project_id',$row->id)->delete();
        }
    }

    private function wiki(object $page, CarbonImmutable $now, array &$objects): void
    {
        DB::table('backtask_wiki_pages')->where('parent_id',$page->id)->update(['parent_id'=>null]);
        foreach (DB::table('backtask_wiki_attachments')->where('page_id',$page->id)->lazyById(100) as $attachment) {
            if ($attachment->deleted_at && $now->lte(self::recoverableUntil($attachment->deleted_at))) throw new RecoveryWindowOpen;
            $objects[] = ['kind'=>'wiki','key'=>'backtask-wiki/'.$page->workspace_id.'/'.$page->project_id.'/'.$page->id.'/'.$attachment->id,'id'=>$attachment->id];
        }
        foreach (['versions','preferences','deliveries','imports','attachments'] as $name) {
            DB::table('backtask_wiki_'.$name)->where('page_id',$page->id)->delete();
        }
    }
}

final class RecoveryWindowOpen extends RuntimeException {}
