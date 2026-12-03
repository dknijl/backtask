<?php

namespace App\WorkItems;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ProjectCollection
{
    /** Return the requested size and zero-based page number used by Plane's cursor response. */
    public static function window(Request $request): array
    {
        $size = filter_var($request->query('per_page', 1000), FILTER_VALIDATE_INT);
        $cursor = $request->query('cursor', $size.':0:0');
        if (!$size || $size < 1 || $size > 1000 || !is_string($cursor) || !preg_match('/^(\d{1,4}):(\d{1,9}):[01]$/D', $cursor, $parts)) {
            ProjectAccess::reject(['detail' => 'Invalid pagination parameter.'], 400);
        }
        return [$size, (int) $parts[2]];
    }

    public static function page(Request $request, Builder $rows, callable $render): JsonResponse
    {
        [$size, $page] = self::window($request);
        $count = (clone $rows)->count();
        $results = $rows->limit($size)->offset($page * $size)->get()->map($render);
        return response()->json(['results' => $results, 'count' => $results->count(), 'total_results' => $count,
            'total_count' => $count, 'total_pages' => (int) ceil($count / $size), 'next_cursor' => $size.':'.($page + 1).':0',
            'prev_cursor' => $size.':'.($page - 1).':1', 'next_page_results' => ($page + 1) * $size < $count,
            'prev_page_results' => $page > 0, 'extra_stats' => null, 'grouped_by' => null, 'sub_grouped_by' => null]);
    }
}
