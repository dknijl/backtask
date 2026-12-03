<?php

namespace App\Pages;

use App\Collaboration\DocumentAccess;
use App\Collaboration\DocumentCodec;
use App\Collaboration\DocumentNotifications;
use App\WorkItems\ProjectAccess;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PageDescriptionController
{
    public function __invoke(Request $request, DocumentNotifications $notifications): JsonResponse
    {
        return DB::transaction(function () use ($request, $notifications): JsonResponse {
            $scope = ProjectAccess::resolve($request, true);
            $page = ProjectPages::one($scope, $request->route('page'), true);
            abort_unless($page->owned_by === $scope->actor || $scope->project->role >= 15, 403);
            if ($page->is_locked || $page->archived_at) {
                return response()->json(['error_code' => $page->is_locked ? 4701 : 4702,
                    'error_message' => $page->is_locked ? 'PAGE_LOCKED' : 'PAGE_ARCHIVED'], 400);
            }
            $document = DocumentAccess::fromRequest($request, $scope->actor, $page->id);
            if ($request->boolean('initialize')) {
                try {
                    $opened = $document->open();
                } catch (DomainException) {
                    abort(409, 'The saved page cannot be opened without converting its original content.');
                }
                return response()->json(['description_binary' => $opened->snapshot]);
            }
            $binary = $request->input('description_binary');
            if ($binary === null) {
                // A legacy retry may include only projections already present in the stored page.
                $consistent = (!$request->has('description_html') || $page->description_html === $request->input('description_html'))
                    && (!$request->has('description_json') || json_decode($page->description_json, true) == $request->input('description_json'));
                abort_unless($consistent, 409, 'Provide the document snapshot to preserve these changes.');
            } else {
                abort_unless(is_string($binary) && strlen($binary) <= 12 * 1024 * 1024, 400);
                $bytes = base64_decode($binary, true);
                abort_unless(is_string($bytes) && $bytes !== '' && strlen($bytes) <= 8 * 1024 * 1024, 400);
                try {
                    $incoming = DocumentCodec::sync(base64_encode($bytes))->projection;
                    abort_if(mb_strlen($incoming->title ?? '') > 255, 400);
                    abort_if($request->has('description_html') && $incoming->html !== $request->input('description_html'), 400);
                    abort_if($request->has('description_json') && json_decode(json_encode($incoming->json), true) != $request->input('description_json'), 400);
                    $document->apply($bytes, $notifications);
                } catch (DomainException) {
                    abort(409, 'The document could not be synchronized without losing content.');
                }
            }
            return response()->json(['message' => 'Updated successfully']);
        });
    }
}
