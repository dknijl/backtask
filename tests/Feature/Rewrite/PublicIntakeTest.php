<?php

namespace Tests\Feature\Rewrite;

use App\Auth\CreateAccount;
use App\Auth\DjangoPassword;
use App\Workspaces\Projects;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PublicIntakeTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    public function test_published_intake_is_bound_to_the_live_board_and_only_the_author_can_change_a_submission(): void
    {
        $this->restoreDomain();
        $project = DB::table('projects')->where('id', '00000000-0000-0000-0000-000000000014')->firstOrFail();
        DB::table('instances')->update(['is_setup_done' => true]);
        $actors = [];
        foreach (['author', 'reader'] as $name) {
            $actor = DB::transaction(fn () => CreateAccount::withPassword($name.'@example.test',
                DjangoPassword::encode('synthetic-fixture-password'), $name, '', ''));
            [$cookies, $token] = $this->loginFixtureAccount($actor->email);
            $actors[$name] = [$actor->id, $cookies, ['HTTP_X_CSRF_TOKEN' => $token, 'HTTP_ACCEPT' => 'application/json']];
        }
        [$author, $cookies, $headers] = $actors['author'];
        [, $reader, $readerHeaders] = $actors['reader'];
        DB::table('projects')->where('id', $project->id)->update(['intake_view' => true]);
        Projects::ensureIntake($project->workspace_id, $project->id, $project->name, $author);
        $intake = DB::table('intakes')->where('project_id', $project->id)->where('is_default', true)->firstOrFail();
        $board = DB::table('deploy_boards')->where('anchor', 'rewrite-public-fixture');
        $board->update(['project_id'=>$project->id, 'entity_identifier'=>$project->id, 'intake_id'=>$intake->id]);
        $public = '/api/public/anchor/rewrite-public-fixture/';
        $path = $public.'intakes/'.$intake->id.'/';
        $payload = ['issue'=>['name'=>'受付の依頼', 'description_html'=>'<p>概要</p><script>c()</script>']];
        $call = function ($method, $url, $body = [], $who = 'author') use ($actors) {
            $this->refreshApplication();
            [, $cookies, $headers] = $actors[$who];
            return $this->call($method, $url, $body, $cookies, [], $headers);
        };

        $this->getJson($path.'intake-issues/')->assertUnauthorized();
        $this->call('POST', $path.'intake-issues/', $payload, $cookies)->assertForbidden();
        $call('POST', $path.'intake-issues/', ['issue'=>['name'=>'']])->assertBadRequest();
        $call('POST', $path.'intake-issues/', $payload)->assertOk()->assertJsonPath('priority','low')->assertJsonPath('created_by',$author);
        $record = $call('GET', $path.'inbox-issues/')->assertOk()->assertJsonCount(1)->json('0');
        $id = $record['id'];
        $bridge = $record['issue_intake'][0]['id'];
        $this->assertNotSame($id, $bridge);
        $this->assertSame('<p>概要</p>', $record['description_html']);
        $this->assertSame('triage', $record['state_detail']['group']);
        $url = $path.'intake-issues/'.$bridge.'/';
        $call('GET', $url, [], 'reader')->assertOk()->assertJsonPath('name','受付の依頼');
        $call('GET',$path.'intake-issues/'.$id.'/')->assertNotFound();
        $call('GET',$path.'intake-issues/?priority=urgent')->assertExactJson([]);
        $call('PATCH',$url,['issue'=>['name'=>'別人の変更']], 'reader')->assertBadRequest();
        $call('DELETE',$url,[], 'reader')->assertBadRequest();
        $call('PATCH',$url,['issue'=>['name'=>'依頼を変更','priority'=>'urgent','state_id'=>(string) Str::uuid()] ,'status'=>1])
            ->assertOk()->assertJsonPath('name','依頼を変更')->assertJsonPath('priority','low')->assertJsonPath('issue_intake.0.status',-2);
        $call('PATCH',$url,['issue'=>['description_html'=>'<pre><code class="language-php">echo 2;</code></pre><img src="https://example.invalid/private.png" alt="添付">']])->assertOk();
        $rendered = $call('GET',$url,[],'reader')->assertOk()->json('description_rendered');
        $this->assertStringContainsString('<code class="language-php">', $rendered);
        $this->assertStringNotContainsString('example.invalid', $rendered);
        DB::table('issues')->where('id',$id)->update(['description_json'=>'{"legacy":true}']);
        $call('GET',$url)->assertOk()->assertJsonPath('can_edit_description',false);
        $call('PATCH',$url,['issue'=>['description_html'=>'<p>置換</p>']])->assertConflict();
        $call('PATCH',$url,['issue'=>['name'=>'書式を保持']])->assertOk();
        $this->assertSame(['legacy'=>true], $call('GET',$url)->assertOk()->json('description_json'));
        $this->getJson($public.'issues/'.$id.'/')->assertNotFound();
        $this->assertDatabaseMissing('project_members',['member_id'=>$author]);
        $call('GET','/api/workspaces/rewrite-fixture/projects/'.$project->id.'/issues/')->assertForbidden();
        $other = (array) $intake; $other['id'] = (string) Str::uuid(); $other['name'] .= ' private'; $other['is_default'] = false;
        DB::table('intakes')->insert($other);
        $wrong = str_replace($intake->id, $other['id'], $path);
        foreach (['GET','POST'] as $method) $call($method, $wrong.'inbox-issues/', $payload)->assertBadRequest();
        foreach (['GET','PATCH','DELETE'] as $method) $call($method,$wrong.'intake-issues/'.$bridge.'/', $payload)->assertBadRequest();
        $board->update(['intake_id'=>null]);
        $call('GET',$url)->assertBadRequest();
        $board->update(['intake_id'=>$intake->id]);
        DB::table('projects')->where('id',$project->id)->update(['intake_view'=>false]);
        $call('POST',$path.'inbox-issues/',$payload)->assertBadRequest();
        DB::table('projects')->where('id',$project->id)->update(['intake_view'=>true]);
        $board->update(['is_disabled'=>true]);
        $call('GET',$url)->assertNotFound();
        $call('PATCH',$url,$payload)->assertNotFound();
        $board->update(['is_disabled'=>false]);
        $call('POST',$path.'inbox-issues/',['issue'=>['name'=>'別の受付','priority'=>'urgent']])->assertOk();
        $call('DELETE',$url)->assertNoContent();
        $call('GET',$url)->assertNotFound();
        $call('GET',$path.'intake-issues/')->assertJsonCount(1);
        $this->assertDatabaseHas('issues',['id'=>$id, 'deleted_at'=>null]);
        $this->assertDatabaseHas('issue_activities',['issue_id'=>$id,'actor_id'=>$author,'verb'=>'created']);
    }
}
