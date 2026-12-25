<?php

declare(strict_types=1);

namespace Mailvoidr\Resources;

use Mailvoidr\Client;

/** Needs a live key with the campaigns scope. */
final class Campaigns
{
    /** @internal */
    public function __construct(private readonly Client $client) {}

    /**
     * Save a draft campaign. You send it from the Mailvoidr dashboard.
     * Without `audience_id`, only the name is saved.
     *
     * @param  array{
     *     name: string,
     *     audience_id?: string,
     *     from?: string,
     *     from_name?: string|null,
     *     reply_to?: string|null,
     *     subject?: string|null,
     *     preview_text?: string|null,
     *     html?: string|null,
     *     text?: string|null,
     *     template_id?: string|null,
     *     variables?: array<string, mixed>|null,
     *     timezone?: string|null,
     *     targets_us?: bool,
     *     ab_enabled?: bool,
     *     ab_subject_a?: string|null,
     *     ab_subject_b?: string|null,
     *     ab_test_share?: int|null,
     *     ab_wait_minutes?: int|null,
     * }  $campaign
     * @return array<string, mixed>
     */
    public function create(array $campaign): array
    {
        return $this->client->request('POST', '/mail/campaigns', $campaign)['campaign'];
    }
}
