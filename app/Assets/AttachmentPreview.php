<?php

namespace App\Assets;

use App\AttachmentSearch\DocumentText;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

final class AttachmentPreview
{
    private const OFFICE = [
        'doc' => null, 'xls' => null, 'ppt' => null,
        'docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml',
    ];
    private const MIME_EXTENSIONS = [
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    ];
    private const MAX_OFFICE_BYTES = 64 * 1024 * 1024;

    public static function supports(string $name, ?string $mime = null): bool
    {
        return self::extension($name, $mime) !== null;
    }

    private static function extension(string $name, ?string $mime): ?string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return $extension === 'pdf' || array_key_exists($extension, self::OFFICE) ? $extension : (self::MIME_EXTENSIONS[$mime ?? ''] ?? null);
    }

    /** The calling controller must first authorize this specific object against its live parent. */
    public function response(string $key, string $name, ?string $mime = null, bool $textOnly = false): Response
    {
        $extension = self::extension($name, $mime);
        abort_if($extension === null, 415);
        $disk = Storage::disk('assets');
        abort_unless($disk->exists($key), 404);
        $input = $disk->readStream($key);
        abort_unless(is_resource($input), 404);
        try {
            if ($textOnly) {
                abort_unless($extension === 'docx', 415);
                return $this->wordTextResponse($input);
            }
            if ($extension === 'pdf') {
                $response = $this->pdfResponse($input, 415);
                $input = null; // The response owns this stream.
                return $response;
            }

            return $this->officeResponse($input, $extension);
        } finally {
            if (is_resource($input)) fclose($input);
        }
    }

    private function wordTextResponse($input): Response
    {
        $file = tmpfile();
        abort_if($file === false, 503);
        try {
            $size = stream_copy_to_stream($input, $file, DocumentText::INPUT_LIMIT + 1);
            abort_if($size === false || $size === 0, 422);
            abort_if($size > DocumentText::INPUT_LIMIT, 413);
            fflush($file);
            try {
                $text = DocumentText::extract(stream_get_meta_data($file)['uri'], 'docx', "\n");
            } catch (\RuntimeException) {
                abort(422);
            }
            abort_if($text === '', 422);
            return response($text, 200, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Vary' => 'Accept',
            ]);
        } finally {
            fclose($file);
        }
    }

    private function officeResponse($input, string $extension): Response
    {
        $spool = config('preview.spool');
        $heartbeat = @filemtime($spool.'/.heartbeat');
        abort_unless($heartbeat && $heartbeat >= time() - 10, 503, 'Office preview worker is unavailable.');
        $job = $spool.'/'.bin2hex(random_bytes(16));
        abort_unless(@mkdir($job, 0700), 503, 'Office preview storage is unavailable.');
        try {
            $path = $job.'/source.'.$extension;
            $file = fopen($path, 'xb');
            try {
                $size = stream_copy_to_stream($input, $file, self::MAX_OFFICE_BYTES + 1);
                abort_if($size === false || $size === 0, 422);
                abort_if($size > self::MAX_OFFICE_BYTES, 413);
            } finally {
                fclose($file);
            }
            $this->validateOffice($path, $extension);
            touch($job.'/ready');
            $deadline = hrtime(true) + 45_000_000_000;
            do {
                if (is_file($job.'/result.pdf')) {
                    $output = fopen($job.'/result.pdf', 'rb');
                    return $this->pdfResponse($output, 502);
                }
                abort_if(is_file($job.'/failed'), 422, 'Document could not be converted.');
                usleep(100_000);
            } while (hrtime(true) < $deadline);
            abort(503, 'Office preview timed out.');
        } finally {
            // The response can stream an open PDF after its private job directory is unlinked.
            File::deleteDirectory($job);
        }
    }

    private function validateOffice(string $path, string $extension): void
    {
        $part = self::OFFICE[$extension];
        if ($part === null) {
            abort_unless(file_get_contents($path, false, null, 0, 8) === "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1", 415);
            return;
        }

        $zip = new ZipArchive();
        abort_unless($zip->open($path, ZipArchive::RDONLY) === true, 415);
        try {
            abort_if($zip->numFiles > 8192, 413);
            $remaining = 256 * 1024 * 1024;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                abort_if($entry === false || !empty($entry['encryption_method']), 422);
                $remaining -= $entry['size'];
                abort_if($remaining < 0, 413);
            }
            abort_unless($zip->locateName('[Content_Types].xml') !== false && $zip->locateName($part) !== false, 415);
        } finally {
            $zip->close();
        }
    }

    private function pdfResponse($stream, int $invalidStatus): Response
    {
        if (!is_resource($stream) || fread($stream, 5) !== '%PDF-') {
            abort($invalidStatus, 'Invalid PDF.');
        }
        return response()->stream(static function () use ($stream): void {
            try {
                echo '%PDF-';
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition('inline', 'preview.pdf'),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'self'",
        ]);
    }
}
