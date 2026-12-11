<?php

namespace Voikit\Store;

use Voikit\Contracts\Store;

/**
 * The worker's state, outbox and nonces in three tables of the shop's own
 * database (MySQL/MariaDB, PostgreSQL or SQLite), through PDO:
 *
 *   {prefix}state   k, v (JSON), expires_at (locks), updated_at
 *   {prefix}outbox  kind, ref, payload, seq, attempts, next_at, last_error
 *   {prefix}seen    nonce, expires_at
 *
 * install() makes them (a Laravel app runs the bridge's migration instead).
 * Values under the keys in $secretKeys (the credentials) are stored through
 * $encrypt / $decrypt when given (Laravel: Crypt), so a database dump does not
 * carry the connection's key.
 */
class PdoStore implements Store
{
    /** @var \PDO */
    private $pdo;
    private $p;
    private $secretKeys;
    private $encrypt;
    private $decrypt;
    /** @var array<string, mixed> values read in this process (a request asks the same few keys many times) */
    private $cache = array();

    /**
     * @param string[] $secretKeys
     * @param callable|null $encrypt string -> string
     * @param callable|null $decrypt string -> string
     */
    public function __construct(\PDO $pdo, $prefix = 'voikit_', array $secretKeys = array('credentials'), $encrypt = null, $decrypt = null)
    {
        if (!preg_match('/^[A-Za-z0-9_]{0,40}$/', (string) $prefix)) {
            throw new \InvalidArgumentException('The table prefix may only hold letters, digits and _.');
        }
        $this->pdo = $pdo;
        $this->p = (string) $prefix;
        $this->secretKeys = $secretKeys;
        $this->encrypt = $encrypt;
        $this->decrypt = $decrypt;
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    private function t($name)
    {
        return $this->p . $name;
    }

    private function driver()
    {
        return (string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
    }

    /** Makes the three tables (once; safe to run again). */
    public function install()
    {
        $d = $this->driver();
        $id = $d === 'mysql' ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : ($d === 'pgsql' ? 'BIGSERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT');
        $text = $d === 'mysql' ? 'LONGTEXT' : 'TEXT';
        $tail = $d === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->t('state') . " (k VARCHAR(120) NOT NULL PRIMARY KEY, v $text NULL, expires_at INTEGER NULL, updated_at INTEGER NOT NULL DEFAULT 0)$tail");
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->t('outbox') . " (id $id, kind VARCHAR(20) NOT NULL, ref VARCHAR(120) NOT NULL, payload $text NULL, seq INTEGER NOT NULL DEFAULT 1, attempts INTEGER NOT NULL DEFAULT 0, next_at INTEGER NOT NULL DEFAULT 0, last_error VARCHAR(255) NULL, created_at INTEGER NOT NULL DEFAULT 0)$tail");
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->t('seen') . " (nonce VARCHAR(64) NOT NULL PRIMARY KEY, expires_at INTEGER NOT NULL)$tail");
        foreach (array(
            'CREATE UNIQUE INDEX ' . $this->t('outbox_kind_ref') . ' ON ' . $this->t('outbox') . ' (kind, ref)',
            'CREATE INDEX ' . $this->t('outbox_due') . ' ON ' . $this->t('outbox') . ' (kind, next_at)',
            'CREATE INDEX ' . $this->t('seen_expires') . ' ON ' . $this->t('seen') . ' (expires_at)',
        ) as $sql) {
            try {
                $this->pdo->exec($sql);
            } catch (\PDOException $e) {
                // there already
            }
        }
    }

    private static function duplicate(\PDOException $e)
    {
        return in_array((string) $e->getCode(), array('23000', '23505', '19'), true) || stripos($e->getMessage(), 'unique') !== false || stripos($e->getMessage(), 'duplicate') !== false;
    }

    /** Forget what was read (another process may have changed it). */
    public function refresh()
    {
        $this->cache = array();
    }

    public function get($key, $default = null)
    {
        $key = (string) $key;
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key] === null ? $default : $this->cache[$key];
        }
        $value = $this->read($key);
        $this->cache[$key] = $value;
        return $value === null ? $default : $value;
    }

    private function read($key)
    {
        $default = null;
        $st = $this->pdo->prepare('SELECT v FROM ' . $this->t('state') . ' WHERE k = ?');
        $st->execute(array((string) $key));
        $v = $st->fetchColumn();
        if ($v === false || $v === null) {
            return $default;
        }
        $v = (string) $v;
        if (strpos($v, 'enc:') === 0) {
            if (!$this->decrypt) {
                return $default;
            }
            try {
                $v = (string) call_user_func($this->decrypt, substr($v, 4));
            } catch (\Exception $e) {
                return $default;
            }
        }
        $out = json_decode($v, true);
        return $out === null && $v !== 'null' ? $default : $out;
    }

    public function set($key, $value)
    {
        $key = (string) $key;
        $this->cache[$key] = $value;
        if ($value === null) {
            $this->pdo->prepare('DELETE FROM ' . $this->t('state') . ' WHERE k = ?')->execute(array($key));
            return;
        }
        $v = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($this->encrypt && in_array($key, $this->secretKeys, true)) {
            $v = 'enc:' . call_user_func($this->encrypt, $v);
        }
        $up = $this->pdo->prepare('UPDATE ' . $this->t('state') . ' SET v = ?, updated_at = ? WHERE k = ?');
        $up->execute(array($v, time(), $key));
        if ($up->rowCount() > 0) {
            return;
        }
        try {
            $this->pdo->prepare('INSERT INTO ' . $this->t('state') . ' (k, v, updated_at) VALUES (?, ?, ?)')->execute(array($key, $v, time()));
        } catch (\PDOException $e) {
            if (!self::duplicate($e)) {
                throw $e;
            }
            // the same value written by another request at the same moment
            $up->execute(array($v, time(), $key));
        }
    }

    public function enqueue($kind, $ref, $payload = null)
    {
        $p = $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $now = time();
        $up = $this->pdo->prepare('UPDATE ' . $this->t('outbox') . ' SET seq = seq + 1, attempts = 0, next_at = ?, payload = ?, last_error = NULL WHERE kind = ? AND ref = ?');
        $up->execute(array($now, $p, (string) $kind, (string) $ref));
        if ($up->rowCount() > 0) {
            return;
        }
        try {
            $this->pdo->prepare('INSERT INTO ' . $this->t('outbox') . ' (kind, ref, payload, seq, attempts, next_at, created_at) VALUES (?, ?, ?, 1, 0, ?, ?)')
                ->execute(array((string) $kind, (string) $ref, $p, $now, $now));
        } catch (\PDOException $e) {
            if (!self::duplicate($e)) {
                throw $e;
            }
            $up->execute(array($now, $p, (string) $kind, (string) $ref));
        }
    }

    public function due($kind, $limit, $now = null)
    {
        $limit = max(1, min(1000, (int) $limit));
        $st = $this->pdo->prepare('SELECT ref, payload, seq, attempts FROM ' . $this->t('outbox') . ' WHERE kind = ? AND next_at <= ? ORDER BY id LIMIT ' . $limit);
        $st->execute(array((string) $kind, $now === null ? time() : (int) $now));
        $out = array();
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[] = array('ref' => (string) $r['ref'], 'payload' => $r['payload'] === null ? null : json_decode($r['payload'], true), 'seq' => (int) $r['seq'], 'attempts' => (int) $r['attempts']);
        }
        return $out;
    }

    public function done($kind, array $rows)
    {
        $st = $this->pdo->prepare('DELETE FROM ' . $this->t('outbox') . ' WHERE kind = ? AND ref = ? AND seq = ?');
        foreach ($rows as $r) {
            $st->execute(array((string) $kind, (string) $r['ref'], (int) $r['seq']));
        }
    }

    public function failed($kind, array $rows, $error, $retryAt)
    {
        $st = $this->pdo->prepare('UPDATE ' . $this->t('outbox') . ' SET attempts = attempts + 1, next_at = ?, last_error = ? WHERE kind = ? AND ref = ? AND seq = ?');
        $error = function_exists('mb_substr') ? mb_substr((string) $error, 0, 250) : substr((string) $error, 0, 250);
        foreach ($rows as $r) {
            $st->execute(array((int) $retryAt, $error, (string) $kind, (string) $r['ref'], (int) $r['seq']));
        }
    }

    public function drop($kind = null)
    {
        if ($kind === null) {
            $this->pdo->exec('DELETE FROM ' . $this->t('outbox'));
        } else {
            $this->pdo->prepare('DELETE FROM ' . $this->t('outbox') . ' WHERE kind = ?')->execute(array((string) $kind));
        }
    }

    public function counts()
    {
        $by = array();
        $pending = 0;
        foreach ($this->pdo->query('SELECT kind, COUNT(*) AS n FROM ' . $this->t('outbox') . ' GROUP BY kind')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $by[(string) $r['kind']] = (int) $r['n'];
            $pending += (int) $r['n'];
        }
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->t('outbox') . ' WHERE attempts > 0 AND next_at > ?');
        $st->execute(array(time()));
        $waiting = (int) $st->fetchColumn();
        $last = $this->pdo->query('SELECT last_error FROM ' . $this->t('outbox') . ' WHERE last_error IS NOT NULL ORDER BY id DESC LIMIT 1')->fetchColumn();
        return array('pending' => $pending, 'waiting' => $waiting, 'byKind' => $by, 'lastError' => $last === false ? null : $last);
    }

    public function seen($nonce, $ttl)
    {
        $now = time();
        if (mt_rand(1, 50) === 1) {
            $this->pdo->prepare('DELETE FROM ' . $this->t('seen') . ' WHERE expires_at < ?')->execute(array($now));
        }
        try {
            $this->pdo->prepare('INSERT INTO ' . $this->t('seen') . ' (nonce, expires_at) VALUES (?, ?)')->execute(array((string) $nonce, $now + (int) $ttl));
            return false;
        } catch (\PDOException $e) {
            if (!self::duplicate($e)) {
                throw $e;
            }
        }
        // seen before: still a replay unless its time is up (then it is taken again)
        $st = $this->pdo->prepare('UPDATE ' . $this->t('seen') . ' SET expires_at = ? WHERE nonce = ? AND expires_at < ?');
        $st->execute(array($now + (int) $ttl, (string) $nonce, $now));
        return $st->rowCount() === 0;
    }

    public function lock($name, $seconds)
    {
        $k = 'lock:' . $name;
        $now = time();
        $st = $this->pdo->prepare('UPDATE ' . $this->t('state') . ' SET expires_at = ?, updated_at = ? WHERE k = ? AND (expires_at IS NULL OR expires_at < ?)');
        $st->execute(array($now + (int) $seconds, $now, $k, $now));
        if ($st->rowCount() > 0) {
            return true;
        }
        try {
            $this->pdo->prepare('INSERT INTO ' . $this->t('state') . ' (k, v, expires_at, updated_at) VALUES (?, NULL, ?, ?)')->execute(array($k, $now + (int) $seconds, $now));
            return true;
        } catch (\PDOException $e) {
            if (!self::duplicate($e)) {
                throw $e;
            }
            return false;
        }
    }

    public function unlock($name)
    {
        $this->pdo->prepare('UPDATE ' . $this->t('state') . ' SET expires_at = NULL WHERE k = ?')->execute(array('lock:' . $name));
    }
}
