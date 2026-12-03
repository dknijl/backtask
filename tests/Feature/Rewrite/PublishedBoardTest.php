<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;

final class PublishedBoardTest extends NativeDatabaseTestCase
{
    public function test_public_state_grouping_and_filters_only_include_published_rows(): void
    {
        $this->restoreDomain();
        $project = '00000000-0000-0000-0000-000000000014';
        $state = '00000000-0000-0000-0000-000000000015';
        $anchor = 'rewrite-public-fixture';
        DB::table('deploy_boards')->where('anchor', $anchor)->update(['project_id' => $project, 'entity_identifier' => $project]);
        $this->getJson("/api/public/anchor/$anchor/settings/")->assertOk()->assertJsonPath('project_details.id', $project);
        $this->getJson("/api/public/anchor/$anchor/issues/?per_page=50&cursor=50:0:0&group_by=state_id&state=$state")
            ->assertOk()->assertJsonPath("results.$state.total_results", 1)->assertJsonPath("results.$state.results.0.name", 'Restored work item');
        $this->getJson("/api/public/anchor/$anchor/issues/?priority=high")->assertJsonPath('total_results', 0);
        $this->getJson("/api/public/anchor/$anchor/issues/?state=invalid")->assertBadRequest();
        $this->getJson("/api/public/anchor/$anchor/issues/?states=invalid")->assertBadRequest();
        $this->getJson("/api/public/anchor/$anchor/issues/?states=$state")->assertJsonPath('count', 1);
        $this->getJson("/api/public/anchor/$anchor/members/")->assertOk()->assertJsonMissingPath('0.email');
    }

    public function test_public_html_and_json_follow_publication_and_never_disclose_a_private_project(): void
    {
        $this->restoreDomain();
        $project = '00000000-0000-0000-0000-000000000028';
        $anchor = 'rewrite-public-fixture';
        $board = DB::table('deploy_boards')->where('anchor', $anchor);
        $board->update(['project_id' => $project]);
        DB::table('projects')->where('id', $project)->update(['name' => 'Published & reviewed', 'description' => 'Shared description']);
        $this->withoutVite();
        $this->get("/spaces/issues/$anchor/")->assertOk()->assertSee('<h1>Published &amp; reviewed</h1>', false)
            ->assertSee('property="og:title" content="Published &amp; reviewed"', false)->assertSee('Shared description')
            ->assertDontSee('Restored work item');
        $this->getJson("/api/public/anchor/$anchor/meta/")->assertOk()->assertJsonPath('id', $project);
        $this->getJson("/api/public/anchor/$anchor/issues/00000000-0000-0000-0000-00000000001e/")->assertNotFound();
        $this->get("/spaces/rewrite-fixture/$project/?board=list")->assertNotFound();
        $board->update(['is_disabled' => true]);
        $this->get("/spaces/issues/$anchor/")->assertNotFound()->assertDontSee('Shared description');
        $this->getJson("/api/public/anchor/$anchor/meta/")->assertNotFound()->assertDontSee('Shared description');
    }
}
