<?php

namespace App\AttachmentSearch;

use App\Backtask\IssueSearch;

final class FoldedBody
{
    /** An empty cache value reuses the original. Compress only if the saved space covers its overhead. */
    public static function pack(string $body): string
    {
        $folded = IssueSearch::normalize($body);
        if ($folded === $body) return '';
        if (strlen($folded) >= 1024 && function_exists('gzdeflate')) {
            $packed = gzdeflate($folded, 1);
            if ($packed !== false && strlen($packed)*4 < strlen($folded)*3) return 'z'.$packed;
        }
        return 't'.$folded;
    }

    public static function unpack(string $stored): ?string
    {
        if (str_starts_with($stored, 't')) return substr($stored, 1);
        if (!str_starts_with($stored, 'z') || !function_exists('gzinflate')) return null;
        $text = @gzinflate(substr($stored, 1), 4*1024*1024);
        return $text === false ? null : $text;
    }

    public static function expression(): string
    {
        $live = IssueSearch::normalizedColumn("coalesce(idx.body,'')");
        return "CASE WHEN idx.folded_body IS NULL THEN $live
            WHEN length(idx.folded_body)=0 THEN idx.body
            WHEN typeof(idx.folded_body)='blob' THEN coalesce(plane_unpack_file_text(idx.folded_body),$live)
            ELSE idx.folded_body END";
    }
}
