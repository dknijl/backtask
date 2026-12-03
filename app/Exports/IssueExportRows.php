<?php

namespace App\Exports;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class IssueExportRows
{
    public function __construct(private ExportScope $scope, private array $projects) {}

    /** Each batch records its exact issue IDs for authorization when the archive is retrieved. */
    public function iterate(array $included, $manifest): \Generator
    {
        $rows = $this->scope->issues($included)
            ->leftJoin('users as author', 'author.id', '=', 'i.created_by_id')
            ->leftJoin('estimate_points as estimate', fn ($j) => $j->on('estimate.id', '=', 'i.estimate_point_id')
                ->on('estimate.workspace_id', '=', 'i.workspace_id')->on('estimate.project_id', '=', 'i.project_id')->whereNull('estimate.deleted_at'))
            ->selectRaw('CASE WHEN s.workspace_id = i.workspace_id AND s.project_id = i.project_id THEN s.name END AS state_name')
            ->addSelect('i.parent_id', 'pr.name as project_name', 'pr.identifier', 'i.sequence_id', 'i.name',
                'i.priority', 'author.first_name', 'author.last_name', 'i.start_date', 'i.target_date', 'i.completed_at', 'i.created_at',
                'i.updated_at', 'i.archived_at', 'i.is_draft', 'estimate.value as estimate');
        $after = null;
        do {
            $page = (clone $rows)->when($after, fn ($q) => $q->where('i.id', '>', $after))->orderBy('i.id')->limit(200)->get();
            if ($page->isEmpty()) {
                return;
            }
            foreach ($page->groupBy('project_id') as $project => $group) {
                fwrite($manifest, json_encode([$project, $group->pluck('id')->all()], JSON_THROW_ON_ERROR)."\n");
            }
            $related = $this->related($page->pluck('id')->all(), $page->pluck('parent_id')->filter()->unique()->values()->all(), $manifest);
            foreach ($page as $i) {
                $fields = $related[$i->id] ?? [];
                $links = $fields['links'] ?? [];
                yield [
                    'project_name' => $i->project_name, 'project_identifier' => $i->identifier,
                    'parent' => $related['parents'][$i->parent_id] ?? '', 'identifier' => $i->identifier.'-'.$i->sequence_id,
                    'sequence_id' => (int) $i->sequence_id, 'name' => $i->name, 'state_name' => $i->state_name ?? '',
                    'priority' => $i->priority, 'assignees' => $fields['assignees'] ?? [], 'subscribers' => $fields['subscribers'] ?? [],
                    'created_by_name' => trim($i->first_name.' '.$i->last_name), 'start_date' => $i->start_date, 'target_date' => $i->target_date,
                    'completed_at' => self::utc($i->completed_at), 'created_at' => self::utc($i->created_at), 'updated_at' => self::utc($i->updated_at),
                    'archived_at' => self::utc($i->archived_at), 'estimate' => $i->estimate ?? '', 'labels' => $fields['labels'] ?? [],
                    'cycles' => $fields['cycles'] ?? [], 'modules' => $fields['modules'] ?? [], 'links' => $links, 'relations' => $fields['relations'] ?? [],
                    'comments' => $fields['comments'] ?? [], 'sub_issues_count' => $fields['sub_issues_count'] ?? 0,
                    'link_count' => count($links), 'attachment_count' => $fields['attachment_count'] ?? 0, 'is_draft' => (bool) $i->is_draft,
                ];
            }
            $after = $page->last()->id;
        } while ($page->count() === 200);
    }

    private static function utc(?string $date): ?string
    {
        return $date === null ? null : CarbonImmutable::parse($date)->utc()->format('Y-m-d\TH:i:s.u\Z');
    }

    private function related(array $ids, array $parents, $manifest): array
    {
        $result = [];
        $links = function (string $table) use ($ids): Builder {
            return DB::table($table.' as l')->join('issues as source', 'source.id', '=', 'l.issue_id')
                ->whereColumn('source.project_id', 'l.project_id')->whereColumn('source.workspace_id', 'l.workspace_id')
                ->where('l.workspace_id', $this->scope->workspace)->whereIn('l.issue_id', $ids)->whereNull('l.deleted_at');
        };
        foreach (['labels' => ['issue_labels', 'labels', 'label_id'], 'cycles' => ['cycle_issues', 'cycles', 'cycle_id'],
            'modules' => ['module_issues', 'modules', 'module_id']] as $field => [$link, $model, $key]) {
            $query = $links($link)->join($model.' as t', 't.id', '=', 'l.'.$key)->whereColumn('t.workspace_id', 'l.workspace_id')
                ->whereNull('t.deleted_at');
            if ($field === 'labels') {
                $query->where(fn ($q) => $q->whereNull('t.project_id')->orWhereColumn('t.project_id', 'l.project_id'));
            } else {
                $query->whereColumn('t.project_id', 'l.project_id');
            }
            foreach ($query->orderBy('t.name')->orderBy('l.id')->get(['l.issue_id', 't.name']) as $item) {
                $result[$item->issue_id][$field][] = $item->name;
            }
        }
        foreach (['assignees' => ['issue_assignees', 'assignee_id'], 'subscribers' => ['issue_subscribers', 'subscriber_id']] as $field => [$link, $key]) {
            $query = $links($link)->join('users as u', 'u.id', '=', 'l.'.$key)->when($field === 'assignees', fn ($q) => $q->where('u.is_active', true));
            foreach ($query->orderBy('l.created_at')->orderBy('l.id')->get(['l.issue_id', 'u.first_name', 'u.last_name']) as $item) {
                $result[$item->issue_id][$field][] = trim($item->first_name.' '.$item->last_name);
            }
        }
        foreach ($links('issue_links')->orderBy('l.created_at')->orderBy('l.id')->get(['l.issue_id', 'l.url', 'l.title']) as $item) {
            $result[$item->issue_id]['links'][] = ['url' => $item->url, 'title' => $item->title ?: $item->url];
        }
        $comments = $links('issue_comments')->leftJoin('users as u', 'u.id', '=', 'l.actor_id')->orderBy('l.created_at')->orderBy('l.id')
            ->get(['l.issue_id', 'l.comment_stripped', 'l.created_at', 'u.first_name', 'u.last_name']);
        foreach ($comments as $item) {
            $result[$item->issue_id]['comments'][] = ['comment' => $item->comment_stripped, 'created_by' => trim($item->first_name.' '.$item->last_name),
                'created_at' => CarbonImmutable::parse($item->created_at)->utc()->format('Y-m-d H:i:s')];
        }
        foreach ($links('file_assets')->where('l.entity_type', 'ISSUE_ATTACHMENT')->where('l.is_uploaded', true)->where('l.is_deleted', false)
            ->groupBy('l.issue_id')->selectRaw('l.issue_id, count(*) as total')->get() as $item) {
            $result[$item->issue_id]['attachment_count'] = (int) $item->total;
        }
        $visible = $this->scope->issues($this->projects);
        $references = [];
        foreach ((clone $visible)->whereIn('i.parent_id', $ids)->select('i.id', 'i.project_id', 'i.parent_id')->cursor() as $item) {
            $result[$item->parent_id]['sub_issues_count'] = ($result[$item->parent_id]['sub_issues_count'] ?? 0) + 1;
            $references[$item->project_id][$item->id] = true;
        }
        foreach ((clone $visible)->whereIn('i.id', $parents)->select('i.id', 'i.project_id', 'pr.identifier', 'i.sequence_id')->get() as $item) {
            $result['parents'][$item->id] = $item->identifier.'-'.$item->sequence_id;
            $references[$item->project_id][$item->id] = true;
        }
        foreach (['outgoing' => ['issue_id', 'related_issue_id'], 'incoming' => ['related_issue_id', 'issue_id']] as $direction => [$source, $target]) {
            $relations = (clone $visible)->join('issue_relations as r', 'r.'.$target, '=', 'i.id')->where('r.workspace_id', $this->scope->workspace)
                ->whereIn('r.'.$source, $ids)->whereNull('r.deleted_at')->orderBy('r.id')
                ->select('r.'.$source.' as source', 'r.relation_type', 'i.id', 'i.project_id', 'pr.identifier', 'i.sequence_id')->get();
            foreach ($relations as $item) {
                $result[$item->source]['relations'][] = ['type' => $item->relation_type, 'issue' => $item->identifier.'-'.$item->sequence_id, 'direction' => $direction];
                $references[$item->project_id][$item->id] = true;
            }
        }
        foreach ($references as $project => $issues) {
            foreach (array_chunk(array_keys($issues), 200) as $batch) {
                fwrite($manifest, json_encode([$project, $batch], JSON_THROW_ON_ERROR)."\n");
            }
        }
        return $result;
    }
}
