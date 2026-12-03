<?php

namespace App\Collaboration;

use DomainException;

/** Track awareness clocks per client and allow only that connection to replace or remove its state. */
final class DocumentPresence
{
    private array $states = [];

    public function update(string $page, int $connection, string $body): ?string
    {
        $message = new DocumentFrame($body);
        $count = $message->number();
        if (strlen($body) > 16384 || $count > 128) {
            throw new DomainException('Awareness update exceeds the supported size.');
        }
        $changes = [];
        for ($i = 0; $i < $count; $i++) {
            $id = $message->number();
            $clock = $message->number();
            $state = $message->data();
            $value = json_decode($state, depth: 24, flags: JSON_THROW_ON_ERROR);
            if ($value !== null && !is_object($value)) {
                throw new DomainException('Invalid awareness state.');
            }
            if (isset($this->states[$page][$id])) {
                $old = $this->states[$page][$id];
                if ($old['owner'] !== $connection || $clock < $old['clock'] || ($clock === $old['clock'] && $value !== null)) {
                    continue;
                }
            } elseif ($value === null || in_array($connection, array_column($this->states[$page] ?? [], 'owner'), true)) {
                continue;
            }
            if ($value === null) {
                unset($this->states[$page][$id]);
            } else {
                $this->states[$page][$id] = ['owner' => $connection, 'clock' => $clock, 'state' => $state];
            }
            $changes[] = DocumentFrame::encode($id, $clock, $state);
        }
        return $changes ? $this->frame($page, $changes) : null;
    }

    public function snapshot(string $page): string
    {
        $entries = [];
        foreach ($this->states[$page] ?? [] as $id => $entry) {
            $entries[] = DocumentFrame::encode($id, $entry['clock'], $entry['state']);
        }
        return $this->frame($page, $entries);
    }

    public function remove(string $page, int $connection): ?string
    {
        $changes = [];
        foreach ($this->states[$page] ?? [] as $id => $entry) {
            if ($entry['owner'] === $connection) {
                $changes[] = DocumentFrame::encode($id, $entry['clock'] + 1, 'null');
                unset($this->states[$page][$id]);
            }
        }
        if (empty($this->states[$page])) {
            unset($this->states[$page]);
        }
        return $changes ? $this->frame($page, $changes) : null;
    }

    private function frame(string $page, array $entries): string
    {
        return DocumentFrame::encode($page, 1, DocumentFrame::encode(count($entries)).implode('', $entries));
    }
}
