<?php

namespace App\WorkItems;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

final class ProseAttributes implements AttributeSanitizerInterface
{
    private array $classes;

    private function __construct()
    {
        $this->classes = json_decode(file_get_contents(resource_path('prose-attributes.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Restore presentation emitted by the original Plane editor while keeping arbitrary classes and CSS out of the UI. */
    public static function configure(HtmlSanitizerConfig $config): HtmlSanitizerConfig
    {
        $guard = new self();
        return $config->allowAttribute('class', array_keys($guard->classes))
            ->allowAttribute('style', ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'])
            ->allowAttribute('spellcheck', ['code'])->allowAttribute('type', ['ol'])
            ->allowAttribute('start', ['ol'])->withAttributeSanitizer($guard);
    }

    public function getSupportedElements(): ?array
    {
        return null;
    }

    public static function allowCodeLanguage(HtmlSanitizerConfig $config): HtmlSanitizerConfig
    {
        return $config->allowAttribute('class', ['code'])->withAttributeSanitizer(new self());
    }

    public function getSupportedAttributes(): ?array
    {
        return ['class', 'style', 'spellcheck', 'type'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        return match ($attribute) {
            'style' => preg_match('/^text-align: *(left|right|center|justify);?$/iD', $value) ? $value : null,
            'class' => ($this->classes[$element] ?? null) === $value
                || ($element === 'code' && preg_match('/^language-[a-z\d_+#.-]{1,48}$/iD', $value)) ? $value : null,
            'spellcheck' => $value === 'false' ? $value : null,
            'type' => $element === 'ol' ? (in_array($value, ['1', 'a', 'A', 'i', 'I'], true) ? $value : null) : $value,
            default => null,
        };
    }
}
