<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final readonly class PurgeExpiredObjects implements ShouldQueue
{
    public function __construct(private array $objects) {}

    public function handle(): void
    {
        foreach ($this->objects as $object) {
            $key = $object['key'];
            if ($key === '' || str_starts_with($key,'/') || preg_match('~(?:^|/)\.{1,2}(?:/|$)|[[:cntrl:]]|\\\\~', $key)) continue;
            $inUse = match ($object['kind']) {
                'legacy' => DB::table('file_assets')->where('asset',$key)->exists() || DB::table('issue_attachments')->where('asset',$key)->exists(),
                'wiki' => DB::table('backtask_wiki_attachments')->where('id',$object['id'])->exists(),
                'shared' => DB::table('backtask_shared_files')->where('id',$object['id'])->exists(),
                default => true,
            };
            if (!$inUse) {
                $disk = Storage::disk('assets');
                if (!$disk->delete($key) && $disk->exists($key)) {
                    throw new \RuntimeException('The expired object could not be removed from storage.');
                }
            }
        }
    }
}
