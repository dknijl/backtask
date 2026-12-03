<?php

namespace App\WorkItems;

use App\Auth\MemberSession;
use App\Space\PublishedBoard;
use Illuminate\Http\Request;

final readonly class CommentThread
{
    private function __construct(
        public string $workspace,
        public string $project,
        public string $issue,
        public ?string $actor,
        public bool $public,
        public bool $externalApi,
        private bool $moderator,
        private bool $writer,
        public ?string $anchor = null,
        public bool $reactionsEnabled = false,
        public ?string $workspaceSlug = null,
    ) {}

    public static function resolve(Request $request, bool $writing = false): self
    {
        if ($request->routeIs('space.comments.*')) {
            $session = app(MemberSession::class);
            $actor = $writing ? $session->lockedUser() : $session->user();
            if ($writing && !$actor) {
                ProjectAccess::reject(['detail' => 'Authentication credentials were not provided.'], 401);
            }
            $boards = PublishedBoard::active()->where('b.anchor', $request->route('anchor'))->where('b.is_comments_enabled', true);
            $board = ($writing ? $boards->lockForUpdate() : $boards)->firstOrFail();
            $issue = PublishedBoard::items($board)->where('i.id', $request->route('issue'))->select('i.id')->value('i.id');
            abort_unless($issue, 404);
            return new self($board->workspace_id, $board->entity_identifier, $issue, $actor?->id, true, false, false, $actor !== null, $board->anchor, (bool) $board->is_reactions_enabled);
        }
        $access = ProjectAccess::resolve($request, $writing);
        $issue = $access->external ? WorkItemRead::one($access, 'id', $request->route('issue'))
            : WorkItemRead::conversationIssue($access, $request->route('issue'));
        return self::forProject($access, $issue->id, $writing);
    }

    public static function forProject(ProjectAccess $access, string $issue, bool $writing = false): self
    {
        $moderator = (int) $access->project->role === 20 || (int) $access->project->workspace_role === 20;
        $writer = !$access->external || $access->project->role >= 15;
        if ($writing && !$writer) {
            ProjectAccess::denied();
        }
        return new self($access->project->workspace_id, $access->project->id, $issue, $access->actor, false,
            $access->external, $moderator, $writer, workspaceSlug: $access->project->workspace_slug ?? null);
    }

    public function mayChange(object $comment): bool
    {
        if (!$this->actor || !$this->writer) {
            return false;
        }
        return $this->public ? $comment->actor_id === $this->actor
            : ($this->moderator || $comment->created_by_id === $this->actor);
    }
}
