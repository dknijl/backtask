<?php

namespace App\Exports;

use App\Auth\MemberSession;
use App\WorkItems\ProjectCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class IssueExportController
{
    private function scope(Request $request, bool $write = false): ExportScope
    {
        $session = app(MemberSession::class);
        $actor = ($write ? $session->lockedUser() : $session->user())?->id ?? abort(401);
        return ExportScope::find($actor, $request->route('slug')) ?? abort(403);
    }

    public function create(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $scope = $this->scope($request, true);
            $provider = $request->input('provider');
            if (!is_string($provider) || !in_array($provider, ['csv', 'json', 'xlsx'], true)) {
                return response()->json(['error' => "Provider '".(is_string($provider) ? $provider : '')."' not found."], 400);
            }
            if ($request->input('rich_filters') || $request->input('filters')) {
                return response()->json(['error' => 'Exports currently support project selection only.'], 400);
            }
            $ids = $request->input('project', []);
            abort_unless(is_array($ids) && array_is_list($ids), 400);
            foreach ($ids as $id) {
                abort_unless(is_string($id) && Str::isUuid($id), 400);
            }
            $ids = array_values(array_unique($ids));
            if (!$ids) {
                $ids = $scope->projects()->orderBy('p.id')->pluck('p.id')->all();
            }
            abort_unless($scope->covers($ids), 403);
            $multiple = $request->input('multiple', false);
            abort_unless(is_bool($multiple), 400);
            $id = (string) Str::uuid();
            DB::table('exporters')->insert(['id' => $id, 'workspace_id' => $scope->workspace, 'initiated_by_id' => $scope->actor,
                'project' => DB::getDriverName() === 'pgsql' ? '{'.implode(',', $ids).'}' : json_encode($ids, JSON_THROW_ON_ERROR),
                'provider' => $provider, 'token' => bin2hex(random_bytes(16)), 'status' => 'queued', 'reason' => '', 'key' => '',
                'type' => 'issue_exports', 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
            Queue::connection('database')->pushOn('domain', new GenerateIssueExport($id, $multiple));
            return response()->json(['message' => 'Once the export is ready you will be able to download it']);
        });
    }

    public function history(Request $request): Response
    {
        $scope = $this->scope($request);
        if (!$request->has(['per_page', 'cursor'])) {
            return response()->json(['error' => 'per_page and cursor are required'], 400);
        }
        $order = $request->query('order_by');
        if (!in_array($order, ['created_at', '-created_at', 'updated_at', '-updated_at'], true)) {
            $order = '-created_at';
        }
        $rows = $this->owned($scope)->orderBy(ltrim($order, '-'), str_starts_with($order, '-') ? 'desc' : 'asc')->orderByDesc('id');
        $actor = app(MemberSession::class)->user();
        $detail = $actor->only(['id', 'first_name', 'last_name', 'display_name', 'avatar', 'is_bot']);
        $detail['avatar_url'] = $actor->avatar_asset_id ? '/api/assets/v2/static/'.$actor->avatar_asset_id.'/' : $actor->avatar;
        return ProjectCollection::page($request, $rows, static function ($row) use ($detail, $scope) {
            $ids = ExportScope::projectIds($row);
            $ready = $row->status === 'completed' && $row->key === ExportFiles::key($row) && !ExportFiles::expired($row)
                && ExportFiles::canDownload($scope, $row);
            return ['id' => $row->id, 'created_at' => $row->created_at, 'updated_at' => $row->updated_at, 'project' => $ids,
                'status' => $row->status, 'provider' => $row->provider, 'token' => $row->token, 'initiated_by' => $scope->actor,
                'initiated_by_detail' => $detail, 'created_by' => $row->created_by_id, 'updated_by' => $row->updated_by_id,
                'url' => $ready ? ExportFiles::url($scope, $row) : null];
        });
    }

    private function owned(ExportScope $scope): \Illuminate\Database\Query\Builder
    {
        return DB::table('exporters')->where('workspace_id', $scope->workspace)->where('initiated_by_id', $scope->actor)
            ->where('type', 'issue_exports')->whereNull('deleted_at');
    }

    public function download(Request $request): Response
    {
        $scope = $this->scope($request);
        $row = $this->owned($scope)->where('id', $request->route('export'))->first() ?? abort(404);
        abort_if(ExportFiles::expired($row), 410);
        abort_unless($row->status === 'completed' && $row->key === ExportFiles::key($row), 404);
        abort_unless(ExportFiles::canDownload($scope, $row), 403);
        $disk = Storage::disk('assets');
        abort_unless($disk->exists($row->key), 404);
        return $disk->download($row->key, "export-{$scope->slug}-{$row->token}.zip", [
            'Content-Type' => 'application/zip', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }
}
