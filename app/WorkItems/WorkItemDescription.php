<?php

namespace App\WorkItems;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

final class WorkItemDescription
{
    private HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $config = (new HtmlSanitizerConfig())->allowSafeElements()->allowRelativeLinks()
            ->allowLinkSchemes(['http', 'https', 'mailto'])->allowRelativeMedias()->allowMediaSchemes(['http', 'https'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer')->withMaxInputLength(1048576);
        $this->sanitizer = new HtmlSanitizer(ProseAttributes::configure($config));
    }

    public function html(string $input): string
    {
        return $this->sanitizer->sanitize($input);
    }

    public function canEdit(object $record): bool
    {
        return !$record->description_binary && in_array($record->description_json, [null, '{}', '[]'], true);
    }
}
