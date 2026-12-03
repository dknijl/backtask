<?php

namespace App\Assets;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final readonly class PurgeLegacyAttachment implements ShouldQueue
{
    public function __construct(public string $id) {}

    public function handle(): void
    {
        DB::transaction(function () {
            $asset=DB::table('file_assets')->where('id',$this->id)->where('entity_type','ISSUE_ATTACHMENT')
                ->where('is_deleted',true)->whereNotNull('deleted_at')->lockForUpdate()->first();
            if ($asset && !DB::table('file_assets')->where('asset',$asset->asset)->where('id','!=',$asset->id)->exists()) {
                Storage::disk('assets')->delete($asset->asset);
            }
        });
    }
}
