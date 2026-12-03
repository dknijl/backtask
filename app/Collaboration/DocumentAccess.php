<?php

namespace App\Collaboration;

use App\Auth\MemberSession;
use DomainException;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class DocumentAccess
{
    private function __construct(private string $sessionId, private string $userId, private string $slug, public string $pageId) {}

    public static function fromRequest(Request $request, string $actor, string $pageId): self
    {
        // The HTTP route has already decrypted the cookie and locked this actor's project membership.
        return new self((string) $request->cookie(MemberSession::COOKIE), $actor, $request->route('slug'), $pageId);
    }

    public static function authenticate(string $cookieHeader, string $claimedUser, string $slug, string $pageId): self
    {
        if (!Str::isUuid($claimedUser) || !Str::isUuid($pageId) || $slug === '' || strlen($slug) > 192) {
            throw new DomainException('Document access denied.');
        }
        foreach (explode(';', $cookieHeader) as $part) {
            [$name, $encrypted] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($name !== MemberSession::COOKIE) {
                continue;
            }
            $cipher = app('encrypter');
            try {
                $plain = $cipher->decrypt(rawurldecode($encrypted), false);
                $value = is_string($plain) ? CookieValuePrefix::validate($name, $plain, $cipher->getAllKeys()) : null;
            } catch (DecryptException) {
                break;
            }
            if ($value !== null) {
                return new self($value, $claimedUser, $slug, $pageId);
            }
        }
        throw new DomainException('Document access denied.');
    }

    /** Resolve the linked project through current membership for every delivery and update. */
    public function page(bool $write = false, bool $content = true): object
    {
        $request = Request::create('/', cookies: [MemberSession::COOKIE => $this->sessionId]);
        $session = new MemberSession($request);
        $user = $write ? $session->lockedUser() : $session->user();
        if (!$user || $user->id !== $this->userId) {
            throw new DomainException('Document access denied.');
        }
        $query = DB::table('project_pages as link')
            ->join('pages as page', 'page.id', '=', 'link.page_id')
            ->join('projects as project', 'project.id', '=', 'link.project_id')
            ->join('workspaces as workspace', 'workspace.id', '=', 'link.workspace_id')
            ->join('workspace_members as wm', 'wm.workspace_id', '=', 'workspace.id')
            ->join('project_members as pm', 'pm.project_id', '=', 'project.id')
            ->where('workspace.slug', $this->slug)->where('page.id', $this->pageId)
            ->whereColumn('page.workspace_id', 'workspace.id')->whereColumn('project.workspace_id', 'workspace.id')
            ->whereColumn('pm.workspace_id', 'workspace.id')->where('wm.member_id', $user->id)
            ->where('pm.member_id', $user->id)->where('wm.is_active', true)->where('pm.is_active', true)
            ->whereNull('page.deleted_at')->whereNull('link.deleted_at')->whereNull('workspace.deleted_at')
            ->whereNull('project.deleted_at')->whereNull('project.archived_at')->whereIn('pm.role', [5, 15, 20])
            ->whereIn('wm.role', [5, 15, 20])->whereNull('wm.deleted_at')->whereNull('pm.deleted_at')
            ->where(function ($q) use ($user) {
                $q->where('page.owned_by_id', $user->id)->orWhere(function ($q) {
                    $q->where('page.access', 0)->where(fn ($q) => $q
                        ->where(fn ($member) => $member->where('pm.role', '>', 5)->where('wm.role', '>', 5))
                        ->orWhere('project.guest_view_all_features', true));
                });
            })
            ->orderByDesc('pm.role')
            ->select(['page.id', 'link.project_id', 'page.workspace_id', 'page.owned_by_id', 'page.is_locked', 'page.archived_at', 'page.updated_at', 'pm.role', 'wm.role as workspace_role']);
        if ($content) {
            $query->addSelect(['page.name', 'page.description_html', 'page.description_json'])
                ->selectRaw("encode(page.description_binary, 'base64') as snapshot")
                ->whereRaw("coalesce(octet_length(page.description_binary), 0) <= 8388608");
        }
        if ($write) {
            $query->lock('for update of page for share of link, project, workspace, pm, wm');
        }
        $page = $query->first();
        if (!$page) {
            throw new DomainException('Document access denied.');
        }
        $page->read_only = (min($page->role, $page->workspace_role) <= 5 && $page->owned_by_id !== $user->id) || $page->is_locked || $page->archived_at !== null;
        if ($write && $page->read_only) {
            throw new DomainException('Document is read only.');
        }
        $page->snapshot = str_replace("\n", '', $page->snapshot ?? '');
        return $page;
    }

    private static function binaryParameter(): string
    {
        return DB::connection()->getDriverName() === 'sqlite' ? "cast(decode(?, 'base64') as blob)" : "decode(?, 'base64')";
    }

    public function open(): object
    {
        $page = $this->page();
        if (!DocumentCodec::saved($page)->needs_initialization) {
            return $page;
        }
        return DB::transaction(function (): object {
            $page = $this->page(true);
            $converted = DocumentCodec::saved($page);
            if ($converted->needs_initialization) {
                DB::update("update pages set description_binary=".self::binaryParameter().", description_html=?, description_json=? where id=?",
                    [$converted->snapshot, $converted->projection->html, json_encode($converted->projection->json, JSON_THROW_ON_ERROR), $this->pageId]);
                $page->snapshot = $converted->snapshot;
            }
            return $page;
        });
    }

    public function apply(string $update, DocumentNotifications $notifications): bool
    {
        return DB::transaction(function () use ($update, $notifications): bool {
            $page = $this->page(true);
            $old = DocumentCodec::saved($page);
            $next = $page->snapshot ? DocumentCodec::sync($page->snapshot, $update) : DocumentCodec::sync(base64_encode($update));
            if (mb_strlen($next->projection->title ?? '') > 255) {
                throw new DomainException('Document title is too long.');
            }
            if ($page->snapshot && $old->snapshot === $next->snapshot) {
                return false;
            }
            $title = $next->projection->title ?? $page->name;
            DB::update("update pages set description_binary = ".self::binaryParameter().", description_json = ?,
                description_html = ?, description_stripped = ?, name = ?, updated_at = ?, updated_by_id = ? where id = ?", [
                $next->snapshot, json_encode($next->projection->json, JSON_THROW_ON_ERROR),
                $next->projection->html, html_entity_decode(strip_tags($next->projection->html), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                $title, now('UTC')->format('Y-m-d H:i:s.u'), $this->userId, $this->pageId,
            ]);
            if ($old->projection->html !== $next->projection->html) {
                $this->saveVersion($page->workspace_id);
            }
            $notifications->publish($this->pageId, $old->vector);
            return true;
        });
    }

    /** At most one body version per author within the reference ten-minute window. The caller holds the page lock. */
    private function saveVersion(string $workspace): void
    {
        $versions = DB::table('page_versions')->where('page_id', $this->pageId)->whereNull('deleted_at');
        $ordered = (clone $versions)->orderByDesc('last_saved_at')->orderByDesc('created_at')->orderByDesc('id');
        $latest = (clone $ordered)->first();
        $saved = now('UTC')->toImmutable();
        $stamp = $saved->format('Y-m-d H:i:s.u');
        if ($latest && $latest->owned_by_id === $this->userId && $saved->subMinutes(10)->lte($latest->last_saved_at)) {
            DB::update('update page_versions as v set description_html=p.description_html, description_json=p.description_json,
                description_binary=p.description_binary, description_stripped=p.description_stripped, updated_at=?
                from pages p where v.id=? and p.id=v.page_id', [$stamp, $latest->id]);
            return;
        }
        DB::insert("insert into page_versions (id, workspace_id, owned_by_id, page_id, created_at, updated_at, last_saved_at,
            description_html, description_json, description_binary, description_stripped, sub_pages_data)
            select ?, ?, ?, id, ?, ?, ?, description_html, description_json, description_binary, description_stripped,
            '{}' from pages where id=?", [(string) Str::uuid(), $workspace, $this->userId, $stamp, $stamp, $stamp, $this->pageId]);
        $expired = $ordered->offset(20)->limit(2147483647)->pluck('id');
        if ($expired->isNotEmpty()) {
            $versions->whereIn('id', $expired)->update(['deleted_at' => now()]);
        }
    }
}
