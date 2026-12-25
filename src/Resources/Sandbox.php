<?php

declare(strict_types=1);

namespace Mailvoidr\Resources;

use Mailvoidr\Client;

/**
 * Needs a test key (`mailvoidr_test_...`).
 *
 * @phpstan-import-type EmailParams from Emails
 */
final class Sandbox
{
    public readonly SandboxMessages $messages;

    /** @internal */
    public function __construct(private readonly Client $client)
    {
        $this->messages = new SandboxMessages($client);
    }

    /**
     * Your sandbox `inbox`, with its SMTP credentials, and `stats`.
     *
     * @return array<string, mixed>
     */
    public function get(): array
    {
        return $this->client->request('GET', '/sandbox');
    }

    /**
     * Put a test email in the sandbox. It is caught, never delivered.
     *
     * @param  EmailParams  $email
     * @return array<string, mixed>
     */
    public function send(array $email): array
    {
        return $this->client->request('POST', '/sandbox/send', $email);
    }
}
