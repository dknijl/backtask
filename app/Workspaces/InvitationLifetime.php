<?php

namespace App\Workspaces;

use App\Backtask\WorkspaceMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

final class InvitationLifetime
{
    public static function forWorkspace(string $workspace): ?Carbon
    {
        return WorkspaceMode::enabled($workspace) ? now()->addWeek() : null;
    }

    /** Older native and adopted invitations have no expiration date. */
    public static function active(Builder $query, string $alias = ''): Builder
    {
        if (config('plane.runtime') !== 'native') return $query;
        $column=$alias ? $alias.'.expires_at' : 'expires_at';
        return $query->where(fn ($q) => $q->whereNull($column)->orWhere($column,'>',now()));
    }

    public static function requireActive(object $invite): void
    {
        abort_if(isset($invite->expires_at) && Carbon::parse($invite->expires_at)->lte(now()),410,'Invitation expired');
    }
}
