<?php

namespace App\Backtask;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Import the supplied portable Wiki manifest without fetching URLs or modifying its source. */
final class WikiImport
{
    private const ID = 'regex:/^[a-zA-Z0-9_.-]{1,120}$/D';

    public function handle(Request $request): JsonResponse
    {
        $scope = WikiScope::resolve($request);
        abort_unless($scope->access->project->role===20,403);
        $data = $request->validate(['source'=>['required','string',self::ID],'dry_run'=>['required','boolean'],
            'pages'=>'required|array|list|max:300','pages.*.source_id'=>['required','string',self::ID,'distinct:strict'],
            'retry_only'=>'sometimes|array|list|max:300','retry_only.*'=>['string',self::ID]]);
        abort_if((int)$request->server('CONTENT_LENGTH')>32*1024*1024,413);
        $source = $data['source'];
        $dry = $request->boolean('dry_run');
        $input = [];
        // Use the original manifest. Validation above only accepts the envelope and its stable keys.
        foreach ($request->input('pages') as $row) {
            $input[$row['source_id']]=$row;
        }
        $known = DB::table('backtask_wiki_imports as im')->joinSub($scope->pages(),'p','p.id','=','im.page_id')
            ->where('im.project_id',$scope->access->project->id)->where('im.source',$source)
            ->get(['im.*','p.visibility'])->keyBy('source_id')->all();
        $ids = array_map(fn($mapped)=>$mapped->page_id,$known);
        foreach ($input as $old=>$row) {
            $ids[$old] ??= $this->uuid($scope->access->project->id,$source,(string)$old);
        }
        $prepared = [];
        $failures = [];
        foreach ($input as $key=>$row) {
            try {
                $prepared[$key]=$this->prepare($scope,$row,$ids,$input,$known);
            } catch (\InvalidArgumentException|HttpExceptionInterface $error) {
                $failures[$key]=$error->getMessage();
            }
        }
        $selected = $data['retry_only']??array_keys($input);
        abort_if(array_diff($selected,array_keys($input)),422,'Unknown retry ID.');
        $order = [];
        foreach ($selected as $key) {
            $this->order((string)$key,$prepared,$failures,$known,$order,[],$selected);
        }
        $results = [];
        $totals = ['pages'=>0,'versions'=>0,'attachments'=>0,'images'=>0,'links'=>0,'failed'=>0];
        foreach (array_keys($order) as $key) {
            $id = (string)$key;
            $item = ['source_id'=>$id,'id'=>$ids[$key],'warnings'=>[]];
            if (!isset($failures[$key]) && ($parent=$prepared[$key]['parent_source_id']??null)!==null && isset($failures[$parent])) {
                $failures[$key]='親ページの移行が完了していません。';
            }
            if (isset($failures[$key])) {
                $result=$item+['status'=>'failed','error'=>$failures[$key]];
            } elseif (isset($known[$key])) {
                $mapping=json_decode($known[$key]->mapping,true,flags:JSON_THROW_ON_ERROR);
                $result=array_merge($item,['status'=>'existing','mapping'=>$mapping,'counts'=>$mapping['counts'],'warnings'=>$mapping['warnings']??[]]);
            } else {
                $page=$prepared[$key];
                try {
                    if (!$dry) {
                        $this->persist($request,$scope,$page,$source,$id);
                    }
                    $result=array_merge($item,['status'=>$dry?'planned':'imported','mapping'=>$page['mapping'],'counts'=>$page['mapping']['counts'],'warnings'=>$page['mapping']['warnings']]);
                } catch (\Throwable $error) {
                    // Authorization may change while a multi-page import is running.
                    if ($error instanceof HttpExceptionInterface && in_array($error->getStatusCode(),[401,403,404],true)) {
                        throw $error;
                    }
                    report($error);
                    $failures[$key]='このページを保存できませんでした。入力と添付を確認して再試行してください。';
                    $result=$item+['status'=>'failed','error'=>$failures[$key]];
                }
            }
            if (in_array($key,$selected) || in_array($id,$selected,true)) {
                $results[]=$result;
                if ($result['status']==='failed') {
                    ++$totals['failed'];
                } else {
                    foreach ($result['counts'] as $field=>$count) {$totals[$field]+=$count;}
                }
            }
        }
        return response()->json(['dry_run'=>$dry,'totals'=>$totals,'results'=>$results]);
    }

    private function uuid(string ...$parts): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL,'backtask-wiki:'.json_encode($parts,JSON_THROW_ON_ERROR))->toString();
    }

    private function order(string $id,array $pages,array &$failures,array $known,array &$order,array $seen,array $selected): void
    {
        if (isset($order[$id])) {return;}
        if (isset($seen[$id])) {
            foreach (array_keys($seen) as $ancestor) {
                $failures[$ancestor]='親ページの指定が循環しています。';
            }
            return;
        }
        $parent=$pages[$id]['parent_source_id']??null;
        if ($parent!==null && !isset($known[$parent])) {
            $seen[$id]=true;
            if (!in_array($parent,$selected)) {
                $failures[$id]='未移行の親ページを再試行対象に含めてください。';
            } else {
                $this->order($parent,$pages,$failures,$known,$order,$seen,$selected);
            }
        }
        $order[$id]=true;
    }

    private function prepare(WikiScope $scope,array $row,array $ids,array $input,array $known): array
    {
        $rules=['title'=>'required|string|max:255','body'=>'present|nullable|string|max:1048576','tags'=>'sometimes|array|list|max:40',
            'tags.*'=>'required|string|max:80','position'=>'sometimes|integer|min:0|max:2147483647','visibility'=>'sometimes|in:project,private',
            'parent_source_id'=>['nullable','string',self::ID],'versions'=>'sometimes|array|list|max:250',
            'versions.*.body'=>'present|nullable|string|max:1048576','versions.*.title'=>'sometimes|required|string|max:255',
            'versions.*.created_at'=>'nullable|date','versions.*.author'=>'nullable|string|max:255',
            'attachments'=>'sometimes|array|list|max:100','attachments.*.source_id'=>['required','string',self::ID,'distinct:strict'],
            'attachments.*.name'=>'required|string|max:240','attachments.*.content_base64'=>'present|string|max:27962028'];
        $validator=Validator::make($row,$rules);
        if ($validator->fails()) {throw new \InvalidArgumentException($validator->errors()->first());}
        $sourceId=$row['source_id'];
        $id=$ids[$sourceId];
        $visibility=$row['visibility']??'project';
        $parent=$row['parent_source_id']??null;
        if ($parent!==null && (!isset($ids[$parent]) || ($known[$parent]->visibility??$input[$parent]['visibility']??'project')!==$visibility)) {
            throw new \InvalidArgumentException('親ページが存在しないか、公開範囲が異なります。');
        }
        $assets=[];
        $map=[];
        $imageCount=0;
        foreach ($row['attachments']??[] as $asset) {
            $bytes=base64_decode($asset['content_base64'],true);
            if ($bytes===false) {throw new \InvalidArgumentException('添付のBase64が不正です。');}
            $meta=WikiAttachments::inspect($asset['name'],$bytes);
            $assetId=$this->uuid($id,$asset['source_id']);
            $map[$asset['source_id']]=$assetId;
            $assets[]=['id'=>$assetId,'metadata'=>$meta,'bytes'=>$bytes];
            $imageCount+=(int)WikiAttachments::image($meta['mime_type']);
        }
        $warnings=[];
        $references=[];
        $rewrite=function(?string $body) use($scope,$id,$ids,$map,&$warnings,&$references): string {
            return preg_replace_callback('~\]\((wiki|attachment):([a-zA-Z0-9_.-]+)\)~',function($m) use($scope,$id,$ids,$map,&$warnings,&$references) {
                [$match,$type,$old]=$m;
                $references[$type.':'.$old]=true;
                $mapped=($type==='wiki'?$ids:$map)[$old]??null;
                if (!$mapped) {$warnings[]='リンク先が見つかりません: '.$type.':'.$old;return $match;}
                $url=$type==='wiki'?$scope->base().$mapped.'/':$scope->base(true).$id.'/attachments/'.$mapped.'/';
                return ']('.$url.')';
            },$body??'')??'';
        };
        $versions=[];
        foreach ($row['versions']??[] as $version) {
            $versions[]=['title'=>trim($version['title']??$row['title']),'body'=>$rewrite($version['body']),
                'date'=>empty($version['created_at'])?null:CarbonImmutable::parse($version['created_at'])->utc()->format('Y-m-d H:i:s.u'),
                'author'=>$version['author']??null];
        }
        $versions[]=['title'=>trim($row['title']),'body'=>$rewrite($row['body']),'date'=>null,'author'=>null];
        $counts=['pages'=>1,'versions'=>count($versions),'attachments'=>count($assets),'images'=>$imageCount,'links'=>count($references)];
        return ['parent_source_id'=>$parent,'id'=>$id,'parent_id'=>$parent===null?null:$ids[$parent],'visibility'=>$visibility,
            'position'=>(int)($row['position']??0),'tags'=>array_values(array_unique(array_map('trim',$row['tags']??[]))),
            'versions'=>$versions,'assets'=>$assets,'mapping'=>['page'=>$id,'attachments'=>(object)$map,'links'=>array_keys($references),
                'version_authors'=>array_column($versions,'author'),'counts'=>$counts,'warnings'=>array_values(array_unique($warnings))]];
    }

    private function persist(Request $request,WikiScope $scope,array $page,string $source,string $sourceId): void
    {
        $written=[];
        try {
            DB::transaction(function() use($request,$page,$source,$sourceId,&$written) {
                $scope=WikiScope::resolve($request,true);
                abort_unless($scope->access->project->role===20,403);
                $where=['project_id'=>$scope->access->project->id,'source'=>$source,'source_id'=>$sourceId];
                if (DB::table('backtask_wiki_imports')->where($where)->exists()) {
                    $scope->page($page['id']);
                    return;
                }
                if ($page['parent_id']) {
                    $parent=$scope->page($page['parent_id']);
                    abort_unless($parent->visibility===$page['visibility'],422);
                }
                $now=now()->utc()->format('Y-m-d H:i:s.u');
                $actor=$scope->access->actor;
                $base=['id'=>$page['id'],'project_id'=>$scope->access->project->id,'workspace_id'=>$scope->access->project->workspace_id,
                    'parent_id'=>$page['parent_id'],'position'=>$page['position'],'created_by'=>$actor,'updated_by'=>$actor,'visibility'=>$page['visibility'],
                    'tags'=>json_encode($page['tags'],JSON_THROW_ON_ERROR),'deleted_at'=>null,'created_at'=>$page['versions'][0]['date']??$now];
                foreach ($page['versions'] as $offset=>$v) {
                    $record=$base+['version'=>$offset+1,'updated_at'=>$v['date']??$now,'title'=>$v['title'],'body'=>$v['body']];
                    if ($offset===0) {
                        DB::table('backtask_wiki_pages')->insert($record);
                    } else {
                        DB::table('backtask_wiki_pages')->where('id',$page['id'])->update(array_diff_key($record,$base));
                    }
                    WikiController::remember((object)$record,$actor,$v['author']);
                }
                foreach ($page['assets'] as $asset) {
                    $written[]=WikiAttachments::key($scope,$page['id'],$asset['id']);
                    WikiAttachments::store($scope,$page['id'],$asset['id'],$asset['metadata'],$asset['bytes']);
                }
                DB::table('backtask_wiki_imports')->insert($where+['page_id'=>$page['id'],'mapping'=>json_encode($page['mapping'],JSON_THROW_ON_ERROR)]);
            });
        } catch (\Throwable $failure) {
            foreach ($written as $key) {Storage::disk('assets')->delete($key);}
            throw $failure;
        }
    }
}
