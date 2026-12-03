<?php

namespace App\Workspaces;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SampleRows
{
    public static function insert(string $table, array $fields, array $values, \DateTimeImmutable|\DateTime $date): void
    {
        foreach ($fields as $key => $value) {
            if (is_array($value) || is_object($value)) {
                $fields[$key] = json_encode($value, JSON_THROW_ON_ERROR);
            } elseif (is_string($value) && str_starts_with($value, '@')) {
                if (preg_match('/^@day\+(\d+)$/D', $value, $day)) {
                    $fields[$key] = \DateTimeImmutable::createFromInterface($date)->modify("+{$day[1]} days")->format('Y-m-d H:i:s.uP');
                } else {
                    $fields[$key] = $values[$value] ?? throw new RuntimeException("Unknown workspace template reference {$value}");
                }
            }
        }
        // Keep insertion order observable in views ordered by creation time.
        $timestamp = now('UTC')->format('Y-m-d H:i:s.uP');
        DB::table($table)->insert($fields + ['created_at' => $timestamp, 'updated_at' => $timestamp]);
    }
}
