<?php

namespace App\Collaboration;

use DomainException;
use Symfony\Component\Process\Process;

final class DocumentCodec
{
    public static function sync(string $snapshot, ?string $update = null, ?string $vector = null): object
    {
        return self::run([
            'snapshot' => $snapshot, 'update' => $update === null ? null : base64_encode($update),
            'vector' => $vector === null ? null : base64_encode($vector),
        ]);
    }

    public static function duplicate(string $snapshot, array $assetMap, string $title, array $linkMap = []): object
    {
        return self::run(['snapshot' => str_replace("\n", '', $snapshot), 'asset_map' => (object) $assetMap,
            'link_map' => (object) $linkMap, 'duplicate_title' => $title]);
    }

    public static function blank(string $title): object
    {
        return self::run(['initialize_title' => $title]);
    }

    public static function fromBody(string $title, array $body): object
    {
        return self::run(['initialize_title'=>$title,'initialize_body'=>$body]);
    }

    public static function fromHtml(string $title, string $html): object
    {
        return self::run(['initialize_title' => $title, 'paragraphs' => LegacyParagraphs::fromHtml($html)]);
    }

    /** Qualify persisted formats without changing the page. A missing binary may be converted only losslessly. */
    public static function saved(object $page): object
    {
        $json = json_decode($page->description_json, flags: JSON_THROW_ON_ERROR);
        if (!$page->snapshot) {
            $state = self::fromHtml($page->name, $page->description_html);
            if ($json == (object)[] || $json == $state->projection->json) {
                $state->needs_initialization = true;
                return $state;
            }
        } else {
            $state = self::sync(str_replace("\n", '', $page->snapshot));
            $view = $state->projection;
            if ($page->description_html === $view->html && $json == $view->json && ($view->title === null || $view->title === $page->name)) {
                $initialize = $view->title === null;
                if ($initialize) {
                    // Some saved documents predate the title fragment. Extend the existing Y.Doc so
                    // an old tab can still merge its unsent body edits against the same item IDs.
                    $state = self::run(['snapshot' => $state->snapshot, 'restore_title' => $page->name]);
                }
                $state->needs_initialization = $initialize;
                return $state;
            }
        }
        throw new DomainException('The saved page formats require reconciliation.');
    }

    private static function run(array $input): object
    {
        // The npm codec's shebang resolves Node through PATH. A web SAPI can expose
        // only a portion of its inherited environment in the server superglobal.
        $path = getenv('PATH', local_only: true);
        $process = new Process([config('document.codec')], env: $path ? ['PATH' => $path] : null);
        $process->setTimeout(5);
        $process->setInput(json_encode($input, JSON_THROW_ON_ERROR));
        $process->run();
        if (!$process->isSuccessful()) {
            throw new DomainException('This document requires a compatible editor codec.');
        }
        return json_decode($process->getOutput(), flags: JSON_THROW_ON_ERROR);
    }
}
