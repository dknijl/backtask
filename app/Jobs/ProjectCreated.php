<?php

namespace App\Jobs;

use App\Webhooks\WebhookPayload;
use App\Webhooks\WebhookModel;
use App\Workspaces\Projects;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

final readonly class ProjectCreated implements ShouldQueue
{
    public function __construct(private string $projectId, private string $actorId, private string $origin) {}

    public function handle(): void
    {
        DB::transaction(function (): void {
            $project = DB::table('projects')->where('id', $this->projectId)->whereNull('deleted_at')->first();
            if (!$project) {
                return;
            }
            $hooks = \App\Webhooks\ProjectHookScope::subscriptions($project->workspace_id,$project->id)->where('project', true)
                ->where('is_active', true)->whereNull('deleted_at')->pluck('id');
            if ($hooks->isEmpty()) {
                return;
            }
            $slug = DB::table('workspaces')->where('id', $project->workspace_id)->whereNull('deleted_at')->value('slug');
            if (!$slug) {
                return;
            }
            $actor = WebhookModel::actor($this->actorId);
            $data = Projects::serialized($project);
            foreach ($hooks as $id) {
                $payload = [
                    'event' => 'project', 'action' => 'created', 'webhook_id' => $id,
                    'workspace_id' => $project->workspace_id, 'workspace_slug' => $slug, 'data' => $data,
                    'activity' => ['field' => null, 'new_value' => null, 'old_value' => null, 'actor' => $actor,
                        'old_identifier' => null, 'new_identifier' => null],
                ];
                $receipt = (string) Str::uuid();
                if (DB::table('laravel_project_webhook_deliveries')->insertOrIgnore([
                    'id' => $receipt, 'project_id' => $project->id, 'webhook_id' => $id,
                    'payload' => WebhookPayload::encode($payload), 'state' => 'queued',
                ])) {
                    Queue::connection('database')->pushOn('domain', new SendProjectWebhook($receipt, $this->origin));
                }
            }
        });
    }
}
