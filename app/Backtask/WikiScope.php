<?php

namespace App\Backtask;

use App\WorkItems\ProjectAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final readonly class WikiScope
{
    private function __construct(public ProjectAccess $access, public string $slug) {}

    public static function resolve(Request $request, bool $lock = false): self
    {
        return self::forProject(ProjectAccess::resolve($request, $lock));
    }

    public static function forProject(ProjectAccess $access): self
    {
        abort_unless(WorkspaceMode::enabled($access->project->workspace_id),404);
        return new self($access,$access->project->workspace_slug);
    }

    public function pages(bool $deleted = false): Builder
    {
        return DB::table('backtask_wiki_pages')->where('workspace_id',$this->access->project->workspace_id)
            ->where('project_id',$this->access->project->id)
            ->where(fn ($q) => $q->where('visibility','project')->orWhere('created_by',$this->access->actor))
            ->whereNull('deleted_at',not:$deleted);
    }

    public function page(string $id, bool $deleted = false): object
    {
        return $this->pages($deleted)->where('id',$id)->firstOrFail();
    }

    public function mayWrite(): bool
    {
        return $this->access->project->role >= 15;
    }

    public function writer(): void
    {
        abort_unless($this->mayWrite(),403);
    }

    public function base(bool $api = false): string
    {
        return ($api ? '/api/workspaces' : '').'/'.rawurlencode($this->slug).'/projects/'.$this->access->project->id.'/wiki/';
    }
}
