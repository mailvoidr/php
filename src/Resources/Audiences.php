<?php

declare(strict_types=1);

namespace Mailvoidr\Resources;

use Mailvoidr\Client;

/** Needs a live key with the audiences scope. */
final class Audiences
{
    /** @internal */
    public function __construct(private readonly Client $client) {}

    /**
     * Double opt-in is on unless you turn it off.
     *
     * @param  array{name: string, description?: string|null, double_opt_in?: bool, from_name?: string|null, from_email?: string|null}  $audience
     * @return array<string, mixed>
     */
    public function create(array $audience): array
    {
        return $this->client->request('POST', '/mail/audiences', $audience)['audience'];
    }

    /**
     * Add someone to an audience. With double opt-in they get a confirmation
     * email and stay "pending" until they confirm.
     *
     * @param  array{email: string, first_name?: string|null, last_name?: string|null, fields?: array<string, mixed>, tags?: list<string>, consent_attested?: bool, consent_text?: string|null}  $subscriber
     * @return array<string, mixed>
     */
    public function addSubscriber(string $audienceId, array $subscriber): array
    {
        $path = '/mail/audiences/'.rawurlencode($audienceId).'/subscribers';

        return $this->client->request('POST', $path, $subscriber)['subscriber'];
    }
}
