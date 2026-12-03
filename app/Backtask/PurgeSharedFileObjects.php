<?php

namespace App\Backtask;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Storage;

final class PurgeSharedFileObjects implements ShouldQueue
{
    public int $tries = 5;

    public function __construct(public readonly string $project, public readonly array $ids) {}

    public function handle(): void
    {
        $disk = Storage::disk('assets');
        foreach ($this->ids as $id) {
            $disk->delete('backtask/files/'.$this->project.'/'.$id);
        }
    }
}
