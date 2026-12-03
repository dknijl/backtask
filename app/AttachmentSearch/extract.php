<?php
// Run only inside the bounded extractor subprocess. No application secrets or storage driver are needed.
use App\AttachmentSearch\DocumentText;

require dirname(__DIR__,2).'/vendor/autoload.php';
try {
    echo DocumentText::extract($argv[1],$argv[2]);
} catch (Throwable) {
    exit(2);
}
