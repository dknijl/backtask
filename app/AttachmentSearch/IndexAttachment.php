<?php

namespace App\AttachmentSearch;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

final readonly class IndexAttachment implements ShouldQueue
{
    public const SOURCES = ['issue'=>'file_assets','document'=>'file_assets','shared'=>'backtask_shared_files','wiki'=>'backtask_wiki_attachments'];

    public function __construct(public string $source, public string $id) {}

    public static function table(string $source): string
    {
        if (!isset(self::SOURCES[$source])) throw new \InvalidArgumentException('Unknown attachment source.');
        return 'plane_'.$source.'_file_texts';
    }

    public static function candidates(string $source): Builder
    {
        $rows=DB::table(self::SOURCES[$source].' as a');
        return match ($source) {
            'issue', 'document' => $rows->where('a.entity_type',$source==='issue'?'ISSUE_ATTACHMENT':'PAGE_DESCRIPTION')->where('a.is_uploaded',true)
                ->where('a.is_deleted',false)->where('a.is_archived',false)->whereNull('a.deleted_at')
                ->when($source==='issue',fn($q)=>$q->whereNotNull('a.issue_id')->whereNotNull('a.project_id')->whereNull('a.page_id'),
                    fn($q)=>$q->whereNotNull('a.page_id')->whereNull('a.issue_id'))
                ->whereNotNull('a.workspace_id')->whereNull('a.comment_id')->whereNull('a.draft_issue_id')->whereNull('a.user_id'),
            'shared' => $rows->where('a.kind','file'),
            'wiki' => $rows->whereNull('a.deleted_at'),
        };
    }

    public static function enqueue(string $source, string $id, bool $refresh=false): bool
    {
        return DB::transaction(function() use($source,$id,$refresh) {
            if (!self::candidates($source)->where('a.id',$id)->sharedLock()->first(['a.id'])) return false;
            $index=DB::table(self::table($source));
            if (!$index->insertOrIgnore(['attachment_id'=>$id,'state'=>'pending'])) {
                $row = $index->where('attachment_id', $id);
                if ($refresh) $row->update(['state'=>'pending', 'body'=>null]);
                elseif (!$row->where('state', 'stale')->update(['state'=>'pending'])) return false;
            }
            Queue::connection('database')->pushOn('domain',new self($source,$id));
            return true;
        });
    }

    private function object(): ?array
    {
        $query=self::candidates($this->source)->where('a.id',$this->id);
        if ($this->source==='wiki') $query->join('backtask_wiki_pages as w','w.id','=','a.page_id')->addSelect('w.workspace_id','w.project_id');
        $row=$query->addSelect('a.*')->first();
        if (!$row) return null;
        return match($this->source) {
            'issue','document' => [$row->asset,data_get(json_decode($row->attributes),'name'),$row->size],
            'wiki' => ['backtask-wiki/'.$row->workspace_id.'/'.$row->project_id.'/'.$row->page_id.'/'.$row->id,$row->name,$row->size],
            'shared' => ['backtask/files/'.$row->project_id.'/'.$row->id,$row->name,$row->size],
        };
    }

    public function handle(): void
    {
        $index=DB::table(self::table($this->source))->where('attachment_id',$this->id);
        if ((clone $index)->value('state')!=='pending') return;
        $object=$this->object();
        if (!$object) { $index->delete(); return; }
        [$key,$name,$size]=$object;
        $extension=is_string($name) ? mb_strtolower(pathinfo($name, PATHINFO_EXTENSION)) : '';
        $state='unsupported'; $body=null;
        if ($size>DocumentText::INPUT_LIMIT) $state='oversize';
        elseif (in_array($extension,DocumentText::TYPES,true)) [$state,$body]=$this->extract($key,$extension);
        DB::transaction(function() use($object,$index,$state,$body) {
            if ((clone $index)->lockForUpdate()->value('state')==='pending' && $this->object()===$object) {
                if (DB::getDriverName() === 'sqlite' && $body !== null) {
                    $table = self::table($this->source);
                    DB::update("UPDATE $table SET state=?,body=?,folded_body=CAST(? AS BLOB) WHERE attachment_id=?",
                        [$state,$body,FoldedBody::pack($body),$this->id]);
                } else {
                    $index->update(['state'=>$state,'body'=>$body]);
                }
                TrigramIndex::refresh($this->source, $this->id);
            }
        });
    }

    private function extract(string $key,string $extension): array
    {
        $disk=Storage::disk('assets');
        if (!$disk->exists($key)) return ['missing',null];
        $stream=$disk->readStream($key);
        $tmp=tmpfile();
        if (!$tmp || !$stream) throw new \RuntimeException('Unable to open attachment stream.');
        try {
            $bytes=stream_copy_to_stream($stream,$tmp,DocumentText::INPUT_LIMIT+1);
            if ($bytes===false) throw new \RuntimeException('Unable to read attachment.');
            if ($bytes>DocumentText::INPUT_LIMIT) return ['oversize',null];
            fflush($tmp);
            $path = stream_get_meta_data($tmp)['uri'];
            $python = config('plane.markitdown_python');
            if ($python && in_array($extension, ['docx', 'xlsx', 'pptx', 'pdf'], true)) {
                $task = new Process([$python, '-I', '-B', __DIR__.'/markitdown_extract.py', $path, $extension, (string) DocumentText::TEXT_LIMIT]);
                $task->setTimeout(25);
            } else {
                $task = new Process([PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'display_errors=0', '-d', 'log_errors=0',
                    __DIR__.'/extract.php', $path, $extension]);
                $task->setTimeout(10);
            }
            try { $task->run(); } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException) { return ['unreadable',null]; }
            if (!$task->isSuccessful()) return ['unreadable',null];
            $body=$task->getOutput();
            return $body===''?['empty',null]:['indexed',$body];
        } finally { fclose($stream); fclose($tmp); }
    }

    public function failed(?\Throwable $error): void
    {
        DB::table(self::table($this->source))->where('attachment_id',$this->id)->where('state','pending')
            ->update(['state'=>'failed','body'=>null]);
    }
}
