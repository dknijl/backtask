<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

final class TransferredIssueLinksPropertyTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_old_issue_numbers_and_signed_bytes_follow_the_current_parent_and_copies_remain_independent(): void
    {
        $owner = $this->actor('transfer-property-owner@example.test');
        $reader = $this->actor('transfer-property-reader@example.test');
        $ws = $this->requestAs($owner,'POST','/api/workspaces/',['slug'=>'transfer-matrix','name'=>'Transfer matrix'])
            ->assertCreated()->json('id');
        Workspaces::addMember($ws,$reader[0],15,$owner[0]);
        $projects = '/api/workspaces/transfer-matrix/projects/';
        $assets = '/api/assets/v2/workspaces/transfer-matrix/projects/';
        $ids = $signed = $links = [];
        foreach (['ORIG','MID','DEST'] as $prefix) {
            $id = $this->requestAs($owner,'POST',$projects,['name'=>$prefix,'identifier'=>$prefix,'network'=>0])
                ->assertCreated()->json('id');
            Projects::addMember($ws,$id,$reader[0],15,$owner[0]);
            $ids[] = $id;
            // Distinct issue numbers detect aliases that accidentally reuse the old sequence.
            for ($n = 1; $n < count($ids); $n++) {
                $this->requestAs($owner,'POST',$projects.$id.'/issues/',['name'=>'Existing issue'])->assertCreated();
            }
        }
        [$from,$middle,$dest] = $ids;
        $subject = 'Moved confidential record';
        $issue = $this->requestAs($owner,'POST',$projects.$from.'/issues/',['name'=>$subject])->assertCreated()->json();
        $bytes = "Transfer fixture\x00\xff";
        $files = $assets.$from.'/issues/'.$issue['id'].'/attachments/';
        $grant = $this->requestAs($owner,'POST',$files,['name'=>'transfer.bin','type'=>'application/octet-stream','size'=>strlen($bytes)])
            ->assertOk()->json();
        $upload = $grant['upload_data'];
        $this->call('POST',$upload['url'],$upload['fields'],[],['file'=>UploadedFile::fake()->createWithContent('transfer.bin',$bytes)])->assertNoContent();
        $this->requestAs($owner,'PATCH',$grant['asset_url'])->assertNoContent();
        $signed[] = $this->requestAs($reader,'GET',$grant['asset_url'])->assertRedirect()->headers->get('Location');
        $links[] = '/transfer-matrix/browse/ORIG-'.$issue['sequence_id'].'/';

        $actions = '/issue-actions/'.$issue['id'].'/';
        $copy = $this->requestAs($owner,'POST',$projects.$from.$actions.'duplicate/',['name'=>'Independent copy'])->assertCreated()->json();
        $file = $this->requestAs($owner,'GET',$assets.$from.'/issues/'.$copy['id'].'/attachments/')->assertOk()->assertJsonCount(1)->json('0');
        self::assertNotSame($grant['asset_id'],$file['id']);
        $signedCopy = $this->requestAs($reader,'GET',$file['asset_url'])->assertRedirect()->headers->get('Location');

        foreach ([[$from,$middle],[$middle,$dest]] as [$before,$after]) {
            $route = $projects.$before.$actions;
            $input = ['destination'=>$after];
            $token = $this->requestAs($owner,'POST',$route.'move-preview/',$input)->assertOk()->json('token');
            $links[] = $this->requestAs($owner,'POST',$route.'move/',$input+['token'=>$token])->assertOk()->json('url');
            $current = $this->requestAs($owner,'GET',$assets.$after.'/issues/'.$issue['id'].'/attachments/')->assertOk()->json('0');
            self::assertSame($grant['asset_id'],$current['id']);
            $signed[] = $this->requestAs($reader,'GET',$current['asset_url'])->assertRedirect()->headers->get('Location');
        }
        self::assertSame(['/transfer-matrix/browse/ORIG-1/','/transfer-matrix/browse/MID-2/','/transfer-matrix/browse/DEST-3/'],$links);
        foreach (['moved','deleted','restored'] as $phase) {
            if ($phase === 'deleted') $this->requestAs($owner,'DELETE',$projects.$dest.'/issues/'.$issue['id'].'/')->assertNoContent();
            if ($phase === 'restored') $this->requestAs($owner,'POST',$projects.$dest.$actions.'restore/')->assertOk();
            foreach ([false,true] as $sourceMember) foreach ([false,true] as $middleMember) {
                foreach ([0,5,15] as $destinationRole) foreach ([false,true] as $guestsReadAll) {
                    $active = [$sourceMember,$middleMember,$destinationRole !== 0];
                    foreach ($ids as $i => $id) {
                        DB::table('project_members')->where('project_id',$id)->where('member_id',$reader[0])->update([
                            'is_active'=>$active[$i], 'role'=>$i === 2 && $destinationRole === 5 ? 5 : 15,
                        ]);
                    }
                    DB::table('projects')->where('id',$dest)->update(['guest_view_all_features'=>$guestsReadAll]);
                    $canRead = $phase !== 'deleted' && ($destinationRole === 15 || ($destinationRole === 5 && $guestsReadAll));
                    foreach ($links as $i => $link) {
                        $result = $this->requestAs($reader,'GET',$link);
                        if ($canRead && $active[$i]) {
                            if ($i === 2) $result->assertOk()->assertViewHas('boot', fn ($boot) => $boot['issueId'] === $issue['id']);
                            else $result->assertRedirect(rtrim($links[2],'/'));
                        } else {
                            self::assertContains($result->getStatusCode(),[403,404],$phase.' '.$link);
                            $result->assertDontSee($subject);
                        }
                        // Image and download URLs retained in moved text resolve at the current parent.
                        $download = $this->requestAs($reader,'GET',$signed[$i]);
                        if ($canRead) $download->assertOk()->assertStreamedContent($bytes);
                        else $download->assertForbidden();
                    }
                    $download = $this->requestAs($reader,'GET',$signedCopy);
                    if ($sourceMember) $download->assertOk()->assertStreamedContent($bytes);
                    else $download->assertForbidden();
                }
            }
        }
    }
}
