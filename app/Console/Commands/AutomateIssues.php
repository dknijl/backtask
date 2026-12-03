<?php

namespace App\Console\Commands;

use App\Maintenance\IssueAutomations;
use Illuminate\Console\Command;

final class AutomateIssues extends Command
{
    protected $signature = 'plane:automate-issues {operation : intake or projects}';
    protected $description = 'Wake snoozed intake items or apply configured project inactivity policies';

    public function handle(IssueAutomations $automations): int
    {
        if (config('plane.runtime') !== 'native') {
            $this->error('This command requires the native Plane runtime.');
            return self::FAILURE;
        }
        $count = match ($this->argument('operation')) {
            'intake' => $automations->wakeIntakes(),
            'projects' => $automations->updateInactiveIssues(),
            default => null,
        };
        if ($count === null) {
            $this->error('Choose intake or projects.');
            return self::INVALID;
        }
        $this->info("Updated {$count} records.");
        return self::SUCCESS;
    }
}
