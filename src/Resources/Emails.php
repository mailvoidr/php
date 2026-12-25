<?php

declare(strict_types=1);

namespace Mailvoidr\Resources;

use Mailvoidr\Client;

/**
 * @phpstan-type EmailParams array{
 *     from: string,
 *     from_name?: string|null,
 *     to: string|list<string>,
 *     cc?: string|list<string>,
 *     bcc?: string|list<string>,
 *     reply_to?: string|null,
 *     subject?: string|null,
 *     html?: string|null,
 *     text?: string|null,
 *     template_id?: string|null,
 *     template_version_id?: string|null,
 *     variables?: array<string, mixed>,
 *     track_opens?: bool,
 *     track_clicks?: bool,
 * }
 */
final class Emails
{
    /** @internal */
    public function __construct(private readonly Client $client) {}

    /**
     * Send an email. With a test key it is caught in your sandbox and never
     * delivered; with a live key it goes to real inboxes.
     *
     * @param  EmailParams  $email
     * @param  string|null  $idempotencyKey  A retry with the same key returns the first result
     *                                       for 24 hours and doesn't send again.
     * @return array<string, mixed> `id`, `message_id`, `status` and, for live keys, `email_usage`
     */
    public function send(array $email, ?string $idempotencyKey = null): array
    {
        return $this->client->request('POST', '/mail/send', $email, idempotencyKey: $idempotencyKey);
    }

    /**
     * Delivery status of a live send. Needs a live key.
     *
     * @return array<string, mixed>
     */
    public function get(string $id): array
    {
        return $this->client->request('GET', '/mail/sends/'.rawurlencode($id));
    }
}
