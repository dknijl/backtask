<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BackfillCommentDescriptions extends Command
{
    protected $signature = 'plane:backfill-comment-descriptions';
    protected $description = 'Attach missing description records to imported work item comments';

    public function handle(): int
    {
        if (config('plane.runtime') !== 'native') return self::FAILURE;
        $total = 0;
        do {
            $written = DB::transaction(function () {
                $pending = DB::table('issue_comments')->whereNull('deleted_at')->whereNull('description_id');
                $rows = (clone $pending)->orderBy('id')->limit(500)->lockForUpdate()->get();
                foreach ($rows as $comment) {
                    $id = (string) Str::uuid();
                    DB::table('descriptions')->insert(['id'=>$id,'created_at'=>$comment->created_at,'updated_at'=>$comment->updated_at,
                        'created_by_id'=>$comment->created_by_id,'updated_by_id'=>$comment->updated_by_id,
                        'project_id'=>$comment->project_id,'workspace_id'=>$comment->workspace_id,'description_json'=>$comment->comment_json,
                        'description_html'=>$comment->comment_html,'description_stripped'=>$comment->comment_stripped]);
                    (clone $pending)->where('id',$comment->id)->update(['description_id'=>$id]);
                }
                return $rows->count();
            },3);
            $total += $written;
        } while ($written === 500);
        $this->info("Linked {$total} comments.");
        return self::SUCCESS;
    }
}
