<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ReleaseWorkspaceSlug extends Command
{
    protected $signature = 'plane:release-workspace-slug {slug} {--dry-run}';
    protected $description = 'Free the original slug of a previously soft-deleted workspace';

    public function handle(): int
    {
        if (config('plane.runtime') !== 'native') return self::FAILURE;
        return DB::transaction(function () {
            $slug = trim($this->argument('slug'));
            $row = DB::table('workspaces')->where('slug',$slug)->lockForUpdate()->first();
            if (!$row?->deleted_at || preg_match('/__\d+$/D',$slug)) {
                $this->error('Supply the original slug of a deleted workspace.');
                return self::FAILURE;
            }
            $suffix = '__'.CarbonImmutable::parse($row->deleted_at,'UTC')->timestamp;
            $next = mb_substr($slug,0,48-strlen($suffix)).$suffix;
            if (DB::table('workspaces')->where('slug',$next)->exists()) {
                $this->error('The archived slug already belongs to another workspace.');
                return self::FAILURE;
            }
            if (!$this->option('dry-run')) DB::table('workspaces')->where('id',$row->id)->update(['slug'=>$next]);
            $this->info($slug.' → '.$next);
            return self::SUCCESS;
        },3);
    }
}
