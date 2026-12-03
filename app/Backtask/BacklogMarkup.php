<?php

namespace App\Backtask;

/** Translate supported Backlog text rules to the same sanitized CommonMark pipeline as the Wiki. */
final class BacklogMarkup
{
    public static function markdown(string $source): string
    {
        $rows=[];
        $language=null;
        $literal=[];
        $quote=false;
        foreach (preg_split('/\R/u',$source) as $line) {
            if ($language!==null) {
                if (trim($line)==='{/code}') {
                    $rows[]=self::codeBlock($literal,$language);
                    $language=null; $literal=[];
                } else $literal[]=$line;
                continue;
            }
            if (preg_match('/^\{code(?::([\w+#.-]{1,48}))?\}$/D',trim($line),$opening)) {
                $language=$opening[1]??''; continue;
            }
            if (trim($line)==='{quote}' || trim($line)==='{/quote}') {
                $quote=trim($line)==='{quote}'; $rows[]=''; continue;
            }
            if (preg_match('/^(\*{1,6})[ \t]*(.+)$/uD',$line,$heading)) $line=str_repeat('#',strlen($heading[1])).' '.$heading[2];
            elseif (preg_match('/^(-{1,6}|\+{1,6})[ \t]+(.+)$/uD',$line,$item)) {
                $line=str_repeat('    ',strlen($item[1])-1).($item[1][0]==='-'?'- ':'1. ').$item[2];
            } elseif (str_ends_with($line,'|h') && str_starts_with($line,'|')) {
                $line=substr($line,0,-1);
                $rows[]=$line;
                $line='|'.str_repeat(' --- |', max(1,substr_count($line,'|')-1));
            }
            $line=preg_replace(["/'''(.+?)'''/u","/''(.+?)''/u",'/%%(.+?)%%/u'],['*$1*','**$1**','~~$1~~'],$line);
            $line=preg_replace_callback('~\[\[(?:([^\]\r\n]+?)[>:])?(https?://[^\s\]\r\n]+)\]\]~iu',
                static fn($m)=>'['.str_replace([']','['],['\\]','\\['],$m[1] ?: $m[2]).'](<'.$m[2].'>)',$line);
            $rows[]=($quote?'> ':'').$line;
        }
        if ($language!==null) $rows[]=self::codeBlock($literal,$language);
        return implode("\n",$rows);
    }

    private static function codeBlock(array $lines,string $language): string
    {
        $content=implode("\n",$lines);
        $fence='~~~';
        while (str_contains($content,$fence)) $fence.=$fence;
        return $fence.$language."\n".$content."\n".$fence;
    }
}
