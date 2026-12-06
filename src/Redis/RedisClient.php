<?php

declare(strict_types=1);

namespace PsRedisFacetedSearch\Redis;

use Configuration;
use Redis;
use Throwable;

/**
 * Lightweight fail-open Redis wrapper for dedicated faceted search DB (default DB 5).
 * Uses igbinary (with JSON fallback) and never touches PHP serialize/unserialize.
 */
class RedisClient
{
    public const DEFAULT_DB = 5;
    public const CONFIG_HOST = "PS_RFS_REDIS_HOST";
    public const CONFIG_PORT = "PS_RFS_REDIS_PORT";
    public const CONFIG_PASS = "PS_RFS_REDIS_PASS";
    public const CONFIG_DB = "PS_RFS_REDIS_DB";

    private ?Redis $redis = null;
    private bool $connectAttempted = false;
    private ?string $lastError = null;
    private string $host;
    private int $port;
    private string $password;
    private int $db;
    private float $connectTimeout;
    private float $readTimeout;

    public function __construct(
        ?string $host = null,
        ?int $port = null,
        ?string $password = null,
        ?int $db = null,
        float $connectTimeout = 0.05,
        float $readTimeout = 0.25
    ) {
        $defaultHost = is_readable('/run/redis/redis-server.sock') ? '/run/redis/redis-server.sock' : '127.0.0.1';
        $this->host = $host ?? self::resolveConfigString(self::CONFIG_HOST, ['PS_REDIS_PERF_REDIS_HOST', 'SLINGOMAMA_REDIS_HOST'], $defaultHost);
        $this->port = $port ?? self::resolveConfigInt(self::CONFIG_PORT, ['PS_REDIS_PERF_REDIS_PORT', 'SLINGOMAMA_REDIS_PORT'], 6379);
        $this->password = $password ?? self::resolveConfigString(self::CONFIG_PASS, ['PS_REDIS_PERF_REDIS_PASSWORD', 'SLINGOMAMA_REDIS_PASSWORD'], '');
        $this->db = $db ?? self::resolveDbIndex();
        $this->connectTimeout = $connectTimeout;
        $this->readTimeout = $readTimeout;
    }

    /**
     * @param array<int, string> $fallbackKeys
     */
    private static function resolveConfigString(string $primaryKey, array $fallbackKeys, string $default): string
    {
        if (class_exists("Configuration")) {
            $val = Configuration::getGlobalValue($primaryKey);
            if (is_string($val) && trim($val) !== "") {
                return trim($val);
            }
            foreach ($fallbackKeys as $fallbackKey) {
                $fb = Configuration::getGlobalValue($fallbackKey);
                if (is_string($fb) && trim($fb) !== "") {
                    return trim($fb);
                }
            }
        }
        return $default;
    }

    /**
     * @param array<int, string> $fallbackKeys
     */
    private static function resolveConfigInt(string $primaryKey, array $fallbackKeys, int $default): int
    {
        if (class_exists("Configuration")) {
            $val = Configuration::getGlobalValue($primaryKey);
            if ($val !== false && $val !== null && $val !== "") {
                return (int) $val;
            }
            foreach ($fallbackKeys as $fallbackKey) {
                $fb = Configuration::getGlobalValue($fallbackKey);
                if ($fb !== false && $fb !== null && $fb !== "") {
                    return (int) $fb;
                }
            }
        }
        return $default;
    }

    private static function resolveDbIndex(): int
    {
        if (class_exists("Configuration")) {
            $val = Configuration::getGlobalValue(self::CONFIG_DB);
            if ($val !== false && $val !== null && $val !== "") {
                return max(0, (int) $val);
            }
        }
        return self::DEFAULT_DB;
    }

    public function getDbIndex(): int
    {
        return $this->db;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function getHost(): string
    {
        return $this->host;
    }

    public function getPort(): int
    {
        return $this->port;
    }

    public function connect(): ?Redis
    {
        if ($this->redis !== null) {
            return $this->redis;
        }
        if ($this->connectAttempted) {
            return null;
        }
        $this->connectAttempted = true;

        if (!class_exists("Redis")) {
            $this->lastError = "phpredis extension not loaded";
            return null;
        }

        try {
            $r = new Redis();
            if (strpos($this->host, "/") === 0) {
                $ok = @$r->connect($this->host, 0, $this->connectTimeout);
            } else {
                $ok = @$r->connect($this->host, $this->port, $this->connectTimeout);
            }
            if (!$ok) {
                $this->lastError = "Redis connect failed";
                return null;
            }
            @$r->setOption(Redis::OPT_READ_TIMEOUT, $this->readTimeout);
            if ($this->password !== "") {
                if (!@$r->auth($this->password)) {
                    $this->lastError = "Redis auth failed";
                    return null;
                }
            }
            if (!@$r->select($this->db)) {
                $this->lastError = "Redis SELECT {$this->db} failed";
                return null;
            }
            $this->redis = $r;
            return $this->redis;
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            return null;
        }
    }

    public function isAvailable(): bool
    {
        $r = $this->connect();
        if ($r === null) {
            return false;
        }
        try {
            $pong = @$r->ping();
            return $pong === true || $pong === "+PONG" || $pong === "PONG";
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            return false;
        }
    }

    public static function keyGen(int $idShop): string
    {
        return "fs:gen:s{$idShop}";
    }

    public static function keyLock(int $idShop): string
    {
        return "fs:lock:s{$idShop}";
    }

    public static function keyIdx(int $idShop, int $gen): string
    {
        return "fs:idx:s{$idShop}:v{$gen}";
    }

    public static function keyPrice(int $idShop, int $gen): string
    {
        return "fs:price:s{$idShop}:v{$gen}";
    }

    public static function keyPriceOverrides(int $idShop, int $gen): string
    {
        return "fs:price_overrides:s{$idShop}:v{$gen}";
    }

    public static function keyCombos(int $idShop, int $gen): string
    {
        return "fs:combos:s{$idShop}:v{$gen}";
    }

    public static function keySort(int $idShop, int $gen): string
    {
        return "fs:sort:s{$idShop}:v{$gen}";
    }

    public static function keyMeta(int $idShop, int $idLang): string
    {
        return "fs:meta:s{$idShop}:l{$idLang}";
    }

    public static function keyPriceNextChange(int $idShop): string
    {
        return "fs:price_next_change:s{$idShop}";
    }

    public static function keyStats(int $idShop): string
    {
        return "fs:stats:s{$idShop}";
    }

    public function getRaw(string $key): ?string
    {
        $r = $this->connect();
        if ($r === null) {
            return null;
        }
        try {
            $val = $r->get($key);
            return is_string($val) ? $val : null;
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            return null;
        }
    }

    public function setRaw(string $key, string $val, int $ttl = 0): bool
    {
        $r = $this->connect();
        if ($r === null) {
            return false;
        }
        try {
            if ($ttl > 0) {
                return (bool) $r->setex($key, $ttl, $val);
            }
            return (bool) $r->set($key, $val);
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            return false;
        }
    }

    /**
     * @return mixed
     */
    public function get(string $key)
    {
        $raw = $this->getRaw($key);
        if ($raw === null) {
            return null;
        }
        return self::decode($raw);
    }

    /**
     * @param mixed $value
     */
    public function set(string $key, $value, int $ttl = 0): bool
    {
        return $this->setRaw($key, self::encode($value), $ttl);
    }

    /**
     * @param array<int, string> $keys
     * @return array<string, mixed>
     */
    public function mGet(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $r = $this->connect();
        if ($r === null) {
            return [];
        }
        try {
            $raws = $r->mGet($keys);
            if (!is_array($raws)) {
                return [];
            }
            $out = [];
            foreach ($keys as $i => $key) {
                $raw = $raws[$i] ?? false;
                if (is_string($raw) && $raw !== "") {
                    $out[$key] = self::decode($raw);
                } else {
                    $out[$key] = null;
                }
            }
            return $out;
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            return [];
        }
    }

    /**
     * @param array<int, string> $keys
     */
    public function del(array $keys): int
    {
        if ($keys === []) {
            return 0;
        }
        $r = $this->connect();
        if ($r === null) {
            return 0;
        }
        try {
            return (int) $r->del($keys);
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            return 0;
        }
    }

    public function delByPattern(string $pattern): int
    {
        $r = $this->connect();
        if ($r === null) {
            return 0;
        }
        try {
            $keys = $r->keys($pattern);
            if (!is_array($keys) || $keys === []) {
                return 0;
            }
            return (int) $r->del($keys);
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            return 0;
        }
    }

    public function expire(string $key, int $ttl): bool
    {
        $r = $this->connect();
        if ($r === null) {
            return false;
        }
        try {
            return (bool) $r->expire($key, $ttl);
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            return false;
        }
    }

    public function acquireLock(string $key, int $ttlMs = 3000): ?string
    {
        $r = $this->connect();
        if ($r === null) {
            return null;
        }
        try {
            $token = bin2hex(random_bytes(8));
            $ok = $r->set($key, $token, ["nx", "px" => $ttlMs]);
            return $ok ? $token : null;
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            return null;
        }
    }

    public function releaseLock(string $key, string $token): void
    {
        $r = $this->connect();
        if ($r === null) {
            return;
        }
        try {
            $lua = "if redis.call(\"get\", KEYS[1]) == ARGV[1] then return redis.call(\"del\", KEYS[1]) else return 0 end";
            $r->eval($lua, [$key, $token], 1);
        } catch (Throwable $e) {
            // Best-effort unlock; short PX TTL cleans up regardless
        }
    }

    public function incrStat(int $idShop, string $field, int $delta = 1): void
    {
        $r = $this->connect();
        if ($r === null) {
            return;
        }
        try {
            $r->hIncrBy(self::keyStats($idShop), $field, $delta);
        } catch (Throwable $e) {
            // Non-critical telemetry
        }
    }

    /**
     * @return array<string, int>
     */
    public function getStats(int $idShop): array
    {
        $r = $this->connect();
        if ($r === null) {
            return [];
        }
        try {
            $raw = $r->hGetAll(self::keyStats($idShop));
            if (!is_array($raw)) {
                return [];
            }
            $out = [];
            foreach ($raw as $k => $v) {
                $out[(string) $k] = (int) $v;
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }

    public function flushDatabase(): bool
    {
        $r = $this->connect();
        if ($r === null) {
            return false;
        }
        try {
            return (bool) $r->flushDB();
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            return false;
        }
    }

    /**
     * Inspect current DB size and per-prefix memory estimate for the BO dashboard.
     *
     * @return array<string, mixed>
     */
    public function getDbInfo(): array
    {
        $r = $this->connect();
        if ($r === null) {
            return [
                "connected" => false,
                "error" => $this->lastError,
                "db" => $this->db,
                "keys" => 0,
                "fs_bytes" => 0,
            ];
        }
        try {
            $dbSize = (int) $r->dbSize();
            $fsKeys = $r->keys("fs:*");
            $fsBytes = 0;
            $keyDetails = [];
            if (is_array($fsKeys)) {
                sort($fsKeys);
                foreach ($fsKeys as $k) {
                    $len = 0;
                    $type = $r->type($k);
                    if ($type === Redis::REDIS_STRING) {
                        $len = (int) $r->strlen($k);
                    } else {
                        $mem = $r->rawCommand("MEMORY", "USAGE", $k);
                        $len = is_int($mem) ? $mem : 0;
                    }
                    $fsBytes += $len;
                    $keyDetails[$k] = $len;
                }
            }
            $memInfo = $r->info("memory");
            return [
                "connected" => true,
                "db" => $this->db,
                "keys" => $dbSize,
                "fs_bytes" => $fsBytes,
                "key_bytes" => $keyDetails,
                "used_memory_human" => is_array($memInfo) ? ($memInfo["used_memory_human"] ?? "") : "",
            ];
        } catch (Throwable $e) {
            return [
                "connected" => false,
                "error" => $e->getMessage(),
                "db" => $this->db,
                "keys" => 0,
                "fs_bytes" => 0,
            ];
        }
    }

    /**
     * @param mixed $value
     */
    public static function encode($value): string
    {
        if (function_exists("igbinary_serialize")) {
            $bin = @igbinary_serialize($value);
            if (is_string($bin)) {
                return "IGB1:" . $bin;
            }
        }
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return "JSN1:" . ($json !== false ? $json : "null");
    }

    /**
     * @return mixed
     */
    public static function decode(string $raw)
    {
        if (strncmp($raw, "IGB1:", 5) === 0 && function_exists("igbinary_unserialize")) {
            return @igbinary_unserialize(substr($raw, 5));
        }
        if (strncmp($raw, "JSN1:", 5) === 0) {
            return json_decode(substr($raw, 5), true);
        }
        // Raw scalar compatibility (e.g. plain integer string in fs:gen)
        if (is_numeric($raw) && (string) (int) $raw === trim($raw)) {
            return (int) $raw;
        }
        return json_decode($raw, true);
    }
}
