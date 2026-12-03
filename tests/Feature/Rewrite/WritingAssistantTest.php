<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Workspaces;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

final class WritingAssistantTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_member_prompt_is_sent_only_to_the_configured_provider(): void
    {
        $owner = $this->actor('writer@example.test');
        $guest = $this->actor('reader@example.test');
        $workspace = $this->requestAs($owner, 'POST', '/api/workspaces/', ['name'=>'Notes', 'slug'=>'notes'])->assertCreated()->json('id');
        $base = '/api/workspaces/notes/';
        $project = $this->requestAs($owner, 'POST', $base.'projects/', ['name'=>'Research', 'identifier'=>'RES'])->assertCreated()->json('id');
        Workspaces::addMember($workspace, $guest[0], 5, $owner[0]);
        $url = $base.'projects/'.$project.'/ai-assistant/';
        $this->requestAs($guest, 'POST', $base.'ai-assistant/', ['task'=>'Write'])->assertForbidden();
        Http::assertNothingSent();
        $this->requestAs($owner, 'POST', $url, ['task'=>'Write'])->assertStatus(400);
        $cases = [
            ['openai', 'api.openai.com', 'Authorization', 'Bearer local-fixture', ['choices'=>[['message'=>['content'=>'<text>']]]]],
            ['anthropic', 'api.anthropic.com', 'x-api-key', 'local-fixture', ['content'=>[['type'=>'text', 'text'=>'<text>']]]],
            ['gemini', 'generativelanguage.googleapis.com', 'x-goog-api-key', 'local-fixture', ['candidates'=>[['content'=>['parts'=>[['text'=>'<text>']]]]]]],
        ];
        foreach ($cases as [$provider, $host, $header, $credential, $reply]) {
            $this->refreshApplication();
            config(['plane_mail.use_instance_settings'=>false,'instance_defaults.LLM_PROVIDER.value'=>$provider,'instance_defaults.LLM_API_KEY.value'=>'local-fixture']);
            Http::fake(['https://'.$host.'/*'=>Http::response($reply)]);
            $this->call('POST', $url, ['task'=>'Write','prompt'=>'日本語'], $owner[1], [], ['HTTP_X_CSRFTOKEN'=>$owner[2]])
                ->assertOk()->assertJsonPath('response','<text>')->assertJsonPath('response_html','&lt;text&gt;')
                ->assertJsonPath('project_detail.id',$project)->assertJsonPath('workspace_detail.slug','notes');
            Http::assertSent(fn (Request $r) => $r->hasHeader($header, $credential)
                && str_contains($r->body(), 'Write') && parse_url($r->url(), PHP_URL_HOST) === $host);
        }
    }
}
