<?php

// Exercise the same Laravel preview service and isolated indexer used for uploads.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$directory = sys_get_temp_dir().'/backtask-documents-'.bin2hex(random_bytes(12));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Cannot create the private test directory.');
}
try {
    $source = $directory.'/check.docx';
    $zip = new ZipArchive();
    if ($zip->open($source, ZipArchive::CREATE) !== true) {
        throw new RuntimeException('Cannot create the test DOCX.');
    }
    $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
    $zip->addFromString('word/document.xml', <<<'XML'
        <w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>
          <w:p><w:r><w:rPr><w:rFonts w:ascii="Liberation Mono"/></w:rPr><w:t>Backtask document check</w:t></w:r></w:p>
          <w:p><w:r><w:rPr><w:rFonts w:eastAsia="Backtask Missing Mincho"/></w:rPr><w:t>本文</w:t></w:r></w:p>
          <w:p><w:r><w:rPr><w:rFonts w:eastAsia="Backtask Missing Gothic"/></w:rPr><w:t>見出し</w:t></w:r></w:p>
        </w:body></w:document>
        XML);
    $zip->close();

    config(['filesystems.disks.assets' => ['driver' => 'local', 'root' => $directory, 'throw' => true]]);
    $response = (new App\Assets\AttachmentPreview())->response('check.docx', 'check.docx');
    ob_start();
    $response->sendContent();
    $pdf = ob_get_clean();
    if (!str_starts_with($pdf, '%PDF-')) {
        throw new RuntimeException('ONLYOFFICE returned an invalid PDF.');
    }
    echo "ONLYOFFICE converted the test DOCX to PDF.\n";
    foreach (['Noto Serif CJK JP', 'Noto Sans CJK JP', 'Liberation Mono'] as $family) {
        if (!str_contains($pdf, str_replace(' ', '#20', $family))) {
            throw new RuntimeException("Test DOCX preview did not use $family.");
        }
    }
    echo "DOCX preview preserved the installed font and used Japanese Noto fonts for missing fonts.\n";
    $python = config('plane.markitdown_python') ?: throw new RuntimeException('Laravel has no configured MarkItDown interpreter.');
    $index = new Symfony\Component\Process\Process([$python, '-I', '-B', app_path('AttachmentSearch/markitdown_extract.py'), $source, 'docx', '4096']);
    $index->mustRun();
    if (!str_contains($index->getOutput(), 'Backtask document check')) {
        throw new RuntimeException('MarkItDown did not extract the test text.');
    }
    echo "MarkItDown extracted the test DOCX text.\n";
} finally {
    Illuminate\Support\Facades\File::deleteDirectory($directory);
}
