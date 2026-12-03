<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class WorkspaceModeUpgradePropertyTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    protected function initializeDatabase(): void
    {
        $paths = array_merge(glob(database_path('migrations/*.php')), glob(database_path('native-migrations/*.php')));
        $prior = array_filter($paths, static fn ($path) => basename($path) < '2026_12_03_000023');
        $this->artisan('migrate', ['--force' => true, '--seed' => true, '--realpath' => true, '--path' => array_values($prior)])
            ->assertSuccessful();
    }

    public function test_last_authorized_choice_per_workspace_survives_upgrade_and_repeated_seeding(): void
    {
        self::assertFalse(Schema::hasTable('native_draft_recipients'));
        $owner = $this->actor('mode-upgrade-owner@example.test');
        $member = $this->actor('mode-upgrade-member@example.test');
        $cases = [];
        // Exhaust every sequence of zero, one or two writes: default, retries, and both switch orders.
        foreach ([[], [false], [true], [false, false], [false, true], [true, false], [true, true]] as $i => $history) {
            $slug = 'mode-history-'.$i;
            $id = $this->requestAs($owner, 'POST', '/api/workspaces/', ['name' => $slug, 'slug' => $slug])->assertCreated()->json('id');
            Workspaces::addMember($id, $member[0], 15, $owner[0]);
            $api = '/api/workspaces/'.$slug.'/';
            foreach ($history as $enabled) {
                $this->requestAs($owner, 'PATCH', $api.'backtask-mode/', ['enabled' => $enabled])->assertOk();
            }
            $last = $history ? $history[array_key_last($history)] : null;
            $this->requestAs($member, 'PATCH', $api.'backtask-mode/', ['enabled' => !($last ?? true)])->assertForbidden();
            $cases[] = [$id, $api, $last];
        }

        // Check all workspaces together to catch a global default or a write to the wrong tenant.
        for ($pass = 0; $pass < 3; $pass++) {
            if ($pass > 0) {
                $this->artisan('migrate', ['--force' => true, '--seed' => true])->assertSuccessful();
                self::assertTrue(Schema::hasTable('native_draft_recipients'));
            }
            foreach ($cases as [$id, $api, $last]) {
                $enabled = $last ?? true;
                $this->requestAs($member, 'GET', $api.'backtask-mode/')->assertOk()->assertJsonPath('enabled', $enabled);
                $this->requestAs($member, 'GET', $api.'backtask-teams/')->assertStatus($enabled ? 200 : 404);
                $saved = DB::table('backtask_workspace_modes')->where('workspace_id', $id)->pluck('enabled')
                    ->map(static fn ($value) => (bool) $value)->all();
                self::assertSame($last === null ? [] : [$last], $saved, $api.' after migrate pass '.$pass);
            }
        }
    }
}
