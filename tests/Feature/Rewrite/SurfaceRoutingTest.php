<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Foundation\Testing\TestCase;
use Tests\UsesNativeApplication;

final class SurfaceRoutingTest extends TestCase
{
    use UsesNativeApplication;

    public function test_public_services_and_reserved_namespaces(): void
    {
        $this->get('/health/')->assertExactJson(['status' => 'OK']);
        $this->get('/robots.txt')->assertContent("User-agent: *\nDisallow: /");
        $this->get('/api/missing/')->assertNotFound()->assertHeader('Content-Type', 'application/json');
        $this->get('/api/projects/00000000-0000-0000-0000-000000000014/pages/')->assertNotFound()->assertHeader('Content-Type', 'application/json');
        $this->post('/internal/auth/member-session')->assertNotFound();
        $this->get('/build/assets/missing.js')->assertNotFound();
        $this->get('/spaces/unknown/route')->assertNotFound();
    }

    public function test_browser_errors_hide_exception_details_and_supply_a_support_reference(): void
    {
        $this->withoutVite();
        \Illuminate\Support\Facades\Route::get('health', fn () => abort(request()->integer('status'), 'Sample private title', ['Retry-After'=>'60']));
        foreach ([403=>'web-forbidden',404=>'web-not-found',500=>'web-error',503=>'web-maintenance'] as $status=>$screen) {
            $response=$this->get('/health?status='.$status)->assertStatus($status)->assertDontSee('Sample private title');
            $reference=$response->headers->get('X-Request-Id');
            $this->assertTrue(\Illuminate\Support\Str::isUuid($reference));
            $response->assertViewHas('boot', fn($boot) => $boot['screen']===$screen && $boot['errorReference']===$reference);
            if ($status===503) $response->assertHeader('Retry-After','60');
        }
    }

    public function test_project_permission_denial_uses_the_html_screen_and_preserves_the_json_contract(): void
    {
        $this->withoutVite();
        \Illuminate\Support\Facades\Route::get('health', static fn()=>\App\WorkItems\ProjectAccess::denied());
        $this->get('/health')->assertForbidden()->assertViewHas('boot',fn($boot)=>$boot['screen']==='web-forbidden');
        $this->getJson('/health')->assertForbidden()->assertExactJson(['error'=>"You don't have the required permissions."]);
    }

    public function test_timezone_offsets_follow_the_reference_including_fractional_zones(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-01-15 00:00:00 UTC'));
        $timezones = collect($this->getJson('/api/timezones/')->assertOk()->json('timezones'))->keyBy('value');
        self::assertSame('UTC+09:00', $timezones['Asia/Tokyo']['utc_offset']);
        self::assertSame('GMT+05:45', $timezones['Asia/Kathmandu']['gmt_offset']);
        self::assertSame('UTC-04:30', $timezones['America/St_Johns']['utc_offset']);
    }

    public function test_space_boot_and_asset_entry(): void
    {
        $this->withoutVite();
        $this->get('/spaces/')->assertOk()->assertViewHas('surface', 'space')
            ->assertSee('id="plane-app"', false)->assertSee('"screen":"space-home"', false);
    }
}
