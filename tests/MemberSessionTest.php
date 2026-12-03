<?php

namespace Tests;

use Illuminate\Support\Facades\DB;

final class MemberSessionTest extends SessionTestCase
{
    public function test_preflight_distinguishes_empty_accounts_from_unmigrated_database(): void
    {
        DB::table('users')->delete();
        foreach ([false, true] as $adminOnly) {
            $this->artisan('plane:auth-preflight', ['--admin-only' => $adminOnly])
                ->expectsOutput('No eligible accounts to inspect.')->assertSuccessful();
        }
        \Illuminate\Support\Facades\Schema::drop('users');
        $this->artisan('plane:auth-preflight')
            ->expectsOutput('Run php artisan migrate before checking credentials.')->assertFailed();
    }

    public function test_preflight_counts_incompatible_formats_without_printing_identity_or_hashes(): void
    {
        $this->artisan('plane:auth-preflight')->assertSuccessful();
        DB::table('users')->update(['password' => 'scrypt$16384$private-salt$8$1$digest']);
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('plane:auth-preflight', ['--admin-only' => true]));
        $output = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringContainsString('Unsupported scrypt', $output);
        $this->assertStringNotContainsString('private-salt', $output);
        $this->assertStringNotContainsString(self::USER, $output);
    }
}
