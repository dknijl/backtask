<?php

namespace App\Pages;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;

final class PagePdfRenderer
{
    public function render(object $page, string $project, array $data): string
    {
        $title = $data['title'] ?? $page->name;
        $content = (new PagePdfContent($page, $project, (bool) ($data['noAssets'] ?? false)))->html();
        return $this->renderHtml($title, $content, $data);
    }

    public function renderHtml(string $title, string $content, array $data = []): string
    {
        $fonts = resource_path('fonts/pdf');
        $cache = config('plane.local_path').'/pdf-fonts';
        File::ensureDirectoryExists($cache, 0700);
        // Dompdf caches resolved family names across instances in the same PHP worker.
        $fontSet = substr(hash('sha256',$cache),0,12);
        $options = new Options();
        $options->setFontDir($cache)->setFontCache($cache)->setTempDir($cache)
            ->setChroot([$fonts])->setIsRemoteEnabled(false)->setIsPhpEnabled(false)
            ->setIsJavascriptEnabled(false)->setIsFontSubsettingEnabled(true);
        // Dompdf registers fonts by writing font files, metrics and a shared catalogue.
        $lock = fopen($cache.'/fonts.lock', 'c');
        try {
            if (!$lock || !flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Could not lock the PDF font catalogue.');
            }
            $pdf = new Dompdf($options);
            $faces = [
                ['Plane Inter', 'normal', 'normal', 'Inter-Regular'], ['Plane Inter', 'bold', 'normal', 'Inter-Bold'],
                ['Plane Inter', 'normal', 'italic', 'Inter-Italic'], ['Plane Inter', 'bold', 'italic', 'Inter-BoldItalic'],
                ['Plane Japanese', 'normal', 'normal', 'BIZUDPGothic-Regular'], ['Plane Japanese', 'bold', 'normal', 'BIZUDPGothic-Bold'],
            ];
            foreach ($faces as [$family, $weight, $style, $file]) {
                $family .= ' '.$fontSet;
                $registered = $pdf->getFontMetrics()->registerFont(compact('family', 'weight', 'style'), 'file://'.$fonts.'/'.$file.'.ttf');
                abort_unless($registered, 500, 'PDF fonts could not be loaded.');
            }
        } finally {
            if ($lock) {
                fclose($lock);
            }
        }
        $pdf->setPaper(strtolower($data['pageSize'] ?? 'A4'), $data['pageOrientation'] ?? 'portrait');
        $pdf->loadHtml(view('page-pdf', ['title' => $title, 'content' => $content, 'fontSet'=>$fontSet])->render(), 'UTF-8');
        $pdf->render();
        foreach (['Title' => $title, 'Author' => $data['author'] ?? '', 'Subject' => $data['subject'] ?? ''] as $field => $value) {
            $pdf->addInfo($field, $value);
        }
        return $pdf->output();
    }
}
