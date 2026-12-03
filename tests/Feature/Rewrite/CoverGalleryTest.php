<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

final class CoverGalleryTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    public function test_disabled_gallery_requires_a_member_and_makes_no_request(): void
    {
        $this->restoreDomain();
        \Illuminate\Support\Facades\DB::table('instances')->update(['is_setup_done' => true]);
        $this->getJson('/api/unsplash/')->assertUnauthorized();
        [$cookies, $csrf] = $this->loginFixtureAccount('owner@example.test');
        $this->refreshApplication();
        config(['plane_mail.use_instance_settings' => false, 'instance.flags.UNSPLASH_ACCESS_KEY' => null]);
        Http::fake();
        $this->call('GET', '/api/unsplash/', [], $cookies)->assertOk()->assertExactJson([]);
        Http::assertNothingSent();
        $cover = '/static/cover-images/image_29.jpg';
        $this->assertFileExists(public_path(ltrim($cover, '/')));
        $this->call('PATCH', '/api/users/me/', ['cover_image' => $cover, 'cover_image_asset' => null], $cookies, [], ['HTTP_X_CSRFTOKEN' => $csrf])
            ->assertOk()->assertJsonPath('cover_image_url', $cover);
        $this->call('PATCH', '/api/users/me/', ['cover_image' => '/static/cover-images/not-a-cover'], $cookies, [], ['HTTP_X_CSRFTOKEN' => $csrf])->assertBadRequest();
    }

    public function test_configured_gallery_preserves_browse_search_and_upstream_error_shapes(): void
    {
        $this->restoreDomain();
        \Illuminate\Support\Facades\DB::table('instances')->update(['is_setup_done' => true]);
        [$cookies] = $this->loginFixtureAccount('owner@example.test');
        $this->refreshApplication();
        config(['plane_mail.use_instance_settings' => false, 'instance.flags.UNSPLASH_ACCESS_KEY' => 'fixture-key']);
        $photo = ['id' => 'fixture', 'urls' => ['small' => 'https://images.unsplash.com/example']];
        Http::fakeSequence()->push([$photo])->push(['results' => [$photo], 'total' => 1])->push(['errors' => ['Rate limit exceeded']], 429);
        $this->call('GET', '/api/unsplash/', [], $cookies)->assertOk()->assertJsonPath('0.id', 'fixture');
        $this->call('GET', '/api/unsplash/', ['query' => '空 & sea', 'page' => 2, 'per_page' => 12], $cookies)
            ->assertOk()->assertJsonPath('results.0.id', 'fixture')->assertJsonPath('total', 1);
        $this->call('GET', '/api/unsplash/', [], $cookies)->assertStatus(429)->assertJsonPath('errors.0', 'Rate limit exceeded');
        Http::assertSent(function (Request $request) {
            $parts = parse_url($request->url());
            parse_str($parts['query'], $parameters);
            return $parts['host'] === 'api.unsplash.com' && $parts['path'] === '/search/photos'
                && $parameters === ['page' => '2', 'per_page' => '12', 'query' => '空 & sea']
                && $request->hasHeader('Authorization', 'Client-ID fixture-key');
        });
    }
}
