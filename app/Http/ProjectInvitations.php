<?php

namespace App\Http;

use App\Instance\Settings;
use App\Personal\WorkspaceData;
use App\WorkItems\ProjectAccess;
use App\Workspaces\Workspaces;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class ProjectInvitations
{
    public function __invoke(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $access = ProjectAccess::resolve($request,!$request->isMethodSafe());
            abort_unless((int) $access->project->role === 20,403);
            $scope = ['project_id'=>$access->project->id,'workspace_id'=>$access->project->workspace_id];
            $rows = DB::table('project_member_invites')->where($scope)->whereNull('deleted_at');
            if ($id = $request->route('invite')) {
                $rows->where('id',$id);
            }
            if ($request->isMethodSafe()) {
                $render = static function ($row) use ($access) {
                    $data = WorkspaceData::resource($row,[],['created_by','updated_by']);
                    unset($data['token'],$data['project_id'],$data['workspace_id']);
                    $data['accepted'] = (bool) $row->accepted;
                    $data['project'] = ['id'=>$access->project->id,'name'=>$access->project->name,'identifier'=>$access->project->identifier];
                    $data['workspace'] = DB::table('workspaces')->where('id',$access->project->workspace_id)->first(['id','name','slug']);
                    return $data;
                };
                return response()->json($id ? $render($rows->firstOrFail()) : $rows->orderByDesc('created_at')->get()->map($render));
            }
            if ($request->isMethod('DELETE')) {
                abort_unless($rows->update(['deleted_at'=>now(),'updated_at'=>now(),'updated_by_id'=>$access->actor]),404);
                return response()->noContent();
            }
            $input = $request->validate(['emails'=>'required|array|min:1|max:100','emails.*.email'=>'required|email:rfc|max:254','emails.*.role'=>'sometimes|integer|in:5,15,20']);
            $smtp = Settings::read(['EMAIL_HOST'=>config('instance.flags.EMAIL_HOST')])['EMAIL_HOST'];
            $links = [];
            foreach ($input['emails'] as $address) {
                $email = mb_strtolower(trim($address['email']));
                $role = (int) ($address['role'] ?? 5);
                $workspaceRole = Workspaces::members($scope['workspace_id'])->join('users','users.id','=','workspace_members.member_id')
                    ->whereRaw('lower(users.email) = ?',[$email])->value('workspace_members.role');
                abort_if(in_array((int) $workspaceRole,[5,20],true) && ((int) $workspaceRole !== $role),400,'The role must match the workspace role.');
                (clone $rows)->where('email',$email)->whereNull('responded_at')->where('expires_at','<=',now())->update(['deleted_at'=>now()]);
                if ((clone $rows)->where('email',$email)->whereNull('responded_at')->exists()) {
                    continue;
                }
                $id = (string) Str::uuid();
                $token = rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
                DB::table('project_member_invites')->insert($scope + ['id'=>$id,'email'=>$email,'role'=>$role,'accepted'=>false,
                    'token'=>$token,'expires_at'=>\App\Workspaces\InvitationLifetime::forWorkspace($scope['workspace_id']),'created_by_id'=>$access->actor,'created_at'=>now(),'updated_at'=>now()]);
                if ($smtp) {
                    DB::table('laravel_membership_deliveries')->insert(['id'=>$id,'object_id'=>$id,'kind'=>'project_invite','workspace_id'=>$scope['workspace_id'],'actor_id'=>$access->actor]);
                } else {
                    $params = http_build_query(['invitation_id'=>$id,'slug'=>$request->route('slug'),'project_id'=>$scope['project_id']],'','&',PHP_QUERY_RFC3986);
                    $links[] = ['email'=>$email,'url'=>rtrim(config('plane.web_url'),'/').'/project-invitations/?'.$params.'#token='.$token];
                }
            }
            return response()->json(['message'=>$smtp ? 'Email sent successfully' : 'Invitations created','invitation_links'=>$links],headers:['Cache-Control'=>'private, no-store']);
        },3);
    }
}
