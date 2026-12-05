<?php

namespace App\AttachmentSearch;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use ZipArchive;

final class DocumentText
{
    public const INPUT_LIMIT = 8 * 1024 * 1024;
    public const TEXT_LIMIT = 128 * 1024;
    public const TYPES = ['txt', 'md', 'csv', 'tsv', 'log', 'json', 'pdf', 'docx', 'pptx', 'xlsx'];

    public static function extract(string $path, string $extension, string $separator = ' '): string
    {
        if (filesize($path) > self::INPUT_LIMIT) throw new RuntimeException('size');
        $parts = match ($extension) {
            'pdf' => [self::pdf($path)],
            'docx', 'pptx', 'xlsx' => self::office($path, $extension),
            default => [self::plain(file_get_contents($path))],
        };
        $text = '';
        foreach ($parts as $part) {
            if (!mb_check_encoding($part, 'UTF-8')) throw new RuntimeException('encoding');
            $part = trim(preg_replace('/[\p{Cc}\p{Z}]+/u', ' ', $part));
            if ($part === '') continue;
            if ($text !== '') $text .= $separator;
            $remaining = self::TEXT_LIMIT - strlen($text);
            if (strlen($part) >= $remaining) return $text.mb_strcut($part, 0, $remaining, 'UTF-8');
            $text .= $part;
        }
        return $text;
    }

    private static function plain(string $bytes): string
    {
        foreach (["\xff\xfe" => 'UTF-16LE', "\xfe\xff" => 'UTF-16BE'] as $bom => $encoding) {
            if (str_starts_with($bytes,$bom)) return mb_convert_encoding(substr($bytes,2),'UTF-8',$encoding);
        }
        if (str_contains($bytes,"\0")) throw new RuntimeException('binary');
        if (!mb_check_encoding($bytes,'UTF-8')) {
            if (!mb_check_encoding($bytes,'SJIS-win')) throw new RuntimeException('encoding');
            return mb_convert_encoding($bytes,'UTF-8','SJIS-win');
        }
        return str_starts_with($bytes,"\xef\xbb\xbf") ? substr($bytes,3) : $bytes;
    }

    private static function pdf(string $path): string
    {
        if (file_get_contents($path,false,null,0,5) !== '%PDF-') throw new RuntimeException('not_pdf');
        $config = new Config();
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit(12 * 1024 * 1024);
        $config->setMaxNestingDepth(64);
        return (new Parser([], $config))->parseFile($path)->getText();
    }

    private static function office(string $path, string $extension): \Generator
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) throw new RuntimeException('invalid_archive');
        try {
            if ($zip->numFiles > 2048 || $zip->locateName('[Content_Types].xml') === false) throw new RuntimeException('invalid_package');
            $budget = 12 * 1024 * 1024;
            $shared = [];
            if ($extension === 'xlsx' && $zip->locateName('xl/sharedStrings.xml') !== false) {
                $xml=self::xml($zip,'xl/sharedStrings.xml',$budget);
                foreach ($xml->query('//*[local-name()="si"]') as $entry) $shared[] = self::runs($xml,$entry);
            }
            $parts = [];
            $pattern = match ($extension) {
                'docx' => '~^word/document\.xml$~D',
                'pptx' => '~^ppt/slides/slide[0-9]+\.xml$~D',
                'xlsx' => '~^xl/worksheets/sheet[0-9]+\.xml$~D',
            };
            for ($i=0; $i<$zip->numFiles; $i++) {
                $name=$zip->getNameIndex($i);
                if (preg_match($pattern,$name)) $parts[]=$name;
            }
            if (!$parts) throw new RuntimeException('wrong_package');
            natsort($parts);
            foreach ($parts as $name) {
                $xml=self::xml($zip,$name,$budget);
                if ($extension === 'xlsx') {
                    foreach ($xml->query('//*[local-name()="c"]') as $cell) {
                        $value=$xml->evaluate('string(*[local-name()="v"])',$cell);
                        yield match($cell->getAttribute('t')) {
                            's' => $shared[$value]??'',
                            'inlineStr' => self::runs($xml,$cell),
                            default => $value,
                        };
                    }
                } else {
                    foreach ($xml->query('//*[local-name()="p"]') as $paragraph) yield self::runs($xml,$paragraph);
                }
            }
        } finally { $zip->close(); }
    }

    private static function runs(DOMXPath $xml, DOMElement $parent): string
    {
        $text='';
        foreach ($xml->query('.//*[local-name()="t"]',$parent) as $run) $text.=$run->textContent;
        return $text;
    }

    private static function xml(ZipArchive $zip, string $name, int &$budget): DOMXPath
    {
        $stat=$zip->statName($name);
        if (!$stat || ($budget -= $stat['size']) < 0 || !empty($stat['encryption_method'])) throw new RuntimeException('archive_limit');
        $bytes=$zip->getFromName($name,$stat['size']+1);
        if (!is_string($bytes) || strlen($bytes)!==$stat['size'] || stripos($bytes,'<!DOCTYPE')!==false) throw new RuntimeException('invalid_xml');
        $doc=new DOMDocument();
        if (!@$doc->loadXML($bytes, LIBXML_NONET | LIBXML_COMPACT) || $doc->doctype) throw new RuntimeException('invalid_xml');
        return new DOMXPath($doc);
    }
}
