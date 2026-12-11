<?php

namespace Voikit\Contracts;

/**
 * Where the worker keeps its state, its outbox and the nonces of live
 * questions. Voikit\Store\PdoStore keeps them in three tables of the shop's
 * database; Voikit\Store\MemoryStore is for tests.
 *
 * The outbox holds one row per (kind, ref): kind is a stream (products, faq,
 * pages) or "event"; ref is the item's id (or the event's id). Queuing a row
 * that waits already only marks it again (seq goes up), so a product changed
 * ten times in a minute is sent once, and a change made while the row was
 * being sent is not lost (done() removes a row only at the seq it read).
 */
interface Store
{
    /** A stored value (any JSON-able value) or $default. */
    public function get($key, $default = null);

    /** Stores a value; null removes it. */
    public function set($key, $value);

    /** Queues (or marks again) one row; due now. */
    public function enqueue($kind, $ref, $payload = null);

    /**
     * Rows of one kind due by $now, oldest first.
     *
     * @return list<array{ref: string, payload: mixed, seq: int, attempts: int}>
     */
    public function due($kind, $limit, $now = null);

    /** Removes rows that were sent, each only at the seq it was read with. @param list<array{ref: string, seq: int}> $rows */
    public function done($kind, array $rows);

    /** Rows that could not be sent: tried again at $retryAt. @param list<array{ref: string, seq: int}> $rows */
    public function failed($kind, array $rows, $error, $retryAt);

    /** Removes every row of one kind (a stream switched off, a disconnect). Null: every kind. */
    public function drop($kind = null);

    /** @return array{pending: int, waiting: int, byKind: array<string, int>, lastError: ?string} */
    public function counts();

    /** True when this nonce was already seen; otherwise records it for $ttl seconds and returns false. */
    public function seen($nonce, $ttl);

    /** Takes a named lock for $seconds; false when someone holds it. */
    public function lock($name, $seconds);

    public function unlock($name);
}
