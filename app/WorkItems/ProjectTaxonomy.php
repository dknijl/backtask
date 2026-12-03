<?php

namespace App\WorkItems;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final readonly class ProjectTaxonomy
{
    public function __construct(public ProjectAccess $access, public bool $states) {}

    public static function resolve(Request $request, bool $writing = false): self
    {
        $access = ProjectAccess::resolve($request, $writing);
        $taxonomy = new self($access, $request->route('kind') === 'states');
        if ($writing && !$taxonomy->mayManage()) {
            ProjectAccess::denied();
        }
        return $taxonomy;
    }

    public function mayManage(): bool
    {
        return (int) $this->access->project->role === 20 || (int) $this->access->project->workspace_role === 20;
    }

    private function table(string $name): Builder
    {
        return DB::table($name)->where('workspace_id', $this->access->project->workspace_id)
            ->where('project_id', $this->access->project->id)->whereNull('deleted_at');
    }

    public function rows(): Builder
    {
        return $this->states ? $this->table('states')->where('group', '!=', 'triage')->where('is_triage', false) : $this->table('labels');
    }

    public function intake(): object
    {
        return $this->table('states')->where('group', 'triage')->firstOrFail();
    }

    public function resource(object $row): array
    {
        $data = (array) $row;
        if ($this->states) {
            $data['default'] = (bool) $row->default;
            $data['is_triage'] = (bool) $row->is_triage;
        } else {
            $data['parent'] = $row->parent_id;
            unset($data['parent_id']);
        }
        if ($this->access->external) {
            foreach (['project', 'workspace', 'created_by', 'updated_by'] as $field) {
                $data[$field] = $data[$field.'_id'];
                unset($data[$field.'_id']);
            }
            foreach (['created_at', 'updated_at', 'deleted_at'] as $field) {
                if ($data[$field] !== null) {
                    $time = CarbonImmutable::parse($data[$field])->utc();
                    $data[$field] = $time->format($time->microsecond ? 'Y-m-d\TH:i:s.u\Z' : 'Y-m-d\TH:i:s\Z');
                }
            }
            return $data;
        }
        $fields = $this->states ? ['group', 'sequence', 'default'] : ['parent', 'sort_order'];
        return array_intersect_key($data, array_flip(['id', 'name', 'description', 'color', 'project_id', 'workspace_id', ...$fields]));
    }

    public function save(array $input, ?object $row, bool $replace = false): object
    {
        $required = !$row || $replace ? 'required' : 'sometimes';
        $rules = ['name' => [$required, 'required', 'string', 'max:255'], 'description' => ['nullable', 'string'],
            'color' => $this->states ? [$required, 'required', 'string', 'max:255'] : ['nullable', 'string', 'max:255']];
        $rules += $this->states ? [
            'group' => ['in:backlog,unstarted,started,completed,cancelled'], 'sequence' => ['numeric'],
        ] : ['parent' => ['nullable', 'uuid'], 'sort_order' => ['numeric']];
        if ($this->access->external) {
            $rules += ['external_source' => ['nullable', 'string', 'max:255'], 'external_id' => ['nullable', 'string', 'max:255']];
            if ($this->states) {
                $rules['default'] = ['boolean'];
            }
        }
        $validator = Validator::make($input, $rules);
        if ($validator->fails()) {
            ProjectAccess::reject($validator->errors()->toArray(), 400);
        }
        $values = $validator->validated();
        if (array_key_exists('description', $values)) {
            $values['description'] ??= '';
        }
        if (array_key_exists('color', $values)) {
            $values['color'] ??= '';
        }
        $order = $this->states ? 'sequence' : 'sort_order';
        if (isset($values[$order]) && !is_finite((float) $values[$order])) {
            ProjectAccess::reject([$order => ['Expected a finite number.']], 400);
        }
        if (array_key_exists('parent', $values)) {
            $this->validateParent($values['parent'], $row?->id);
            $values['parent_id'] = $values['parent'];
            unset($values['parent']);
        }
        $this->unique($values, $row);
        if ($this->states && isset($values['name'])) {
            $values['slug'] = substr(Str::slug($values['name']), 0, 100);
        }
        if ($this->states && $row?->default && array_key_exists('default', $values) && !$values['default']) {
            ProjectAccess::reject(['error' => 'Choose another default state before clearing this one.'], 400);
        }
        $stamp = ['updated_at' => now(), 'updated_by_id' => $this->access->actor];
        if ($row) {
            $id = $row->id;
            $this->rows()->where('id', $id)->update($values + $stamp);
        } else {
            $id = (string) Str::uuid();
            $position = $this->states ? 'sequence' : 'sort_order';
            $largest = $this->rows()->max($position);
            $values[$position] = $largest === null ? ($values[$position] ?? 65535) : $largest + ($this->states ? 15000 : 10000);
            $defaults = $this->states ? ['default' => false, 'is_triage' => false, 'group' => 'backlog'] : ['color' => ''];
            DB::table($this->states ? 'states' : 'labels')->insert($values + $defaults + $stamp + ['description' => '', 'id' => $id,
                'project_id' => $this->access->project->id, 'workspace_id' => $this->access->project->workspace_id,
                'created_by_id' => $this->access->actor, 'created_at' => $stamp['updated_at']]);
        }
        if ($values['default'] ?? false) {
            $this->markDefault($id);
        }
        return $this->rows()->where('id', $id)->firstOrFail();
    }

    private function unique(array $values, ?object $row): void
    {
        $rows = $this->table($this->states ? 'states' : 'labels')->when($row, fn ($query) => $query->where('id', '!=', $row->id));
        if (isset($values['name'])) {
            $names = clone $rows;
            if ($this->states || $this->access->external) {
                $names->where('name', $values['name']);
            } else {
                $names->whereRaw('lower(name) = lower(?)', [$values['name']]);
            }
            if ($id = $names->value('id')) {
                ProjectAccess::reject(['name' => ['The name is already in use.'], 'id' => $id], $this->access->external ? 409 : 400);
            }
        }
        $external = $values + (array) $row;
        if (!empty($external['external_id']) && !empty($external['external_source'])) {
            $id = $rows->where('external_id', $external['external_id'])->where('external_source', $external['external_source'])->value('id');
            if ($id) {
                ProjectAccess::reject(['error' => 'This external identifier is already in use.', 'id' => $id], 409);
            }
        }
    }

    private function validateParent(?string $id, ?string $child): void
    {
        $seen = [];
        while ($id !== null) {
            if ($id === $child || isset($seen[$id])) {
                ProjectAccess::reject(['parent' => ['A label cannot be its own ancestor.']], 400);
            }
            $seen[$id] = true;
            $parent = $this->rows()->where('id', $id)->first(['parent_id']);
            if (!$parent) {
                ProjectAccess::reject(['parent' => ['Choose a parent label from this project.']], 400);
            }
            $id = $parent->parent_id;
        }
    }

    public function markDefault(string $id): void
    {
        $this->rows()->where('id', $id)->firstOrFail();
        $this->table('states')->where('id', '!=', $id)->where('default', true)->update(['default' => false]);
        $this->rows()->where('id', $id)->update(['default' => true]);
    }

    public function remove(object $row): void
    {
        $changes = ['deleted_at' => now()->format('Y-m-d H:i:s.uP'), 'updated_at' => now(), 'updated_by_id' => $this->access->actor];
        if ($this->states) {
            if (\App\Backtask\WorkspaceMode::enabled($this->access->project->workspace_id)) {
                foreach (['issues','draft_issues'] as $table) {
                    if (DB::table($table)->where('workspace_id',$this->access->project->workspace_id)->where('project_id',$this->access->project->id)
                        ->where('state_id',$row->id)->whereNotNull('deleted_at')->exists()) {
                        ProjectAccess::reject(['error'=>'ごみ箱の課題が参照しています。置換先の状態を選んで削除してください。'],409);
                    }
                }
            }
            if ($row->default || $this->table('issues')->where('state_id', $row->id)->exists()
                || $this->table('draft_issues')->where('state_id', $row->id)->exists()) {
                ProjectAccess::reject(['error' => $row->default ? 'Default state cannot be deleted' : 'The state is not empty, only empty states can be deleted'], 400);
            }
            $this->rows()->where('id', $row->id)->update($changes);
            DB::table('projects')->where('id', $this->access->project->id)->where('default_state_id', $row->id)->update(['default_state_id' => null]);
            return;
        }
        $level = [$row->id];
        while ($level) {
            $next = [];
            foreach (array_chunk($level, 400) as $ids) {
                $this->rows()->whereIn('id', $ids)->update($changes);
                foreach (['issue_labels', 'draft_issue_labels', 'page_labels'] as $table) {
                    $query = DB::table($table)->where('workspace_id', $this->access->project->workspace_id)
                        ->whereIn('label_id', $ids)->whereNull('deleted_at');
                    if ($table === 'page_labels') {
                        $query->whereIn('page_id', $this->table('project_pages')->select('page_id'));
                    } else {
                        $query->where('project_id', $this->access->project->id);
                    }
                    $query->update($changes);
                }
                $this->table('github_repository_syncs')->whereIn('label_id', $ids)->update(['label_id' => null,
                    'updated_at' => $changes['updated_at'], 'updated_by_id' => $this->access->actor]);
                array_push($next, ...$this->rows()->whereIn('parent_id', $ids)->pluck('id')->all());
            }
            $level = $next;
        }
    }
}
