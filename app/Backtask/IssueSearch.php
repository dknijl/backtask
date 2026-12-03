<?php

namespace App\Backtask;

use App\WorkItems\ProjectAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Normalizer;

final class IssueSearch
{
    public static function normalize(string $text): string
    {
        return mb_strtolower(mb_convert_kana(Normalizer::normalize($text, Normalizer::FORM_KC), 'c'));
    }

    public static function normalizedColumn(string $column): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') return "backtask_normalize($column)";
        $kata = implode('',array_map(mb_chr(...),range(0x30a1,0x30f6)));
        $hira = mb_convert_kana($kata,'c');
        return "lower(translate(normalize($column, NFKC), '$kata', '$hira'))";
    }

    public static function apply(Request $request, ProjectAccess $access, Builder $query): void
    {
        $fields = $request->validate([
            'keyword'=>['nullable','string','max:200'], 'due_from'=>['nullable','date_format:Y-m-d'],
            'due_to'=>['nullable','date_format:Y-m-d'], 'hierarchy'=>['nullable','in:child,root'],
        ]);
        if (empty(array_filter($fields,fn($v)=>$v!==null && $v!==''))) return;
        abort_unless(WorkspaceMode::enabled($access->project->workspace_id),404);
        foreach (['due_from'=>'>=', 'due_to'=>'<='] as $key=>$operator) {
            if (!empty($fields[$key])) $query->where('i.target_date',$operator,$fields[$key]);
        }
        if (!empty($fields['hierarchy'])) $query->whereNull('i.parent_id',not:$fields['hierarchy']==='child');
        if (empty($fields['keyword']) && ($fields['keyword']??null)!=='0') return;
        // Groups separated by OR contain AND terms; NOT negates the next term. Quotes keep a phrase together.
        preg_match_all('/"([^"]+)"|[^\s"]+/u',Normalizer::normalize(trim($fields['keyword']),Normalizer::FORM_KC),$matches,PREG_SET_ORDER);
        $groups=[];$terms=[];$negate=false;
        foreach ($matches as $match) {
            if ($match[0]==='OR' && $terms) { $groups[]=$terms;$terms=[];$negate=false;continue; }
            if ($match[0]==='NOT') { $negate=true;continue; }
            $terms[]=[self::normalize($match[1]??$match[0]),$negate];$negate=false;
        }
        if ($terms) $groups[]=$terms;
        if (!$groups) return;
        $query->where(function($any) use ($groups,$access): void {
            foreach ($groups as $terms) $any->orWhere(function($all) use ($terms,$access): void {
                foreach ($terms as [$term,$negative]) {
                    $all->where(function($match) use ($term,$access): void {
                        $pattern='%'.strtr($term,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
                        foreach (['i.name',"coalesce(i.description_stripped,'')"] as $field)
                            $match->orWhereRaw(self::normalizedColumn($field)." LIKE ? ESCAPE '!'",[$pattern]);
                        if (preg_match('/^(?:'.preg_quote(self::normalize($access->project->identifier),'/').'-|#)?([0-9]{1,10})$/u',$term,$sequence))
                            $match->orWhere('i.sequence_id',(int)$sequence[1]);
                    }, boolean:$negative?'and not':'and');
                }
            });
        });
    }

    public static function snippet(string $body, string $term): string
    {
        $text = preg_replace('/\s+/u', ' ', trim($body)) ?? '';
        $length = max(140, mb_strlen($term) + 70);
        if ($term === '' || mb_strlen($text) <= $length) return mb_substr($text, 0, $length);

        $offset = mb_stripos($text, $term);
        if ($offset === false) {
            $normalizedOffset = mb_strpos(IssueSearch::normalize($text), IssueSearch::normalize($term));
            if ($normalizedOffset === false) return mb_substr($text, 0, $length);
            // Half-width kana and compatibility ligatures can change length under NFKC.
            // Locate the match in the original text to preserve how the author wrote it.
            $start = 0;
            $end = mb_strlen($text);
            while ($start < $end) {
                $mid = intdiv($start + $end, 2);
                if (mb_strlen(IssueSearch::normalize(mb_substr($text, 0, $mid))) < $normalizedOffset) $start = $mid + 1;
                else $end = $mid;
            }
            $offset = $start;
        }
        return mb_substr($text, max(0, $offset - 35), $length);
    }
}
