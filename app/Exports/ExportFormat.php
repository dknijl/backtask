<?php

namespace App\Exports;

use PharData;
use RuntimeException;

final class ExportFormat
{
    public static function write(string $directory, string $base, string $format, iterable $rows): string
    {
        $path = "$directory/$base.$format";
        $sheet = $format === 'xlsx' ? "$directory/$base.xml" : $path;
        $stream = fopen($sheet, 'xb');
        try {
            if ($format === 'json') {
                fwrite($stream, '[');
            } elseif ($format === 'xlsx') {
                fwrite($stream, '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>');
            }
            $number = 0;
            foreach ($rows as $row) {
                if ($format === 'json') {
                    fwrite($stream, ($number ? ",\n" : "\n").self::json($row));
                } else {
                    if (!$number) {
                        $titles = array_map(static fn ($k) => ucwords(str_replace('_', ' ', $k)), array_keys($row));
                        self::tableRow($stream, $titles, $format, 1);
                    }
                    self::tableRow($stream, array_values($row), $format, $number + 2);
                }
                $number++;
            }
            if ($format === 'json') {
                fwrite($stream, "\n]");
            } elseif ($format === 'xlsx') {
                fwrite($stream, '</sheetData></worksheet>');
            }
            if (!fflush($stream)) {
                throw new RuntimeException('Cannot write export.');
            }
        } finally {
            fclose($stream);
        }
        if ($format === 'xlsx') {
            self::workbook($path, $sheet);
        }
        return $path;
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function tableRow($stream, array $cells, string $format, int $number): void
    {
        $values = [];
        foreach ($cells as $value) {
            if (is_array($value)) {
                $value = $format === 'csv' ? self::json($value) : implode(', ', array_map(static fn ($v) => is_array($v) ? self::json($v) : $v, $value));
            }
            if ($format === 'csv' && is_string($value) && preg_match('/^(?:[\t\r\n]|\s*[=+@-])/u', $value)) {
                $value = "'".$value;
            }
            $values[] = $value;
        }
        if ($format === 'csv') {
            $values = array_map(static fn ($v) => is_bool($v) ? ($v ? 'True' : 'False') : $v, $values);
            if (fputcsv($stream, $values, ',', '"', '', "\r\n") === false) {
                throw new RuntimeException('Cannot write CSV.');
            }
            return;
        }
        if ($number > 1048576) {
            throw new RuntimeException('Too many rows for an XLSX worksheet.');
        }
        fwrite($stream, '<row r="'.$number.'">');
        foreach ($values as $value) {
            if (is_int($value) || is_float($value)) {
                fwrite($stream, '<c t="n"><v>'.$value.'</v></c>');
            } elseif (is_bool($value)) {
                fwrite($stream, '<c t="b"><v>'.(int) $value.'</v></c>');
            } else {
                $text = (string) $value;
                if (mb_strlen($text) > 32767) {
                    throw new RuntimeException('An XLSX cell exceeds the spreadsheet text limit.');
                }
                $xml = htmlspecialchars($text, ENT_QUOTES | ENT_XML1 | ENT_DISALLOWED, 'UTF-8');
                fwrite($stream, '<c t="inlineStr"><is><t xml:space="preserve">'.$xml.'</t></is></c>');
            }
        }
        fwrite($stream, '</row>');
    }

    private static function workbook(string $path, string $sheet): void
    {
        // PharData recognizes the ZIP container by its extension. Excel reads the same bytes as .xlsx.
        $zip = new PharData($path.'.zip');
        $zip['[Content_Types].xml'] = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>';
        $relations = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $root = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $zip['_rels/.rels'] = $root.'<Relationship Id="rId1" Type="'.$relations.'/officeDocument" Target="xl/workbook.xml"/></Relationships>';
        $zip['xl/workbook.xml'] = '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="'.$relations.'">'
            .'<sheets><sheet name="Sheet" sheetId="1" r:id="rId1"/></sheets></workbook>';
        $zip['xl/_rels/workbook.xml.rels'] = $root.'<Relationship Id="rId1" Type="'.$relations.'/worksheet" Target="worksheets/sheet1.xml"/></Relationships>';
        $zip->addFile($sheet, 'xl/worksheets/sheet1.xml');
        unset($zip);
        rename($path.'.zip', $path);
    }
}
