<?php

namespace App\Collaboration;

use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\TimeoutCancellation;
use Amp\Websocket\Server\WebsocketClientHandler;
use Amp\Websocket\WebsocketClient;
use DomainException;
use Psr\Log\LoggerInterface;
use Throwable;

final class DocumentSocket implements WebsocketClientHandler
{
    /** @var array<int,array{WebsocketClient,DocumentAccess}> */
    private array $peers = [];
    private array $revisions = [];

    private readonly DocumentPresence $presence;
    private readonly DocumentNotifications $notifications;

    public function __construct(private readonly LoggerInterface $logger)
    {
        $this->presence = new DocumentPresence();
        $this->notifications = new DocumentNotifications();
    }

    public function handleClient(WebsocketClient $client, Request $request, Response $response): void
    {
        $id = null;
        try {
            $opening = $client->receive(new TimeoutCancellation(10));
            if (!$opening || !$opening->isBinary()) {
                throw new DomainException('Authentication required.');
            }
            parse_str($request->getUri()->getQuery(), $query);
            $frame = new DocumentFrame($opening->buffer(limit: 16384));
            $id = $frame->data();
            if ($frame->number() !== 2 || $frame->number() !== 0 || ($query['documentType'] ?? '') !== 'project_page') {
                throw new DomainException('Invalid document authentication.');
            }
            $token = json_decode($frame->data(), flags: JSON_THROW_ON_ERROR);
            $access = DocumentAccess::authenticate($request->getHeader('cookie') ?? '', $token->id ?? '', $query['workspaceSlug'] ?? '', $id);
            $this->notifications->listen($this->remoteEdit(...), function (): void {
                foreach ($this->peers as [$peer]) {
                    $peer->close(1012, 'Reconnect to synchronize your document.');
                }
            }, $this->localChanges(...));
            $page = $access->open();
            $this->revisions[$client->getId()] = [$page->updated_at, $page->read_only];
            $this->peers[$client->getId()] = [$client, $access];
            $client->sendBinary(DocumentFrame::encode($id, 2, 2, $page->read_only ? 'readonly' : 'read-write'));

            $client->sendBinary($this->presence->snapshot($id));

            while ($message = $client->receive()) {
                if (!$message->isBinary()) {
                    throw new DomainException('Expected a binary document frame.');
                }
                $frame = new DocumentFrame($message->buffer(limit: 4 * 1024 * 1024));
                if ($frame->data() !== $id) {
                    throw new DomainException('Document changed within an authenticated connection.');
                }
                $kind = $frame->number();
                $page = $access->page(content: $kind === 0 || $kind === 4);
                if ($kind === 0 || $kind === 4) {
                    $step = $frame->number();
                    $body = $frame->data();
                    if ($step === 0) {
                        $state = DocumentCodec::sync($page->snapshot, vector: $body);
                        $client->sendBinary(DocumentFrame::encode($id, 0, 1, base64_decode($state->diff)));
                        if ($kind === 0) {
                            $client->sendBinary(DocumentFrame::encode($id, 0, 0, base64_decode($state->vector)));
                        }
                    } elseif ($step === 1 || $step === 2) {
                        if (!$page->read_only && $body !== "\x00\x00" && $access->apply($body, $this->notifications)) {
                            $this->broadcast($client, $id, DocumentFrame::encode($id, 0, 2, $body));
                        }
                        $client->sendBinary(DocumentFrame::encode($id, 8, (!$page->read_only || $body === "\x00\x00") ? 1 : 0));
                    } else {
                        throw new DomainException('Unsupported document sync frame.');
                    }
                } elseif ($kind === 7) {
                    break;
                } elseif ($kind === 1) {
                    $changes = $this->presence->update($id, $client->getId(), $frame->data());
                    if ($changes) {
                        $this->broadcast($client, $id, $changes);
                    }
                } elseif ($kind === 3) {
                    $client->sendBinary($this->presence->snapshot($id));
                } elseif ($kind === 5) {
                    $event = [
                        'lock' => 'locked', 'unlock' => 'unlocked', 'archive' => 'archived', 'unarchive' => 'unarchived',
                        'make-public' => 'made-public', 'make-private' => 'made-private', 'delete' => 'deleted',
                        'move' => 'moved', 'duplicate' => 'duplicated', 'property_update' => 'property_updated', 'restore' => 'restored',
                    ][$frame->data()] ?? null;
                    if ($event && !$page->read_only) {
                        $notice = DocumentFrame::encode($id, 5, $event);
                        $this->broadcast($client, $id, $notice);
                        $client->sendBinary($notice);
                    }
                } else {
                    throw new DomainException('Unsupported document message.');
                }
            }
        } catch (Throwable $e) {
            if (!$e instanceof DomainException && !$client->isClosed()) {
                $this->logger->warning('Document connection closed during a request.', ['exception_type' => $e::class]);
            }
            if (!isset($this->peers[$client->getId()]) && is_string($id) && strlen($id) <= 64 && !$client->isClosed()) {
                $client->sendBinary(DocumentFrame::encode($id, 2, 1, 'Document unavailable.'));
            }
            $client->close(1008, 'Document unavailable.');
        } finally {
            unset($this->peers[$client->getId()], $this->revisions[$client->getId()]);
            if (is_string($id) && ($changes = $this->presence->remove($id, $client->getId()))) {
                $this->broadcast($client, $id, $changes);
            }
            $client->close();
            if (!$this->peers) {
                $this->notifications->stop();
            }
        }
    }

    /** Deliver SQLite HTTP fallback edits and enforce permission changes on already-open sockets. */
    private function localChanges(): void
    {
        $messages = [];
        foreach ($this->peers as $id => [$peer, $access]) {
            try {
                $page = $access->page(content: false);
                [$revision, $readOnly] = $this->revisions[$id];
                if ($page->read_only !== $readOnly) {
                    $peer->close(1008, 'Document permissions changed.');
                } elseif ($page->updated_at !== $revision) {
                    // A full Yjs update also recovers multiple commits between polls.
                    // The receiver's state vector makes already-applied operations idempotent.
                    $messages[$page->id] ??= DocumentFrame::encode($page->id, 0, 2, base64_decode($access->page()->snapshot));
                    $peer->sendBinary($messages[$page->id]);
                    $this->revisions[$id] = [$page->updated_at, $page->read_only];
                }
            } catch (Throwable) {
                $peer->close(1008, 'Document unavailable.');
            }
        }
    }

    private function remoteEdit(string $pageId, string $vector): void
    {
        $message = null;
        foreach ($this->peers as [$peer, $access]) {
            if ($pageId !== $access->pageId) {
                continue;
            }
            try {
                $page = $access->page(content: $message === null);
                if ($message === null) {
                    $diff = DocumentCodec::sync($page->snapshot, vector: $vector)->diff;
                    $message = DocumentFrame::encode($pageId, 0, 2, base64_decode($diff));
                }
                $peer->sendBinary($message);
            } catch (Throwable) {
                $peer->close(1008, 'Document unavailable.');
            }
        }
    }

    private function broadcast(WebsocketClient $source, string $pageId, string $message): void
    {
        foreach ($this->peers as [$peer, $access]) {
            if ($source === $peer || $pageId !== $access->pageId) {
                continue;
            }
            try {
                // Recheck every receiver's own session and project membership.
                $access->page(content: false);
                $peer->sendBinary($message);
            } catch (Throwable) {
                $peer->close(1008, 'Document unavailable.');
            }
        }
    }
}
