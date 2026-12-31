# Mailvoidr for PHP

The official Mailvoidr SDK for PHP. It needs PHP 8.1+ with the curl extension and has no other dependencies.

Using Laravel? Install [`mailvoidr/laravel`](https://github.com/mailvoidr/laravel) instead, which plugs into Laravel Mail.

```bash
composer require mailvoidr/php
```

## Send an email

```php
use Mailvoidr\Client;

$mailvoidr = new Client('mailvoidr_live_...'); // or set MAILVOIDR_API_KEY and call new Client()

$email = $mailvoidr->emails->send([
    'from' => 'Acme <hello@yourdomain.com>',
    'to' => 'jane@example.com',
    'subject' => 'Welcome to Acme',
    'html' => '<p>Thanks for signing up!</p>',
]);

echo $email['id'], ' ', $email['status']; // "queued"
```

The `from` domain must be verified in your workspace. `to`, `cc` and `bcc` take one address or a list, up to 50 in total. To send a saved template, pass `template_id` and `variables` instead of `html` and `text`.

### Attachments

```php
$mailvoidr->emails->send([
    'from' => 'hello@yourdomain.com',
    'to' => 'jane@example.com',
    'subject' => 'Your invoice',
    'html' => '<p>Your invoice is attached.</p>',
    'attachments' => [
        ['filename' => 'invoice.pdf', 'content' => base64_encode(file_get_contents('invoice.pdf'))],
    ],
]);
```

Files can be up to 10 MB in total per email, or per batch. To show a picture inside the HTML, give it a `content_id` and use it as the image source: `<img src="cid:logo">`.

### Headers

Add headers of your own, such as `List-Unsubscribe`, or `References` and `In-Reply-To` to keep a reply in its thread:

```php
$mailvoidr->emails->send([
    'from' => 'hello@yourdomain.com',
    'to' => 'jane@example.com',
    'subject' => 'Our news',
    'html' => '<p>Hello</p>',
    'headers' => ['List-Unsubscribe' => '<https://yourdomain.com/unsubscribe/42>'],
]);
```

Up to 50 per email. Headers Mailvoidr sets itself, such as `From`, `Subject` and `Message-ID`, are refused.

### Check delivery

```php
$status = $mailvoidr->emails->get($email['id']);
print_r($status['recipients']);
```

### Avoid double sends

With an idempotency key, a retry returns the first result and doesn't send again:

```php
$mailvoidr->emails->send($params, idempotencyKey: "welcome-{$user->id}");
```

### Send many emails at once

`sendBatch` sends up to 100 separate emails in one request. Each email is checked on its own, so one bad email doesn't stop the rest:

```php
$batch = $mailvoidr->emails->sendBatch([
    ['from' => 'hello@yourdomain.com', 'to' => 'jane@example.com', 'subject' => 'Hi Jane', 'text' => 'Hello'],
    ['from' => 'hello@yourdomain.com', 'to' => 'sam@example.com', 'subject' => 'Hi Sam', 'text' => 'Hello'],
], idempotencyKey: 'welcome-batch-1'); // the key is optional

foreach ($batch['results'] as $result) {
    echo $result['index'], ' ', $result['success'] ? $result['id'] : $result['error'], PHP_EOL;
}
```

Results come back in the order you sent the emails. If no email was accepted, it throws a `MailvoidrException` with the results in `$e->body['results']`.

A timeout or a lost connection also throws a `MailvoidrException`, and then some emails may already be on their way. Use an idempotency key, and send the same batch again with the same key: emails that went out are not sent twice.

## Test in the sandbox

Use a test key (`mailvoidr_test_...`). Every email is caught in your sandbox and never reaches a real inbox:

```php
$page = $mailvoidr->sandbox->messages->list(['search' => 'Welcome']);
$message = $mailvoidr->sandbox->messages->get($page['data'][0]['id']); // html_body, text_body, analysis ...
$source = $mailvoidr->sandbox->messages->raw($page['data'][0]['id']);
```

`markAllRead()` marks every message as read and `clear()` deletes them all.

## Audiences and campaigns

These need a live key with the right scopes.

```php
$audience = $mailvoidr->audiences->create(['name' => 'Newsletter']);

$mailvoidr->audiences->addSubscriber($audience['id'], [
    'email' => 'jane@example.com',
    'first_name' => 'Jane',
    'tags' => ['beta'],
]);

// Saved as a draft. You send it from the Mailvoidr dashboard.
$mailvoidr->campaigns->create([
    'name' => 'March update',
    'audience_id' => $audience['id'],
    'from' => 'news@yourdomain.com',
    'subject' => 'What we shipped in March',
    'html' => '<p>...</p>',
]);
```

## Errors

```php
use Mailvoidr\MailvoidrException;

try {
    $mailvoidr->emails->send($params);
} catch (MailvoidrException $e) {
    $e->status;       // 401, 402 (plan limit), 403, 422, 429 ... 0 if there was no response
    $e->getMessage(); // a plain explanation from the API
    $e->errors;       // ['from' => ['The from field must be a valid email address.']]
}
```

## Options

```php
new Client('mailvoidr_live_...',
    timeout: 10,      // seconds per attempt, default 30 (120 for sendBatch)
    maxRetries: 3,    // for network errors, 429 and 5xx, default 2
    baseUrl: 'https://api.mailvoidr.com/api/v1',
);
```

Only reads and sends with an idempotency key are retried, so an email is never sent twice by accident.
