<?php

namespace App\Planning;

use App\WorkItems\ProjectAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final readonly class PlanningGroup
{
    public function __construct(public ProjectAccess $access, public string $table, public string $entity, public string $timezone) {}

    public static function resolve(Request $request, bool $lock = false, bool $allowGuest = false): self
    {
        $access = ProjectAccess::resolve($request, $lock);
        if (!$allowGuest && min($access->project->role, $access->project->workspace_role) < 15) {
            ProjectAccess::denied();
        }
        $table = $request->route('kind');
        $entity = match ($table) { 'cycles' => 'cycle', 'modules' => 'module' };
        $tz = DB::table('projects')->where('id', $access->project->id)->value('timezone');
        return new self($access, $table, $entity, $tz);
    }

    public function rows(string $table): Builder
    {
        return DB::table($table)->where('workspace_id', $this->access->project->workspace_id)
            ->where('project_id', $this->access->project->id)->whereNull('deleted_at');
    }

    public function stamp(): array
    {
        return ['workspace_id' => $this->access->project->workspace_id, 'project_id' => $this->access->project->id,
            'created_by_id' => $this->access->actor, 'updated_by_id' => $this->access->actor, 'created_at' => now(), 'updated_at' => now()];
    }

    public function find(string $id): object
    {
        return $this->rows($this->table)->where('id', $id)->firstOrFail();
    }

    public function list(bool $archived, ?string $id = null, bool $current = false, ?int $limit = null, int $offset = 0, string $order = '-created_at'): array
    {
        $query = $this->rows($this->table);
        $archived ? $query->whereNotNull('archived_at') : $query->whereNull('archived_at');
        if ($id) {
            $query->where('id', $id);
        }
        if ($current && $this->table === 'cycles') {
            $query->where('start_date', '<=', now())->where('end_date', '>=', now());
        }
        $column = ltrim($order, '-');
        $allowed = ['name', 'created_at', 'updated_at', 'sort_order', 'start_date', $this->entity === 'cycle' ? 'end_date' : 'target_date'];
        if (!in_array($column, $allowed, true)) {
            ProjectAccess::reject(['detail' => 'Invalid order_by.'], 400);
        }
        if ($limit !== null) {
            $query->limit($limit)->offset($offset);
        }
        $rows = $query->orderBy($column, str_starts_with($order, '-') ? 'desc' : 'asc')->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $ids = $rows->pluck('id');
        $key = $this->entity.'_id';
        $items = DB::table($this->entity.'_issues as links')->join('issues as i', 'i.id', '=', 'links.issue_id')
            ->leftJoin('states as s', 's.id', '=', 'i.state_id')->leftJoin('estimate_points as pt', 'pt.id', '=', 'i.estimate_point_id')
            ->leftJoin('estimates as e', 'e.id', '=', 'pt.estimate_id')->whereColumn('links.workspace_id', 'i.workspace_id')
            ->whereColumn('links.project_id', 'i.project_id')->where('i.workspace_id', $this->access->project->workspace_id)
            ->where('i.project_id', $this->access->project->id)->whereIn('links.'.$key, $ids)->whereNull('links.deleted_at')
            ->whereNull('i.deleted_at')->where('i.is_draft', false)->whereNull('i.archived_at');
        if ($this->access->project->role === 5 && !$this->access->project->guest_view_all_features) {
            $items->where('i.created_by_id', $this->access->actor);
        }
        $groups = (clone $items)->groupBy('links.'.$key)->select('links.'.$key)
            ->selectRaw('count(*) as total_issues');
        foreach (['completed', 'cancelled', 'backlog', 'started', 'unstarted'] as $state) {
            $groups->selectRaw('count(*) filter (where s."group" = ?) as '.$state.'_issues', [$state]);
        }
        $number = self::estimateValue('pt');
        $groups->selectRaw("sum($number) as total_estimate_points")
            ->selectRaw('sum('.$number.') filter (where s."group" = ?) as completed_estimate_points', ['completed']);
        $stats = $groups->get()->keyBy($key);
        if ($this->table === 'cycles') {
            $people = (clone $items)->join('issue_assignees as a', 'a.issue_id', '=', 'i.id')->whereNull('a.deleted_at')
                ->whereColumn('a.workspace_id', 'i.workspace_id')->whereColumn('a.project_id', 'i.project_id')
                ->select('links.cycle_id', 'a.assignee_id as person')->distinct()->get()->groupBy($key);
        } else {
            $people = $this->rows('module_members')->whereIn($key, $ids)->select($key, 'member_id as person')->get()->groupBy($key);
        }
        $favorites = $this->rows('user_favorites')->where('user_id', $this->access->actor)->where('entity_type', $this->entity)
            ->whereIn('entity_identifier', $ids)->pluck('entity_identifier')->flip();
        $result = [];
        foreach ($rows as $row) {
            $resource = (array) $row;
            unset($resource['deleted_at'], $resource['updated_by_id']);
            $resource['created_by'] = $row->created_by_id;
            unset($resource['created_by_id']);
            foreach (['view_props', 'logo_props', 'description_html', 'description_text', 'progress_snapshot'] as $field) {
                if (isset($resource[$field])) {
                    $resource[$field] = json_decode($resource[$field], flags: JSON_THROW_ON_ERROR);
                }
            }
            foreach (['total_issues', 'completed_issues', 'cancelled_issues', 'backlog_issues', 'started_issues', 'unstarted_issues',
                'total_estimate_points', 'completed_estimate_points'] as $field) {
                $resource[$field] = $stats->get($row->id)?->{$field} ?? 0;
            }
            $resource['is_favorite'] = $favorites->has($row->id);
            $resource[$this->entity === 'cycle' ? 'assignee_ids' : 'member_ids'] = $people->get($row->id)?->pluck('person')->all() ?? [];
            if ($this->entity === 'cycle') {
                $start = $row->start_date ? CarbonImmutable::parse($row->start_date)->setTimezone($this->timezone) : null;
                $end = $row->end_date ? CarbonImmutable::parse($row->end_date)->setTimezone($this->timezone) : null;
                $resource['start_date'] = $start?->toIso8601String();
                $resource['end_date'] = $end?->toIso8601String();
                $resource['status'] = match (true) {
                    !$start || !$end => 'DRAFT', $start->isFuture() => 'UPCOMING', $end->isPast() => 'COMPLETED', default => 'CURRENT',
                };
            }
            if ($this->access->external) {
                foreach (['workspace', 'project', $this->entity === 'cycle' ? 'owned_by' : 'lead'] as $field) {
                    $resource[$field] = $resource[$field.'_id'];
                    unset($resource[$field.'_id']);
                }
                $resource['updated_by'] = $row->updated_by_id;
                $resource['deleted_at'] = $row->deleted_at;
                if ($this->entity === 'module') {
                    $resource['members'] = $resource['member_ids'];
                }
                unset($resource['member_ids'], $resource['assignee_ids'], $resource['is_favorite']);
            }
            $result[] = $resource;
        }
        if (!$this->access->external) {
            usort($result, static fn ($a, $b) => $b['is_favorite'] <=> $a['is_favorite']);
        }
        return $result;
    }

    public static function estimateValue(string $alias): string
    {
        $value = $alias.'.value';
        $valid = DB::connection()->getDriverName() === 'sqlite'
            ? "trim($value) glob '*[0-9]*' and trim($value) not glob '*[^0-9.]*' and trim($value) not glob '*.*.*'"
            : "$value ~ '^ *([0-9]+[.]?[0-9]*|[.][0-9]+) *$'";
        return "case when e.type = 'points' and $valid then cast($value as double precision) else 0 end";
    }

    public function day(string $value, bool $start): CarbonImmutable
    {
        $day = CarbonImmutable::parse(substr($value, 0, 10), $this->timezone)->startOfDay();
        if ($start && $day->isToday()) {
            return CarbonImmutable::now('UTC');
        }
        return ($start ? $day->setTime(0, 0, 1) : $day->setTime(23, 59))->utc();
    }
}
