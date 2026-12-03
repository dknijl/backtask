<?php

namespace App\Backtask;

final class WikiDiff
{
    public static function lines(string $before, string $after): array
    {
        $old = explode("\n", $before);
        $new = explode("\n", $after);
        $prefix = 0;
        $limit = min(count($old), count($new));
        $result = [];
        while ($prefix < $limit && $old[$prefix] === $new[$prefix]) {
            $result[] = ['kind'=>'unchanged', 'text'=>$old[$prefix++]];
        }
        $suffix = 0;
        while ($prefix + $suffix < $limit && $old[count($old)-1-$suffix] === $new[count($new)-1-$suffix]) {
            ++$suffix;
        }
        $a = array_slice($old, $prefix, count($old)-$prefix-$suffix);
        $b = array_slice($new, $prefix, count($new)-$prefix-$suffix);
        $n = count($a);
        $m = count($b);
        // Bound memory for wholesale replacements in long imported documents.
        if (!$m || !$n || $n * $m > 100000) {
            foreach ($a as $line) {
                $result[] = ['kind'=>'removed', 'text'=>$line];
            }
            foreach ($b as $line) {
                $result[] = ['kind'=>'added', 'text'=>$line];
            }
        } else {
            $lcs = array_fill(0, $n+1, array_fill(0, $m+1, 0));
            for ($i=$n-1; $i>=0; --$i) {
                for ($j=$m-1; $j>=0; --$j) {
                    $lcs[$i][$j] = $a[$i] === $b[$j] ? 1+$lcs[$i+1][$j+1] : max($lcs[$i+1][$j], $lcs[$i][$j+1]);
                }
            }
            $i = $j = 0;
            while ($i < $n || $j < $m) {
                if ($i < $n && $j < $m && $a[$i] === $b[$j]) {
                    $result[] = ['kind'=>'unchanged', 'text'=>$a[$i++]];
                    ++$j;
                } elseif ($i < $n && ($j === $m || $lcs[$i+1][$j] >= $lcs[$i][$j+1])) {
                    $result[] = ['kind'=>'removed', 'text'=>$a[$i++]];
                } else {
                    $result[] = ['kind'=>'added', 'text'=>$b[$j++]];
                }
            }
        }
        foreach (array_slice($old,count($old)-$suffix) as $line) {
            $result[] = ['kind'=>'unchanged', 'text'=>$line];
        }
        return $result;
    }
}
