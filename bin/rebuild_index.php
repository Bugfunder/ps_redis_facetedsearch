<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$psRoot = dirname(__DIR__, 3);
require_once $psRoot . '/config/config.inc.php';
require_once __DIR__ . '/../vendor/autoload.php';

use PsRedisFacetedSearch\Index\IndexBuilder;
use PsRedisFacetedSearch\Redis\RedisClient;

$opts = getopt('', ['shop:', 'status']);
$dbIndex = (int) (Configuration::get('PS_RFS_REDIS_DB') ?: 5);
if ($dbIndex <= 0) {
    $dbIndex = 5;
}
$redis = new RedisClient(null, null, null, $dbIndex);

if (!$redis->isAvailable()) {
    fwrite(STDERR, "Redis DB {$dbIndex} unavailable: " . ($redis->getLastError() ?? 'unknown error') . "\n");
    exit(2);
}

$rawShops = isset($opts['shop']) ? (string) $opts['shop'] : (string) (Configuration::get('PS_RFS_SHOPS') ?: '1,2');
$shops = array_values(array_unique(array_filter(array_map('intval', explode(',', $rawShops)), static function (int $s): bool {
    return $s > 0;
})));

if (isset($opts['status'])) {
    $info = $redis->getDbInfo();
    echo json_encode([
        'db' => $info['db'],
        'connected' => $info['connected'],
        'keys' => $info['keys'],
        'fs_mb' => round(($info['fs_bytes'] ?? 0) / 1048576, 3),
        'shops' => array_combine($shops, array_map(static function (int $s) use ($redis): array {
            return [
                'gen' => (int) ($redis->getRaw(RedisClient::keyGen($s)) ?? 0),
                'index_info' => $redis->getIndexInfo($s),
                'stats' => $redis->getStats($s),
                'recent_queries' => count($redis->getRecentQueries($s, 25)),
                'top_filtered' => $redis->getTopQueries($s, true, 5),
            ];
        }, $shops)),
    ], JSON_PRETTY_PRINT) . "\n";
    exit(0);
}

$builder = new IndexBuilder(Db::getInstance(), $redis);
$totalT0 = microtime(true);

foreach ($shops as $idShop) {
    $res = $builder->rebuildShop($idShop);
    echo sprintf(
        "Shop #%d: gen v%d (prev v%d), %d products, %d combos, %d overrides, langs=[%s], %.2f ms\n",
        $res['shop_id'],
        $res['generation'],
        $res['previous_generation'],
        $res['products_indexed'],
        $res['combinations_indexed'],
        $res['price_overrides_count'],
        implode(',', $res['languages_cached']),
        $res['elapsed_ms']
    );
}

$info = $redis->getDbInfo();
$totalMs = round((microtime(true) - $totalT0) * 1000, 2);
echo sprintf(
    "Total rebuild elapsed: %.2f ms | Redis DB %d keys=%d mem=%.3f MB\n",
    $totalMs,
    $info['db'],
    $info['keys'],
    ($info['fs_bytes'] ?? 0) / 1048576
);
