<?php

namespace Tests\Feature\Rewrite;

use App\Auth\CreateAccount;
use App\Auth\DjangoPassword;
use Illuminate\Support\Facades\DB;

final class BoardFeedbackTest extends NativeDatabaseTestCase
{
    public function test_publishing_allows_feedback_without_granting_team_membership(): void
    {
        $this->restoreDomain();
        $project = '00000000-0000-0000-0000-000000000014';
        $issue = '00000000-0000-0000-0000-00000000001e';
        $url = '/api/public/anchor/rewrite-public-fixture/issues/'.$issue;
        $board = DB::table('deploy_boards')->where('anchor', 'rewrite-public-fixture');
        $visitor = DB::transaction(static fn () => CreateAccount::withPassword('visitor@example.test',
            DjangoPassword::encode('synthetic-fixture-password'), 'Visitor', '', ''));
        DB::table('instances')->update(['is_setup_done' => true]);
        $csrf = $this->getJson('/auth/get-csrf-token/');
        $cookies = ['plane_form_token' => $csrf->getCookie('plane_form_token', false)->getValue()];
        $proof = ['csrfmiddlewaretoken' => $csrf->json('csrf_token')];
        $login = $this->call('POST', '/auth/sign-in/', $proof + ['email' => $visitor->email, 'password' => 'synthetic-fixture-password'], $cookies);
        $cookies['plane_user_session'] = $login->getCookie('plane_user_session', false)->getValue();
        $this->refreshApplication();
        $board->update(['is_votes_enabled' => true, 'is_reactions_enabled' => true]);
        $this->call('POST', $url.'/votes/', $proof + ['vote' => 1], $cookies)->assertNotFound();
        $board->update(['project_id' => $project, 'entity_identifier' => $project]);
        $this->call('POST', $url.'/votes/', $proof + ['vote' => 9], $cookies)->assertStatus(400);
        $this->call('POST', $url.'/votes/', [], $cookies)->assertForbidden();
        $this->call('POST', $url.'/votes/', $proof + ['vote' => 1], $cookies)->assertCreated()->assertJsonPath('actor', $visitor->id);
        $this->call('POST', $url.'/votes/', $proof + ['vote' => 1], $cookies)->assertCreated();
        $this->call('POST', $url.'/reactions/', $proof + ['reaction' => 'heart'], $cookies)->assertCreated();
        $this->assertDatabaseCount('project_public_members', 1);
        $this->assertDatabaseMissing('project_members', ['member_id' => $visitor->id]);
        $this->assertDatabaseMissing('workspace_members', ['member_id' => $visitor->id]);
        $this->assertDatabaseCount('issue_activities', 2);
        $this->getJson($url)->assertOk()->assertJsonPath('votes.0.vote', 1)->assertJsonPath('reactions.0.reaction', 'heart');
        $this->call('GET', '/api/workspaces/rewrite-fixture/projects/'.$project.'/issues/', [], $cookies)->assertForbidden();
        $this->getJson('/api/public/anchor/rewrite-public-fixture/issues/')->assertOk()->assertJsonPath('results.0.vote_items.0.vote', 1)
            ->assertJsonPath('results.0.reaction_items.0.actor_details.id', $visitor->id);
        $board->update(['is_reactions_enabled' => false]);
        $this->getJson($url)->assertOk()->assertJsonPath('reactions', []);
        $this->call('POST', $url.'/reactions/', $proof + ['reaction' => 'heart'], $cookies)->assertStatus(400);
        $this->call('DELETE', $url.'/votes/', $proof, $cookies)->assertNoContent();
        $this->getJson($url)->assertJsonPath('votes', []);
        DB::table('issues')->where('id', $issue)->update(['is_draft' => true]);
        $this->call('POST', $url.'/votes/', $proof, $cookies)->assertNotFound();
        $board->update(['is_disabled' => true]);
        $this->getJson($url)->assertNotFound();
        $this->call('GET', $url.'/votes/', [], $cookies)->assertNotFound();
        $this->assertDatabaseCount('issue_activities', 3);
    }
}
