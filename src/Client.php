<?php

declare(strict_types=1);

namespace Mailvoidr;

use Mailvoidr\Resources\Audiences;
use Mailvoidr\Resources\Campaigns;
use Mailvoidr\Resources\Emails;
use Mailvoidr\Resources\Sandbox;

final class Client
{
    public const VERSION = '0.2.0';

    public const DEFAULT_BASE_URL = 'https://api.mailvoidr.com/api/v1';

    private const DEFAULT_TIMEOUT = 30.0;

    /** A full batch takes longer than a single request. */
    private const DEFAULT_BATCH_TIMEOUT = 120.0;

    public readonly Emails $emails;

    public readonly Audiences $audiences;

    public readonly Campaigns $campaigns;

    /** Needs a test key (`mailvoidr_test_...`). */
    public readonly Sandbox $sandbox;

    private readonly string $apiKey;

    private readonly string $baseUrl;

    /**
     * @param  string|null  $apiKey  Defaults to the MAILVOIDR_API_KEY environment variable.
     * @param  float|null  $timeout  Seconds allowed for each attempt. Default 30, or 120 for `emails->sendBatch()`.
     * @param  int  $maxRetries  Retries after a network error, 429 or 5xx. Only reads and sends with an
     *                           idempotency key are retried, so an email is never sent twice.
     */
    public function __construct(
        #[\SensitiveParameter] ?string $apiKey = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly ?float $timeout = null,
        private readonly int $maxRetries = 2,
    ) {
        $apiKey = $apiKey ?: self::keyFromEnvironment();

        if ($apiKey === '') {
            throw new MailvoidrException(
                'Missing API key. Pass new Client("mailvoidr_...") or set MAILVOIDR_API_KEY.',
            );
        }

        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->emails = new Emails($this);
        $this->audiences = new Audiences($this);
        $this->campaigns = new Campaigns($this);
        $this->sandbox = new Sandbox($this);
    }

    /**
     * Keeps the API key out of var_dump() and error pages.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'timeout' => $this->timeout ?? self::DEFAULT_TIMEOUT, 'maxRetries' => $this->maxRetries];
    }

    /**
     * @internal
     *
     * @param  non-empty-string  $method
     * @param  non-empty-string  $path
     * @param  array<string, mixed>|null  $body
     * @param  array<string, string|bool|null>  $query
     * @return array<string, mixed>
     */
    public function request(
        string $method,
        string $path,
        ?array $body = null,
        array $query = [],
        ?string $idempotencyKey = null,
    ): array {
        $url = $this->baseUrl.$path;
        $query = array_filter($query, static fn ($value) => $value !== null && $value !== '');
        if ($query !== []) {
            $url .= '?'.http_build_query(array_map(
                static fn ($value) => is_bool($value) ? ($value ? 'true' : 'false') : $value,
                $query,
            ));
        }

        $headers = [
            'Authorization: Bearer '.$this->apiKey,
            'Accept: application/json',
            'User-Agent: mailvoidr-php/'.self::VERSION,
        ];
        // The API ignores a blank key, so retrying with one could send twice.
        $hasKey = $idempotencyKey !== null && trim($idempotencyKey) !== '';
        if ($hasKey) {
            if (preg_match('/[\r\n]/', $idempotencyKey) === 1) {
                throw new MailvoidrException('The idempotency key cannot contain line breaks.');
            }
            $headers[] = 'Idempotency-Key: '.$idempotencyKey;
        }

        $payload = null;
        if ($body !== null) {
            try {
                $payload = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } catch (\JsonException $e) {
                throw new MailvoidrException('Could not encode the request: '.$e->getMessage());
            }
            $headers[] = 'Content-Type: application/json';
        }

        $timeout = $this->timeout ?? ($path === Emails::BATCH_PATH ? self::DEFAULT_BATCH_TIMEOUT : self::DEFAULT_TIMEOUT);
        $attempts = $method === 'GET' || $hasKey ? 1 + max(0, $this->maxRetries) : 1;

        for ($attempt = 1; ; $attempt++) {
            [$status, $text, $retryAfter, $networkError] = $this->attempt($method, $url, $headers, $payload, $timeout);

            // 409: an earlier attempt with the same idempotency key is still running.
            if ($attempt < $attempts && ($networkError !== null || $status === 409 || $status === 429 || $status >= 500)) {
                usleep((int) ($this->delay($attempt, $retryAfter) * 1_000_000));

                continue;
            }

            if ($networkError !== null) {
                throw new MailvoidrException($networkError);
            }

            return $this->parse($status, $text);
        }
    }

    /**
     * @param  non-empty-string  $method
     * @param  non-empty-string  $url
     * @param  list<string>  $headers
     * @return array{int, string, string|null, string|null}
     */
    private function attempt(string $method, string $url, array $headers, ?string $payload, float $timeout): array
    {
        $retryAfter = null;
        $curl = curl_init();
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$retryAfter): int {
                if (stripos($line, 'Retry-After:') === 0) {
                    $retryAfter = trim(substr($line, 12));
                }

                return strlen($line);
            },
        ];
        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = $payload;
        }
        curl_setopt_array($curl, $options);

        $text = curl_exec($curl);

        if (! is_string($text)) {
            $message = curl_errno($curl) === CURLE_OPERATION_TIMEDOUT
                ? "Request timed out after {$timeout}s."
                : 'Could not reach Mailvoidr: '.curl_error($curl);

            return [0, '', null, $message];
        }

        return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $text, $retryAfter, null];
    }

    private function delay(int $attempt, ?string $retryAfter): float
    {
        if ($retryAfter !== null && ctype_digit($retryAfter)) {
            return (float) min((int) $retryAfter, 30);
        }

        return min(0.5 * 2 ** ($attempt - 1), 8.0) + random_int(0, 250) / 1000;
    }

    /** @return array<string, mixed> */
    private function parse(int $status, string $text): array
    {
        $body = json_decode($text, true) ?? $text;

        if ($status >= 200 && $status < 300) {
            if (! is_array($body)) {
                throw new MailvoidrException('Could not read the response from Mailvoidr.', $status, [], $body);
            }

            return $body;
        }

        $data = is_array($body) ? $body : [];
        $errors = is_array($data['errors'] ?? null) ? $data['errors'] : [];

        if ($status >= 300 && $status < 400) {
            $message = "Unexpected redirect (HTTP {$status}). Check that baseUrl points at the Mailvoidr API.";
        } else {
            $message = "Mailvoidr returned HTTP {$status}.";
            $first = reset($errors);
            $candidates = [
                $data['error'] ?? null,
                $data['message'] ?? null,
                is_array($first) ? reset($first) : $first,
                // A batch where every email was refused has its reasons in the results.
                $data['results'][0]['error'] ?? null,
            ];
            foreach ($candidates as $candidate) {
                if (is_string($candidate) && $candidate !== '') {
                    $message = $candidate;
                    break;
                }
            }
        }

        throw new MailvoidrException($message, $status, $errors, $body);
    }

    private static function keyFromEnvironment(): string
    {
        $key = $_ENV['MAILVOIDR_API_KEY'] ?? $_SERVER['MAILVOIDR_API_KEY'] ?? getenv('MAILVOIDR_API_KEY');

        return is_string($key) ? $key : '';
    }
}
