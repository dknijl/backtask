<?php

namespace App\Console\Commands;

use App\AttachmentSearch\IndexAttachment;
use Illuminate\Console\Command;

final class IndexAttachments extends Command
{
    protected $signature='plane:index-attachments {--limit=200 : Maximum files per source} {--retry : Retry missing or unreadable files}';
    protected $description='Queue content indexing for existing issue, shared-file and Wiki attachments';

    public function handle(): int
    {
        $limit=filter_var($this->option('limit'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]]);
        if (!$limit) { $this->error('Choose a limit between 1 and 10000.'); return self::INVALID; }
        $count=0;
        foreach (array_keys(IndexAttachment::SOURCES) as $source) {
            $index=IndexAttachment::table($source);
            $rows=IndexAttachment::candidates($source)->leftJoin($index.' as idx','idx.attachment_id','=','a.id')
                ->where(function($q) {
                    $q->whereNull('idx.attachment_id')->orWhere('idx.state', 'stale');
                    if ($this->option('retry')) $q->orWhereIn('idx.state',['missing','unreadable','failed']);
                })->orderBy('a.id')->limit($limit)->get(['a.id','idx.state']);
            foreach ($rows as $row) $count+=(int)IndexAttachment::enqueue($source,$row->id,$row->state!==null && $row->state!=='stale');
            \App\AttachmentSearch\TrigramIndex::refresh($source, limit:$limit);
        }
        $this->info("Queued {$count} attachments.");
        return self::SUCCESS;
    }
}
