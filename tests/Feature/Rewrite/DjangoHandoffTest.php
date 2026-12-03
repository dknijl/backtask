<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DjangoHandoffTest extends NativeDatabaseTestCase
{
    public function test_only_a_drained_postgresql_installation_can_hand_off(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->artisan('plane:django-handoff')->expectsOutputToContain('requires the adopted native PostgreSQL schema')->assertFailed();
            return;
        }

        $this->restoreDomain();
        $this->artisan('plane:django-handoff')->assertSuccessful();
        $receipt = (string) Str::uuid();
        DB::table('laravel_domain_webhook_deliveries')->insert([
            'id' => $receipt, 'webhook_id' => (string) Str::uuid(), 'state' => 'uncertain',
            'payload' => '{}', 'origin' => 'http://localhost',
        ]);
        $this->artisan('plane:django-handoff')->assertFailed();
        $this->assertDatabaseHas('laravel_domain_webhook_deliveries', ['id' => $receipt, 'state' => 'uncertain']);
        DB::table('laravel_domain_webhook_deliveries')->where('id', $receipt)->update(['state' => 'sent']);
        $invite = DB::table('workspace_member_invites')->value('id');
        DB::table('workspace_member_invites')->where('id', $invite)->update(['expires_at' => now()->subMinute()]);
        $this->artisan('plane:django-handoff')->assertFailed();
        $this->assertDatabaseHas('workspace_member_invites', ['id' => $invite, 'deleted_at' => null, 'responded_at' => null]);
        DB::table('workspace_member_invites')->where('id', $invite)->update(['deleted_at' => now()]);
        $this->artisan('plane:django-handoff')->assertSuccessful();
    }
}
