<?php

namespace App\WorkItems;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class IssueCreation
{
    /** Allocate under the project lock, including pre-ledger issues and numbers reserved for moved issues. */
    public static function nextSequence(string $project): int
    {
        if (!DB::transactionLevel()) {
            throw new LogicException('Issue creation requires a transaction.');
        }
        // Same advisory key as Issue.save() in retained releases.
        if (DB::connection()->getDriverName() === 'pgsql') {
            $key = unpack('J', substr(hash('sha256', $project, true), 0, 8))[1];
            DB::select('select pg_advisory_xact_lock(?)', [$key]);
        }
        return 1 + max((int) DB::table('issue_sequences')->where('project_id', $project)->max('sequence'),
            (int) DB::table('issues')->where('project_id', $project)->max('sequence_id'));
    }

    /** Insert the issue and reserve its project sequence within the caller's authorized transaction. */
    public static function insert(array $stamp, string $actor, array $data): array
    {
        $sequence = self::nextSequence($stamp['project_id']);
        $sort = DB::table('issues')->where('project_id', $stamp['project_id'])->where('state_id', $data['state_id'])->whereNull('deleted_at')->max('sort_order');
        $id = (string) Str::uuid();
        $type = DB::table('project_issue_types')->where('project_id', $stamp['project_id'])->whereNull('deleted_at')
            ->where('is_default', true)->value('issue_type_id');
        DB::table('issues')->insert($data + $stamp + ['id' => $id, 'created_by_id' => $actor,
            'updated_by_id' => $actor, 'sequence_id' => $sequence, 'sort_order' => $sort === null ? 65535 : $sort + 10000,
            'priority' => 'none', 'description_json' => '{}', 'description_html' => '<p></p>', 'description_stripped' => '',
            'type_id' => $type, 'is_draft' => false]);
        DB::table('issue_sequences')->insert($stamp + ['id' => (string) Str::uuid(), 'issue_id' => $id,
            'sequence' => $sequence, 'deleted' => false]);
        return [$id, $type];
    }
}
