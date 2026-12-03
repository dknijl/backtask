<?php

namespace App\Mail;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IssueDigest
{
    public static function message(object $digest): ?array
    {
        $issue = DB::table('issues as i')->join('projects as p', function ($join) {
            $join->on('p.id', '=', 'i.project_id')->on('p.workspace_id', '=', 'i.workspace_id');
        })->join('workspaces as w', 'w.id', '=', 'p.workspace_id')
            ->join('project_members as pm', function ($join) {
                $join->on('pm.project_id', '=', 'p.id')->on('pm.workspace_id', '=', 'w.id');
            })->join('workspace_members as wm', function ($join) {
                $join->on('wm.member_id', '=', 'pm.member_id')->on('wm.workspace_id', '=', 'w.id');
            })->join('users as u', 'u.id', '=', 'wm.member_id')
            ->where('i.id', $digest->issue_id)->where('u.id', $digest->receiver_id)
            ->whereNull('i.deleted_at')->whereNull('i.archived_at')->where('i.is_draft',false)
            ->whereNull('p.deleted_at')->whereNull('p.archived_at')->whereNull('w.deleted_at')
            ->whereNull('pm.deleted_at')->whereNull('wm.deleted_at')
            ->whereIn('pm.role',[5,15,20])->whereIn('wm.role',[5,15,20])->where('wm.is_active', true)->where('pm.is_active', true)->where('u.is_active', true)->where('u.is_bot', false)
            ->where(function ($query) {
                $query->where(fn ($members) => $members->whereIn('pm.role',[15,20])->whereIn('wm.role',[15,20]))
                    ->orWhere('p.guest_view_all_features',true)->orWhereColumn('i.created_by_id','u.id');
            })->first(['i.id', 'i.name', 'i.sequence_id', 'p.id as project_id', 'p.identifier', 'w.slug', 'w.id as workspace_id', 'u.email']);
        $preferences = DB::table('user_notification_preferences')->where('user_id', $digest->receiver_id)
            ->whereNull('deleted_at')->when(config('plane.runtime')==='native',fn($q)=>$q->whereNull('workspace_id')->whereNull('project_id'))->limit(2)->get();
        if (!$issue || !$issue->email || $preferences->count() !== 1 || !\App\Backtask\Operations::acceptsDigest($issue->workspace_id)) {
            return null;
        }
        $records = DB::table('laravel_digest_items as d')->join('email_notification_logs as l', 'l.id', '=', 'd.log_id')
            ->join('users as a', 'a.id', '=', 'l.triggered_by_id')
            ->where('d.digest_id', $digest->id)->where('l.receiver_id', $digest->receiver_id)
            ->where('l.entity_identifier', $issue->id)->where('l.entity_name', 'issue')
            ->whereNull('l.deleted_at')->whereNull('l.sent_at')->orderBy('l.created_at')->orderBy('l.id')
            ->get(['l.id', 'l.data', 'l.triggered_by_id', 'a.first_name', 'a.last_name', 'a.display_name', 'l.created_at']);
        $changes = [];
        $ids = [];
        foreach ($records as $row) {
            $data = json_decode($row->data ?? '', true);
            $context = $data['issue'] ?? [];
            $activity = $data['issue_activity'] ?? [];
            $field = $activity['field'] ?? null;
            if (!is_string($field) || $field === '' || ($context['id'] ?? $issue->id) !== $issue->id
                || ($context['project_id'] ?? $issue->project_id) !== $issue->project_id
                || ($activity['actor'] ?? $row->triggered_by_id) !== $row->triggered_by_id
                || !self::enabled($preferences->first(), $field, $activity, $issue->project_id)) {
                continue;
            }
            $ids[] = $row->id;
            $actor = $row->triggered_by_id;
            $changes[$actor]['name'] = trim($row->first_name.' '.$row->last_name) ?: $row->display_name;
            $changes[$actor]['time'] = $activity['activity_time'] ?? $row->created_at;
            foreach (['old_value', 'new_value'] as $side) {
                $value = $activity[$side] ?? '';
                $plain = self::plainValue(is_string($value) ? $value : '', $field, $issue->workspace_id);
                $changes[$actor]['fields'][$field][$side][$plain] = true;
            }
        }
        if (!$ids) {
            return null;
        }

        $subject = preg_replace('/[\x00-\x1F\x7F-\x9F]/u', '', "$issue->identifier-$issue->sequence_id $issue->name");
        $origin = rtrim(config('membership_mail.origin'), '/');
        $workspace = $origin.'/'.rawurlencode($issue->slug);
        $url = $workspace.'/projects/'.$issue->project_id.'/issues/'.$issue->id;
        $preferencesUrl = $origin.'/settings/profile/notifications/';
        $lines = [$subject];
        foreach ($changes as $actor) {
            $lines[] = '';
            $lines[] = $actor['name'].' · '.$actor['time'];
            foreach ($actor['fields'] as $field => $values) {
                $old = implode(', ', array_filter(array_keys($values['old_value']), 'strlen'));
                $new = implode(', ', array_filter(array_keys($values['new_value']), 'strlen'));
                $lines[] = ucfirst($field).': '.implode(' → ', array_filter([$old, $new], 'strlen'));
            }
        }
        $body = implode("\n", $lines);
        return ['to' => $issue->email, 'subject' => $subject, 'ids' => $ids,
            'text' => $body."\n\n".$url."\nEmail preferences: ".$preferencesUrl,
            'html' => nl2br(e($body)).'<p><a href="'.e($url).'">View work item</a></p><p><a href="'.e($preferencesUrl).'">Email preferences</a></p>'];
    }

    public static function enabled(object $prefs, string $field, array $activity, string $project): bool
    {
        if ($field === 'mention') {
            return (bool) $prefs->mention;
        }
        if ($field === 'description') {
            return false;
        }
        // The Django producer falls back to property_change for state and comment events as well.
        if ($prefs->property_change || ($field === 'comment' && $prefs->comment) || ($field === 'state' && $prefs->state_change)) {
            return true;
        }
        $state = $activity['new_identifier'] ?? null;
        return $field === 'state' && $prefs->issue_completed && Str::isUuid($state) &&
            DB::table('states')->where('id', $state)->where('project_id', $project)->where('group', 'completed')->whereNull('deleted_at')->exists();
    }

    private static function plainValue(string $value, string $field, string $workspace): string
    {
        if ($value === 'None') {
            return '';
        }
        if ($field !== 'comment' && $field !== 'mention') {
            return $value;
        }
        if (str_contains($value, '<mention-component')) {
            $dom = new \DOMDocument();
            $dom->loadHTML('<?xml encoding="utf-8" ?>'.$value, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            foreach (iterator_to_array($dom->getElementsByTagName('mention-component')) as $mention) {
                $id = $mention->getAttribute('entity_identifier');
                $name = Str::isUuid($id) ? DB::table('users as u')
                    ->join('workspace_members as wm', 'wm.member_id', '=', 'u.id')->where('u.id', $id)
                    ->where('wm.workspace_id', $workspace)->where('wm.is_active', true)->whereNull('wm.deleted_at')
                    ->value('u.display_name') : null;
                $mention->parentNode?->replaceChild($dom->createTextNode($name ? '@'.$name : $mention->textContent), $mention);
            }
            return trim($dom->textContent);
        }
        return trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** Mark precisely the logs included in the message that the relay accepted. */
    public static function confirm(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $rows = DB::table('laravel_digest_deliveries')->where('id', $id)->where('state', 'sending');
            if (!(clone $rows)->lockForUpdate()->first()) {
                return;
            }
            DB::table('email_notification_logs')->whereIn('id', DB::table('laravel_digest_items')
                ->where('digest_id', $id)->where('included', true)->select('log_id'))->update(['sent_at' => now()]);
            $rows->update(['state' => 'sent', 'finished_at' => now()]);
        });
    }
}
