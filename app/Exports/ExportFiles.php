<?php

namespace App\Exports;

use Carbon\CarbonImmutable;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class ExportFiles
{
    public static function key(object $row): string
    {
        return 'issue-exports/'.$row->workspace_id.'/'.$row->id.'.zip';
    }

    public static function expired(object $row): bool
    {
        return CarbonImmutable::parse($row->created_at)->addDays(7)->isPast();
    }

    public static function url(ExportScope $scope, object $row): string
    {
        return route('exports.download', ['slug' => $scope->slug, 'export' => $row->id], false).'/';
    }

    public static function canDownload(ExportScope $scope, object $row): bool
    {
        $disk = Storage::disk('assets');
        $key = self::key($row).'.scope';
        if (!$disk->exists($key)) {
            return false;
        }
        return self::permitsManifest($scope, $row, $disk->readStream($key));
    }

    /** Check every issue and cross-issue reference captured in the report against today's scope. */
    public static function permitsManifest(ExportScope $scope, object $row, $manifest): bool
    {
        try {
            $projects = ExportScope::projectIds($row);
            if (!$scope->covers($projects)) {
                return false;
            }
            while (($line = fgets($manifest)) !== false) {
                if ($line === "end\n") {
                    return fgets($manifest) === false && feof($manifest);
                }
                $batch = json_decode($line, true);
                if (!is_array($batch) || count($batch) !== 2 || !in_array($batch[0], $projects, true) || !is_array($batch[1])) {
                    return false;
                }
                if (count($batch[1]) !== $scope->issues([$batch[0]])->whereIn('i.id', $batch[1])->count()) {
                    return false;
                }
            }
            return false;
        } finally {
            fclose($manifest);
        }
    }

    public static function prune(): void
    {
        $deadline = now('UTC')->subDays(8);
        DB::table('exporters')->where('type', 'issue_exports')->where('created_at', '<=', $deadline)
            ->where(fn ($q) => $q->whereNotNull('url')->orWhereIn('status', ['processing', 'queued']))
            ->chunkById(100, static function ($rows): void {
                foreach ($rows as $row) {
                    // A worker can stop after writing bytes and before publishing the key in the database.
                    $key = self::key($row);
                    Storage::disk('assets')->delete([$key, $key.'.scope']);
                    $updates = ['url' => null];
                    if (in_array($row->status, ['processing', 'queued'], true)) {
                        $updates['status'] = 'failed';
                    }
                    DB::table('exporters')->where('id', $row->id)->update($updates);
                }
            });
        $files = new Filesystem();
        $work = config('plane.local_path').'/export-work';
        if ($files->isDirectory($work)) {
            foreach ($files->directories($work) as $directory) {
                if (preg_match('/^[a-f0-9-]{36}-[a-f0-9]{32}$/D', basename($directory)) && filemtime($directory) < $deadline->timestamp) {
                    $files->deleteDirectory($directory);
                }
            }
        }
    }
}
