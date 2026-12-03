<?php

namespace App\Workspaces;

final class MembershipDefaults
{
    public static function properties(): array
    {
        return [
            'filters' => array_fill_keys(['priority', 'state', 'state_group', 'assignees', 'created_by', 'labels',
                'start_date', 'target_date', 'subscriber'], null),
            'display_filters' => ['group_by' => null, 'order_by' => '-created_at', 'type' => null,
                'sub_issue' => true, 'show_empty_groups' => true, 'layout' => 'list', 'calendar_date_range' => ''],
            'display_properties' => array_fill_keys(['assignee', 'attachment_count', 'created_on', 'due_date', 'estimate',
                'key', 'labels', 'link', 'priority', 'start_date', 'state', 'sub_issue_count', 'updated_on'], true),
        ];
    }

    public static function projectPreferences(): string
    {
        return json_encode(['pages' => ['block_display' => true], 'navigation' => ['default_tab' => 'work_items', 'hide_in_more_menu' => []]]);
    }
}
