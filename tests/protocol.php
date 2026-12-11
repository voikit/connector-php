<?php
/**
 * The client over real HTTP (against tests/mock-voikit.php on PHP's own web
 * server), and the shared vectors: requests signed exactly as the Voikit
 * server signs them. php tests/protocol.php
 */

require __DIR__ . '/../src/Connector.php';

use Voikit\Connector;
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
        echo "FAIL $name" . ($detail !== '' ? ' — ' . (is_string($detail) ? $detail : json_encode($detail)) : '') . "\n";
    }
}
/** The code a call fails with ('' when it does not). */
function codeOf($fn, &$e = null)
{
    try {
        $fn();
    } catch (VoikitException $e) {
        return $e->errorCode;
    }
    return '';
}

$V = json_decode(file_get_contents(__DIR__ . '/vectors.json'), true);

// ── vectors: live questions ─────────────────────────────────────────────────
foreach ($V['liveQuestions'] as $q) {
    $r = Connector::verifyRequest($V['secret'], $q['method'], $q['path'], $q['body'], $q['headers'], $V['connectorId'], null, $q['now']);
    check('vector: ' . $q['name'] . ' → ' . $q['expect'], ($r === true ? 'ok' : $r) === $q['expect'], $r);
}
$q = $V['liveQuestions'][0];
$server = array();
foreach ($q['headers'] as $k => $v) {
    $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
}
check('$_SERVER header names are read (no getallheaders)', Connector::verifyRequest($V['secret'], $q['method'], $q['path'], $q['body'], $server + array('REQUEST_METHOD' => 'POST'), $V['connectorId'], null, $q['now']) === true);
$seen = array();
$once = function ($nonce) use (&$seen) {
    if (isset($seen[$nonce])) {
        return true;
    }
    $seen[$nonce] = 1;
    return false;
};
$bad = array_merge($q['headers'], array('X-Voikit-Signature' => 'v1=' . str_repeat('0', 64)));
check('a bad signature does not use up the nonce', Connector::verifyRequest($V['secret'], $q['method'], $q['path'], $q['body'], $bad, null, $once, $q['now']) === 'bad_signature' && !$seen);
check('a nonce is accepted once', Connector::verifyRequest($V['secret'], $q['method'], $q['path'], $q['body'], $q['headers'], null, $once, $q['now']) === true
    && Connector::verifyRequest($V['secret'], $q['method'], $q['path'], $q['body'], $q['headers'], null, $once, $q['now']) === 'replayed');

// ── vectors: webhooks ───────────────────────────────────────────────────────
foreach ($V['webhooks'] as $w) {
    $r = Connector::verifyWebhook($w['secrets'], $w['body'], $w['headers'], 300, $w['now']);
    $got = $r['ok'] ? 'ok' : $r['reason'];
    $same = $got === $w['expect'] && (!$r['ok'] || ($r['event'] === $w['event'] && $r['id'] === $w['id'] && $r['attempt'] === $w['attempt'] && $r['test'] === $w['test']));
    check('webhook vector: ' . $w['name'] . ' → ' . $w['expect'], $same, $r);
}
$w = $V['webhooks'][0];
check('webhook: one secret as a string, $_SERVER names', Connector::verifyWebhook($w['secrets'][0], $w['body'], array('HTTP_X_VOIKIT_SIGNATURE' => $w['headers']['X-Voikit-Signature']), 300, $w['now'])['ok'] === true);
check('webhook: no secret configured is missing, never a pass', Connector::verifyWebhook('', $w['body'], $w['headers'], 300, $w['now']) === array('ok' => false, 'reason' => 'missing'));
foreach ($V['webhooks'] as $x) {
    if ($x['expect'] === 'expired') {
        check('webhook: a wider tolerance', Connector::verifyWebhook($x['secrets'], $x['body'], $x['headers'], 900, $x['now'])['ok'] === true);
    }
}

// ── vectors: phones ─────────────────────────────────────────────────────────
foreach ($V['phones'] as $p) {
    check('samePhone(' . json_encode($p[0], JSON_UNESCAPED_UNICODE) . ', ' . json_encode($p[1], JSON_UNESCAPED_UNICODE) . ')', Connector::samePhone($p[0], $p[1]) === $p[2]);
}

// ── live questions: handleOperation ─────────────────────────────────────────
$secret = 'vsec_live_test';
$cid = '11111111-2222-4333-8444-555555555555';
$nonceN = 0;
$sign = function ($path, $body, $with = null, $connector = null, $at = null) use ($secret, $cid, &$nonceN) {
    $ts = (string) ($at === null ? time() : $at);
    $nonce = substr(hash('sha256', 'n' . (++$nonceN)), 0, 32);
    return array('X-Voikit-Connector' => $connector ?: $cid, 'X-Voikit-Timestamp' => $ts, 'X-Voikit-Nonce' => $nonce,
        'X-Voikit-Signature' => 'v1=' . hash_hmac('sha256', "v1:$ts:$nonce:POST:$path:" . hash('sha256', $body), $with ?: $secret));
};
$orders = array('1042' => array('phone' => '09121234567', 'status' => 'shipped'));
$errors = array();
$ops = array(
    'order_status' => function ($params, $context) use ($orders) {
        $o = isset($params['order_id'], $orders[$params['order_id']]) ? $orders[$params['order_id']] : null;
        if (!$o || !Connector::samePhone($o['phone'], $context['phone'])) {
            return array('ok' => false, 'message' => 'No order with this number and phone.');
        }
        return array('ok' => true, 'data' => array('status' => $o['status']), 'text' => 'Order ' . $params['order_id'] . ': ' . $o['status']);
    },
    'boom' => function () {
        throw new RuntimeException('database is down');
    },
    'wrong_shape' => function () {
        return 'shipped';
    },
);
$ask = function ($path, $payload, $method = 'POST', $headers = null) use ($secret, $cid, $ops, $sign, &$errors) {
    $body = is_string($payload) ? $payload : json_encode($payload);
    return Connector::handleOperation($secret, $cid, $ops, null, $method, $path, $headers ?: $sign($path, $body), $body, function ($e) use (&$errors) {
        $errors[] = $e->getMessage();
    });
};
$ctx = function ($phone, $source = 'verified') {
    return array('phone' => $phone, 'phoneSource' => $source, 'channel' => 'widget', 'language' => 'fa');
};
check('ping', $ask('/voikit/ping', array('op' => 'ping', 'params' => array(), 'context' => $ctx(null, null))) === array(200, array('ok' => true, 'sdk' => Connector::SDK_VERSION)));
check('an answer', $ask('/voikit/ops/order_status', array('op' => 'order_status', 'params' => array('order_id' => '1042'), 'context' => $ctx('+989121234567'))) === array(200, array('ok' => true, 'data' => array('status' => 'shipped'), 'text' => 'Order 1042: shipped')));
check('not found and phone mismatch read the same', $ask('/voikit/ops/order_status', array('op' => 'order_status', 'params' => array('order_id' => '1042'), 'context' => $ctx('+989350000000')))
    === $ask('/voikit/ops/order_status', array('op' => 'order_status', 'params' => array('order_id' => '9'), 'context' => $ctx('+989121234567'))));
check('no context: no phone, no answer', $ask('/voikit/ops/order_status', array('op' => 'order_status', 'params' => array('order_id' => '1042')))[1]['ok'] === false);
check('an unknown operation is a normal no', $ask('/voikit/ops/stock', array('op' => 'stock'))[0] === 200 && $ask('/voikit/ops/stock', array('op' => array('x')))[1]['ok'] === false);
$body = json_encode(array('op' => 'ping'));
check('another secret: 401 bad_signature', $ask('/voikit/ping', $body, 'POST', $sign('/voikit/ping', $body, 'vsec_other')) === array(401, array('ok' => false, 'message' => 'bad_signature')));
check('another connector: wrong_connector', $ask('/voikit/ping', $body, 'POST', $sign('/voikit/ping', $body, null, 'someone-else'))[1]['message'] === 'wrong_connector');
check('the query is part of what is signed', $ask('/voikit/ping?x=1', $body, 'POST', $sign('/voikit/ping', $body))[1]['message'] === 'bad_signature' && $ask('/voikit/ping?x=1', $body)[0] === 200);
check('old: expired', $ask('/voikit/ping', $body, 'POST', $sign('/voikit/ping', $body, null, null, time() - 400))[1]['message'] === 'expired');
check('GET: 405', $ask('/voikit/ping', $body, 'GET')[0] === 405);
check('not JSON: 400', $ask('/voikit/ping', 'not json')[0] === 400);
check('our own error never reaches the caller', $ask('/voikit/ops/boom', array('op' => 'boom')) === array(500, array('ok' => false, 'message' => 'The site could not answer.')) && $errors === array('database is down'));
check('a reply of the wrong shape: 500, told to onError', $ask('/voikit/ops/wrong_shape', array('op' => 'wrong_shape'))[0] === 500 && strpos($errors[1], 'must return') !== false);

// ── the client over real HTTP ───────────────────────────────────────────────
check('SDK_VERSION is semver', (bool) preg_match('/^\d+\.\d+\.\d+$/', Connector::SDK_VERSION));
check('a host without http(s) is refused before any request', codeOf(function () {
    Connector::pair('voikit.com', '1', 'https://a.b', array());
}) === 'BAD_HOST');
check('credentials are required', codeOf(function () {
    new Connector(array('host' => 'https://voikit.com'));
}) === 'NOT_CONNECTED');

$stateFile = tempnam(sys_get_temp_dir(), 'voikit-mock-');
$port = 0;
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
putenv('VOIKIT_MOCK_STATE=' . $stateFile);
$command = (DIRECTORY_SEPARATOR === '\\' ? '' : 'exec ') . escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' ' . escapeshellarg(__DIR__ . '/mock-voikit.php');
$proc = proc_open($command, array(0 => array('pipe', 'r'), 1 => array('file', $null, 'w'), 2 => array('file', $null, 'w')), $pipes, __DIR__);
$host = "http://127.0.0.1:$port";
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(50000);
}
$state = function () use ($stateFile) {
    return json_decode(file_get_contents($stateFile), true);
};
$plant = function (array $change) use ($stateFile) {
    $fp = fopen($stateFile, 'c+');
    flock($fp, LOCK_EX);
    $s = json_decode(stream_get_contents($fp), true);
    foreach ($change as $k => $v) {
        if ($k === 'connector.status') {
            $s['connector']['status'] = $v;
        } elseif ($k === 'events.off') {
            $s['connector']['settings']['events'][$v] = false;
        } else {
            $s[$k] = $v;
        }
    }
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($s));
    flock($fp, LOCK_UN);
    fclose($fp);
};
$last = function () use ($state) {
    $r = $state()['requests'];
    return end($r);
};
$manifest = array(
    'endpoint' => 'https://shop.example.com/voikit',
    'platform' => array('name' => 'my-shop', 'version' => '3.2'),
    'streams' => array('products', 'faq'),
    'events' => array('order.paid', 'cart.abandoned'),
    'operations' => array(array('key' => 'order_status', 'title' => 'Order status', 'path' => '/ops/order_status', 'params' => array(array('name' => 'order_id'), array('name' => 'phone', 'from' => 'context:phone')))),
);
$fast = array('maxRetryDelay' => 0.02);

try {
    $e = null;
    check('a wrong code: INVALID_CODE with the request id, not retried', codeOf(function () use ($host, $manifest) {
        Connector::pair($host, '0000-0000', 'https://shop.example.com', $manifest);
    }, $e) === 'INVALID_CODE' && $e->status === 400 && strpos((string) $e->requestId, 'req_') === 0 && count($state()['requests']) === 1);

    $creds = Connector::pair($host . '/', '۱۲۳۴-۵۶۷۸', 'https://shop.example.com', $manifest, 'My shop');
    $sent = $last()['body'];
    check('pair: Persian digits, kind, versions, trailing slash on host', $creds['host'] === $host && $creds['connectorId'] === 'c0ffee00-1111-4222-8333-444455556666' && $sent['kind'] === 'custom'
        && $sent['manifest']['connector']['name'] === 'voikit-connector-php' && $sent['connectorVersion'] === Connector::SDK_VERSION && $sent['platformVersion'] === '3.2' && strpos($last()['agent'], 'voikit-connector-php/') === 0, $sent);
    check('the code works once', codeOf(function () use ($host, $manifest) {
        Connector::pair($host, '12345678', 'https://shop.example.com', $manifest);
    }) === 'INVALID_CODE');

    $voikit = new Connector($creds, 3, $fast);
    $info = $voikit->info();
    check('info', $info['status'] === 'active' && $info['operations'] === array('order_status'));

    $catalogue = function ($n) {
        for ($i = 1; $i <= $n; $i++) {
            yield array('id' => "p-$i", 'name' => "Product $i", 'price' => 1000 * $i, 'inStock' => $i % 2 === 0);
        }
    };
    $first = $voikit->fullSync('products', $catalogue(450));
    $sizes = array();
    foreach ($state()['requests'] as $r) {
        if (isset($r['body']['action']) && $r['body']['action'] === 'upsert') {
            $sizes[] = count($r['body']['items']);
        }
    }
    check('fullSync: a generator, 200 at a time', $first['received'] === 450 && $first['created'] === 450 && $first['deleted'] === 0 && $sizes === array(200, 200, 50), $first);
    $second = $voikit->fullSync('products', $catalogue(440));
    check('fullSync again: unchanged skipped, what was not sent removed', $second['unchanged'] === 440 && $second['deleted'] === 10 && count($state()['items']['products']) === 440, $second);
    $kept = $voikit->fullSync('products', array());
    check('an empty full sync removes nothing', $kept['deleted'] === 0 && $last()['body']['allowEmpty'] === false);
    check('…unless allowEmpty', $voikit->fullSync('products', array(), true)['deleted'] === 440);

    $voikit->upsert('faq', array(array('id' => 'old', 'question' => 'Old?', 'answer' => 'Yes')));
    $run = $voikit->start('faq');
    $part = $voikit->upsert('faq', array(array('id' => 'q1', 'question' => 'Delivery?', 'answer' => '<p>2 days</p>')), $run);
    check('start / upsert / finish by hand', $part['created'] === 1 && $part['runId'] === $run && $voikit->finish('faq', $run)['deleted'] === 1);
    check('a closed run: RUN_NOT_FOUND', codeOf(function () use ($voikit, $run) {
        $voikit->finish('faq', $run);
    }, $e) === 'RUN_NOT_FOUND' && $e->status === 409);

    $voikit->upsert('products', array(array('id' => 'a', 'name' => 'A', 'price' => 1), array('id' => 'b', 'name' => 'B', 'price' => 2)));
    $plant(array('productLimit' => 3));
    $r = $voikit->upsert('products', array('x' => array('id' => 'a', 'name' => 'A', 'price' => 1), array('id' => 'b', 'name' => 'B', 'price' => 3), array('id' => 'c', 'name' => 'C', 'visible' => false),
        array('id' => 'bad id!', 'name' => 'X'), array('id' => 'd', 'name' => 'D'), array('id' => 'e', 'name' => 'E')));
    $plant(array('productLimit' => -1));
    check('upsert: unchanged, updated, bad id, created, over the plan (string keys still go out as a list)', array($r['unchanged'], $r['updated'], $r['failed'], $r['created'], $r['overLimit']) === array(1, 1, 1, 1, 1) && $r['errors'][0]['id'] === 'bad id!', $r);

    $before = count($state()['requests']);
    $r = $voikit->remove('products', array_merge(array('a'), range(0, 1499)));
    $sizes = array();
    foreach (array_slice($state()['requests'], $before) as $x) {
        $sizes[] = count($x['body']['ids']);
    }
    check('remove: numbers too, 1000 at a time', $r['deleted'] === 1 && $sizes === array(1000, 501) && is_string($last()['body']['ids'][0]));
    check('a stream the manifest does not list', codeOf(function () use ($voikit) {
        $voikit->upsert('pages', array(array('id' => '1', 'title' => 'About', 'content' => '…')));
    }) === 'STREAM_NOT_DECLARED');

    $events = array();
    for ($i = 0; $i < 150; $i++) {
        $events[] = array('id' => "order-$i-paid", 'type' => 'order.paid', 'occurredAt' => '2026-12-01T09:30:00Z', 'customer' => array('phone' => '09121234567', 'name' => 'سارا'), 'data' => array('orderCode' => "DLC-$i", 'total' => 1850000, 'currency' => 'IRT'));
    }
    $before = count($state()['requests']);
    $first = $voikit->events($events);
    $sizes = array();
    foreach (array_slice($state()['requests'], $before) as $x) {
        $sizes[] = count($x['body']['events']);
    }
    check('events: 100 at a time, Persian text intact', array($first['received'], $first['accepted'], $first['duplicate']) === array(150, 150, 0) && $sizes === array(100, 50) && $state()['events']['order-0-paid']['customer']['name'] === 'سارا', $first);
    $again = $voikit->events(array_merge(array_slice($events, 0, 5), array(array('id' => 'x', 'type' => 'order.refunded', 'customer' => array('phone' => '09121234567')), array('id' => 'cart-9', 'type' => 'cart.abandoned', 'customer' => array('phone' => '123')))));
    check('events: the same id acted on once, bad ones reported', array($again['duplicate'], $again['failed'], $again['skipped']) === array(5, 1, 1) && $again['errors'][0]['code'] === 'INVALID_EVENT', $again);

    $plant(array('command' => 'full_sync', 'events.off' => 'cart.abandoned'));
    $hb = $voikit->heartbeat(array('stats' => array('products' => 420)));
    check('heartbeat: version, a command handed over once, the owner\'s switches', $hb['command'] === 'full_sync' && $hb['status'] === 'active' && $hb['settings']['events']['cart.abandoned'] === false
        && $last()['body'] === array('connectorVersion' => Connector::SDK_VERSION, 'stats' => array('products' => 420)) && $voikit->heartbeat()['command'] === null, $hb);

    $plant(array('failNext' => array(array('status' => 429, 'retryAfter' => 30), array('status' => 503), array('status' => 502, 'html' => true))));
    $t = microtime(true);
    check('429 and 5xx are retried; Retry-After never longer than maxRetryDelay', $voikit->info()['status'] === 'active' && microtime(true) - $t < 2);
    $plant(array('failNext' => array(array('status' => 429, 'retryAfter' => 7), array('status' => 429, 'retryAfter' => 7))));
    check('after the last try: status, code, retryAfter', codeOf(function () use ($creds) {
        (new Connector($creds, 1, array('maxRetryDelay' => 0.01)))->info();
    }, $e) === 'RATE_LIMIT_EXCEEDED' && $e->status === 429 && $e->retryAfter === 7);
    $plant(array('failNext' => array(array('status' => 502, 'html' => true))));
    check('a gateway\'s HTML error page: HTTP_502', codeOf(function () use ($creds) {
        (new Connector($creds, 0))->info();
    }, $e) === 'HTTP_502' && $e->status === 502);
    $plant(array('failNext' => array(array('hang' => true))));
    $t = microtime(true);
    check('a Voikit that never answers: TIMEOUT', codeOf(function () use ($creds) {
        (new Connector($creds, 0, array('timeout' => 1)))->info();
    }, $e) === 'TIMEOUT' && $e->status === 0 && microtime(true) - $t < 2.5);
    check('an unreachable host: NETWORK', codeOf(function () use ($creds) {
        (new Connector(array('host' => 'http://127.0.0.1:1') + $creds, 1, array('maxRetryDelay' => 0.01)))->info();
    }, $e) === 'NETWORK' && $e->status === 0);

    $plant(array('connector.status' => 'paused'));
    check('paused: PAUSED, and the heartbeat says so', codeOf(function () use ($voikit) {
        $voikit->upsert('products', array(array('id' => 'z', 'name' => 'Z')));
    }, $e) === 'PAUSED' && $e->status === 409 && $voikit->heartbeat()['status'] === 'paused');
    $plant(array('connector.status' => 'active'));
    check('another key: INVALID_API_KEY', codeOf(function () use ($creds) {
        (new Connector(array('apiKey' => 'agl_sk_other') + $creds, 0))->info();
    }) === 'INVALID_API_KEY');
    check('disconnect, then REVOKED', $voikit->disconnect() === array('disconnected' => true) && codeOf(function () use ($voikit) {
        $voikit->info();
    }, $e) === 'REVOKED' && $e->status === 401);
} finally {
    proc_terminate($proc);
    proc_close($proc);
    @unlink($stateFile);
}

echo "\n$count checks, $failures failed\n";
exit($failures ? 1 : 0);
