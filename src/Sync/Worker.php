<?php

namespace Voikit\Sync;

use Voikit\Connector;
use Voikit\Contracts\ShopAdapter;
use Voikit\Contracts\Store;
use Voikit\VoikitException;

/**
 * Keeps a shop in step with a Voikit account, on its own:
 *
 *   pair($host, $code)        the owner's one-time code -> credentials (kept in the store)
 *   changed($stream, $id)     wherever the shop changes an item: queued, never sent in the request
 *   event($event)             a store event for the account's CRM (order paid…): queued
 *   work()                    a cron every minute: heartbeat, full syncs that resume
 *                             where they stopped, queued changes, queued events
 *   flush()                   after a response: queued changes and events only, briefly
 *   answer(...)               a live question from Voikit (signature, nonce, dispatch)
 *   status()                  everything the shop's admin page shows
 *
 * Nothing here ever throws into the shop's own work except pair() (the owner
 * is waiting for its answer): a Voikit that is down or slow only grows the
 * queue, which empties itself when it is back.
 *
 * State keys: credentials, connection (state, pairedAt…), settings (streams,
 * events), full.<stream> (a full sync in progress), last_sync.<stream>,
 * heartbeat_at, manifest_hash, last_error, last_error_at, hold_until.
 */
class Worker
{
    const BATCH = 200;
    const EVENTS_BATCH = 100;
    const HEARTBEAT_EVERY = 300;
    const NONCE_TTL = 600;
    const STREAMS = array('products', 'faq', 'pages');
    const EVENT_KIND = 'event';

    /** @var ShopAdapter */
    private $shop;
    /** @var Store */
    private $store;
    /** @var callable array $credentials -> client (a Voikit\Connector or anything with its methods) */
    private $clientFactory;
    /** @var callable the pairing call (Voikit\Connector::pair) */
    private $pairWith;
    /** @var callable|null */
    private $log;
    /** @var callable|null */
    private $clock;
    /** @var array{name: string, version: string} */
    private $connector;
    private $client;
    private $deadline = 0;

    /** @var bool something was queued in this request (a bridge sends it after the response) */
    public $queuedThisRequest = false;

    /**
     * Options: connector => [name, version] (what the panel shows as the plugin),
     * log => function ($level, $message, array $context), clock => function (): int,
     * pair => the pairing call (tests).
     */
    public function __construct(ShopAdapter $shop, Store $store, $clientFactory = null, array $options = array())
    {
        $this->shop = $shop;
        $this->store = $store;
        $this->clientFactory = $clientFactory ?: function (array $credentials) {
            return new Connector($credentials, 2);
        };
        $this->pairWith = isset($options['pair']) ? $options['pair'] : array(Connector::class, 'pair');
        $this->log = isset($options['log']) ? $options['log'] : null;
        $this->clock = isset($options['clock']) ? $options['clock'] : null;
        $this->connector = array(
            'name' => isset($options['connector']['name']) ? (string) $options['connector']['name'] : 'voikit-connector-php',
            'version' => isset($options['connector']['version']) ? (string) $options['connector']['version'] : Connector::SDK_VERSION,
        );
    }

    public function store()
    {
        return $this->store;
    }

    public function shop()
    {
        return $this->shop;
    }

    private function now()
    {
        return $this->clock ? (int) call_user_func($this->clock) : time();
    }

    private function log($level, $message, array $context = array())
    {
        if ($this->log) {
            try {
                call_user_func($this->log, $level, $message, $context);
            } catch (\Throwable $e) {
                // a logger never stops the sync
            }
        }
    }

    // ── the connection ──────────────────────────────────────────────────────

    /** @return ?array{host: string, connectorId: string, apiKey: string, signingSecret: string} */
    public function credentials()
    {
        $c = $this->store->get('credentials');
        return is_array($c) && !empty($c['host']) && !empty($c['connectorId']) && !empty($c['apiKey']) && !empty($c['signingSecret']) ? $c : null;
    }

    /** disconnected | active | paused | revoked */
    public function state()
    {
        if (!$this->credentials()) {
            return 'disconnected';
        }
        $c = $this->store->get('connection', array());
        return isset($c['state']) ? (string) $c['state'] : 'active';
    }

    /** Paired and not cut off by Voikit (a paused connection is still connected). */
    public function connected()
    {
        $s = $this->state();
        return $s === 'active' || $s === 'paused';
    }

    private function setState($state)
    {
        $c = $this->store->get('connection', array());
        $c['state'] = $state;
        $c['stateAt'] = $this->now();
        $this->store->set('connection', $c);
    }

    private function client()
    {
        if (!$this->client) {
            $creds = $this->credentials();
            if (!$creds) {
                throw new VoikitException(0, 'NOT_CONNECTED', 'This shop is not connected to Voikit.');
            }
            $this->client = call_user_func($this->clientFactory, $creds);
        }
        return $this->client;
    }

    /** What this shop says about itself (sent at pairing and whenever it changes). */
    public function manifest()
    {
        $platform = $this->shop->platform();
        $m = array(
            'endpoint' => (string) $this->shop->endpoint(),
            'platform' => array(
                'name' => isset($platform['name']) ? (string) $platform['name'] : $this->shop->kind(),
                'version' => isset($platform['version']) ? (string) $platform['version'] : null,
                'extensions' => isset($platform['extensions']) && is_array($platform['extensions']) ? $platform['extensions'] : array(),
            ),
            'connector' => $this->connector,
            'streams' => array_values(array_intersect(self::STREAMS, (array) $this->shop->streams())),
            'operations' => array_values((array) $this->shop->operations()),
        );
        $events = array_values((array) $this->shop->events());
        if ($events) {
            $m['events'] = $events;
        }
        return $m;
    }

    /**
     * The owner's one-time code -> this shop's credentials. Throws
     * VoikitException with Voikit's reason (a wrong or expired code, another
     * site's code, a plan without connections…).
     */
    public function pair($host, $code, $name = null)
    {
        $host = rtrim(trim((string) $host), '/');
        if (!preg_match('#^https?://#i', $host)) {
            $host = 'https://' . $host;
        }
        $manifest = $this->manifest();
        $platform = $this->shop->platform();
        $creds = call_user_func(
            $this->pairWith,
            $host,
            (string) $code,
            (string) $this->shop->siteUrl(),
            $manifest,
            $name !== null && $name !== '' ? (string) $name : (string) $this->shop->name(),
            (string) $this->shop->kind(),
            isset($platform['version']) ? (string) $platform['version'] : null
        );
        $this->client = null;
        $this->store->drop();
        foreach (self::STREAMS as $s) {
            $this->store->set('full.' . $s, null);
            $this->store->set('last_sync.' . $s, null);
        }
        $this->store->set('credentials', $creds);
        $this->store->set('connection', array('state' => 'active', 'stateAt' => $this->now(), 'pairedAt' => $this->now(), 'host' => $creds['host'], 'connectorId' => $creds['connectorId']));
        $this->store->set('settings', null);
        $this->store->set('manifest_hash', sha1(json_encode($manifest)));
        $this->store->set('heartbeat_at', null);
        $this->store->set('hold_until', null);
        $this->clearError();
        $this->requestFullSync();
        $this->log('info', 'paired', array('connector' => $creds['connectorId'], 'host' => $creds['host']));
        return $creds;
    }

    /**
     * Ends the connection here (and, when it can, tells Voikit, which revokes
     * the key; the knowledge stays in the account).
     */
    public function disconnect($tellVoikit = true)
    {
        if ($tellVoikit && $this->credentials()) {
            try {
                $this->client()->disconnect();
            } catch (\Throwable $e) {
                $this->log('warning', 'disconnect: ' . $e->getMessage());
            }
        }
        $this->client = null;
        $this->store->drop();
        foreach (self::STREAMS as $s) {
            $this->store->set('full.' . $s, null);
        }
        $this->store->set('credentials', null);
        $this->store->set('connection', array('state' => 'disconnected', 'stateAt' => $this->now()));
        $this->store->set('hold_until', null);
    }

    // ── what changed ────────────────────────────────────────────────────────

    /** The streams the owner lets in (Voikit's settings; all until it said). */
    public function streamOn($stream)
    {
        if (!in_array($stream, self::STREAMS, true) || !in_array($stream, (array) $this->shop->streams(), true)) {
            return false;
        }
        $s = $this->store->get('settings', array());
        return !isset($s['streams'][$stream]) || $s['streams'][$stream] !== false;
    }

    /** An event type the shop sends and the owner did not switch off. */
    public function eventOn($type)
    {
        if (!in_array($type, (array) $this->shop->events(), true)) {
            return false;
        }
        $s = $this->store->get('settings', array());
        return !isset($s['events'][$type]) || $s['events'][$type] !== false;
    }

    /** One item changed (or was removed) in the shop. Cheap: one row in the outbox. */
    public function changed($stream, $id)
    {
        try {
            if ($this->connected() && $this->streamOn($stream) && $id !== null && $id !== '') {
                $this->store->enqueue($stream, (string) $id);
                $this->queuedThisRequest = true;
                return true;
            }
        } catch (\Throwable $e) {
            $this->log('warning', 'queue: ' . $e->getMessage());
        }
        return false;
    }

    /**
     * A store event for the CRM: {id, type, occurredAt, customer: {phone, name}, data}.
     * The id must be stable (the same happening twice has the same id).
     */
    public function event(array $event)
    {
        try {
            $type = isset($event['type']) ? (string) $event['type'] : '';
            $id = isset($event['id']) ? (string) $event['id'] : '';
            if ($id === '' || !$this->connected() || !$this->eventOn($type)) {
                return false;
            }
            if (empty($event['occurredAt'])) {
                $event['occurredAt'] = gmdate('Y-m-d\TH:i:s\Z', $this->now());
            }
            $this->store->enqueue(self::EVENT_KIND, $id, $event);
            $this->queuedThisRequest = true;
            return true;
        } catch (\Throwable $e) {
            $this->log('warning', 'event: ' . $e->getMessage());
        }
        return false;
    }

    /** A full sync of these streams (all) at the next work(). */
    public function requestFullSync($streams = null)
    {
        foreach ($streams === null ? self::STREAMS : (array) $streams as $s) {
            if (in_array($s, self::STREAMS, true) && in_array($s, (array) $this->shop->streams(), true)) {
                $cur = $this->store->get('full.' . $s);
                // one already running goes on; a new request starts after it from the top
                if (!is_array($cur) || empty($cur['runId'])) {
                    $this->store->set('full.' . $s, array('pending' => true, 'runId' => null, 'cursor' => null, 'sent' => 0, 'requestedAt' => $this->now(), 'startedAt' => null, 'summary' => self::emptySummary()));
                } else {
                    $cur['again'] = true;
                    $this->store->set('full.' . $s, $cur);
                }
            }
        }
    }

    // ── the work ────────────────────────────────────────────────────────────

    /**
     * One run of the worker (a cron every minute; it stops itself before
     * $seconds): heartbeat when due, full syncs, queued changes, events.
     *
     * @return array what it did
     */
    public function work($seconds = 50)
    {
        $report = array('heartbeat' => false, 'full' => array(), 'sent' => 0, 'removed' => 0, 'events' => 0, 'stopped' => null);
        if (method_exists($this->store, 'refresh')) {
            $this->store->refresh();
        }
        if (!$this->connected()) {
            $report['stopped'] = 'not_connected';
            return $report;
        }
        if (!$this->store->lock('work', (int) $seconds + 120)) {
            $report['stopped'] = 'busy';
            return $report;
        }
        try {
            $this->deadline = $this->now() + max(5, (int) $seconds);
            $hb = $this->heartbeat(false);
            $report['heartbeat'] = $hb !== null;
            if ($this->state() !== 'active') {
                $report['stopped'] = $this->state();
                return $report;
            }
            if ($this->held()) {
                $report['stopped'] = 'held';
                return $report;
            }
            foreach (self::STREAMS as $s) {
                $r = $this->fullSyncStep($s);
                if ($r !== null) {
                    $report['full'][$s] = $r;
                }
                if ($r === 'stop') {
                    $report['stopped'] = $this->state();
                    return $report;
                }
            }
            $d = $this->flushChanges();
            $report['sent'] = $d['sent'];
            $report['removed'] = $d['removed'];
            if ($d['stop']) {
                $report['stopped'] = $this->state();
                return $report;
            }
            $report['events'] = $this->flushEvents();
        } catch (\Throwable $e) {
            $this->error('worker: ' . $e->getMessage());
            $this->log('error', 'work: ' . $e->getMessage(), array('exception' => get_class($e)));
            $report['stopped'] = 'error';
        } finally {
            $this->store->unlock('work');
        }
        return $report;
    }

    /**
     * Sends what this request queued, right after the response (no
     * heartbeat, no full sync; a few seconds at most, and never while the
     * cron's worker is running).
     */
    public function flush($seconds = 5)
    {
        if (!$this->connected() || $this->state() !== 'active' || $this->held()) {
            return 0;
        }
        if (!$this->store->lock('work', (int) $seconds + 30)) {
            return 0;
        }
        try {
            $this->deadline = $this->now() + max(1, (int) $seconds);
            $d = $this->flushChanges();
            return $d['sent'] + $d['removed'] + ($d['stop'] ? 0 : $this->flushEvents());
        } catch (\Throwable $e) {
            $this->log('warning', 'flush: ' . $e->getMessage());
            return 0;
        } finally {
            $this->store->unlock('work');
        }
    }

    private function timeLeft()
    {
        return $this->now() < $this->deadline;
    }

    private function held()
    {
        $until = (int) $this->store->get('hold_until', 0);
        return $until > $this->now();
    }

    /**
     * Reports in (every five minutes, or now): health, the shop's numbers, a
     * changed manifest; takes the owner's settings and commands.
     *
     * @return ?array Voikit's reply, null when not due or it failed
     */
    public function heartbeat($force = true)
    {
        if (!$this->connected()) {
            return null;
        }
        $last = (int) $this->store->get('heartbeat_at', 0);
        if (!$force && $this->now() - $last < self::HEARTBEAT_EVERY) {
            return null;
        }
        $platform = $this->shop->platform();
        $body = array(
            'connectorVersion' => $this->connector['version'],
            'platformVersion' => isset($platform['version']) ? (string) $platform['version'] : null,
            'stats' => (array) $this->shop->stats(),
            'lastError' => $this->store->get('last_error'),
        );
        $manifest = $this->manifest();
        $hash = sha1(json_encode($manifest));
        if ($hash !== $this->store->get('manifest_hash')) {
            $body['manifest'] = $manifest;
        }
        try {
            $r = $this->client()->heartbeat($body);
        } catch (VoikitException $e) {
            $this->store->set('heartbeat_at', $this->now());
            $this->classify($e, 'heartbeat');
            return null;
        } catch (\Throwable $e) {
            $this->store->set('heartbeat_at', $this->now());
            $this->error('heartbeat: ' . $e->getMessage());
            return null;
        }
        $this->store->set('heartbeat_at', $this->now());
        if (isset($body['manifest'])) {
            $this->store->set('manifest_hash', $hash);
        }
        $r = is_array($r) ? $r : array();
        $status = isset($r['status']) ? (string) $r['status'] : 'active';
        $this->setState($status === 'paused' ? 'paused' : ($status === 'revoked' ? 'revoked' : 'active'));
        $settings = array('streams' => array(), 'events' => array());
        if (isset($r['settings']['streams']) && is_array($r['settings']['streams'])) {
            foreach ($r['settings']['streams'] as $k => $v) {
                $settings['streams'][(string) $k] = (bool) $v;
            }
        }
        if (isset($r['settings']['events']) && is_array($r['settings']['events'])) {
            foreach ($r['settings']['events'] as $k => $v) {
                $settings['events'][(string) $k] = (bool) $v;
            }
        }
        $this->store->set('settings', $settings);
        foreach ($settings['streams'] as $s => $on) {
            if (!$on) {
                $this->store->drop($s);
                $this->store->set('full.' . $s, null);
            }
        }
        // a plan changed, a key renewed: try again now rather than in an hour
        $this->store->set('hold_until', null);
        if (isset($r['command']) && $r['command'] === 'full_sync') {
            $this->requestFullSync();
        }
        return $r;
    }

    /**
     * One stream's full sync, from where it stopped: start (once), the ids a
     * page at a time, finish (Voikit removes what the run did not send).
     *
     * @return ?string null (nothing to do), running, done, retry, stop
     */
    private function fullSyncStep($stream, $mayRestart = true)
    {
        $f = $this->store->get('full.' . $stream);
        if (!is_array($f) || empty($f['pending'])) {
            return null;
        }
        if (!$this->streamOn($stream)) {
            $this->store->set('full.' . $stream, null);
            return null;
        }
        try {
            if (empty($f['runId'])) {
                $f['runId'] = $this->client()->start($stream);
                $f['startedAt'] = $this->now();
                $f['cursor'] = null;
                $f['sent'] = 0;
                $f['summary'] = self::emptySummary();
                $this->store->set('full.' . $stream, $f);
            }
            while ($this->timeLeft()) {
                $page = $this->shop->ids($stream, isset($f['cursor']) ? $f['cursor'] : null, self::BATCH);
                $ids = array_values(array_map('strval', isset($page['ids']) ? (array) $page['ids'] : array()));
                if ($ids) {
                    $items = $this->present($stream, $ids);
                    if ($items['present']) {
                        $s = $this->client()->upsert($stream, $items['present'], $f['runId']);
                        $f['summary'] = self::addSummary($f['summary'], $s);
                        $f['sent'] += count($items['present']);
                    }
                }
                $f['cursor'] = isset($page['next']) && $page['next'] !== null && $page['next'] !== '' ? (string) $page['next'] : null;
                $this->store->set('full.' . $stream, $f);
                if ($f['cursor'] === null) {
                    $end = $this->client()->finish($stream, $f['runId'], false);
                    $f['summary']['deleted'] += isset($end['deleted']) ? (int) $end['deleted'] : 0;
                    $this->store->set('last_sync.' . $stream, array('at' => $this->now(), 'mode' => 'full', 'startedAt' => $f['startedAt'], 'summary' => $f['summary']));
                    $again = !empty($f['again']);
                    $this->store->set('full.' . $stream, null);
                    if ($again) {
                        $this->requestFullSync(array($stream));
                    }
                    $this->clearError();
                    $this->log('info', 'full sync done', array('stream' => $stream, 'sent' => $f['sent']));
                    return 'done';
                }
            }
            return 'running';
        } catch (VoikitException $e) {
            $what = $this->classify($e, 'full sync of ' . $stream);
            if ($what === 'restart_run') {
                // Voikit closed the run (a newer one, or it was abandoned): start over, once in this run
                $f['runId'] = null;
                $f['cursor'] = null;
                $this->store->set('full.' . $stream, $f);
                return $mayRestart ? $this->fullSyncStep($stream, false) : 'retry';
            }
            if ($what === 'stream_off') {
                $this->store->set('full.' . $stream, null);
                return null;
            }
            $this->store->set('full.' . $stream, $f);
            return $what === 'stop' ? 'stop' : 'retry';
        } catch (\Throwable $e) {
            $this->store->set('full.' . $stream, $f);
            $this->error('full sync of ' . $stream . ': ' . $e->getMessage());
            $this->log('error', 'full sync: ' . $e->getMessage(), array('stream' => $stream));
            return 'retry';
        }
    }

    /** @return array{present: list<array>, gone: list<string>} */
    private function present($stream, array $ids)
    {
        $items = (array) $this->shop->items($stream, $ids);
        $present = array();
        $gone = array();
        foreach ($ids as $id) {
            $it = isset($items[$id]) ? $items[$id] : null;
            if (is_array($it)) {
                if (!isset($it['id']) || (string) $it['id'] === '') {
                    $it['id'] = $id;
                }
                $present[] = $it;
            } else {
                $gone[] = $id;
            }
        }
        return array('present' => $present, 'gone' => $gone);
    }

    /** @return array{sent: int, removed: int, stop: bool} */
    private function flushChanges()
    {
        $out = array('sent' => 0, 'removed' => 0, 'stop' => false);
        foreach (self::STREAMS as $stream) {
            if (!in_array($stream, (array) $this->shop->streams(), true)) {
                continue;
            }
            if (!$this->streamOn($stream)) {
                $this->store->drop($stream);
                continue;
            }
            // each item at most once per run: one that changes while it is being sent goes next time
            $sent = array();
            while ($this->timeLeft()) {
                $rows = array();
                foreach ($this->store->due($stream, self::BATCH, $this->now()) as $r) {
                    if (!isset($sent[$r['ref']])) {
                        $rows[] = $r;
                    }
                }
                if (!$rows) {
                    break;
                }
                $ids = array();
                foreach ($rows as $r) {
                    $ids[] = $r['ref'];
                    $sent[$r['ref']] = true;
                }
                try {
                    $items = $this->present($stream, $ids);
                    $summary = self::emptySummary();
                    if ($items['present']) {
                        $summary = self::addSummary($summary, $this->client()->upsert($stream, $items['present']));
                    }
                    if ($items['gone']) {
                        $summary = self::addSummary($summary, $this->client()->remove($stream, $items['gone']));
                    }
                    $this->store->done($stream, $rows);
                    $out['sent'] += count($items['present']);
                    $out['removed'] += count($items['gone']);
                    $prev = $this->store->get('last_sync.' . $stream);
                    $this->store->set('last_sync.' . $stream, array(
                        'at' => $this->now(),
                        'mode' => is_array($prev) && isset($prev['mode']) ? $prev['mode'] : 'delta',
                        'startedAt' => is_array($prev) && isset($prev['startedAt']) ? $prev['startedAt'] : null,
                        'summary' => is_array($prev) && isset($prev['summary']) ? $prev['summary'] : self::emptySummary(),
                        'lastChange' => array('at' => $this->now(), 'summary' => $summary),
                    ));
                    $this->clearError();
                } catch (VoikitException $e) {
                    $what = $this->classify($e, 'sync of ' . $stream);
                    if ($what === 'stream_off') {
                        $this->store->drop($stream);
                        break;
                    }
                    $this->store->failed($stream, $rows, $e->getMessage(), $this->retryAt($rows));
                    if ($what === 'stop') {
                        $out['stop'] = true;
                        return $out;
                    }
                    break;
                } catch (\Throwable $e) {
                    // the shop could not read its own items: try these again later
                    $this->store->failed($stream, $rows, $e->getMessage(), $this->retryAt($rows));
                    $this->error('reading ' . $stream . ': ' . $e->getMessage());
                    $this->log('error', 'items: ' . $e->getMessage(), array('stream' => $stream));
                    break;
                }
            }
        }
        return $out;
    }

    /** @return int events Voikit received */
    private function flushEvents()
    {
        $sent = 0;
        $seen = array();
        while ($this->timeLeft()) {
            $rows = array();
            foreach ($this->store->due(self::EVENT_KIND, self::EVENTS_BATCH, $this->now()) as $r) {
                if (!isset($seen[$r['ref']])) {
                    $rows[] = $r;
                    $seen[$r['ref']] = true;
                }
            }
            if (!$rows) {
                break;
            }
            $events = array();
            foreach ($rows as $r) {
                if (is_array($r['payload'])) {
                    $events[] = $r['payload'];
                }
            }
            try {
                if ($events) {
                    $r = $this->client()->events($events);
                    $this->store->set('last_events', array('at' => $this->now(), 'result' => $r));
                }
                // accepted, a duplicate, skipped or refused as invalid: sending it again changes nothing
                $this->store->done(self::EVENT_KIND, $rows);
                $sent += count($events);
            } catch (VoikitException $e) {
                $what = $this->classify($e, 'events');
                $this->store->failed(self::EVENT_KIND, $rows, $e->getMessage(), $this->retryAt($rows));
                break;
            } catch (\Throwable $e) {
                $this->store->failed(self::EVENT_KIND, $rows, $e->getMessage(), $this->retryAt($rows));
                break;
            }
        }
        return $sent;
    }

    private function retryAt(array $rows)
    {
        $attempts = 0;
        foreach ($rows as $r) {
            $attempts = max($attempts, (int) $r['attempts']);
        }
        return $this->now() + (int) min(3600, 30 * pow(2, min(7, $attempts)));
    }

    /**
     * What Voikit's refusal means here.
     *
     * @return string stop (cut off, paused, the plan), stream_off, restart_run, retry
     */
    private function classify(VoikitException $e, $what)
    {
        $code = strtoupper((string) $e->errorCode);
        $this->error($what . ': ' . $e->getMessage() . ($code ? ' (' . $code . ')' : ''));
        $this->log('warning', $what . ': ' . $e->getMessage(), array('status' => $e->status, 'code' => $code));
        if ($code === 'REVOKED' || $e->status === 401) {
            $this->setState('revoked');
            return 'stop';
        }
        if ($code === 'PAUSED') {
            $this->setState('paused');
            return 'stop';
        }
        if ($code === 'PLAN_FEATURE' || $e->status === 403) {
            $this->store->set('hold_until', $this->now() + 3600);
            return 'stop';
        }
        if ($code === 'STREAM_DISABLED') {
            return 'stream_off';
        }
        if ($code === 'STREAM_NOT_DECLARED') {
            // the manifest Voikit has is older: send it with the next heartbeat (now)
            $this->store->set('manifest_hash', null);
            $this->store->set('heartbeat_at', 0);
            return 'retry';
        }
        if ($code === 'RUN_NOT_FOUND') {
            return 'restart_run';
        }
        return 'retry';
    }

    private function error($message)
    {
        $message = function_exists('mb_substr') ? mb_substr((string) $message, 0, 480) : substr((string) $message, 0, 480);
        $this->store->set('last_error', $message);
        $this->store->set('last_error_at', $this->now());
    }

    private function clearError()
    {
        if ($this->store->get('last_error') !== null) {
            $this->store->set('last_error', null);
        }
    }

    private static function emptySummary()
    {
        return array('received' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0, 'failed' => 0, 'overLimit' => 0, 'errors' => array());
    }

    private static function addSummary(array $t, $s)
    {
        $s = is_array($s) ? $s : array();
        foreach (array('received', 'created', 'updated', 'unchanged', 'deleted', 'failed', 'overLimit') as $k) {
            $t[$k] = (isset($t[$k]) ? (int) $t[$k] : 0) + (isset($s[$k]) ? (int) $s[$k] : 0);
        }
        foreach (isset($s['errors']) && is_array($s['errors']) ? $s['errors'] : array() as $e) {
            if (count($t['errors']) < 10) {
                $t['errors'][] = $e;
            }
        }
        return $t;
    }

    // ── live questions (Voikit -> the shop) ─────────────────────────────────

    /**
     * Checks and answers one live question. $path is the path with its query
     * as requested (REQUEST_URI), $body the raw body.
     *
     * @return array{0: int, 1: array} HTTP status and the reply
     */
    public function answer($method, $path, array $headers, $body)
    {
        $creds = $this->credentials();
        if (!$creds || $this->state() === 'revoked') {
            return array(503, array('ok' => false, 'message' => 'not connected'));
        }
        $shop = $this->shop;
        $ops = array();
        foreach ((array) $shop->operations() as $op) {
            if (isset($op['key'])) {
                $key = (string) $op['key'];
                $ops[$key] = function ($params, $context) use ($shop, $key) {
                    return $shop->runOperation($key, is_array($params) ? $params : array(), is_array($context) ? $context : array());
                };
            }
        }
        $store = $this->store;
        $seen = function ($nonce) use ($store) {
            return $store->seen($nonce, self::NONCE_TTL);
        };
        return Connector::handleOperation($creds['signingSecret'], $creds['connectorId'], $ops, $seen, $method, $path, $headers, (string) $body);
    }

    // ── what the admin page shows ───────────────────────────────────────────

    public function status()
    {
        $conn = $this->store->get('connection', array());
        $creds = $this->credentials();
        $full = array();
        $last = array();
        foreach (self::STREAMS as $s) {
            $f = $this->store->get('full.' . $s);
            if (is_array($f)) {
                $full[$s] = $f;
            }
            $l = $this->store->get('last_sync.' . $s);
            if (is_array($l)) {
                $last[$s] = $l;
            }
        }
        return array(
            'state' => $this->state(),
            'connected' => $this->connected(),
            'host' => $creds ? $creds['host'] : (isset($conn['host']) ? $conn['host'] : null),
            'connectorId' => $creds ? $creds['connectorId'] : null,
            'pairedAt' => isset($conn['pairedAt']) ? (int) $conn['pairedAt'] : null,
            'stateAt' => isset($conn['stateAt']) ? (int) $conn['stateAt'] : null,
            'heartbeatAt' => $this->store->get('heartbeat_at'),
            'lastError' => $this->store->get('last_error'),
            'lastErrorAt' => $this->store->get('last_error_at'),
            'holdUntil' => $this->held() ? (int) $this->store->get('hold_until') : null,
            'settings' => $this->store->get('settings', array('streams' => array(), 'events' => array())),
            'streams' => array_values(array_intersect(self::STREAMS, (array) $this->shop->streams())),
            'queue' => $this->store->counts(),
            'full' => $full,
            'lastSync' => $last,
            'lastEvents' => $this->store->get('last_events'),
        );
    }
}
