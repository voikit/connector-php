# voikit/connector (PHP)

Connect any store, CMS, CRM or in-house system to [Voikit](https://voikit.ai), the AI call-center and conversation
platform: products, FAQ and pages stay current in the AI assistant's knowledge, store events reach the account's
CRM, the assistant asks your system live questions (order status, stock) — signed, with the customer's phone taken
from the conversation, never from the AI — and you can verify Voikit's webhooks.

PHP 7.2+, ext-curl, ext-json; no other dependencies. A sync worker with a queue and a Laravel bridge are included.
Also for [Node](https://www.npmjs.com/package/@voikit/connector) and [Python](https://pypi.org/project/voikit-connector/).
On WordPress use the **Voikit Connect** plugin instead. فارسی: [README.fa.md](./README.fa.md)

```bash
composer require voikit/connector
```

```php
use Voikit\Connector;

// 1. Once: the pairing code from My business → Knowledge → Add knowledge → My own system (8 digits, 10 minutes, single use)
$creds = Connector::pair('https://voikit.com', '1234-5678', 'https://shop.example.com', array(
    'endpoint' => 'https://shop.example.com/voikit',
    'platform' => array('name' => 'my-shop', 'version' => '3.2'),
    'streams' => array('products', 'faq'),
    'operations' => array(array(
        'key' => 'order_status', 'title' => 'Order status', 'path' => '/ops/order_status',
        'params' => array(array('name' => 'order_id', 'label' => 'Order number'), array('name' => 'phone', 'from' => 'context:phone')),
    )),
));
// Store $creds (host, connectorId, apiKey, signingSecret) encrypted.

// 2. Sync
$voikit = new Connector($creds);
$voikit->fullSync('products', productsGenerator());        // Voikit removes what you no longer send
$voikit->upsert('products', array(array('id' => '11', 'name' => 'Running shoe', 'price' => 1200000, 'inStock' => true)));
$hb = $voikit->heartbeat(array('stats' => array('products' => 420)));

// 3. Live questions — e.g. public/voikit/index.php
list($status, $reply) = Connector::handleOperation($creds['signingSecret'], $creds['connectorId'], array(
    'order_status' => function ($params, $context) {
        $order = findOrder($params['order_id']);
        if (!$order || !Connector::samePhone($order->phone, $context['phone'])) {
            return array('ok' => false, 'message' => 'No order with this number and phone.');
        }
        return array('ok' => true, 'data' => array('status' => $order->status), 'text' => "Order {$order->id}: {$order->statusLabel}");
    },
), function ($nonce) { return !apcu_add('voikit_n_' . $nonce, 1, 600); }); // true when the nonce was seen before
Connector::respond(array($status, $reply));
```

`handleOperation` checks the connector id, the signature and the 300-second window, and answers Voikit's connection
test (`POST <endpoint>/ping`). The nonce callback (APCu, Redis, your database) stops a captured request from being
sent again. `$context['phoneSource']` is `verified`, `contact` or `stated`; a `stated` phone proves nothing — answer
only together with the order number.

```php
// 4. Store events for the account's CRM (declare them in the manifest: 'events' => ['order.paid', …])
$voikit->events(array(array(
    'id' => 'order-1042-paid',            // stable: the same happening always has the same id (acted on once)
    'type' => 'order.paid',
    'customer' => array('phone' => '09121234567', 'name' => 'Sara'),
    'data' => array('orderCode' => 'DLC-1042', 'total' => 1850000, 'currency' => 'IRT'),
)));

// 5. Verify a webhook Voikit sent you (call ended, summary ready, booking, form, CRM changes)
$hook = Connector::verifyWebhook(getenv('VOIKIT_WEBHOOK_SECRET'), file_get_contents('php://input'), getallheaders());
if (!$hook['ok']) { http_response_code(401); exit; }
// $hook['event'], $hook['id'] (the same on every retry — drop duplicates with it), $hook['attempt'], $hook['test']
```

Errors throw `Voikit\VoikitException` with `status` (0 when Voikit could not be reached), `errorCode`, `retryAfter`
and `requestId`; network errors, timeouts, 429 and 5xx are retried with backoff
(`new Connector($creds, 3, ['timeout' => 30, 'maxRetryDelay' => 60])`). Codes: `INVALID_CODE`, `SITE_MISMATCH`,
`BAD_MANIFEST`, `PLAN_FEATURE`, `LIMIT`, `PAUSED`, `REVOKED`, `STREAM_DISABLED`, `STREAM_NOT_DECLARED`,
`RUN_NOT_FOUND`, `RATE_LIMIT_EXCEEDED`, `TIMEOUT`, `NETWORK`.

## A shop that stays in step on its own: the worker

`Connector` is the protocol, one call at a time. `Voikit\Sync\Worker` is what a shop actually needs around it: a
queue in the shop's database, full syncs that resume where they stopped, heartbeats, the owner's settings, store
events for the CRM, and the live-question endpoint. You write one adapter.

```php
use Voikit\Store\PdoStore;
use Voikit\Sync\Worker;

class MyShop implements Voikit\Contracts\ShopAdapter
{
    // kind(), siteUrl(), name(), platform(), endpoint(), streams(), operations(), events(), stats()
    // ids($stream, $cursor, $limit)  → ['ids' => [...], 'next' => ?string]   most useful first
    // items($stream, array $ids)     → [id => item | null]                   null = gone
    // runOperation($key, $params, $context) → ['ok' => true, 'text' => '…'] | ['ok' => false, 'message' => '…']
}

$store = new PdoStore($pdo, 'voikit_', ['credentials'], $encrypt, $decrypt);
$store->install();                                   // once
$worker = new Worker(new MyShop(), $store, null, ['connector' => ['name' => 'my-shop-voikit', 'version' => '1.0.0']]);

$worker->pair('https://voikit.com', '1234-5678');    // the owner's code; throws VoikitException with Voikit's reason
$worker->changed('products', $productId);            // wherever an item changes — one row in the outbox, no network
$worker->event(['id' => "order-$id-paid", 'type' => 'order.paid', 'customer' => ['phone' => $mobile], 'data' => [...]]);
$worker->work();                                     // a cron every minute
$worker->flush(5);                                   // optional, after the response: this request's changes now

// the live-question endpoint (POST <endpoint>/ops/<key> and <endpoint>/ping)
list($status, $reply) = $worker->answer($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], getallheaders(), file_get_contents('php://input'));
```

What the worker does for you:

* **One row per item** in the outbox: a product changed ten times in a minute is sent once; a change made while it
  is being sent waits for the next send instead of being lost.
* **Full syncs resume**: `start` → pages of 200 with the run id → `finish` (Voikit removes what the run did not send).
  A run that does not finish in one cron tick goes on from its cursor in the next.
* **Refusals are understood**: unreachable / 5xx / 429 → backoff (30 s doubling to an hour); `PAUSED` → waits for a
  heartbeat that says active; `REVOKED` / 401 → stops and shows «disconnected»; `PLAN_FEATURE` → holds an hour;
  `STREAM_DISABLED` → drops that stream; `RUN_NOT_FOUND` → starts the run again; `STREAM_NOT_DECLARED` → sends the
  manifest with the next heartbeat.
* **Heartbeat every five minutes**: the shop's numbers, its last error, its manifest when it changed; takes the
  owner's stream and event switches and the panel's «full sync».
* **Live questions**: signature, 300-second window and a nonce kept 10 minutes, then your `runOperation`.
* `status()` returns everything an admin page shows (state, queue, run progress, last syncs, last error).

The tables: `{prefix}state` (credentials sealed with your `$encrypt`), `{prefix}outbox`, `{prefix}seen`.

### Laravel

`Voikit\Laravel\VoikitServiceProvider` (auto-discovered): set `VOIKIT_ADAPTER` (or `voikit.adapter`), run the
migration, schedule `php artisan voikit:work` every minute. The live questions are at `POST /voikit/{op}` unless you
set `voikit.ops_path` to `null` and route `Voikit\Laravel\OpsController` yourself (with your own middleware).
What a request queued is sent right after its response. Commands: `voikit:pair`, `voikit:work`, `voikit:sync`,
`voikit:status`, `voikit:disconnect`. Credentials are sealed with Laravel's `Crypt`.

Tests: `composer test` (the worker against a fake Voikit, the client over real HTTP against `tests/mock-voikit.php`,
and requests signed exactly as the Voikit server signs them).

Full reference: `https://voikit.com/api/docs` · `https://voikit.ai/api/docs` (Site & store connectors). MIT license.
