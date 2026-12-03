<?php

namespace App\Exports;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PharData;
use Throwable;

final readonly class GenerateIssueExport implements ShouldQueue
{
    public function __construct(private string $id, private bool $multiple) {}

    public function handle(): void
    {
        $run = DB::table('exporters')->where('id', $this->id)->where('type', 'issue_exports')->whereNull('deleted_at')
            ->whereIn('status', ['queued', 'processing']);
        if (!(clone $run)->update(['status' => 'processing', 'updated_at' => now('UTC')])) {
            return;
        }
        $row = $run->first();
        if (!$row) {
            return;
        }
        $scope = ExportScope::find($row->initiated_by_id, id: $row->workspace_id);
        $projects = ExportScope::projectIds($row);
        if (!$scope || !$scope->covers($projects) || ExportFiles::expired($row)) {
            $this->failed();
            return;
        }
        $work = config('plane.local_path').'/export-work';
        $directory = $work.'/'.$this->id.'-'.bin2hex(random_bytes(16));
        (new Filesystem())->ensureDirectoryExists($directory, 0700);
        try {
            $manifest = fopen($directory.'/access', 'xb');
            try {
                $archive = new PharData($directory.'/export.zip');
                $groups = $this->multiple && $projects ? array_combine($projects, array_map(static fn ($id) => [$id], $projects)) : [$scope->workspace => $projects];
                $issues = new IssueExportRows($scope, $projects);
                $slug = preg_replace('/[^A-Za-z0-9_-]/', '-', $scope->slug);
                foreach ($groups as $key => $group) {
                    $file = ExportFormat::write($directory, $slug.'-'.$key, $row->provider, $issues->iterate($group, $manifest));
                    $archive->addFile($file, basename($file));
                }
                unset($archive);
                fwrite($manifest, "end\n");
            } finally {
                fclose($manifest);
            }
            DB::transaction(function () use ($run, $directory) {
                $current = (clone $run)->lockForUpdate()->first();
                if (!$current) {
                    return;
                }
                $scope = ExportScope::find($current->initiated_by_id, id: $current->workspace_id);
                if (!$scope || ExportFiles::expired($current) || !ExportFiles::permitsManifest($scope, $current, fopen($directory.'/access', 'rb'))) {
                    $this->failed();
                    return;
                }
                $key = ExportFiles::key($current);
                foreach (['access' => $key.'.scope', 'export.zip' => $key] as $file => $destination) {
                    $stream = fopen($directory.'/'.$file, 'rb');
                    try {
                        Storage::disk('assets')->put($destination, $stream);
                    } finally {
                        fclose($stream);
                    }
                }
                $run->update(['status' => 'completed', 'reason' => '', 'url' => ExportFiles::url($scope, $current),
                    'key' => $key, 'updated_at' => now('UTC')]);
            }, 3);
        } finally {
            (new Filesystem())->deleteDirectory($directory);
        }
    }

    public function failed(?Throwable $cause = null): void
    {
        DB::table('exporters')->where('id', $this->id)->whereIn('status', ['queued', 'processing'])->update([
            'status' => 'failed', 'reason' => 'Unable to generate export.', 'url' => null, 'updated_at' => now('UTC')]);
    }
}
