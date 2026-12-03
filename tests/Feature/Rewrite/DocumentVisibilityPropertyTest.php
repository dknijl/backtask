<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DocumentVisibilityPropertyTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_search_and_counts_follow_the_current_eligible_links(): void
    {
        $owner = $this->actor('author@example.test');
        $reader = $this->actor('reader@example.test');
        $root = '/api/workspaces/route-property/';
        $ws = $this->requestAs($owner, 'POST', '/api/workspaces/', ['slug'=>'route-property','name'=>'Route property'])
            ->assertCreated()->json('id');
        Workspaces::addMember($ws, $reader[0], 15, $owner[0]);
        $projects = [];
        foreach (['FIRST','SECOND'] as $name) {
            $project = $this->requestAs($owner, 'POST', $root.'projects/', ['name'=>$name,'identifier'=>$name,'page_view'=>true])
                ->assertCreated()->json('id');
            Projects::addMember($ws, $project, $reader[0], 15, $owner[0]);
            $projects[] = $project;
        }
        sort($projects, SORT_STRING);
        [$first, $second] = $projects;
        $page = $this->requestAs($owner, 'POST', $root.'projects/'.$first.'/pages/', ['name'=>'specimen', 'access'=>0])
            ->assertCreated()->json('id');
        $other = (array) DB::table('project_pages')->where('page_id', $page)->sole();
        DB::table('project_pages')->insert(array_replace($other, ['id'=>(string) Str::uuid(), 'project_id'=>$second]));
        $grant = $this->requestAs($owner, 'POST', '/api/assets/v2/workspaces/route-property/projects/'.$first.'/',
            ['entity_type'=>'PAGE_DESCRIPTION','entity_identifier'=>$page,'name'=>'specimen.txt','type'=>'text/plain','size'=>3])
            ->assertOk()->json();
        $this->call('POST', $grant['upload_data']['url'], $grant['upload_data']['fields'], [],
            ['file'=>UploadedFile::fake()->createWithContent('specimen.txt', 'abc')])->assertNoContent();
        $this->call('PATCH', $grant['asset_url'], ['csrfmiddlewaretoken'=>$owner[2]], $owner[1])->assertNoContent();
        $file = DB::table('file_assets')->where('id', $grant['asset_id']);

        // Enumerate all 16 states per link independently. The remaining fields rotate
        // across this matrix; private, owner and archived examples are included.
        for ($case = 0; $case < 256; $case++) {
            $private = $case % 7 === 0;
            $owned = $case % 5 === 0;
            $archived = $case % 13 === 0;
            $pin = [null, $first, $second][$case % 3];
            $scope = [null, $first, $second][intdiv($case, 3) % 3];
            DB::table('pages')->where('id', $page)->update(['access'=>$private ? 1 : 0,
                'owned_by_id'=>$owned ? $reader[0] : $owner[0], 'archived_at'=>$archived ? now() : null]);
            $file->update(['project_id'=>$pin]);
            $visible = [];
            foreach ($projects as $index => $project) {
                $flags = ($case >> (4 * $index)) & 15;
                $joined = (bool) ($flags & 1);
                $enabled = (bool) ($flags & 2);
                $member = (bool) ($flags & 4);
                $guestMayRead = (bool) ($flags & 8);
                DB::table('project_members')->where('project_id', $project)->where('member_id', $reader[0])
                    ->update(['role'=>$member ? 15 : 5,'is_active'=>$joined]);
                DB::table('projects')->where('id', $project)->update(['page_view'=>$enabled,'guest_view_all_features'=>$guestMayRead]);
                if ((!$scope || $scope === $project) && $joined && $enabled && !$archived
                    && ($owned || (!$private && ($member || $guestMayRead)))) $visible[] = $project;
            }
            $response = $this->requestAs($reader, 'GET', $root.'search/?'.http_build_query(
                ['search'=>'specimen','entities'=>'page,file','project_id'=>$scope]))->assertOk()->json('results');
            $actual = $response['page'][0]['project_ids'] ?? [];
            sort($actual, SORT_STRING);
            self::assertSame($visible, $actual, "page routes, case $case");
            $eligible = array_values(array_filter($visible, fn($id)=>!$pin || $pin === $id));
            self::assertSame(array_slice($eligible, 0, 1), array_column($response['file'], 'project_id'), "file route, case $case");
            $stats = $this->requestAs($reader, 'GET', $root.'advance-analytics-charts/?'.http_build_query(
                ['type'=>'projects','project_ids'=>$scope]))->assertOk()->json();
            self::assertSame((int) (bool) $visible, collect($stats)->firstWhere('key', 'pages')['count'], "distinct visible pages, case $case");
        }
    }
}
