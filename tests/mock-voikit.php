<?php
/**
 * A small Voikit for the tests, served by PHP's own web server
 * (php -S 127.0.0.1:PORT tests/mock-voikit.php): the connector routes of
 * /api/v1 with the same envelope, codes and rules as the real server. Its
 * state lives in the JSON file named by VOIKIT_MOCK_STATE, so the test can
 * read what arrived and plant faults.
 */
$file = getenv('VOIKIT_MOCK_STATE');
$fp = fopen($file, 'c+');
flock($fp, LOCK_EX);
$state = json_decode(stream_get_contents($fp) ?: 'null', true);
if (!is_array($state)) {
    $state = array('codeUsed' => false, 'connector' => null, 'items' => array('products' => array(), 'faq' => array(), 'pages' => array()), 'run' => null, 'events' => array(), 'command' => null, 'requests' => array(), 'failNext' => array(), 'productLimit' => -1);
}
$save = function () use (&$state, $fp) {
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($state));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
};
$raw = (string) file_get_contents('php://input');
$body = $raw === '' ? array() : json_decode($raw, true);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$state['requests'][] = array('method' => $method, 'path' => $path, 'auth' => isset($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '', 'agent' => isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '', 'body' => $body);
$n = count($state['requests']);

$send = function ($status, array $payload, array $headers = array()) use ($save, $n) {
    $save();
    http_response_code($status);
    header('Content-Type: application/json');
    foreach ($headers as $h) {
        header($h);
    }
    echo json_encode($payload + array('meta' => array('requestId' => 'req_' . $n, 'timestamp' => gmdate('c'))));
    exit;
};
$ok = function ($data, $status = 200) use ($send) {
    $send($status, array('success' => true, 'data' => $data));
};
$err = function ($status, $code, $message, array $headers = array()) use ($send) {
    $send($status, array('success' => false, 'error' => array('code' => $code, 'message' => $message)), $headers);
};
$digits = function ($v) {
    return preg_replace('/[^0-9]/', '', strtr((string) $v, array('۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9')));
};
$view = function (array $c) {
    $ops = array();
    foreach (isset($c['manifest']['operations']) ? $c['manifest']['operations'] : array() as $o) {
        $ops[] = $o['key'];
    }
    return array('id' => $c['id'], 'name' => $c['name'], 'kind' => $c['kind'], 'siteUrl' => $c['siteUrl'], 'status' => $c['status'], 'settings' => $c['settings'], 'folderId' => null, 'operations' => $ops, 'lastSyncAt' => null);
};
$ID = '/^[\w.:\-\/@]{1,120}$/';
$TYPES = array('order.created', 'order.paid', 'order.shipped', 'order.delivered', 'order.cancelled', 'cart.abandoned', 'customer.created');

if ($state['failNext']) {
    $fault = array_shift($state['failNext']);
    if (!empty($fault['hang'])) {
        $save();
        sleep(3);
        exit;
    }
    if (!empty($fault['html'])) {
        $save();
        http_response_code($fault['status']);
        header('Content-Type: text/html');
        echo '<html>Bad gateway</html>';
        exit;
    }
    $err($fault['status'], $fault['status'] === 429 ? 'RATE_LIMIT_EXCEEDED' : 'INTERNAL_ERROR', 'injected', isset($fault['retryAfter']) ? array('Retry-After: ' . $fault['retryAfter']) : array());
}

if ($method === 'POST' && $path === '/api/v1/connectors/pair') {
    if ($digits(isset($body['code']) ? $body['code'] : '') !== '12345678' || $state['codeUsed']) {
        $err(400, 'INVALID_CODE', 'The pairing code is not valid or has expired.');
    }
    $site = parse_url((string) (isset($body['siteUrl']) ? $body['siteUrl'] : ''));
    if (empty($site['host'])) {
        $err(422, 'BAD_MANIFEST', 'siteUrl: Site address is not a valid URL.');
    }
    $m = isset($body['manifest']) && is_array($body['manifest']) ? $body['manifest'] : array();
    if (!empty($m['endpoint']) && parse_url($m['endpoint'], PHP_URL_HOST) !== $site['host']) {
        $err(422, 'BAD_MANIFEST', 'endpoint: The operations endpoint must be on the same host as the site.');
    }
    $events = array();
    foreach (isset($m['events']) ? $m['events'] : array() as $e) {
        $events[$e] = true;
    }
    $state['codeUsed'] = true;
    $state['connector'] = array(
        'id' => 'c0ffee00-1111-4222-8333-444455556666', 'apiKey' => 'agl_sk_mock_key', 'signingSecret' => 'vsec_mock_secret', 'manifest' => $m, 'status' => 'active',
        'kind' => in_array(isset($body['kind']) ? $body['kind'] : '', array('wordpress', 'digilara', 'custom'), true) ? $body['kind'] : 'custom',
        'name' => !empty($body['name']) ? $body['name'] : $site['host'], 'siteUrl' => $site['scheme'] . '://' . $site['host'],
        'settings' => array('streams' => array('products' => true, 'faq' => true, 'pages' => true), 'events' => (object) $events),
        'pairBody' => $body,
    );
    $c = $state['connector'];
    $ok(array('connector' => $view($c), 'credentials' => array('apiKey' => $c['apiKey'], 'signingSecret' => $c['signingSecret']), 'endpoints' => array('self' => '/api/v1/connectors/' . $c['id'])), 201);
}

if (!preg_match('#^/api/v1/connectors/([^/]+)(/[a-z]+)?$#', $path, $mm)) {
    $err(404, 'NOT_FOUND', 'Not found.');
}
$c = &$state['connector'];
$auth = isset($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '';
if (strpos($auth, 'Bearer ') !== 0) {
    $err(401, 'UNAUTHORIZED', 'API key is required.');
}
if (!$c || substr($auth, 7) !== $c['apiKey']) {
    $err(401, 'INVALID_API_KEY', 'Invalid or expired API key.');
}
if (rawurldecode($mm[1]) !== $c['id']) {
    $err(404, 'NOT_FOUND', 'No connector with this id for this key.');
}
if ($c['status'] === 'revoked') {
    $err(401, 'REVOKED', 'This connector was disconnected in Voikit. Pair it again.');
}
if (!is_array($body)) {
    $err(400, 'VALIDATION_ERROR', 'Body is not JSON.');
}
$action = isset($mm[2]) ? $mm[2] : '';

if ($method === 'GET' && $action === '') {
    $ok($view($c));
}
if ($method === 'POST' && $action === '/heartbeat') {
    if (!empty($body['manifest'])) {
        $c['manifest'] = $body['manifest'];
    }
    $c['lastHeartbeat'] = $body;
    $command = $state['command'];
    $state['command'] = null;
    $ok(array('status' => $c['status'] === 'paused' ? 'paused' : 'active', 'command' => $command, 'settings' => $c['settings'], 'serverTime' => gmdate('c')));
}
if ($method === 'POST' && $action === '/disconnect') {
    $c['status'] = 'revoked';
    $ok(array('disconnected' => true));
}
if ($method === 'POST' && $action === '/events') {
    if ($c['status'] === 'paused') {
        $err(409, 'PAUSED', 'The owner paused this connector in Voikit.');
    }
    if (!isset($body['events']) || !is_array($body['events'])) {
        $err(400, 'VALIDATION_ERROR', 'Send { events: [...] }.');
    }
    if (count($body['events']) > 100) {
        $err(413, 'TOO_MANY', 'At most 100 events per request.');
    }
    $out = array('received' => count($body['events']), 'accepted' => 0, 'duplicate' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => array());
    foreach ($body['events'] as $e) {
        $id = isset($e['id']) && is_string($e['id']) ? $e['id'] : null;
        $type = isset($e['type']) ? $e['type'] : '';
        if ($id === null || !preg_match($ID, $id) || !in_array($type, $TYPES, true)) {
            $out['failed']++;
            $out['errors'][] = array('id' => $id, 'code' => 'INVALID_EVENT', 'message' => 'type: Unknown event type.');
        } elseif (isset($state['events'][$id])) {
            $out['duplicate']++;
        } elseif ((isset($c['settings']['events'][$type]) && $c['settings']['events'][$type] === false) || strlen($digits(isset($e['customer']['phone']) ? $e['customer']['phone'] : '')) < 10) {
            $state['events'][$id] = $e;
            $out['skipped']++;
        } else {
            $state['events'][$id] = $e;
            $out['accepted']++;
        }
    }
    $ok($out);
}
if ($method === 'POST' && $action === '/sync') {
    $stream = isset($body['stream']) ? $body['stream'] : '';
    $act = isset($body['action']) ? $body['action'] : '';
    if (!in_array($stream, array('products', 'faq', 'pages'), true)) {
        $err(400, 'BAD_STREAM', 'stream must be one of: products, faq, pages.');
    }
    if (!in_array($act, array('upsert', 'delete', 'start', 'finish'), true)) {
        $err(400, 'BAD_ACTION', 'action must be upsert, delete, start or finish.');
    }
    if ($c['status'] === 'paused') {
        $err(409, 'PAUSED', 'The owner paused this connector in Voikit.');
    }
    if (isset($c['manifest']['streams']) && !in_array($stream, $c['manifest']['streams'], true)) {
        $err(409, 'STREAM_NOT_DECLARED', 'The manifest does not list "' . $stream . '".');
    }
    $s = array('runId' => null, 'received' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0, 'failed' => 0, 'overLimit' => 0, 'errors' => array());
    $store = &$state['items'][$stream];
    $runId = isset($body['runId']) ? $body['runId'] : null;
    $open = $state['run'] && $state['run']['id'] === $runId && $state['run']['stream'] === $stream;
    if ($act === 'start') {
        $state['run'] = array('id' => 'run_' . $n, 'stream' => $stream, 'seen' => array(), 'received' => 0);
        $s['runId'] = $state['run']['id'];
        $ok($s);
    }
    if ($act === 'finish') {
        if (!$open) {
            $err(409, 'RUN_NOT_FOUND', 'This full sync run is not open.');
        }
        if ($state['run']['received'] > 0 || (isset($body['allowEmpty']) && $body['allowEmpty'] === true)) {
            foreach (array_keys($store) as $id) {
                if (!isset($state['run']['seen'][$id])) {
                    unset($store[$id]);
                    $s['deleted']++;
                }
            }
        }
        $s['runId'] = $state['run']['id'];
        $state['run'] = null;
        $ok($s);
    }
    if ($act === 'delete') {
        $ids = isset($body['ids']) && is_array($body['ids']) ? array_slice($body['ids'], 0, 1000) : array();
        if (!$ids) {
            $err(400, 'EMPTY', 'ids is empty.');
        }
        foreach ($ids as $id) {
            if (isset($store[(string) $id])) {
                unset($store[(string) $id]);
                $s['deleted']++;
            }
        }
        $ok($s);
    }
    $items = isset($body['items']) && is_array($body['items']) ? $body['items'] : array();
    if (!$items) {
        $err(400, 'EMPTY', 'items is empty.');
    }
    if (count($items) > 200) {
        $err(413, 'TOO_MANY', 'At most 200 items per request.');
    }
    if ($runId && !$open) {
        $err(409, 'RUN_NOT_FOUND', 'This full sync run is not open.');
    }
    $s['received'] = count($items);
    if ($open) {
        $state['run']['received'] += count($items);
    }
    foreach ($items as $it) {
        $id = isset($it['id']) ? (string) $it['id'] : '';
        if (!preg_match($ID, $id)) {
            $s['failed']++;
            $s['errors'][] = array('id' => substr($id, 0, 40), 'error' => 'Item id is not valid.');
            continue;
        }
        if ($open) {
            $state['run']['seen'][$id] = 1;
        }
        if ((!empty($it['status']) && !in_array($it['status'], array('publish', 'active'), true)) || (isset($it['visible']) && $it['visible'] === false)) {
            if (isset($store[$id])) {
                unset($store[$id]);
                $s['deleted']++;
            }
            continue;
        }
        $text = md5(json_encode($it));
        if (!isset($store[$id])) {
            if ($stream === 'products' && $state['productLimit'] >= 0 && count($store) >= $state['productLimit']) {
                $s['overLimit']++;
                continue;
            }
            $store[$id] = $text;
            $s['created']++;
        } elseif ($store[$id] === $text) {
            $s['unchanged']++;
        } else {
            $store[$id] = $text;
            $s['updated']++;
        }
    }
    $s['runId'] = $open ? $runId : null;
    $ok($s);
}
$err(404, 'NOT_FOUND', 'Not found.');
