<?php

namespace Voikit\Store;

use Voikit\Contracts\Store;

/**
 * Everything in memory, for tests and for a quick try; nothing survives the
 * request.
 */
class MemoryStore implements Store
{
    public $state = array();
    public $outbox = array();
    private $nonces = array();
    private $locks = array();
    private $clock;

    /** @param callable|null $clock returns the time (tests move it) */
    public function __construct($clock = null)
    {
        $this->clock = $clock;
    }

    private function now()
    {
        return $this->clock ? (int) call_user_func($this->clock) : time();
    }

    public function get($key, $default = null)
    {
        return array_key_exists($key, $this->state) ? $this->state[$key] : $default;
    }

    public function set($key, $value)
    {
        if ($value === null) {
            unset($this->state[$key]);
        } else {
            $this->state[$key] = $value;
        }
    }

    public function enqueue($kind, $ref, $payload = null)
    {
        $k = $kind . "\0" . $ref;
        $seq = isset($this->outbox[$k]) ? $this->outbox[$k]['seq'] + 1 : 1;
        $this->outbox[$k] = array('kind' => (string) $kind, 'ref' => (string) $ref, 'payload' => $payload, 'seq' => $seq, 'attempts' => 0, 'next_at' => $this->now(), 'error' => null);
    }

    public function due($kind, $limit, $now = null)
    {
        $now = $now === null ? $this->now() : $now;
        $out = array();
        foreach ($this->outbox as $row) {
            if ($row['kind'] === $kind && $row['next_at'] <= $now) {
                $out[] = array('ref' => $row['ref'], 'payload' => $row['payload'], 'seq' => $row['seq'], 'attempts' => $row['attempts']);
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    public function done($kind, array $rows)
    {
        foreach ($rows as $r) {
            $k = $kind . "\0" . $r['ref'];
            if (isset($this->outbox[$k]) && $this->outbox[$k]['seq'] === (int) $r['seq']) {
                unset($this->outbox[$k]);
            }
        }
    }

    public function failed($kind, array $rows, $error, $retryAt)
    {
        foreach ($rows as $r) {
            $k = $kind . "\0" . $r['ref'];
            if (isset($this->outbox[$k]) && $this->outbox[$k]['seq'] === (int) $r['seq']) {
                $this->outbox[$k]['attempts']++;
                $this->outbox[$k]['next_at'] = (int) $retryAt;
                $this->outbox[$k]['error'] = (string) $error;
            }
        }
    }

    public function drop($kind = null)
    {
        foreach ($this->outbox as $k => $row) {
            if ($kind === null || $row['kind'] === $kind) {
                unset($this->outbox[$k]);
            }
        }
    }

    public function counts()
    {
        $now = $this->now();
        $by = array();
        $pending = 0;
        $waiting = 0;
        $last = null;
        foreach ($this->outbox as $row) {
            $by[$row['kind']] = (isset($by[$row['kind']]) ? $by[$row['kind']] : 0) + 1;
            $pending++;
            if ($row['attempts'] > 0 && $row['next_at'] > $now) {
                $waiting++;
                $last = $row['error'];
            }
        }
        return array('pending' => $pending, 'waiting' => $waiting, 'byKind' => $by, 'lastError' => $last);
    }

    public function seen($nonce, $ttl)
    {
        $now = $this->now();
        if (isset($this->nonces[$nonce]) && $this->nonces[$nonce] > $now) {
            return true;
        }
        $this->nonces[$nonce] = $now + (int) $ttl;
        return false;
    }

    public function lock($name, $seconds)
    {
        $now = $this->now();
        if (isset($this->locks[$name]) && $this->locks[$name] > $now) {
            return false;
        }
        $this->locks[$name] = $now + (int) $seconds;
        return true;
    }

    public function unlock($name)
    {
        unset($this->locks[$name]);
    }
}
