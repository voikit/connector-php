<?php
/**
 * voikit/connector — connect any store, CMS, CRM or in-house system to Voikit.
 *
 *   Connector::pair()            one-time code from the Voikit panel -> credentials
 *   new Connector($credentials)  sync products / FAQ / pages, store events,
 *                                heartbeat, disconnect
 *   Connector::verifyRequest()   check a live question really comes from Voikit
 *   Connector::handleOperation() verify + dispatch a live question
 *   Connector::verifyWebhook()   check a Voikit webhook (call ended, booking, CRM…)
 *
 * For a shop that should stay in step on its own (a queue, a worker, a full
 * sync that resumes, a Laravel bridge) see Voikit\Sync\Worker.
 *
 * PHP 7.2+ with ext-curl and ext-json. The protocol is in the Voikit API
 * reference (/api/docs, "Site & store connectors").
 */

namespace Voikit;

// Without Composer (require 'src/Connector.php'): the exception comes along.
if (!class_exists(VoikitException::class, false) && is_file(__DIR__ . '/VoikitException.php')) {
    require_once __DIR__ . '/VoikitException.php';
}

class Connector
{
    const SDK_VERSION = '1.2.0'; // x-release-please-version
    /** Items in one sync request, ids in one delete request, store events in one request. */
    const SYNC_BATCH_MAX = 200;
    const DELETE_BATCH_MAX = 1000;
    const EVENTS_BATCH_MAX = 100;
    /** Seconds a signed request stays valid. */
    const SIGNATURE_WINDOW_SECONDS = 300;
    const STREAMS = array('products', 'faq', 'pages');
    /** How the Voikit panel shows the connection. */
    const KINDS = array('wordpress', 'digilara', 'custom');
    /** What a store may tell the account's CRM. */
    const EVENT_TYPES = array('order.created', 'order.paid', 'order.shipped', 'order.delivered', 'order.cancelled', 'cart.abandoned', 'customer.created');

    /** @var array host, connectorId, apiKey, signingSecret */
    private $c;
    private $retries;
    private $timeout;
    private $maxRetryDelay;

    /**
     * $credentials: what pair() returned (host, connectorId, apiKey, signingSecret).
     * $retries: extra tries after a network error, 429 or 5xx.
     * $options: timeout (seconds per request, default 30), maxRetryDelay (the longest wait between tries, default 60).
     */
    public function __construct(array $credentials, $retries = 3, array $options = array())
    {
        if (empty($credentials['host']) || empty($credentials['connectorId']) || empty($credentials['apiKey'])) {
            throw new VoikitException(0, 'NOT_CONNECTED', 'Credentials are missing (host, connectorId, apiKey, signingSecret): pair() first.');
        }
        $credentials['host'] = self::checkHost($credentials['host']);
        $this->c = $credentials;
        $this->retries = max(0, (int) $retries);
        $this->timeout = isset($options['timeout']) ? max(1, (int) $options['timeout']) : 30;
        $this->maxRetryDelay = isset($options['maxRetryDelay']) ? max(0, (float) $options['maxRetryDelay']) : 60.0;
    }

    private static function checkHost($host)
    {
        $h = rtrim(trim((string) $host), '/');
        if (!preg_match('#^https?://[^\s/]+#i', $h)) {
            throw new VoikitException(0, 'BAD_HOST', 'host must be your Voikit address, e.g. "https://voikit.com".');
        }
        return $h;
    }

    private static function call($method, $url, $body, array $headers, $retries, $timeout = 30, $maxRetryDelay = 60.0)
    {
        $attempt = 0;
        while (true) {
            $backoff = min($maxRetryDelay, 0.5 * pow(2, $attempt));
            $retryAfter = null;
            $ch = curl_init($url);
            $h = array_merge(array('Accept: application/json', 'Content-Type: application/json', 'User-Agent: voikit-connector-php/' . self::SDK_VERSION), $headers);
            curl_setopt_array($ch, array(
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $h,
                CURLOPT_TIMEOUT => (int) $timeout,
                CURLOPT_CONNECTTIMEOUT => min(10, (int) $timeout),
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$retryAfter) {
                    if (stripos($line, 'Retry-After:') === 0) {
                        $v = trim(substr($line, 12));
                        if (ctype_digit($v)) {
                            $retryAfter = (int) $v;
                        }
                    }
                    return strlen($line);
                },
            ));
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            $text = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            curl_close($ch);
            if ($text === false) {
                if ($attempt < $retries) {
                    usleep((int) ($backoff * 1000000));
                    $attempt++;
                    continue;
                }
                if ($errno === 28) { // CURLE_OPERATION_TIMEDOUT
                    throw new VoikitException(0, 'TIMEOUT', 'Voikit did not answer in ' . (int) $timeout . ' seconds.');
                }
                throw new VoikitException(0, 'NETWORK', 'Could not reach Voikit: ' . $err);
            }
            $json = json_decode($text, true);
            $ok = $status >= 200 && $status < 300;
            if ($ok && is_array($json) && isset($json['success']) && $json['success'] === true) {
                return isset($json['data']) ? $json['data'] : null;
            }
            if (($status === 429 || $status >= 500) && $attempt < $retries) {
                usleep((int) (($retryAfter ? min($maxRetryDelay, $retryAfter) : $backoff) * 1000000));
                $attempt++;
                continue;
            }
            $error = is_array($json) && isset($json['error']) && is_array($json['error']) ? $json['error'] : array();
            throw new VoikitException(
                $status,
                isset($error['code']) ? $error['code'] : ($ok ? 'BAD_RESPONSE' : 'HTTP_' . $status),
                isset($error['message']) ? $error['message'] : ($ok ? 'Voikit sent an unexpected reply.' : 'Voikit answered HTTP ' . $status),
                $retryAfter,
                is_array($json) && isset($json['meta']['requestId']) ? $json['meta']['requestId'] : null,
                isset($error['details']) ? $error['details'] : null
            );
        }
    }

    /**
     * Exchanges the owner's pairing code for this connector's credentials (shown once — store them encrypted).
     * $kind: wordpress | digilara | custom (how the Voikit panel shows the connection).
     */
    public static function pair($host, $code, $siteUrl, array $manifest, $name = null, $kind = 'custom', $platformVersion = null, $timeout = 30)
    {
        $host = self::checkHost($host);
        $manifest = array_merge(array('connector' => array('name' => 'voikit-connector-php', 'version' => self::SDK_VERSION)), $manifest);
        if ($platformVersion === null && isset($manifest['platform']['version'])) {
            $platformVersion = $manifest['platform']['version'];
        }
        // Never retried: the code is single use.
        $d = self::call('POST', $host . '/api/v1/connectors/pair', array(
            'code' => (string) $code,
            'siteUrl' => $siteUrl,
            'name' => $name,
            'kind' => in_array($kind, self::KINDS, true) ? $kind : 'custom',
            'manifest' => $manifest,
            'connectorVersion' => isset($manifest['connector']['version']) ? (string) $manifest['connector']['version'] : self::SDK_VERSION,
            'platformVersion' => $platformVersion !== null ? (string) $platformVersion : PHP_VERSION,
        ), array(), 0, $timeout);
        if (!isset($d['connector']['id'], $d['credentials']['apiKey'], $d['credentials']['signingSecret'])) {
            throw new VoikitException(200, 'BAD_RESPONSE', "Voikit's pairing reply had no credentials.");
        }
        return array('host' => $host, 'connectorId' => (string) $d['connector']['id'], 'apiKey' => (string) $d['credentials']['apiKey'], 'signingSecret' => (string) $d['credentials']['signingSecret']);
    }

    private function request($method, $suffix, $body = null)
    {
        $url = $this->c['host'] . '/api/v1/connectors/' . rawurlencode($this->c['connectorId']) . $suffix;
        return self::call($method, $url, $body, array('Authorization: Bearer ' . $this->c['apiKey']), $this->retries, $this->timeout, $this->maxRetryDelay);
    }

    /** The connector as Voikit sees it (status and the owner's settings). */
    public function info()
    {
        return $this->request('GET', '');
    }

    /**
     * Call every few minutes; send 'manifest' when it changed. Act on
     * ['command'] === 'full_sync' (handed over once) and on ['settings']
     * (the owner's stream and event switches).
     */
    public function heartbeat(array $body = array())
    {
        return $this->request('POST', '/heartbeat', array_merge(array('connectorVersion' => self::SDK_VERSION), $body));
    }

    private static function emptySummary($runId = null)
    {
        return array('runId' => $runId, 'received' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0, 'failed' => 0, 'overLimit' => 0, 'errors' => array());
    }

    private static function add(array &$t, array $s)
    {
        foreach (array('received', 'created', 'updated', 'unchanged', 'deleted', 'failed', 'overLimit') as $k) {
            $t[$k] += isset($s[$k]) ? (int) $s[$k] : 0;
        }
        foreach (isset($s['errors']) ? $s['errors'] : array() as $e) {
            if (count($t['errors']) < 50) {
                $t['errors'][] = $e;
            }
        }
    }

    /** Adds or updates items (any number; sent 200 at a time). Unchanged items are skipped by Voikit. */
    public function upsert($stream, array $items, $runId = null)
    {
        $t = self::emptySummary($runId);
        foreach (array_chunk(array_values($items), self::SYNC_BATCH_MAX) as $chunk) {
            $body = array('stream' => $stream, 'action' => 'upsert', 'items' => $chunk);
            if ($runId) {
                $body['runId'] = $runId;
            }
            self::add($t, $this->request('POST', '/sync', $body));
        }
        return $t;
    }

    /** Removes items by your ids (any number; sent 1000 at a time). */
    public function remove($stream, array $ids, $runId = null)
    {
        $t = self::emptySummary($runId);
        foreach (array_chunk(array_map('strval', $ids), self::DELETE_BATCH_MAX) as $chunk) {
            $body = array('stream' => $stream, 'action' => 'delete', 'ids' => $chunk);
            if ($runId) {
                $body['runId'] = $runId;
            }
            self::add($t, $this->request('POST', '/sync', $body));
        }
        return $t;
    }

    /** Opens a full sync of one stream; returns its runId (send upserts with it, then finish()). */
    public function start($stream)
    {
        $start = $this->request('POST', '/sync', array('stream' => $stream, 'action' => 'start'));
        if (empty($start['runId'])) {
            throw new VoikitException(200, 'BAD_RESPONSE', 'Voikit did not return a runId.');
        }
        return (string) $start['runId'];
    }

    /** Closes a full sync: Voikit removes what the run did not send (never on an empty run unless $allowEmpty). */
    public function finish($stream, $runId, $allowEmpty = false)
    {
        return $this->request('POST', '/sync', array('stream' => $stream, 'action' => 'finish', 'runId' => $runId, 'allowEmpty' => (bool) $allowEmpty));
    }

    /**
     * The store's events for the account's CRM (order paid, cart abandoned…), each
     * {id, type, occurredAt, customer: {phone, name}, data}. The same id twice is
     * acted on once. Returns {received, accepted, duplicate, skipped, failed, errors}.
     */
    public function events(array $events)
    {
        $t = array('received' => 0, 'accepted' => 0, 'duplicate' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => array());
        foreach (array_chunk(array_values($events), self::EVENTS_BATCH_MAX) as $chunk) {
            $r = $this->request('POST', '/events', array('events' => $chunk));
            foreach (array('received', 'accepted', 'duplicate', 'skipped', 'failed') as $k) {
                $t[$k] += isset($r[$k]) ? (int) $r[$k] : 0;
            }
            foreach (isset($r['errors']) ? $r['errors'] : array() as $e) {
                if (count($t['errors']) < 50) {
                    $t['errors'][] = $e;
                }
            }
        }
        return $t;
    }

    /** Sends a whole stream (array or any iterable/generator); Voikit removes what was not sent. */
    public function fullSync($stream, $items, $allowEmpty = false)
    {
        $runId = $this->start($stream);
        $t = self::emptySummary($runId);
        $batch = array();
        foreach ($items as $item) {
            $batch[] = $item;
            if (count($batch) === self::SYNC_BATCH_MAX) {
                self::add($t, $this->request('POST', '/sync', array('stream' => $stream, 'action' => 'upsert', 'runId' => $runId, 'items' => $batch)));
                $batch = array();
            }
        }
        if ($batch) {
            self::add($t, $this->request('POST', '/sync', array('stream' => $stream, 'action' => 'upsert', 'runId' => $runId, 'items' => $batch)));
        }
        $end = $this->finish($stream, $runId, $allowEmpty && $t['received'] === 0);
        $t['deleted'] += isset($end['deleted']) ? (int) $end['deleted'] : 0;
        return $t;
    }

    /** Disconnects from your side; what was synced stays in Voikit as ordinary items. */
    public function disconnect()
    {
        return $this->request('POST', '/disconnect', array());
    }

    // ── live questions: Voikit -> you ───────────────────────────────────────

    /** Case-insensitive; also reads $_SERVER names (HTTP_X_VOIKIT_NONCE) where getallheaders() does not exist. */
    private static function header(array $headers, $name)
    {
        foreach ($headers as $k => $v) {
            $key = strtolower(str_replace('_', '-', (string) $k));
            if ($key === $name || $key === 'http-' . $name) {
                return is_array($v) ? (string) reset($v) : (string) $v;
            }
        }
        return '';
    }

    /**
     * Checks a live question. $path is the path with its query string
     * ($_SERVER['REQUEST_URI']) and $body the raw body (php://input).
     * $seenNonce(string $nonce): bool returns true when the nonce was already seen
     * (store nonces for 10 minutes: APCu, Redis, your database).
     * Returns true or the reason it failed.
     */
    public static function verifyRequest($secret, $method, $path, $body, array $headers, $connectorId = null, $seenNonce = null, $now = null)
    {
        $ts = self::header($headers, 'x-voikit-timestamp');
        $nonce = self::header($headers, 'x-voikit-nonce');
        $sig = self::header($headers, 'x-voikit-signature');
        if (!preg_match('/^[0-9]{1,12}$/', $ts) || !preg_match('/^[a-f0-9]{16,64}$/', $nonce) || strpos($sig, 'v1=') !== 0) {
            return 'missing';
        }
        if ($connectorId !== null && !hash_equals((string) $connectorId, self::header($headers, 'x-voikit-connector'))) {
            return 'wrong_connector';
        }
        if (abs(($now === null ? time() : $now) - (int) $ts) > self::SIGNATURE_WINDOW_SECONDS) {
            return 'expired';
        }
        $want = hash_hmac('sha256', 'v1:' . $ts . ':' . $nonce . ':' . strtoupper($method) . ':' . $path . ':' . hash('sha256', (string) $body), (string) $secret);
        if (!hash_equals($want, substr($sig, 3))) {
            return 'bad_signature';
        }
        if ($seenNonce !== null && call_user_func($seenNonce, $nonce)) {
            return 'replayed';
        }
        return true;
    }

    /** Last 10 digits equal (09…, +98…, 0098… and Persian digits all compare). */
    public static function samePhone($a, $b)
    {
        $map = array('۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9');
        $x = preg_replace('/\D+/', '', strtr((string) $a, $map));
        $y = preg_replace('/\D+/', '', strtr((string) $b, $map));
        return strlen($x) >= 10 && strlen($y) >= 10 && substr($x, -10) === substr($y, -10);
    }

    /**
     * Verifies and answers one live question; returns array($httpStatus, $replyArray).
     * $operations maps a key to function(array $params, array $context): array
     * (['ok' => true, 'data' => …, 'text' => '…'] or ['ok' => false, 'message' => '…']).
     * Without the last arguments it reads the current request ($_SERVER, php://input, getallheaders()).
     * Also answers Voikit's connection test (POST <endpoint>/ping).
     * $seenNonce: see verifyRequest() — without it a captured request can be sent again for five minutes.
     * $onError(\Throwable): told when your own operation failed (the caller never sees why).
     */
    public static function handleOperation($secret, $connectorId, array $operations, $seenNonce = null, $method = null, $path = null, $headers = null, $body = null, $onError = null)
    {
        $method = $method !== null ? $method : (isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'POST');
        $path = $path !== null ? $path : (isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/');
        $headers = $headers !== null ? $headers : (function_exists('getallheaders') ? getallheaders() : $_SERVER);
        $body = $body !== null ? (string) $body : (string) file_get_contents('php://input');
        if (strtoupper((string) $method) !== 'POST') {
            return array(405, array('ok' => false, 'message' => 'POST only'));
        }
        $ok = self::verifyRequest($secret, 'POST', $path, $body, (array) $headers, $connectorId, $seenNonce);
        if ($ok !== true) {
            return array(401, array('ok' => false, 'message' => $ok));
        }
        $req = json_decode($body, true);
        if (!is_array($req)) {
            return array(400, array('ok' => false, 'message' => 'not JSON'));
        }
        $op = isset($req['op']) && is_string($req['op']) ? $req['op'] : '';
        if ($op === 'ping') {
            return array(200, array('ok' => true, 'sdk' => self::SDK_VERSION));
        }
        if ($op === '' || !isset($operations[$op]) || !is_callable($operations[$op])) {
            return array(200, array('ok' => false, 'message' => 'This question is not defined here.'));
        }
        $context = array_merge(
            array('phone' => null, 'phoneSource' => null, 'channel' => null, 'language' => null),
            isset($req['context']) && is_array($req['context']) ? $req['context'] : array()
        );
        try {
            $reply = call_user_func($operations[$op], isset($req['params']) && is_array($req['params']) ? $req['params'] : array(), $context);
            if (!is_array($reply) || !isset($reply['ok']) || !is_bool($reply['ok'])) {
                throw new \UnexpectedValueException('Operation "' . $op . '" must return [\'ok\' => true, …] or [\'ok\' => false, \'message\' => …].');
            }
            return array(200, $reply);
        } catch (\Throwable $e) {
            if ($onError !== null) {
                call_user_func($onError, $e);
            } else {
                error_log('[voikit-connector] operation ' . $op . ': ' . $e->getMessage());
            }
            return array(500, array('ok' => false, 'message' => 'The site could not answer.'));
        }
    }

    /** Sends what handleOperation() returned (status, JSON, no caching). */
    public static function respond(array $result)
    {
        if (!headers_sent()) {
            http_response_code((int) $result[0]);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode($result[1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // ── webhooks: Voikit tells you something happened ───────────────────────

    /**
     * Checks a webhook Voikit sent you (Tools › Connections, or /api/v1/webhooks):
     * X-Voikit-Signature: t=<unix>,v1=<hex> with v1 = HMAC-SHA256(secret, "<t>.<raw body>").
     * While a secret is being rotated there are two v1 values; either is
     * accepted, and $secret may be an array of your secrets. A t more than
     * $tolerance seconds away is refused.
     *
     * Returns ['ok' => true, 'event' => ?string, 'id' => ?string, 'attempt' => ?int, 'test' => bool]
     * or ['ok' => false, 'reason' => 'missing' | 'expired' | 'bad_signature'].
     * 'id' is the same on every retry: drop duplicates with it.
     * $headers: getallheaders() or $_SERVER; $body: the raw body (php://input).
     */
    public static function verifyWebhook($secret, $body, array $headers, $tolerance = self::SIGNATURE_WINDOW_SECONDS, $now = null)
    {
        $secrets = array_values(array_filter(is_array($secret) ? $secret : array($secret), function ($s) {
            return is_string($s) && $s !== '';
        }));
        $t = '';
        $given = array();
        foreach (explode(',', self::header($headers, 'x-voikit-signature')) as $part) {
            $i = strpos($part, '=');
            if ($i === false || $i < 1) {
                continue;
            }
            $k = trim(substr($part, 0, $i));
            $v = trim(substr($part, $i + 1));
            if ($k === 't') {
                $t = $v;
            } elseif ($k === 'v1') {
                $given[] = $v;
            }
        }
        if (!preg_match('/^[0-9]{1,12}$/', $t) || !$given || !$secrets) {
            return array('ok' => false, 'reason' => 'missing');
        }
        if (abs(($now === null ? time() : $now) - (int) $t) > $tolerance) {
            return array('ok' => false, 'reason' => 'expired');
        }
        $good = false;
        foreach ($secrets as $s) {
            $want = hash_hmac('sha256', $t . '.' . (string) $body, $s);
            foreach ($given as $g) {
                if (hash_equals($want, (string) $g)) {
                    $good = true;
                }
            }
        }
        if (!$good) {
            return array('ok' => false, 'reason' => 'bad_signature');
        }
        $attempt = self::header($headers, 'x-webhook-attempt');
        $event = self::header($headers, 'x-webhook-event');
        $id = self::header($headers, 'x-webhook-id');
        return array(
            'ok' => true,
            'event' => $event !== '' ? $event : null,
            'id' => $id !== '' ? $id : null,
            'attempt' => ctype_digit($attempt) && (int) $attempt > 0 ? (int) $attempt : null,
            'test' => self::header($headers, 'x-voikit-test') === '1',
        );
    }
}
