<?php

namespace App\Assets;

use App\WorkItems\AuthenticateApiKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

final class ExternalAssetRead
{
    public function show(Request $request): Response
    {
        $asset=DB::table('file_assets')->where('id',$request->route('asset'))->whereNull('deleted_at')->where('is_deleted',false)->first()??abort(404);
        AssetPolicy::visible($request,$asset);
        abort_unless($asset->is_uploaded,400,'Asset not yet uploaded');
        $url=self::signedUrl($request,$asset->id,$request->routeIs('external.assets.generic.read'));
        if ($request->route('issue')) return redirect()->to($url)->header('Cache-Control','private, no-store');
        $attrs=json_decode($asset->attributes,true);
        return response()->json(['asset_id'=>$asset->id,'asset_url'=>url($url),'asset_name'=>$attrs['name']??'','asset_type'=>$attrs['type']??''],
            headers:['Cache-Control'=>'private, no-store']);
    }

    public static function signedUrl(Request $request,string $asset,bool $image): string
    {
        return URL::temporarySignedRoute('assets.api.content',now()->addMinutes(10),['keyId'=>$request->attributes->get('key_id'),
            'asset'=>$asset,'content'=>1,'image'=>(int)$image],absolute:false);
    }

    public function content(Request $request): Response
    {
        $token=AuthenticateApiKey::activeTokens()->where('k.id',$request->route('keyId'))->first()??abort(403);
        $asset=DB::table('file_assets')->where('id',$request->route('asset'))->whereNull('deleted_at')
            ->where('is_uploaded',true)->where('is_deleted',false)->first()??abort(404);
        abort_unless(!$token->workspace_id || $token->workspace_id===$asset->workspace_id,403);
        $workspace=AssetPolicy::membership($token->user_id,null,$asset->workspace_id,false);
        abort_unless(AssetPolicy::allowed($asset,$token->user_id,$workspace,false),403);
        return AssetController::delivery($request,$asset,$request->boolean('image'));
    }
}
