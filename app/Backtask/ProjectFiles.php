<?php

namespace App\Backtask;

use App\Assets\AttachmentPreview;
use App\Pages\ProjectPages;
use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemRead;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ProjectFiles
{
    private const ROOT = '00000000-0000-0000-0000-000000000000';
    private const PREVIEW = ['image/jpeg','image/png','image/gif','image/webp','application/pdf'];

    private function access(Request $request, bool $write = false): ProjectAccess
    {
        $access = ProjectAccess::resolve($request, $write);
        abort_unless(WorkspaceMode::enabled($access->project->workspace_id), 404);
        abort_unless(ProjectDisplay::get($access->project->id)['shared_files'],404);
        abort_if($write && $access->project->role < 15, 403);
        return $access;
    }

    private function rows(ProjectAccess $access): Builder
    {
        return DB::table('backtask_shared_files')->where('project_id', $access->project->id);
    }

    private function folders(ProjectAccess $access, string $parent, ?string $moving = null): array
    {
        $path = [];
        while ($parent !== self::ROOT) {
            abort_if($parent === $moving || isset($path[$parent]), 409, 'A folder cannot contain itself.');
            $folder = $this->rows($access)->where('kind', 'folder')->where('id', $parent)->first(['id','name','parent_id']);
            abort_unless($folder, 404);
            $path[$parent] = ['id'=>$folder->id,'name'=>$folder->name];
            $parent = $folder->parent_id;
        }
        return array_values(array_reverse($path));
    }

    private function linked(ProjectAccess $access, string $kind): Builder
    {
        return $kind === 'issue' ? WorkItemRead::query($access) : ProjectPages::visible($access)->whereNull('p.archived_at');
    }

    public function index(Request $request): JsonResponse
    {
        $access = $this->access($request);
        $params = $request->validate(['parent'=>'nullable|uuid','q'=>'nullable|string|max:255','order'=>'nullable|in:name,size,updated_at','direction'=>'nullable|in:asc,desc']);
        if ($id=$request->query('issue')) {
            abort_unless(is_string($id)&&Str::isUuid($id)&&$this->linked($access,'issue')->where('i.id',$id)->exists(),404);
            return response()->json($this->rows($access)->where('issue_id',$id)->where('kind','file')->orderBy('name_key')->get(['id','name','parent_id']));
        }
        $parent = $params['parent'] ?? self::ROOT;
        $path = $this->folders($access, $parent);
        $query = $this->rows($access)->where('parent_id', $parent);
        if ($q = trim($params['q'] ?? '')) {
            $query->whereRaw("name_key LIKE ? ESCAPE '!'", ['%'.strtr(mb_strtolower($q), ['!'=>'!!','%'=>'!%','_'=>'!_']).'%']);
        }
        $items = $query->orderByDesc('kind')->orderBy(($params['order'] ?? 'name') === 'name' ? 'name_key' : $params['order'], $params['direction'] ?? 'asc')
            ->orderBy('id')->get(['id','kind','name','size','mime_type','updated_at','issue_id','page_id']);
        foreach (['issue'=>'i','page'=>'p'] as $kind=>$alias) {
            $column = $kind.'_id';
            $ids = $items->pluck($column)->filter()->unique();
            $links = $ids->isEmpty() ? collect() : $this->linked($access,$kind)->whereIn($alias.'.id',$ids)->pluck($alias.'.name',$alias.'.id');
            foreach ($items as $item) {
                $item->{$kind} = isset($links[$item->$column]) ? ['id'=>$item->$column,'name'=>$links[$item->$column]] : null;
                unset($item->$column);
            }
        }
        foreach ($items as $item) {
            $item->preview = $item->kind === 'file' && (in_array($item->mime_type, self::PREVIEW, true) || AttachmentPreview::supports($item->name, $item->mime_type));
        }
        return response()->json(['items'=>$items,'breadcrumbs'=>$path,'folders'=>$this->rows($access)->where('kind','folder')
            ->orderBy('name_key')->get(['id','parent_id','name']),'used_bytes'=>(int) $this->rows($access)->sum('size')]);
    }

    private function changes(Request $request, ProjectAccess $access, ?object $item = null): array
    {
        $data = $request->validate(['name'=>'sometimes|required|string|max:255','parent'=>'nullable|uuid','issue'=>'nullable|uuid','page'=>'nullable|uuid']);
        $name = trim($data['name'] ?? $item?->name ?? $request->file('file')?->getClientOriginalName() ?? '');
        abort_if($name === '' || mb_strlen($name) > 255 || in_array($name,['.','..'],true) || str_contains($name,'\\')
            || preg_match('~[/[:cntrl:]]~u',$name),422,'Invalid name.');
        $parent = array_key_exists('parent',$data) ? ($data['parent'] ?? self::ROOT) : ($item?->parent_id ?? self::ROOT);
        $this->folders($access,$parent,$item?->id);
        $key = mb_strtolower($name);
        abort_if($this->rows($access)->where('parent_id',$parent)->where('name_key',$key)
            ->when($item,fn($q)=>$q->where('id','<>',$item->id))->exists(),409,'Name already in use.');
        $row = ['name'=>$name,'name_key'=>$key,'parent_id'=>$parent,'updated_at'=>now()];
        foreach (['issue'=>'i','page'=>'p'] as $kind=>$alias) {
            if (!array_key_exists($kind,$data)) continue;
            $id = $data[$kind];
            abort_if($id && !$this->linked($access,$kind)->where($alias.'.id',$id)->exists(),404);
            $row[$kind.'_id'] = $id;
        }
        return $row;
    }

    public function create(Request $request): JsonResponse
    {
        $id = (string) Str::uuid();
        $written = null;
        try {
            return DB::transaction(function () use ($request,$id,&$written) {
                $access = $this->access($request,true);
                $request->validate(['kind'=>'required|in:folder,file','file'=>'required_if:kind,file|prohibited_if:kind,folder|file']);
                $row = $this->changes($request,$access) + ['id'=>$id,'kind'=>$request->input('kind'),'project_id'=>$access->project->id,
                    'created_by_id'=>$access->actor,'created_at'=>now()];
                if ($file = $request->file('file')) {
                    abort_if($file->getSize() > config('instance.file_size_limit'),413);
                    $row['size'] = $file->getSize();
                    $row['mime_type'] = $file->getMimeType() ?: 'application/octet-stream';
                    $written = 'backtask/files/'.$access->project->id.'/'.$id;
                    Storage::disk('assets')->putFileAs(dirname($written), $file, $id);
                }
                DB::table('backtask_shared_files')->insert($row);
                if ($written) \App\AttachmentSearch\IndexAttachment::enqueue('shared',$id);
                return response()->json(['id'=>$id],201);
            });
        } catch (Throwable $failure) {
            if ($written) Storage::disk('assets')->delete($written);
            throw $failure;
        }
    }

    public function update(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $access = $this->access($request,true);
            $query = $this->rows($access)->where('id',$request->route('item'));
            abort_unless($item = $query->first(),404);
            $query->update($this->changes($request,$access,$item));
            if ($item->kind==='file' && $request->has('name')) \App\AttachmentSearch\IndexAttachment::enqueue('shared',$item->id,true);
            return response()->json(['id'=>$item->id]);
        },3);
    }

    public function delete(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $access = $this->access($request,true);
            $id = $request->route('item');
            abort_unless($item = $this->rows($access)->where('id',$id)->first(),404);
            if ($item->kind === 'folder' && !$request->boolean('recursive')) {
                abort_if($this->rows($access)->where('parent_id',$id)->exists(),409,'Folder contains files.');
            }
            $pending = [$id];
            while ($pending) {
                $batch = array_splice($pending,0,300);
                $rows = $this->rows($access)->whereIn('id',$batch);
                $objects = (clone $rows)->where('kind','file')->pluck('id')->all();
                $pending = array_merge($pending,$this->rows($access)->whereIn('parent_id',$batch)->pluck('id')->all());
                if ($objects) Queue::connection('database')->pushOn('domain',new PurgeSharedFileObjects($access->project->id,$objects));
                $rows->delete();
            }
            return response()->noContent();
        },3);
    }

    public function content(Request $request): Response
    {
        $access = $this->access($request);
        $item = $this->rows($access)->where('id',$request->route('item'))->where('kind','file')->first();
        abort_unless($item,404);
        $disk = Storage::disk('assets');
        $key = 'backtask/files/'.$access->project->id.'/'.$item->id;
        abort_unless($disk->exists($key),404);
        if ($request->boolean('preview')) return app(AttachmentPreview::class)->response($key, $item->name, $item->mime_type, $request->header('Accept') === 'text/plain');
        $inline = !$request->boolean('download') && in_array($item->mime_type,self::PREVIEW,true);
        return $disk->response($key,$item->name,['Content-Type'=>$item->mime_type,'Cache-Control'=>'private, no-store',
            'X-Content-Type-Options'=>'nosniff','Content-Security-Policy'=>"default-src 'none'; sandbox"],$inline ? 'inline' : 'attachment');
    }
}
