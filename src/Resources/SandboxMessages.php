<?php

declare(strict_types=1);

namespace Mailvoidr\Resources;

use Mailvoidr\Client;

final class SandboxMessages
{
    /** @internal */
    public function __construct(private readonly Client $client) {}

    /**
     * One page of caught messages, newest first.
     *
     * @param  array{search?: string|null, unread?: bool|null, read?: bool|null, cursor?: string|null}  $filters  `cursor` is `meta.next_cursor` from the previous page.
     * @return array<string, mixed> `data` and `meta`
     */
    public function list(array $filters = []): array
    {
        return $this->client->request('GET', '/sandbox/messages', query: $filters);
    }

    /**
     * One message with its content and spam check. Marks it as read.
     *
     * @return array<string, mixed>
     */
    public function get(string $id): array
    {
        return $this->client->request('GET', '/sandbox/messages/'.rawurlencode($id))['message'];
    }

    /** The full MIME source of a message. */
    public function raw(string $id): string
    {
        return $this->client->request('GET', '/sandbox/messages/'.rawurlencode($id).'/raw')['raw'];
    }

    /** Mark every message as read. Returns how many changed. */
    public function markAllRead(): int
    {
        return $this->client->request('POST', '/sandbox/messages/mark-all-read')['count'];
    }

    /** Delete every message in the sandbox. Returns how many were deleted. */
    public function clear(): int
    {
        return $this->client->request('DELETE', '/sandbox/messages')['count'];
    }
}
