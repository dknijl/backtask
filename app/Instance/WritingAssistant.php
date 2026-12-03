<?php

namespace App\Instance;

use App\WorkItems\ProjectAccess;
use App\Workspaces\Projects;
use App\Workspaces\WorkspaceAccess;
use App\Workspaces\Workspaces;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class WritingAssistant
{
    public function __invoke(Request $request): JsonResponse
    {
        $workspace = WorkspaceAccess::resolve($request)->workspace;
        $project = $request->route('project') ? ProjectAccess::resolve($request)->project : null;
        abort_unless($workspace->role >= 15 && (!$project || $project->role >= 15), 403);

        $settings = Settings::read(collect(config('instance_defaults'))->only(['LLM_API_KEY', 'LLM_PROVIDER', 'LLM_MODEL'])
            ->map(fn ($entry) => $entry['value'])->all());
        $provider = strtolower((string) $settings['LLM_PROVIDER']);
        $model = $settings['LLM_MODEL'];
        if (!$settings['LLM_API_KEY'] || !$model || !in_array($provider, ['openai', 'anthropic', 'gemini'], true)) {
            return response()->json(['error' => 'LLM provider API key and model are required'], 400);
        }
        $task = $request->input('task');
        $prompt = $request->input('prompt', '');
        if (!is_string($task) || trim($task) === '' || !is_string($prompt)) {
            return response()->json(['error' => 'Task is required'], 400);
        }

        try {
            $text = $this->complete($provider, $settings['LLM_API_KEY'], $model, $task."\n".$prompt);
        } catch (ConnectionException) {
            $text = null;
        }
        if (!is_string($text) || $text === '') {
            return response()->json(['error' => 'An internal error has occurred.'], 500);
        }
        $result = ['response' => $text, 'response_html' => str_replace("\n", '<br/>', e($text))];
        if ($project) {
            $record = DB::table('projects')->where('workspace_id', $workspace->id)->where('id', $project->id)->firstOrFail();
            $result['project_detail'] = Arr::only(Projects::serialized($record), ['id','identifier','name','cover_image','cover_image_url','logo_props','description']);
            $result['workspace_detail'] = Arr::only(Workspaces::resource($workspace), ['name','slug','id','logo_url']);
        }
        return response()->json($result);
    }

    private function complete(string $provider, #[\SensitiveParameter] string $key, string $model, string $content): ?string
    {
        $http = Http::acceptJson()->connectTimeout(5)->timeout(60)->withoutRedirecting();
        $messages = [['role' => 'user', 'content' => $content]];
        if ($provider === 'gemini') {
            $response = $http->withHeaders(['x-goog-api-key' => $key])
                ->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent',
                    ['contents' => [['parts' => [['text' => $content]]]]]);
            return $response->successful() ? collect($response->json('candidates.0.content.parts'))->pluck('text')->implode('') : null;
        }
        if ($provider === 'anthropic') {
            $response = $http->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])
                ->post('https://api.anthropic.com/v1/messages', ['model' => $model, 'max_tokens' => 2048, 'messages' => $messages]);
            return $response->successful() ? collect($response->json('content'))->where('type', 'text')->pluck('text')->implode('') : null;
        }
        $response = $http->withToken($key)->post('https://api.openai.com/v1/chat/completions', ['model' => $model, 'messages' => $messages]);
        $text = $response->json('choices.0.message.content');
        return $response->successful() && is_string($text) ? $text : null;
    }
}
