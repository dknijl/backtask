<?php

namespace App\Webhooks;

use App\Jobs\SendWebhook;
use App\WorkItems\ProjectAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;

final class DomainWebhooks
{
    public static function subscription(string $event): string
    {
        return match ($event) {
            'project', 'issue', 'issue_comment' => $event,
            'cycle', 'cycle_issue' => 'cycle',
            'module', 'module_issue' => 'module',
        };
    }

    /** Snapshot accepted changes in the mutation transaction, once per subscribed receiver and changed field. */
    public static function record(ProjectAccess $access, string $event, string $id, string $action, array $changes = []): void
    {
        self::recordForProject($access->project->workspace_id, $access->project->id, $access->actor, $event, $id, $action, $changes);
    }

    public static function recordForProject(string $workspace, string $project, string $actorId, string $event, string $id,
        string $action, array $changes = []): void
    {
        if (!DB::transactionLevel()) {
            throw new LogicException('Webhook publication must run in the domain transaction.');
        }
        $hooks = ProjectHookScope::subscriptions($workspace,$project)
            ->where(self::subscription($event), true)->whereNull('deleted_at')->pluck('id');
        if ($hooks->isEmpty()) {
            return;
        }
        $fields = match ($action) {
            'updated' => array_filter($changes, static fn (array $change) => $change[0] !== $change[1]),
            'created', 'deleted' => [null => [null, null]],
        };
        if (!$fields) {
            return;
        }
        $slug = DB::table('workspaces')->where('id', $workspace)->value('slug');
        $actor = WebhookModel::actor($actorId);
        $data = $action === 'deleted' ? ['id' => $id] : WebhookModel::snapshot($workspace, $project, $event, $id);
        foreach ($hooks as $hook) {
            foreach ($fields as $field => [$old, $new]) {
                $receipt = (string) Str::uuid();
                $body = [
                    'event' => $event, 'action' => $action, 'webhook_id' => $hook,
                    'workspace_id' => $workspace, 'workspace_slug' => $slug, 'data' => $data,
                    'activity' => ['field' => $field === '' ? null : $field, 'new_value' => $new, 'old_value' => $old,
                        'actor' => $actor, 'old_identifier' => null, 'new_identifier' => null],
                ];
                DB::table('laravel_domain_webhook_deliveries')->insert([
                    'id' => $receipt, 'webhook_id' => $hook, 'payload' => WebhookPayload::encode($body),
                    'state' => 'queued', 'origin' => config('instance.oauth_origin'),
                ]);
                Queue::connection('database')->pushOn('domain', new SendWebhook($receipt));
            }
        }
    }
}
