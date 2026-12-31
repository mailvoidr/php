<?php

declare(strict_types=1);

namespace Mailvoidr\Tests;

use Mailvoidr\Client;
use Mailvoidr\MailvoidrException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    private const MSG = ['from' => 'Acme <a@b.com>', 'to' => 'c@d.com', 'subject' => 's', 'text' => 't'];

    private static string $dir;

    private static int $port;

    /** @var resource */
    private static $server;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir().'/mailvoidr-sdk-'.bin2hex(random_bytes(6));
        mkdir(self::$dir);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.self::$port, __DIR__.'/server.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['MAILVOIDR_TEST_DIR' => self::$dir] + getenv(),
        );
        for ($i = 0; $i < 100 && ! @fsockopen('127.0.0.1', self::$port); $i++) {
            usleep(20_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
        array_map('unlink', glob(self::$dir.'/*'));
        rmdir(self::$dir);
    }

    /** @param  list<array<string, mixed>>  $replies */
    private function client(array $replies, float $timeout = 5.0): Client
    {
        file_put_contents(self::$dir.'/replies.json', json_encode($replies));
        file_put_contents(self::$dir.'/calls.json', '[]');

        return new Client('mailvoidr_live_abc', 'http://127.0.0.1:'.self::$port.'/api/v1/', $timeout);
    }

    /** @return list<array<string, mixed>> */
    private function calls(): array
    {
        return json_decode(file_get_contents(self::$dir.'/calls.json'), true);
    }

    private function failure(callable $request): MailvoidrException
    {
        try {
            $request();
        } catch (MailvoidrException $e) {
            return $e;
        }
        self::fail('Expected a MailvoidrException.');
    }

    public function test_sends_an_email(): void
    {
        $client = $this->client([['status' => 202, 'body' => ['success' => true, 'id' => 'e1', 'status' => 'queued']]]);
        $result = $client->emails->send(self::MSG, idempotencyKey: 'order-1');

        self::assertSame('e1', $result['id']);
        [$call] = $this->calls();
        self::assertSame(['POST', '/api/v1/mail/send'], [$call['method'], $call['uri']]);
        self::assertSame(self::MSG, $call['body']);
        foreach ([
            'authorization' => 'Bearer mailvoidr_live_abc', 'accept' => 'application/json',
            'content-type' => 'application/json', 'idempotency-key' => 'order-1',
            'user-agent' => 'mailvoidr-php/'.Client::VERSION,
        ] as $name => $value) {
            self::assertSame($value, $call['headers'][$name]);
        }
    }

    /** @return array<string, array{int, mixed, string}> */
    public static function errors(): array
    {
        return [
            'error field' => [402, ['error' => 'Plan limit.'], 'Plan limit.'],
            'message field' => [422, ['message' => 'Bad from.', 'errors' => ['from' => ['Bad from.']]], 'Bad from.'],
            'field error only' => [422, ['errors' => ['from' => ['Bad from.']]], 'Bad from.'],
            'empty errors' => [422, ['error' => 'Nope', 'errors' => []], 'Nope'],
            'not json' => [500, '<html>', 'Mailvoidr returned HTTP 500.'],
            'redirect' => [302, '', 'Unexpected redirect (HTTP 302). Check that baseUrl points at the Mailvoidr API.'],
            'unreadable success' => [200, '<html>', 'Could not read the response from Mailvoidr.'],
        ];
    }

    #[DataProvider('errors')]
    public function test_error_messages(int $status, mixed $body, string $message): void
    {
        $client = $this->client([['status' => $status, 'body' => $body, 'headers' => ['Location' => '/x']]]);
        $e = $this->failure(fn () => $client->emails->send(self::MSG));

        self::assertSame([$status, $message], [$e->status, $e->getMessage()]);
        self::assertSame($body['errors'] ?? [], $e->errors);
        self::assertCount(1, $this->calls(), 'A send without a key must never be retried.');
    }

    public function test_retries_a_send_with_a_key(): void
    {
        $retry = ['status' => 429, 'body' => '', 'headers' => ['Retry-After' => '0']];
        $client = $this->client([$retry, $retry, ['status' => 202, 'body' => ['id' => 'x']]]);

        self::assertSame('x', $client->emails->send(self::MSG, 'k')['id']);
        self::assertCount(3, $this->calls());
    }

    public function test_sends_a_batch(): void
    {
        $body = [
            'success' => false, 'accepted' => 1, 'rejected' => 1,
            'results' => [
                ['index' => 0, 'success' => true, 'id' => 'e1', 'message_id' => 'm1', 'status' => 'queued'],
                ['index' => 1, 'success' => false, 'status_code' => 422, 'error' => 'Bad from.', 'errors' => ['from' => ['Bad from.']]],
            ],
        ];
        $retry = ['status' => 409, 'body' => '', 'headers' => ['Retry-After' => '0']];
        $client = $this->client([$retry, ['status' => 202, 'body' => $body]]);
        $bad = ['from' => 'bad'] + self::MSG;

        self::assertSame($body, $client->emails->sendBatch([3 => self::MSG, 7 => $bad], idempotencyKey: 'b1'));
        $calls = $this->calls();
        self::assertCount(2, $calls);
        self::assertSame(['POST', '/api/v1/mail/send/batch'], [$calls[1]['method'], $calls[1]['uri']]);
        self::assertSame('b1', $calls[1]['headers']['idempotency-key']);
        self::assertSame(['emails' => [self::MSG, $bad]], $calls[1]['body']);
    }

    public function test_a_refused_batch(): void
    {
        $body = ['success' => false, 'accepted' => 0, 'rejected' => 1, 'results' => [
            ['index' => 0, 'success' => false, 'status_code' => 402, 'error' => 'Plan limit reached.'],
        ]];
        $client = $this->client([['status' => 402, 'body' => $body]]);
        $e = $this->failure(fn () => $client->emails->sendBatch([self::MSG]));

        self::assertSame([402, 'Plan limit reached.', $body], [$e->status, $e->getMessage(), $e->body]);
    }

    public function test_a_batch_without_a_key_is_never_retried(): void
    {
        foreach ([null, '', ' '] as $key) {
            $client = $this->client([['status' => 503, 'body' => '']]);
            self::assertSame(503, $this->failure(fn () => $client->emails->sendBatch([self::MSG], $key))->status);
            self::assertCount(1, $this->calls());
        }
    }

    public function test_gives_up_after_the_last_retry(): void
    {
        $down = ['status' => 503, 'body' => '', 'headers' => ['Retry-After' => '0']];
        $client = $this->client([$down, $down, $down]);

        self::assertSame(503, $this->failure(fn () => $client->emails->get('e1'))->status);
    }

    public function test_network_errors(): void
    {
        $client = $this->client([['status' => 200, 'body' => [], 'delay' => 0.3]], timeout: 0.05);
        self::assertStringContainsString('timed out', $this->failure(fn () => $client->emails->send(self::MSG))->getMessage());
        usleep(400_000);

        $e = $this->failure(fn () => (new Client('k', 'http://127.0.0.1:1'))->emails->send(self::MSG));
        self::assertStringContainsString('Could not reach Mailvoidr', $e->getMessage());
        self::assertSame(0, $e->status);
    }

    public function test_get_escapes_the_id(): void
    {
        $client = $this->client([['status' => 200, 'body' => ['status' => 'sent']]]);
        self::assertSame('sent', $client->emails->get('e/1 2')['status']);
        self::assertSame('/api/v1/mail/sends/e%2F1%202', $this->calls()[0]['uri']);
    }

    public function test_newsletter(): void
    {
        $client = $this->client([
            ['status' => 201, 'body' => ['audience' => ['id' => 'a1']]],
            ['status' => 201, 'body' => ['subscriber' => ['status' => 'pending']]],
            ['status' => 201, 'body' => ['campaign' => ['id' => 'c1']]],
        ]);
        self::assertSame('a1', $client->audiences->create(['name' => 'News', 'double_opt_in' => false])['id']);
        self::assertSame('pending', $client->audiences->addSubscriber('a1', ['email' => 'j@x.com'])['status']);
        self::assertSame('c1', $client->campaigns->create(['name' => 'Launch'])['id']);
        self::assertSame(['name' => 'News', 'double_opt_in' => false], $this->calls()[0]['body']);
        self::assertSame('/api/v1/mail/audiences/a1/subscribers', $this->calls()[1]['uri']);
    }

    public function test_sandbox(): void
    {
        $client = $this->client([
            ['status' => 200, 'body' => ['inbox' => null, 'stats' => null]],
            ['status' => 202, 'body' => ['status' => 'captured']],
            ['status' => 200, 'body' => ['data' => [['id' => 'm1']], 'meta' => ['next_cursor' => null]]],
            ['status' => 200, 'body' => ['message' => ['html_body' => '<p>é</p>']]],
            ['status' => 200, 'body' => ['raw' => "From: a@b.com\r\n\r\nhello"]],
            ['status' => 200, 'body' => ['success' => true, 'count' => 2]],
            ['status' => 200, 'body' => ['success' => true, 'count' => 3]],
        ]);
        self::assertNull($client->sandbox->get()['inbox']);
        self::assertSame('captured', $client->sandbox->send(self::MSG)['status']);
        self::assertSame('m1', $client->sandbox->messages->list(['search' => 'hi you', 'unread' => true])['data'][0]['id']);
        self::assertSame('<p>é</p>', $client->sandbox->messages->get('m1')['html_body']);
        self::assertSame("From: a@b.com\r\n\r\nhello", $client->sandbox->messages->raw('m1'));
        self::assertSame(2, $client->sandbox->messages->markAllRead());
        self::assertSame(3, $client->sandbox->messages->clear());

        $calls = $this->calls();
        self::assertSame('/api/v1/sandbox/messages?search=hi+you&unread=true', $calls[2]['uri']);
        self::assertSame(['DELETE', '/api/v1/sandbox/messages'], [$calls[6]['method'], $calls[6]['uri']]);
    }

    public function test_api_key(): void
    {
        $saved = getenv('MAILVOIDR_API_KEY');
        putenv('MAILVOIDR_API_KEY');
        self::assertStringContainsString('Missing API key', $this->failure(fn () => new Client)->getMessage());

        putenv('MAILVOIDR_API_KEY=from_env');
        self::assertStringNotContainsString('from_env', print_r(new Client, true));
        putenv($saved === false ? 'MAILVOIDR_API_KEY' : "MAILVOIDR_API_KEY=$saved");
    }

    public function test_sends_attachments(): void
    {
        $files = [['filename' => 'a.pdf', 'content' => base64_encode("\x00\xFF"), 'content_id' => 'logo']];
        $this->client([['status' => 202, 'body' => ['id' => 'e1']]])->emails->send(self::MSG + ['attachments' => $files]);

        $this->assertStringContainsString('AP8=', (string) json_encode($this->calls()));
        $this->assertStringContainsString('content_id', (string) json_encode($this->calls()));
    }

    public function test_sends_custom_headers(): void
    {
        $this->client([['status' => 202, 'body' => ['id' => 'e1']]])->emails->send(self::MSG + ['headers' => ['X-Order' => 'order-42']]);

        $this->assertStringContainsString('order-42', (string) json_encode($this->calls()));
    }
}
