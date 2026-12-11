<?php
/**
 * The SDK's own tests, with no framework: php tests/run.php
 * (the worker against a fake Voikit; PdoStore on SQLite when pdo_sqlite is there).
 */

require __DIR__ . '/../src/Connector.php';
spl_autoload_register(function ($class) {
    if (strpos($class, 'Voikit\\') === 0) {
        $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, 7)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use Voikit\Connector;
use Voikit\Contracts\ShopAdapter;
use Voikit\Store\MemoryStore;
use Voikit\Store\PdoStore;
use Voikit\Sync\Worker;
use Voikit\VoikitException;

$failures = 0;
$count = 0;
function check($name, $ok, $detail = '')
{
    global $failures, $count;
    $count++;
    if ($ok) {
        echo "ok   $name\n";
    } else {
        $failures++;
        echo "FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

class FakeShop implements ShopAdapter
{
    public $products = array();
    public $faq = array();
    public $ops = array();
    public $events = array('order.paid', 'cart.abandoned');
    public $failItems = false;

    public function kind() { return 'digilara'; }
    public function siteUrl() { return 'https://shop.example'; }
    public function name() { return 'Shop'; }
    public function platform() { return array('name' => 'digilara', 'version' => '5.1', 'extensions' => array('laravel' => '8.83')); }
    public function endpoint() { return 'https://shop.example/api/voikit'; }
    public function streams() { return array('products', 'faq'); }
    public function ids($stream, $cursor, $limit)
    {
        $all = array_keys($stream === 'products' ? $this->products : $this->faq);
        $from = $cursor === null ? 0 : (int) $cursor;
        $ids = array_slice($all, $from, $limit);
        return array('ids' => array_map('strval', $ids), 'next' => $from + $limit < count($all) ? (string) ($from + $limit) : null);
    }
    public function items($stream, array $ids)
    {
        if ($this->failItems) {
            throw new \RuntimeException('database is down');
        }
        $src = $stream === 'products' ? $this->products : $this->faq;
        $out = array();
        foreach ($ids as $id) {
            $out[$id] = isset($src[$id]) ? $src[$id] : null;
        }
        return $out;
    }
    public function operations() { return array(array('key' => 'order_status', 'title' => 'Order', 'path' => '/ops/order_status', 'params' => array())); }
    public function runOperation($key, array $params, array $context)
    {
        $this->ops[] = array($key, $params, $context);
        return array('ok' => true, 'text' => 'order ' . (isset($params['order_code']) ? $params['order_code'] : '?'));
    }
    public function events() { return $this->events; }
    public function stats() { return array('products' => count($this->products)); }
}

class FakeVoikit
{
    public $calls = array();
    public $fail = array();      // method => VoikitException (thrown once)
    public $heartbeatReply = array('status' => 'active', 'command' => null, 'settings' => array('streams' => array('products' => true, 'faq' => true, 'pages' => true)));
    public $onUpsert = null;
    private $run = 0;

    private function maybeFail($m)
    {
        if (isset($this->fail[$m])) {
            $e = $this->fail[$m];
            unset($this->fail[$m]);
            throw $e;
        }
    }
    public function heartbeat($body) { $this->calls[] = array('heartbeat', $body); $this->maybeFail('heartbeat'); return $this->heartbeatReply; }
    public function start($stream) { $this->maybeFail('start'); $this->run++; $this->calls[] = array('start', $stream); return 'run' . $this->run; }
    public function finish($stream, $runId, $allowEmpty = false) { $this->maybeFail('finish'); $this->calls[] = array('finish', $stream, $runId); return array('deleted' => 2); }
    public function upsert($stream, array $items, $runId = null)
    {
        $this->maybeFail('upsert');
        $this->calls[] = array('upsert', $stream, count($items), $runId, array_map(function ($i) { return $i['id']; }, $items));
        if ($this->onUpsert) {
            call_user_func($this->onUpsert);
        }
        return array('received' => count($items), 'created' => count($items), 'updated' => 0, 'unchanged' => 0, 'deleted' => 0, 'failed' => 0, 'overLimit' => $stream === 'products' ? 1 : 0, 'errors' => array());
    }
    public function remove($stream, array $ids, $runId = null) { $this->maybeFail('remove'); $this->calls[] = array('remove', $stream, $ids); return array('deleted' => count($ids)); }
    public function events(array $events) { $this->maybeFail('events'); $this->calls[] = array('events', $events); return array('received' => count($events), 'accepted' => count($events)); }
    public function disconnect() { $this->calls[] = array('disconnect'); return array('disconnected' => true); }
    public function only($m) { return array_values(array_filter($this->calls, function ($c) use ($m) { return $c[0] === $m; })); }
}

function setup(&$shop, &$voikit, &$store, &$now)
{
    $now = 1800000000;
    $shop = new FakeShop();
    for ($i = 1; $i <= 450; $i++) {
        $shop->products[(string) $i] = array('title' => 'P' . $i, 'price' => $i * 1000, 'status' => 'publish');
    }
    $shop->faq['g1'] = array('question' => 'Q?', 'answer' => 'A.');
    $voikit = new FakeVoikit();
    $store = new MemoryStore(function () use (&$now) { return $now; });
    $v = $voikit;
    $worker = new Worker($shop, $store, function () use ($v) { return $v; }, array(
        'clock' => function () use (&$now) { return $now; },
        'connector' => array('name' => 'digilara-voikit', 'version' => '1.0.0'),
        'pair' => function ($host, $code, $site, $manifest, $name, $kind, $pv) {
            if ($code !== '1234-5678') {
                throw new VoikitException(400, 'INVALID_CODE', 'The pairing code is not valid.');
            }
            $GLOBALS['paired'] = compact('host', 'site', 'manifest', 'name', 'kind', 'pv');
            return array('host' => $host, 'connectorId' => 'c1', 'apiKey' => 'agl_sk_x', 'signingSecret' => 'vsec_secret');
        },
    ));
    return $worker;
}

// ── pairing ─────────────────────────────────────────────────────────────────
$w = setup($shop, $voikit, $store, $now);
try {
    $w->pair('voikit.com', '0000-0000');
    check('a wrong code throws', false);
} catch (VoikitException $e) {
    check('a wrong code throws Voikit\'s reason', $e->errorCode === 'INVALID_CODE' && !$w->connected());
}
$w->pair('voikit.com', '1234-5678');
check('pairing keeps the credentials and the https host', $w->connected() && $w->credentials()['host'] === 'https://voikit.com');
check('pairing says the kind and the manifest', $GLOBALS['paired']['kind'] === 'digilara' && $GLOBALS['paired']['manifest']['endpoint'] === 'https://shop.example/api/voikit'
    && $GLOBALS['paired']['manifest']['streams'] === array('products', 'faq') && $GLOBALS['paired']['manifest']['events'] === array('order.paid', 'cart.abandoned')
    && $GLOBALS['paired']['manifest']['connector']['name'] === 'digilara-voikit' && $GLOBALS['paired']['pv'] === '5.1');
check('pairing asks for a full sync of the shop\'s streams', is_array($store->get('full.products')) && is_array($store->get('full.faq')) && $store->get('full.pages') === null);

// ── a full sync, in one run ────────────────────────────────────────────────
$r = $w->work(50);
$ups = $voikit->only('upsert');
check('heartbeat first, without the manifest it paired with', count($voikit->only('heartbeat')) === 1 && !isset($voikit->only('heartbeat')[0][1]['manifest']) && $voikit->only('heartbeat')[0][1]['stats']['products'] === 450);
check('450 products in batches of 200 with the run id', count($ups) === 4 && $ups[0][2] === 200 && $ups[1][2] === 200 && $ups[2][2] === 50 && $ups[0][3] === 'run1' && $ups[3][1] === 'faq', json_encode(array_map(function ($u) { return array($u[1], $u[2], $u[3]); }, $ups)));
check('each run finished once', count($voikit->only('finish')) === 2 && $store->get('full.products') === null);
$last = $store->get('last_sync.products');
check('the run\'s totals are kept (incl. over the limit)', $last['summary']['created'] === 450 && $last['summary']['overLimit'] === 3 && $last['summary']['deleted'] === 2, json_encode($last['summary']));

// ── a full sync that resumes ───────────────────────────────────────────────
$w = setup($shop, $voikit, $store, $now);
$w->pair('voikit.com', '1234-5678');
$voikit->onUpsert = function () use (&$now) { $now += 30; };   // each batch takes 30 s
$r = $w->work(50);
check('a run stops before its time is up', $r['full']['products'] === 'running' && count($voikit->only('upsert')) === 2 && $store->get('full.products')['cursor'] === '400');
$now += 60;
$r = $w->work(50);
$ups = $voikit->only('upsert');
check('and goes on where it stopped, same run', $r['full']['products'] === 'done' && $ups[2][2] === 50 && $ups[2][3] === 'run1' && count($voikit->only('start')) >= 1 && $voikit->only('start')[0][1] === 'products');
check('the next run is not the same', $store->get('full.products') === null);

// ── changes ─────────────────────────────────────────────────────────────────
$w = setup($shop, $voikit, $store, $now);
$w->pair('voikit.com', '1234-5678');
$w->work(50);
$voikit->calls = array();
$w->changed('products', '5');
$w->changed('products', '5');
$w->changed('products', '9999');      // gone from the shop
$w->changed('pages', '1');            // a stream the shop does not send
check('a change is one row however often it happens', count($store->due('products', 10)) === 2 && $store->due('pages', 10) === array() && $w->queuedThisRequest);
$n = $w->flush(5);
$up = $voikit->only('upsert');
$rm = $voikit->only('remove');
check('flush sends what is there and removes what is gone', $n === 2 && count($up) === 1 && $up[0][4] === array('5') && $up[0][3] === null && $rm[0][2] === array('9999') && $store->due('products', 10) === array());

// a change made while its row was being sent is not lost
$voikit->onUpsert = function () use ($w) { $w->changed('products', '7'); };
$w->changed('products', '7');
$w->flush(5);
check('a change during the send waits for the next send', count($store->due('products', 10)) === 1);
$voikit->onUpsert = null;

// ── refusals ────────────────────────────────────────────────────────────────
$voikit->fail['upsert'] = new VoikitException(0, 'NETWORK', 'Could not reach Voikit');
$w->changed('products', '8');
$w->flush(5);
$rows = $store->outbox["products\0" . '8'];
check('Voikit unreachable: the row waits with a backoff', $rows['attempts'] === 1 && $rows['next_at'] > $now && $store->get('last_error') !== null);
$now += 31;
$w->flush(5);
check('and goes when it is due', !isset($store->outbox["products\0" . '8']) && $store->get('last_error') === null);

$voikit->fail['upsert'] = new VoikitException(409, 'STREAM_DISABLED', 'off');
$w->changed('products', '9');
$w->flush(5);
check('a stream the owner switched off is dropped', $store->due('products', 10) === array());

$voikit->fail['upsert'] = new VoikitException(409, 'PAUSED', 'paused');
$w->changed('products', '10');
$w->flush(5);
check('paused: nothing more until a heartbeat says active', $w->state() === 'paused' && $w->connected() && $w->flush(5) === 0);
$now += 400;
$w->work(50);
check('the heartbeat brings it back', $w->state() === 'active' && $store->due('products', 10) === array());

$voikit->fail['heartbeat'] = new VoikitException(401, 'REVOKED', 'This connector is disconnected.');
$now += 400;
$r = $w->work(50);
check('a revoked key stops everything', $w->state() === 'revoked' && !$w->connected() && $r['stopped'] === 'revoked' && !$w->changed('products', '1'));

$w = setup($shop, $voikit, $store, $now);
$w->pair('voikit.com', '1234-5678');
$voikit->fail['upsert'] = new VoikitException(403, 'PLAN_FEATURE', 'Connectors are not part of this account\'s plan.');
$r = $w->work(50);
check('a plan without connectors holds the work for an hour', $w->status()['holdUntil'] === $now + 3600 && $w->work(50)['stopped'] === 'held');
$now += 400;
$w->heartbeat(true);
check('a heartbeat lifts the hold', $w->status()['holdUntil'] === null);

$w = setup($shop, $voikit, $store, $now);
$w->pair('voikit.com', '1234-5678');
$voikit->fail['upsert'] = new VoikitException(409, 'RUN_NOT_FOUND', 'closed');
$w->work(50);
check('a run Voikit closed starts again', count($voikit->only('start')) >= 2 && $store->get('full.products') === null);

$w = setup($shop, $voikit, $store, $now);
$w->pair('voikit.com', '1234-5678');
$shop->failItems = true;
$w->changed('faq', 'g1');
$w->work(50);
check('the shop failing to read its items is retried, not lost', isset($store->outbox["faq\0g1"]) && $store->outbox["faq\0g1"]['attempts'] === 1);
$shop->failItems = false;

// ── settings from the heartbeat ─────────────────────────────────────────────
$w = setup($shop, $voikit, $store, $now);
$w->pair('voikit.com', '1234-5678');
$voikit->heartbeatReply = array('status' => 'active', 'command' => 'full_sync', 'settings' => array('streams' => array('products' => true, 'faq' => false), 'events' => array('cart.abandoned' => false)));
$w->heartbeat(true);
check('a stream switched off in Voikit is not queued', !$w->changed('faq', 'g1') && $w->changed('products', '1'));
check('an event type switched off is not queued', !$w->event(array('id' => 'cart-1', 'type' => 'cart.abandoned')) && $w->event(array('id' => 'order-1-paid', 'type' => 'order.paid')));
check('an unknown event type is not queued', !$w->event(array('id' => 'x', 'type' => 'order.weird')));
$shop->products['1']['title'] = 'changed';
$voikit->heartbeatReply['settings']['streams']['faq'] = true;
$now += 400;
$w->work(50);
check('the panel\'s «full sync» runs', count($voikit->only('start')) >= 1);
$ev = $voikit->only('events');
check('events go in batches, with occurredAt', count($ev) === 1 && $ev[0][1][0]['id'] === 'order-1-paid' && isset($ev[0][1][0]['occurredAt']) && $store->due('event', 10) === array());

// the manifest goes again when it changed
$voikit->calls = array();
$shop->events = array('order.paid');
$now += 400;
$w->work(50);
$hb = $voikit->only('heartbeat');
check('a changed manifest goes with the heartbeat', isset($hb[0][1]['manifest']) && $hb[0][1]['manifest']['events'] === array('order.paid'));
$now += 400;
$voikit->calls = array();
$w->work(50);
check('and only once', !isset($voikit->only('heartbeat')[0][1]['manifest']));

// ── live questions ──────────────────────────────────────────────────────────
function signed($secret, $path, $body, $ts, $nonce = null)
{
    $nonce = $nonce ?: bin2hex(random_bytes(16));
    $sig = hash_hmac('sha256', 'v1:' . $ts . ':' . $nonce . ':POST:' . $path . ':' . hash('sha256', $body), $secret);
    return array('x-voikit-connector' => array('c1'), 'x-voikit-timestamp' => array((string) $ts), 'x-voikit-nonce' => array($nonce), 'x-voikit-signature' => array('v1=' . $sig));
}
$w = setup($shop, $voikit, $store, $now);
$w->pair('voikit.com', '1234-5678');
$body = json_encode(array('op' => 'order_status', 'params' => array('order_code' => 'DL-1'), 'context' => array('phone' => '+989121234567', 'phoneSource' => 'verified')));
$h = signed('vsec_secret', '/api/voikit/ops/order_status', $body, time());
list($st, $reply) = $w->answer('POST', '/api/voikit/ops/order_status', $h, $body);
check('a signed question reaches the adapter with the context', $st === 200 && $reply['text'] === 'order DL-1' && $shop->ops[0][2]['phone'] === '+989121234567');
list($st, $reply) = $w->answer('POST', '/api/voikit/ops/order_status', $h, $body);
check('the same nonce twice is refused', $st === 401 && $reply['message'] === 'replayed');
list($st, $reply) = $w->answer('POST', '/api/voikit/ops/order_status', signed('wrong', '/api/voikit/ops/order_status', $body, time()), $body);
check('a wrong signature is refused', $st === 401 && $reply['message'] === 'bad_signature');
list($st, $reply) = $w->answer('POST', '/api/voikit/other', signed('vsec_secret', '/api/voikit/ops/order_status', $body, time()), $body);
check('a signature for another path is refused', $st === 401);
$ping = json_encode(array('op' => 'ping'));
list($st, $reply) = $w->answer('POST', '/api/voikit/ping', signed('vsec_secret', '/api/voikit/ping', $ping, time()), $ping);
check('ping answers ok', $st === 200 && $reply['ok'] === true);
$w->disconnect();
list($st) = $w->answer('POST', '/api/voikit/ping', signed('vsec_secret', '/api/voikit/ping', $ping, time()), $ping);
check('disconnected: no answers, Voikit told', $st === 503 && count($voikit->only('disconnect')) === 1 && $w->state() === 'disconnected');

// ── PdoStore ────────────────────────────────────────────────────────────────
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $pdo = new PDO('sqlite::memory:');
    $s = new PdoStore($pdo, 'vk_', array('credentials'), function ($p) { return base64_encode(strrev($p)); }, function ($c) { return strrev(base64_decode($c)); });
    $s->install();
    $s->install();
    $s->set('credentials', array('apiKey' => 'agl_sk_1'));
    $raw = $pdo->query("SELECT v FROM vk_state WHERE k = 'credentials'")->fetchColumn();
    check('pdo: secrets are stored sealed', strpos($raw, 'enc:') === 0 && strpos($raw, 'agl_sk_1') === false && $s->get('credentials')['apiKey'] === 'agl_sk_1');
    $s->set('a', array('x' => 1));
    $s->set('a', array('x' => 2));
    check('pdo: values', $s->get('a')['x'] === 2 && $s->get('none', 'd') === 'd');
    $s->set('a', null);
    check('pdo: null removes', $s->get('a') === null);
    $s->enqueue('products', '1');
    $s->enqueue('products', '1');
    $s->enqueue('products', '2', array('p' => 1));
    $due = $s->due('products', 10);
    check('pdo: one row per ref, seq moves', count($due) === 2 && $due[0]['seq'] === 2 && $due[1]['payload']['p'] === 1);
    $s->enqueue('products', '1');
    $s->done('products', $due);
    check('pdo: done keeps a row marked again', count($s->due('products', 10)) === 1);
    $s->failed('products', $s->due('products', 10), 'boom', time() + 100);
    $c = $s->counts();
    check('pdo: failed waits and counts', $s->due('products', 10) === array() && $c['pending'] === 1 && $c['waiting'] === 1 && $c['lastError'] === 'boom');
    check('pdo: lock', $s->lock('work', 60) && !$s->lock('work', 60));
    $s->unlock('work');
    check('pdo: unlock', $s->lock('work', 60));
    check('pdo: nonces', $s->seen('n1', 600) === false && $s->seen('n1', 600) === true && $s->seen('n2', 600) === false);
    $s->drop();
    check('pdo: drop', $s->counts()['pending'] === 0);
} else {
    echo "skip PdoStore (no pdo_sqlite)\n";
}

echo "\n$count checks, $failures failed\n";
exit($failures ? 1 : 0);
