<?php

declare(strict_types=1);

namespace Mailvoidr\Resources;

use Mailvoidr\Client;

/**
 * @phpstan-type AttachmentParams array{
 *     filename: string,
 *     content: string,
 *     content_type?: string|null,
 *     content_id?: string|null,
 * }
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
 *     headers?: array<string, string>,
 *     attachments?: list<AttachmentParams>,
 * }
 * @phpstan-type BatchEmailResult array{
 *     index: int,
 *     success: bool,
 *     id?: string,
 *     message_id?: string|null,
 *     status?: string,
 *     status_code?: int,
 *     error?: string,
 *     errors?: array<string, list<string>>,
 * }
 * @phpstan-type BatchResponse array{
 *     success: bool,
 *     accepted: int,
 *     rejected: int,
 *     results: list<BatchEmailResult>,
 *     email_usage?: array{used: int, limit: int|null, remaining: int|null}|null,
 * }
 */
final class Emails
{
    /** @internal */
    public const BATCH_PATH = '/mail/send/batch';

    /** @internal */
    public function __construct(private readonly Client $client) {}

    /**
     * Send an email. With a test key it is caught in your sandbox and never
     * delivered; with a live key it goes to real inboxes.
     *
     * The `content` of an attachment is base64: `base64_encode(file_get_contents($path))`.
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
     * Send up to 100 separate emails in one request. Each one is checked on its own, so
     * some can be accepted while others are refused: look at `results`, which is in the
     * same order as `$emails`. If no email was accepted, it throws with the results in
     * `$e->body`. After a timeout or lost connection some may have gone out: repeat the
     * batch with the same idempotency key.
     *
     * @param  array<EmailParams>  $emails
     * @param  string|null  $idempotencyKey  A retry with the same key within 24 hours doesn't
     *                                       send the emails that already went out again.
     * @return BatchResponse
     */
    public function sendBatch(array $emails, ?string $idempotencyKey = null): array
    {
        // Filtering a list leaves gaps in its keys, and the API only takes a plain list.
        $body = ['emails' => array_values($emails)];

        /** @var BatchResponse */
        return $this->client->request('POST', self::BATCH_PATH, $body, idempotencyKey: $idempotencyKey);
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
