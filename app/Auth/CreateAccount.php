<?php

namespace App\Auth;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CreateAccount
{
    /** The caller owns the transaction containing the account, profile, preferences and role. */
    public static function withPassword(string $email, #[\SensitiveParameter] string $verifier, string $firstName,
        string $lastName, string $company): PlaneUser
    {
        $now = now();
        $id = (string) Str::uuid();
        $timestamps = ['created_at' => $now, 'updated_at' => $now];
        DB::table('users')->insert($timestamps + [
            'id' => $id, 'email' => $email, 'username' => bin2hex(random_bytes(16)), 'password' => $verifier,
            'display_name' => explode('@', $email)[0], 'first_name' => $firstName, 'last_name' => $lastName,
            'date_joined' => $now, 'last_active' => $now, 'is_active' => true, 'is_bot' => false,
            'is_staff' => false, 'is_superuser' => false, 'is_managed' => false, 'is_password_expired' => false,
            'is_password_autoset' => false, 'is_password_reset_required' => false, 'is_email_verified' => false,
            'is_email_valid' => false, 'user_timezone' => 'UTC', 'last_login_medium' => 'email',
            'last_login_ip' => '', 'last_login_uagent' => '', 'last_logout_ip' => '', 'last_location' => '',
            'created_location' => '', 'avatar' => '', 'token' => '',
        ]);
        $onboarding = ['profile_complete' => false, 'workspace_create' => false, 'workspace_join' => false];
        DB::table('profiles')->insert($timestamps + [
            'id' => (string) Str::uuid(), 'user_id' => $id, 'theme' => '{}', 'is_app_rail_docked' => true,
            'is_tour_completed' => false, 'is_onboarded' => false, 'onboarding_step' => json_encode($onboarding + ['workspace_invite' => false]),
            'billing_address_country' => 'INDIA', 'has_billing_address' => false, 'company_name' => $company,
            'notification_view_mode' => 'full', 'is_smooth_cursor_enabled' => false, 'is_mobile_onboarded' => false,
            'mobile_onboarding_step' => json_encode($onboarding), 'mobile_timezone_auto_set' => false,
            'language' => 'ja', 'start_of_the_week' => 0, 'goals' => '{}', 'background_color' => '#'.bin2hex(random_bytes(3)),
            'is_navigation_tour_completed' => false, 'has_marketing_email_consent' => false, 'is_subscribed_to_changelog' => false,
            'product_tour' => json_encode(array_fill_keys(['work_items', 'cycles', 'modules', 'intake', 'pages'], false)),
        ]);
        DB::table('user_notification_preferences')->insert($timestamps + [
            'id' => (string) Str::uuid(), 'user_id' => $id, 'property_change' => true,
            'state_change' => true, 'comment' => true, 'mention' => true, 'issue_completed' => true,
        ]);
        return PlaneUser::findOrFail($id);
    }
}
