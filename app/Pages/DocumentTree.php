<?php

namespace App\Pages;

use App\WorkItems\ProjectAccess;
use Illuminate\Support\Facades\DB;

final class DocumentTree
{
    public static function validateParent(ProjectAccess $access, string $parent, ?string $page, int $visibility, string $owner): void
    {
        $seen = $page ? [$page=>true] : [];
        do {
            abort_if(isset($seen[$parent]), 400, 'A document cannot contain its ancestor.');
            $seen[$parent] = true;
            $row = ProjectPages::visible($access)->where('p.id', $parent)->first();
            abort_unless($row, 404);
            abort_unless(ProjectPages::editable($access, $row), 403);
            abort_if((int)$row->access === 1 && ($visibility !== 1 || $row->owned_by !== $owner), 400, 'Incompatible private parent.');
            $parent = $row->parent;
        } while ($parent);
    }

    /** Keep a new private branch from exposing another author's existing children. */
    public static function canChangeAccess(object $page, int $level): bool
    {
        if ($level === (int)$page->access) return true;
        $children = DB::table('pages')->where('parent_id',$page->id)->whereNull('deleted_at');
        if ($level === 1 && $children->where(fn($q) => $q->where('access',0)->orWhere('owned_by_id','!=',$page->owned_by))->exists()) return false;
        return !$page->parent || $level === 1 || !DB::table('pages')->where('id',$page->parent)->whereNull('deleted_at')->where('access',1)->exists();
    }
}
