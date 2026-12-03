<?php

namespace App\Assets;

use App\Auth\MemberSession;
use App\WorkItems\WorkItemRead;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AssetPolicy
{
    public const PROFILE = ['USER_AVATAR', 'USER_COVER'];
    public const PUBLIC_IMAGES = ['USER_AVATAR', 'USER_COVER', 'WORKSPACE_LOGO', 'PROJECT_COVER'];
    public const TARGETS = [
        'ISSUE_ATTACHMENT' => 'issue_id', 'ISSUE_DESCRIPTION' => 'issue_id', 'COMMENT_DESCRIPTION' => 'comment_id',
        'PAGE_DESCRIPTION' => 'page_id', 'DRAFT_ISSUE_DESCRIPTION' => 'draft_issue_id', 'DRAFT_ISSUE_ATTACHMENT' => 'draft_issue_id',
    ];

    public static function actor(Request $request,bool $write): string
    {
        $session=app(MemberSession::class);
        return ($request->routeIs('external.*')?$request->attributes->get('key_user'):($write?$session->lockedUser():$session->user())?->id)??abort(401);
    }

    public static function visible(Request $request, object $asset, bool $write = false): void
    {
        if ($issue = $request->route('issue')) {
            abort_unless($asset->issue_id === $issue && $asset->entity_type === 'ISSUE_ATTACHMENT', 404);
        }
        if ($request->routeIs('assets.static')) {
            abort_unless(in_array($asset->entity_type, self::PUBLIC_IMAGES, true), 400);
            // The static endpoint serves branding only. A mixed-scope import must not publish a team's file.
            abort_if($asset->issue_id || $asset->page_id || $asset->comment_id || $asset->draft_issue_id, 404);
            abort_unless(in_array($asset->entity_type, self::PROFILE, true) ? $asset->user_id : $asset->workspace_id, 404);
            return;
        }
        $actor=self::actor($request,$write);
        if ($scope=$request->attributes->get('key_workspace')) abort_if($asset->workspace_id && $scope!==$asset->workspace_id,403);
        if ($request->routeIs('assets.user.*','external.assets.user.*')) {
            abort_unless($asset->user_id === $actor && in_array($asset->entity_type, self::PROFILE, true), 404);
            if ($asset->workspace_id) {
                $workspace = self::membership($actor, null, $asset->workspace_id, $write);
                abort_unless(self::allowed($asset, $actor, $workspace, $write), 403);
            }
            return;
        }
        $project = $request->route('project');
        if ($project && $project !== $asset->project_id) {
            // Imported editor text retains project-qualified image URLs after an issue moves.
            // Accept only a recorded former project on a member read, then authorize the current target below.
            abort_unless(!$write && $request->routeIs('assets.project.read', 'assets.attachments.read'), 404);
            $issue = match ($asset->entity_type) {
                'ISSUE_ATTACHMENT', 'ISSUE_DESCRIPTION' => $asset->issue_id,
                'COMMENT_DESCRIPTION' => DB::table('issue_comments')->where('id', $asset->comment_id)
                    ->where('project_id', $asset->project_id)->whereNull('deleted_at')->value('issue_id'),
                default => null,
            };
            abort_unless($issue && DB::table('issue_sequences')->where('workspace_id', $asset->workspace_id)
                ->where('project_id', $project)->where('issue_id', $issue)->whereNull('deleted_at')->exists(), 404);
        }
        $workspace = self::membership($actor, $request->route('slug'), $asset->workspace_id, $write);
        abort_unless(self::allowed($asset, $actor, $workspace, $write), 403);
    }

    /** Signed uploads must still satisfy the creator's current permissions. */
    public static function upload(object $asset): void
    {
        $creator = DB::table('users')->where('id', $asset->created_by_id)->where('is_active', true)->sharedLock()->first(['id']);
        abort_unless($creator, 403);
        if (in_array($asset->entity_type, self::PROFILE, true)) {
            abort_unless($asset->user_id === $creator->id, 403);
            if (!$asset->workspace_id) {
                return;
            }
        }
        $workspace = self::membership($creator->id, null, $asset->workspace_id, true);
        abort_unless(self::allowed($asset, $creator->id, $workspace, true), 403);
    }

    public static function membership(string $actor, ?string $slug, ?string $workspaceId, bool $write): object
    {
        abort_unless($slug !== null || $workspaceId !== null, 403);
        $query = DB::table('workspaces as w')->join('workspace_members as m', 'm.workspace_id', '=', 'w.id')
            ->when($workspaceId !== null, fn ($q) => $q->where('w.id', $workspaceId))
            ->when($slug !== null, fn ($q) => $q->where('w.slug', $slug))->whereNull('w.deleted_at')
            ->where('m.member_id', $actor)->where('m.is_active', true)->whereNull('m.deleted_at')->whereIn('m.role', [5, 15, 20]);
        return ($write ? $query->lockForUpdate() : $query)->first(['w.id', 'm.role']) ?? abort(403);
    }

    public static function allowed(object $asset, string $actor, object $workspace, bool $write): bool
    {
        if ($asset->workspace_id !== $workspace->id) {
            return false;
        }
        $kind = $asset->entity_type;
        $own = $asset->created_by_id === $actor;
        if ($kind === 'WORKSPACE_LOGO') {
            if (($asset->issue_id??null) || ($asset->comment_id??null) || ($asset->page_id??null) || ($asset->draft_issue_id??null) || ($asset->project_id??null)) return false;
            return !$write || (int) $workspace->role === 20;
        }
        $profile = in_array($kind, self::PROFILE, true);
        $project = $asset->project_id ?? null;
        if ($profile && ($asset->user_id !== $actor || !$project)) {
            return $asset->user_id === $actor;
        }
        // Multipart uploads predating typed entity grants carry no entity_type.
        $legacy=$kind===null && !($asset->user_id??null) && !($asset->issue_id??null) && !($asset->page_id??null)
            && !($asset->comment_id??null) && !($asset->draft_issue_id??null);
        if ($legacy && !$project) return !$write || $own || $workspace->role>=15;
        $field = self::TARGETS[$kind] ?? null;
        if ($field === 'page_id' && (($asset->issue_id ?? null) || ($asset->comment_id ?? null) || ($asset->draft_issue_id ?? null))) {
            return false;
        }
        $target = $field ? ($asset->$field ?? null) : null;
        // Before the editor associates an upload, its uploader alone may manage or inspect it.
        if (!$target && !$project) {
            return $own && ($field !== null || ($kind === 'PROJECT_COVER' && $workspace->role >= 15));
        }
        $members = DB::table('project_members as m')->join('projects as p', 'p.id', '=', 'm.project_id')
            ->whereColumn('p.workspace_id', 'm.workspace_id')->where('m.workspace_id', $workspace->id)
            ->when($project, fn ($q) => $q->where('p.id', $project))
            ->where('m.member_id', $actor)->where('m.is_active', true)->whereNull('m.deleted_at')->whereIn('m.role', [5, 15, 20])
            ->whereNull('p.deleted_at')->whereNull('p.archived_at')->select(['m.role', 'p.guest_view_all_features']);
        if ($target && ($field === 'issue_id' || $field === 'comment_id')) {
            $issue = WorkItemRead::conversationItems($workspace->id)->select('i.project_id', 'i.created_by_id');
            if ($field === 'comment_id') {
                $issue->join('issue_comments as c', 'c.issue_id', '=', 'i.id')->whereColumn('c.project_id', 'i.project_id')
                    ->whereColumn('c.workspace_id', 'i.workspace_id')->whereNull('c.deleted_at')->where('c.id', $target);
            } else {
                $issue->where('i.id', $target);
            }
            if ($write) {
                $issue->lock($field === 'comment_id' ? 'for share of i, c' : 'for share of i');
            }
            $issue = $issue->first();
            if (!$issue) {
                return false;
            }
            $members->where('p.id', $issue->project_id);
            if ($issue->created_by_id !== $actor) {
                $members->where(function ($query) use ($workspace) {
                    $query->where('p.guest_view_all_features', true);
                    if ($workspace->role > 5) {
                        $query->orWhere('m.role', '>', 5);
                    }
                });
            }
        } elseif ($target && $field === 'page_id') {
            $members->join('project_pages as l', 'l.project_id', '=', 'p.id')->join('pages as pg', 'pg.id', '=', 'l.page_id')
                ->whereColumn('l.workspace_id', 'p.workspace_id')->whereColumn('pg.workspace_id', 'p.workspace_id')
                ->where('pg.id', $target)->whereNull('l.deleted_at')->whereNull('pg.deleted_at')
                ->where(function ($query) use ($actor, $workspace) {
                    $query->where('pg.owned_by_id', $actor)->orWhere(function ($shared) use ($workspace) {
                        $shared->where('pg.access', 0)->where(function ($guest) use ($workspace) {
                            $guest->where('p.guest_view_all_features', true);
                            if ($workspace->role > 5) {
                                $guest->orWhere('m.role', '>', 5);
                            }
                        });
                    });
                });
            if ($write) {
                $members->where('pg.is_locked', false)->whereNull('pg.archived_at')->where(function ($q) use ($workspace, $actor) {
                    $q->where('pg.owned_by_id', $actor);
                    if ($workspace->role > 5) {
                        $q->orWhere('m.role', '>=', 15);
                    }
                });
            }
        } elseif ($target && $field === 'draft_issue_id') {
            $drafts = DB::table('draft_issues')->where('id', $target)->where('workspace_id', $workspace->id)
                ->where('created_by_id', $actor)->whereNull('deleted_at');
            $draft = ($write ? $drafts->sharedLock() : $drafts)->first(['project_id']);
            if (!$draft || ($draft->project_id && $project && $draft->project_id !== $project)) {
                return false;
            }
            if (!$draft->project_id && !$project) {
                return true;
            }
            $members->where('p.id', $draft->project_id ?? $project);
        } elseif ($project && $kind==='ISSUE_ATTACHMENT' && !$own && ($asset->is_uploaded??false)) {
            // Restored, project-scoped attachments without an issue can still be cleaned up by a project administrator.
            if (!$write || $workspace->role<15 || ($asset->page_id??null) || ($asset->comment_id??null) || ($asset->draft_issue_id??null)) return false;
            $members->where('m.role',20);
        } elseif (!$legacy && !$profile && $kind !== 'PROJECT_COVER' && (!$field || !$own)) {
            return false;
        }

        $role = (int) ($write ? $members->sharedLock() : $members)->orderByDesc('m.role')->value('m.role');
        if (!$role) {
            return false;
        }
        if (!$write) {
            return true;
        }
        $role = match ((int) $workspace->role) { 5 => 5, 20 => 20, default => $role };
        return match ($kind) {
            'PROJECT_COVER' => $role === 20,
            'ISSUE_ATTACHMENT' => $role === 20 || $own,
            default => $role >= 15 || $own,
        };
    }
}
