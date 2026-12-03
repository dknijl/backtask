<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Workspaces\SampleRows;

final readonly class SeedWorkspace implements ShouldQueue
{
    public function __construct(private string $workspaceId) {}

    public function handle(): void
    {
        DB::transaction(function (): void {
            $workspace = DB::table('workspaces')->where('id', $this->workspaceId)->whereNull('deleted_at')->lockForUpdate()->first();
            if (!$workspace || !DB::table('laravel_workspace_seeds')->insertOrIgnore(['workspace_id' => $workspace->id])) {
                return;
            }
            $template = json_decode(file_get_contents(database_path('seeders/workspace.json')), flags: JSON_THROW_ON_ERROR);
            $now = now('UTC');
            $bot = 'bot_user_'.$workspace->id;
            $values = [
                '@workspace' => $workspace->id, '@project_name' => $workspace->name, '@project_timezone' => $workspace->timezone,
                '@project_identifier' => mb_strtoupper(mb_substr(preg_replace('/[^\p{L}\p{N}]/u', '', $workspace->name), 0, 5)),
                '@bot_username' => $bot, '@bot_email' => $bot.'@'.(parse_url(config('plane.web_url'), PHP_URL_HOST) ?: 'plane.so'),
                '@bot_password' => '!'.bin2hex(random_bytes(20)), '@bot_token' => bin2hex(random_bytes(32)),
                '@now' => $now->format('Y-m-d H:i:s.uP'), '@epoch' => $now->getTimestamp(),
            ];

            // This versioned starter graph retains the reference model defaults, sample rich text and relationships.
            foreach ($template as $table => $section) {
                foreach ($section->rows as $row) {
                    $fields = (array) $row + (array) $section->defaults;
                    $values[$fields['id']] = (string) Str::uuid();
                    if ($table === 'project_members' || $table === 'project_user_properties') {
                        $members = DB::table('workspace_members')->where('workspace_id', $workspace->id)
                            ->whereNull('deleted_at')->where('is_active', true)->get(['member_id', 'role']);
                        foreach ($members as $member) {
                            $fields['id'] = (string) Str::uuid();
                            if ($table === 'project_members') {
                                $fields['role'] = $member->role;
                            }
                            SampleRows::insert($table, $fields, ['@member' => $member->member_id] + $values, $now);
                        }
                    } else {
                        SampleRows::insert($table, $fields, $values, $now);
                    }
                }
            }
        });
    }
}
