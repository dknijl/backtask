<?php

namespace App\Personal;

use App\Auth\BrowserIdentity;
use App\Auth\MemberSession;
use App\Workspaces\Workspaces;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class PersonalBrowser
{
    public function __invoke(Request $request, MemberSession $session): Response
    {
        if (!$actor = $session->user()) {
            return redirect('/?'.http_build_query(['next_path'=>$request->getRequestUri()]));
        }
        $workspace = Workspaces::visibleTo($actor)->where('w.slug',$request->route('slug'))->firstOrFail();
        $screen = $request->route('screen');
        $target = $request->route('person');
        $section = $request->route('section');
        if ($target && !Workspaces::members($workspace->id)->join('users as u', 'u.id', '=', 'member_id')
            ->where('u.id', $target)->where('u.is_active', true)->exists()) {
            abort_unless(DepartedMember::visible($workspace, $target), 404);
            $section = 'departed';
        }
        if ($screen === 'analytics') abort_unless($workspace->role >= 15,403);
        return response()->view('surface',['surface'=>'web','boot'=>['screen'=>$screen,'workspaceSlug'=>$workspace->slug,
            'workspaceRole'=>$workspace->role,'section'=>$section,'profileUserId'=>$target,'user'=>BrowserIdentity::serialize($actor),
            'locale'=>DB::table('profiles')->where('user_id',$actor->id)->value('language') ?: 'ja']],headers:['Cache-Control'=>'private, no-store']);
    }
}
