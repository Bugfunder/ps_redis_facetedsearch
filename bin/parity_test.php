<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$psRoot = dirname(__DIR__, 3);
require_once $psRoot . '/config/config.inc.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once $psRoot . '/modules/ps_facetedsearch/ps_facetedsearch.php';
require_once $psRoot . '/modules/ps_facetedsearch/vendor/autoload.php';
require_once __DIR__ . '/../ps_redis_facetedsearch.php';

use PrestaShop\Module\FacetedSearch\Filters;
use PrestaShop\Module\FacetedSearch\Product\SearchFactory;
use PrestaShop\Module\FacetedSearch\Product\SearchProvider as NativeSearchProvider;
use PrestaShop\Module\FacetedSearch\URLSerializer;
use PrestaShop\PrestaShop\Core\Product\Search\ProductSearchContext;
use PrestaShop\PrestaShop\Core\Product\Search\ProductSearchQuery;
use PrestaShop\PrestaShop\Core\Product\Search\SortOrder;
use PsRedisFacetedSearch\Redis\RedisClient;
use PsRedisFacetedSearch\Search\PriceEvaluator;
use PsRedisFacetedSearch\Search\RedisSearchProvider;
use PsRedisFacetedSearch\Shadow\ParityComparator;

$db = Db::getInstance();
$context = Context::getContext();
$noFlush = in_array('--no-flush', $argv ?? [], true);
if (empty($_SERVER['HTTP_HOST'])) {
    $_SERVER['HTTP_HOST'] = (string) (Configuration::get('PS_SHOP_DOMAIN_SSL') ?: 'localhost');
}
if (empty($_SERVER['REQUEST_URI'])) {
    $_SERVER['REQUEST_URI'] = '/';
}

/** @var Ps_Facetedsearch|false $psFaceted */
$psFaceted = Module::getInstanceByName('ps_facetedsearch');
/** @var Ps_Redis_Facetedsearch|false $psRedis */
$psRedis = Module::getInstanceByName('ps_redis_facetedsearch');

if (!$psFaceted || !$psFaceted->active) {
    fwrite(STDERR, "ERROR: ps_facetedsearch is missing or inactive\n");
    exit(1);
}
if (!$psRedis || !$psRedis->active) {
    fwrite(STDERR, "ERROR: ps_redis_facetedsearch is missing or inactive\n");
    exit(1);
}

$redis = $psRedis->getRedisClient();
$builder = $psRedis->getIndexBuilder();
$comparator = new ParityComparator();

$failures = 0;
$passes = 0;

$setShopContext = static function (int $idShop, int $idLang, int $idCountry = 0, int $idCustomer = 0) use ($context, $psFaceted): void {
    $shop = new Shop($idShop);
    $context->shop = $shop;
    Shop::setContext(Shop::CONTEXT_SHOP, $idShop);

    $context->language = new Language($idLang);
    $defCurrency = (int) Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop);
    $context->currency = new Currency($defCurrency);
    if ($idCountry <= 0) {
        $idCountry = (int) Configuration::get('PS_COUNTRY_DEFAULT', null, null, $idShop);
    }
    $context->country = new Country($idCountry);

    if ($idCustomer > 0) {
        $context->customer = new Customer($idCustomer);
    } else {
        $cust = new Customer();
        $cust->id = 0;
        $cust->id_default_group = (int) Configuration::get('PS_UNIDENTIFIED_GROUP');
        $context->customer = $cust;
    }

    if (!$context->employee || !$context->employee->id) {
        $emp = new Employee(1);
        $context->employee = $emp;
    }
    $cart = new Cart();
    $cart->id_shop = $idShop;
    $cart->id_lang = $idLang;
    $cart->id_currency = $defCurrency;
    $cart->id_customer = (int) $context->customer->id;
    $context->cart = $cart;

    $ref = new ReflectionProperty($psFaceted, 'context');
    $ref->setAccessible(true);
    $ref->setValue($psFaceted, $context);
};

$makeNative = static function () use ($psFaceted): NativeSearchProvider {
    $s = new URLSerializer();
    $da = new Filters\DataAccessor($psFaceted->getDatabase());
    $p = new Filters\Provider($psFaceted->getDatabase());
    return new NativeSearchProvider(
        $psFaceted,
        new Filters\Converter($psFaceted->getContext(), $psFaceted->getDatabase(), $s, $da, $p),
        $s,
        $da,
        new SearchFactory(),
        $p
    );
};

$runParity = static function (
    string $label,
    int $idShop,
    int $idLang,
    int $idCategory,
    string $encodedFacets,
    string $orderField = 'position',
    string $orderDir = 'asc',
    int $perPage = 24,
    int $page = 1
) use (&$passes, &$failures, $context, $psFaceted, $psRedis, $redis, $builder, $comparator, $setShopContext, $makeNative): array {
    $setShopContext($idShop, $idLang);

    $searchCtx = new ProductSearchContext($context);
    $query = (new ProductSearchQuery())
        ->setQueryType('category')
        ->setIdCategory($idCategory)
        ->setEncodedFacets($encodedFacets)
        ->setSortOrder(new SortOrder('product', $orderField, $orderDir))
        ->setResultsPerPage($perPage)
        ->setPage($page);

    $native = $makeNative();
    $redisProvider = new RedisSearchProvider($psRedis, $psFaceted, $redis, $builder, $comparator);

    $t0 = microtime(true);
    $exp = $native->runQuery($searchCtx, clone $query);
    $nativeMs = round((microtime(true) - $t0) * 1000, 2);

    $t1 = microtime(true);
    $act = $redisProvider->runQuery($searchCtx, clone $query);
    $redisMs = round((microtime(true) - $t1) * 1000, 2);

    $cmp = $comparator->compare($exp, $act);
    if ($cmp['equal']) {
        $passes++;
        echo sprintf(
            "[PASS] %-48s total=%d | MySQL=%.2f ms vs Redis=%.2f ms\n",
            $label,
            $act->getTotalProductsCount(),
            $nativeMs,
            $redisMs
        );
    } else {
        $failures++;
        echo sprintf(
            "[FAIL] %-48s | MySQL total=%d vs Redis total=%d\n",
            $label,
            $exp->getTotalProductsCount(),
            $act->getTotalProductsCount()
        );
        echo "  Diffs: " . json_encode($cmp['diffs'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    }
    return ['expected' => $exp, 'actual' => $act];
};

$origPriceSliderFlag = (string) Configuration::getGlobalValue('PS_RFS_PRICE_FILTER_ENABLED');
$origAvailRadioFlag = (string) Configuration::getGlobalValue('PS_RFS_AVAILABILITY_RADIO');
Configuration::updateGlobalValue('PS_RFS_PRICE_FILTER_ENABLED', '0');
Configuration::updateGlobalValue('PS_RFS_AVAILABILITY_RADIO', '0');

$enabledShops = $psRedis->getEnabledShopIds();
if ($enabledShops === []) {
    $enabledShops = array_map('intval', Shop::getShops(true, null, true));
}
$shopTargets = [];
foreach ($enabledShops as $sId) {
    $topCat = (int) $db->getValue(
        "SELECT lc.id_category FROM " . _DB_PREFIX_ . "layered_category lc "
        . "INNER JOIN " . _DB_PREFIX_ . "category c ON (c.id_category = lc.id_category AND c.active = 1) "
        . "INNER JOIN " . _DB_PREFIX_ . "category_shop cs ON (cs.id_category = lc.id_category AND cs.id_shop = " . (int) $sId . ") "
        . "INNER JOIN " . _DB_PREFIX_ . "category_product cp ON (cp.id_category = lc.id_category) "
        . "INNER JOIN " . _DB_PREFIX_ . "product_shop ps ON (ps.id_product = cp.id_product AND ps.id_shop = " . (int) $sId . " AND ps.active = 1 AND ps.visibility IN ('both','catalog')) "
        . "WHERE lc.id_shop = " . (int) $sId . " AND lc.controller = 'category' "
        . "GROUP BY lc.id_category "
        . "ORDER BY COUNT(DISTINCT ps.id_product) DESC, COUNT(DISTINCT lc.`type`, COALESCE(lc.id_value, 0)) DESC"
    );
    if ($topCat > 0) {
        $shopTargets[(int) $sId] = $topCat;
    }
}
if ($shopTargets === []) {
    fwrite(STDERR, "ERROR: No active category with faceted filters found\n");
    exit(1);
}

$shopIdsList = array_keys($shopTargets);
$primaryShop = $shopIdsList[0];
$primaryCat = $shopTargets[$primaryShop];
$enLang = (int) Language::getIdByIso('en') ?: (int) Configuration::get('PS_LANG_DEFAULT');

try {
    // 1. Primary shop top category: unfiltered + availability + sorts + attr/feat/multi-facet
    $rPrimary = $runParity("Shop {$primaryShop} cat={$primaryCat} unfiltered pos asc", $primaryShop, $enLang, $primaryCat, '', 'position', 'asc');
    $runParity("Shop {$primaryShop} cat={$primaryCat} avail=In stock", $primaryShop, $enLang, $primaryCat, 'Availability-In stock', 'position', 'asc');
    $runParity("Shop {$primaryShop} cat={$primaryCat} sort name asc", $primaryShop, $enLang, $primaryCat, '', 'name', 'asc');
    $runParity("Shop {$primaryShop} cat={$primaryCat} sort name desc", $primaryShop, $enLang, $primaryCat, '', 'name', 'desc');
    $runParity("Shop {$primaryShop} cat={$primaryCat} sort date_add desc", $primaryShop, $enLang, $primaryCat, '', 'date_add', 'desc');
    $runParity("Shop {$primaryShop} cat={$primaryCat} sort sales desc", $primaryShop, $enLang, $primaryCat, '', 'sales', 'desc');

    $attrStub = null;
    $featStub = null;
    $multiStubs = [];
    foreach ($rPrimary['expected']->getFacetCollection()->getFacets() as $f) {
        if ($f->getType() === 'attribute_group' && $attrStub === null) {
            foreach ($f->getFilters() as $flt) {
                if ($flt->isDisplayed() && $flt->getMagnitude() > 0 && $flt->getNextEncodedFacets() !== '') {
                    $attrStub = $flt->getNextEncodedFacets();
                    $multiStubs[] = $attrStub;
                    break;
                }
            }
        } elseif ($f->getType() === 'feature' && $featStub === null) {
            foreach ($f->getFilters() as $flt) {
                if ($flt->isDisplayed() && $flt->getMagnitude() > 0 && $flt->getNextEncodedFacets() !== '') {
                    $featStub = $flt->getNextEncodedFacets();
                    $multiStubs[] = $featStub;
                    break;
                }
            }
        }
    }

    if ($attrStub !== null) {
        $runParity("Shop {$primaryShop} cat={$primaryCat} attr", $primaryShop, $enLang, $primaryCat, $attrStub, 'position', 'asc');
    }
    if ($featStub !== null) {
        $runParity("Shop {$primaryShop} cat={$primaryCat} feat", $primaryShop, $enLang, $primaryCat, $featStub, 'position', 'asc');
    }
    if (count($multiStubs) >= 2) {
        $combined = $multiStubs[0] . '/' . $multiStubs[1] . '/Availability-In stock';
        $runParity("Shop {$primaryShop} cat={$primaryCat} attr+feat+avail", $primaryShop, $enLang, $primaryCat, $combined, 'position', 'asc');
    }

    // Additional configured shops
    foreach ($shopIdsList as $idx => $sId) {
        if ($idx === 0) {
            continue;
        }
        $cId = $shopTargets[$sId];
        $rOther = $runParity("Shop {$sId} cat={$cId} unfiltered pos asc", $sId, $enLang, $cId, '', 'position', 'asc');
        $runParity("Shop {$sId} cat={$cId} avail=In stock", $sId, $enLang, $cId, 'Availability-In stock', 'position', 'asc');
        $otherStubs = [];
        foreach ($rOther['expected']->getFacetCollection()->getFacets() as $f) {
            if ($f->getType() === 'attribute_group' || $f->getType() === 'feature') {
                foreach ($f->getFilters() as $flt) {
                    if ($flt->isDisplayed() && $flt->getMagnitude() > 0 && $flt->getNextEncodedFacets() !== '') {
                        $otherStubs[] = $flt->getNextEncodedFacets();
                        break;
                    }
                }
                if (count($otherStubs) >= 2) {
                    break;
                }
            }
        }
        if (!empty($otherStubs[0])) {
            $runParity("Shop {$sId} cat={$cId} facet1", $sId, $enLang, $cId, $otherStubs[0], 'position', 'asc');
        }
        if (count($otherStubs) >= 2) {
            $runParity("Shop {$sId} cat={$cId} multi-facet", $sId, $enLang, $cId, $otherStubs[0] . '/' . $otherStubs[1], 'position', 'asc');
        }
    }

    // Empty / inactive category edge case
    $emptyCat = (int) $db->getValue(
        "SELECT c.id_category FROM " . _DB_PREFIX_ . "category c "
        . "INNER JOIN " . _DB_PREFIX_ . "category_shop cs ON (cs.id_category = c.id_category AND cs.id_shop = {$primaryShop}) "
        . "LEFT JOIN " . _DB_PREFIX_ . "category_product cp ON (cp.id_category = c.id_category) "
        . "WHERE c.id_parent > 0 AND (c.active = 0 OR cp.id_product IS NULL) "
        . "ORDER BY c.active ASC, c.id_category ASC"
    );
    if ($emptyCat > 0) {
        $runParity("Shop {$primaryShop} cat={$emptyCat} empty category", $primaryShop, $enLang, $emptyCat, '', 'position', 'asc');
    }

    // 2. Price sort order check
    $setShopContext($primaryShop, $enLang);
    $redisProvider = new RedisSearchProvider($psRedis, $psFaceted, $redis, $builder, $comparator);
    $priceQuery = (new ProductSearchQuery())
        ->setQueryType('category')
        ->setIdCategory($primaryCat)
        ->setSortOrder(new SortOrder('product', 'price', 'asc'))
        ->setResultsPerPage(300)
        ->setPage(1);
    $priceRes = $redisProvider->runQuery(new ProductSearchContext($context), $priceQuery);
    $genP = (int) $redis->getRaw(RedisClient::keyGen($primaryShop));
    $loadedP = $redis->mGet([RedisClient::keyPrice($primaryShop, $genP), RedisClient::keyPriceOverrides($primaryShop, $genP), RedisClient::keyCombos($primaryShop, $genP), RedisClient::keyMeta($primaryShop, $enLang)]);
    $peP = new PriceEvaluator($context, $loadedP[RedisClient::keyMeta($primaryShop, $enLang)], $loadedP[RedisClient::keyPrice($primaryShop, $genP)], $loadedP[RedisClient::keyPriceOverrides($primaryShop, $genP)] ?: [], $loadedP[RedisClient::keyCombos($primaryShop, $genP)] ?: []);
    $prevSortP = -1.0;
    $priceSortedOk = true;
    foreach ($priceRes->getProducts() as $pRow) {
        $sp = $peP->getSortPrice((int) $pRow['id_product'], 'asc');
        if ($sp + 0.0001 < $prevSortP) {
            $priceSortedOk = false;
            break;
        }
        $prevSortP = $sp;
    }
    $lpiCount = (int) $db->getValue("SELECT COUNT(*) FROM " . _DB_PREFIX_ . "layered_price_index WHERE id_shop={$primaryShop}");
    if ($priceSortedOk && $priceRes->getTotalProductsCount() > 0) {
        $passes++;
        echo sprintf("[PASS] %-48s count=%d (ps_layered_price_index=%d)\n", "Shop {$primaryShop} cat={$primaryCat} price asc order", $priceRes->getTotalProductsCount(), $lpiCount);
    } else {
        $failures++;
        echo "[FAIL] Shop {$primaryShop} cat={$primaryCat} price asc order invalid\n";
    }

    // 3. Multi-country VAT & group-reduction PriceEvaluator accuracy against Product::getPriceStatic()
    $ctryRows = $db->executeS(
        "SELECT c.id_country, c.iso_code FROM " . _DB_PREFIX_ . "country c "
        . "INNER JOIN " . _DB_PREFIX_ . "country_shop cs ON (cs.id_country = c.id_country AND cs.id_shop = {$primaryShop}) "
        . "WHERE c.active = 1 "
        . "ORDER BY CASE WHEN c.iso_code IN ('NL','DE','FR','US') THEN 0 ELSE 1 END, c.id_country ASC LIMIT 4"
    ) ?: [];
    $sampleProds = $db->executeS("SELECT ps.id_product FROM " . _DB_PREFIX_ . "product_shop ps WHERE ps.id_shop={$primaryShop} AND ps.active=1 AND ps.visibility IN ('both','catalog') ORDER BY ps.id_product DESC LIMIT 20");
    $sampleIds = array_map(static fn($r) => (int) $r['id_product'], $sampleProds ?: []);
    $ovP = $loadedP[RedisClient::keyPriceOverrides($primaryShop, $genP)] ?: [];
    if ($ovP !== []) {
        $sampleIds = array_values(array_unique(array_merge($sampleIds, array_slice(array_keys($ovP), 0, 5))));
    }

    foreach ($ctryRows as $cr) {
        $iso = (string) $cr['iso_code'];
        $idCtry = (int) $cr['id_country'];
        $setShopContext($primaryShop, $enLang, $idCtry, 0);
        $pe = new PriceEvaluator($context, $loadedP[RedisClient::keyMeta($primaryShop, $enLang)], $loadedP[RedisClient::keyPrice($primaryShop, $genP)], $ovP, $loadedP[RedisClient::keyCombos($primaryShop, $genP)] ?: []);
        $maxDiff = 0.0;
        foreach ($sampleIds as $idP) {
            $ev = $pe->evaluate($idP);
            $core = (float) Product::getPriceStatic($idP, $pe->isUseTax(), null, 2, null, false, true, 1, false, null);
            $diff = abs($ev['def'] - $core);
            if ($diff > $maxDiff) {
                $maxDiff = $diff;
            }
        }
        if ($maxDiff < 0.015) {
            $passes++;
            echo sprintf("[PASS] %-48s n=%d max_diff=%.4f\n", "PriceEvaluator country={$iso} VAT parity", count($sampleIds), $maxDiff);
        } else {
            $failures++;
            echo sprintf("[FAIL] %-48s max_diff=%.4f\n", "PriceEvaluator country={$iso} VAT parity", $maxDiff);
        }
    }

    $b2bCust = (int) $db->getValue(
        "SELECT c.id_customer FROM " . _DB_PREFIX_ . "customer c "
        . "INNER JOIN " . _DB_PREFIX_ . "group g ON g.id_group = c.id_default_group "
        . "WHERE c.active = 1 AND c.deleted = 0 AND (g.reduction > 0 OR g.price_display_method = 1) "
        . "ORDER BY c.id_default_group DESC"
    );
    if ($b2bCust > 0) {
        $defCtry = (int) Configuration::get('PS_COUNTRY_DEFAULT', null, null, $primaryShop);
        $setShopContext($primaryShop, $enLang, $defCtry, $b2bCust);
        $peB2b = new PriceEvaluator($context, $loadedP[RedisClient::keyMeta($primaryShop, $enLang)], $loadedP[RedisClient::keyPrice($primaryShop, $genP)], $ovP, $loadedP[RedisClient::keyCombos($primaryShop, $genP)] ?: []);
        $maxDiff = 0.0;
        foreach ($sampleIds as $idP) {
            $ev = $peB2b->evaluate($idP);
            $core = (float) Product::getPriceStatic($idP, $peB2b->isUseTax(), null, 2, null, false, true, 1, false, $b2bCust);
            $diff = abs($ev['def'] - $core);
            if ($diff > $maxDiff) {
                $maxDiff = $diff;
            }
        }
        if ($maxDiff < 0.015) {
            $passes++;
            echo sprintf("[PASS] %-48s grp=#%d max_diff=%.4f\n", 'PriceEvaluator customer group parity', $context->customer->id_default_group, $maxDiff);
        } else {
            $failures++;
            echo sprintf("[FAIL] %-48s max_diff=%.4f\n", 'PriceEvaluator customer group parity', $maxDiff);
        }
    }

    // 4. Incremental patchProduct() check
    $patchId = (int) $db->getValue(
        "SELECT cp.id_product FROM " . _DB_PREFIX_ . "category_product cp "
        . "INNER JOIN " . _DB_PREFIX_ . "product_shop ps ON (ps.id_product=cp.id_product AND ps.id_shop={$primaryShop} AND ps.active=1) "
        . "WHERE cp.id_category={$primaryCat}"
    );
    if ($patchId > 0 && $builder->patchProduct($patchId, $primaryShop)) {
        $passes++;
        echo "[PASS] Incremental patchProduct(#{$patchId}, shop={$primaryShop})\n";
        $runParity("Post-patch Shop {$primaryShop} cat={$primaryCat}", $primaryShop, $enLang, $primaryCat, '', 'position', 'asc');
    } else {
        $failures++;
        echo "[FAIL] Incremental patchProduct failed for #{$patchId}\n";
    }
} finally {
    Configuration::updateGlobalValue('PS_RFS_PRICE_FILTER_ENABLED', $origPriceSliderFlag !== '' ? $origPriceSliderFlag : '1');
    Configuration::updateGlobalValue('PS_RFS_AVAILABILITY_RADIO', $origAvailRadioFlag !== '' ? $origAvailRadioFlag : '1');
}

// 4b. Feature Checks: Displayed-Price Slider & Availability Radio
Configuration::updateGlobalValue('PS_RFS_PRICE_FILTER_ENABLED', '1');
Configuration::updateGlobalValue('PS_RFS_AVAILABILITY_RADIO', '1');
try {
    $redisProvider = new RedisSearchProvider($psRedis, $psFaceted, $redis, $builder, $comparator);
    $findPriceFacet = static function ($result) {
        $coll = $result->getFacetCollection();
        if (!$coll) {
            return null;
        }
        foreach ($coll->getFacets() as $f) {
            if ($f->getType() === 'price') {
                return $f;
            }
        }
        return null;
    };

    $setShopContext($primaryShop, $enLang);
    $scPrimary = new ProductSearchContext($context);
    $resFull = $redisProvider->runQuery($scPrimary, (new ProductSearchQuery())->setQueryType('category')->setIdCategory($primaryCat)->setResultsPerPage(500)->setPage(1));
    $pfFull = $findPriceFacet($resFull);
    $genF = (int) $redis->getRaw(RedisClient::keyGen($primaryShop));
    $lF = $redis->mGet([RedisClient::keyPrice($primaryShop, $genF), RedisClient::keyPriceOverrides($primaryShop, $genF), RedisClient::keyCombos($primaryShop, $genF), RedisClient::keyMeta($primaryShop, $enLang)]);
    $peF = new PriceEvaluator($context, $lF[RedisClient::keyMeta($primaryShop, $enLang)], $lF[RedisClient::keyPrice($primaryShop, $genF)], $lF[RedisClient::keyPriceOverrides($primaryShop, $genF)] ?: [], $lF[RedisClient::keyCombos($primaryShop, $genF)] ?: []);
    $allIds = array_map(static fn($r) => (int) $r['id_product'], $resFull->getProducts());
    list($expMin, $expMax) = $peF->getMinMaxRange($allIds);

    $gotMin = $pfFull ? (float) $pfFull->getProperty('min') : -1.0;
    $gotMax = $pfFull ? (float) $pfFull->getProperty('max') : -1.0;
    if ($pfFull && $pfFull->isDisplayed() && $pfFull->getWidgetType() === 'slider' && $gotMin === $expMin && $gotMax === $expMax && $gotMax > $gotMin) {
        $passes++;
        echo sprintf("[PASS] %-48s bounds=[%.0f,%.0f] n=%d\n", "Shop {$primaryShop} cat={$primaryCat} displayed price bounds", $gotMin, $gotMax, $resFull->getTotalProductsCount());
    } else {
        $failures++;
        echo sprintf("[FAIL] Shop {$primaryShop} cat={$primaryCat} price bounds expected=[%.0f,%.0f] got=[%.0f,%.0f]\n", $expMin, $expMax, $gotMin, $gotMax);
    }

    // Mid-range filter using currency sign & price label
    $currSign = (string) ($context->currency->sign ?: '€');
    $priceWord = (string) $context->getTranslator()->trans('Price', [], 'Modules.Facetedsearch.Shop');
    $midLow = floor($expMin + (($expMax - $expMin) * 0.25));
    $midHigh = ceil($expMin + (($expMax - $expMin) * 0.75));
    if ($midLow < $midHigh) {
        $encodedMid = "{$priceWord}-{$currSign}-{$midLow}-{$midHigh}";
        $resMid = $redisProvider->runQuery($scPrimary, (new ProductSearchQuery())->setQueryType('category')->setIdCategory($primaryCat)->setEncodedFacets($encodedMid)->setResultsPerPage(500)->setPage(1));
        $pfMid = $findPriceFacet($resMid);
        $fltMid = $pfMid ? ($pfMid->getFilters()[0] ?? null) : null;
        $midIds = array_map(static fn($r) => (int) $r['id_product'], $resMid->getProducts());
        $allInMid = true;
        foreach ($midIds as $pid) {
            $d = $peF->evaluate($pid)['def'];
            if ($d < $midLow || $d > $midHigh) {
                $allInMid = false;
                break;
            }
        }
        $midOk = $resMid->getTotalProductsCount() > 0 && $pfMid && (float) $pfMid->getProperty('min') === $expMin && (float) $pfMid->getProperty('max') === $expMax && $fltMid && $fltMid->isActive() && $fltMid->getValue() == [$midLow, $midHigh] && $allInMid;
        if ($midOk) {
            $passes++;
            echo sprintf("[PASS] %-48s filtered=%d/%d\n", "Price mid-range filter ({$encodedMid})", $resMid->getTotalProductsCount(), $resFull->getTotalProductsCount());
        } else {
            $failures++;
            echo "[FAIL] Price mid-range filter ({$encodedMid}) failed\n";
        }

        // Combined with Availability-In stock + Radio verification
        $resComb = $redisProvider->runQuery($scPrimary, (new ProductSearchQuery())->setQueryType('category')->setIdCategory($primaryCat)->setEncodedFacets("{$encodedMid}/Availability-In stock")->setResultsPerPage(50)->setPage(1));
        $availF = null;
        foreach ($resComb->getFacetCollection()->getFacets() as $f) {
            if ($f->getType() === 'availability') {
                $availF = $f;
                break;
            }
        }
        $inStockNext = null;
        $otherAvailNext = null;
        if ($availF) {
            foreach ($availF->getFilters() as $flt) {
                if ($flt->isActive()) {
                    $inStockNext = (string) $flt->getNextEncodedFacets();
                } else {
                    $otherAvailNext = (string) $flt->getNextEncodedFacets();
                }
            }
        }
        $radioOk = $availF && $availF->getWidgetType() === 'radio' && !$availF->isMultipleSelectionAllowed() && $inStockNext === $encodedMid && ($otherAvailNext === null || strpos($otherAvailNext, 'In stock') === false);
        if ($resComb->getTotalProductsCount() <= $resMid->getTotalProductsCount() && $radioOk) {
            $passes++;
            echo sprintf("[PASS] %-48s total=%d radio=1\n", 'Price+Availability radio mode & combined', $resComb->getTotalProductsCount());
        } else {
            $failures++;
            echo "[FAIL] Price+Availability radio mode failed\n";
        }

        // Overlapping clamp check ([midHigh, expMax + 200] -> clamped to [midHigh, expMax])
        $clampQuery = "{$priceWord}-{$currSign}-{$midHigh}-" . ($expMax + 200);
        $resClamp = $redisProvider->runQuery($scPrimary, (new ProductSearchQuery())->setQueryType('category')->setIdCategory($primaryCat)->setEncodedFacets($clampQuery)->setResultsPerPage(50)->setPage(1));
        $pfClamp = $findPriceFacet($resClamp);
        $fltClamp = $pfClamp ? ($pfClamp->getFilters()[0] ?? null) : null;
        if ($pfClamp && $fltClamp && $fltClamp->isActive() && $fltClamp->getValue() == [$midHigh, $expMax]) {
            $passes++;
            echo sprintf("[PASS] %-48s clamped=[%.0f,%.0f]\n", 'Out-of-bounds price slider clamping', $midHigh, $expMax);
        } else {
            $failures++;
            echo "[FAIL] Out-of-bounds price slider clamping failed\n";
        }
    }

    // Selection-range narrowing check
    $narrowed = false;
    foreach ($resFull->getFacetCollection()->getFacets() as $f) {
        if ($f->getType() === 'price') {
            continue;
        }
        foreach ($f->getFilters() as $flt) {
            if (!$flt->isDisplayed() || $flt->getMagnitude() < 2 || $flt->getNextEncodedFacets() === '') {
                continue;
            }
            $probeRes = $redisProvider->runQuery($scPrimary, (new ProductSearchQuery())->setQueryType('category')->setIdCategory($primaryCat)->setEncodedFacets($flt->getNextEncodedFacets())->setResultsPerPage(500)->setPage(1));
            $probePf = $findPriceFacet($probeRes);
            if ($probePf && $probePf->isDisplayed()) {
                $pMin = (float) $probePf->getProperty('min');
                $pMax = (float) $probePf->getProperty('max');
                if ($pMin > $expMin || $pMax < $expMax) {
                    $probeIds = array_map(static fn($r) => (int) $r['id_product'], $probeRes->getProducts());
                    list($eNMin, $eNMax) = $peF->getMinMaxRange($probeIds);
                    if ($pMin === $eNMin && $pMax === $eNMax) {
                        $narrowed = true;
                        $passes++;
                        echo sprintf("[PASS] %-48s [%.0f,%.0f] < [%.0f,%.0f]\n", 'Selection-range slider narrowing', $pMin, $pMax, $expMin, $expMax);
                        break 2;
                    }
                }
            }
        }
    }
    if (!$narrowed) {
        echo "[SKIP] Selection-range narrowing: all discrete subsets span full price range\n";
    }

    // Second active language localized price filter check (if available)
    $altLang = (int) $db->getValue(
        "SELECT l.id_lang FROM " . _DB_PREFIX_ . "lang l "
        . "INNER JOIN " . _DB_PREFIX_ . "lang_shop ls ON (ls.id_lang = l.id_lang AND ls.id_shop = {$primaryShop}) "
        . "WHERE l.active = 1 AND l.id_lang <> {$enLang} ORDER BY l.id_lang ASC"
    );
    if ($altLang > 0 && isset($midLow, $midHigh) && $midLow < $midHigh) {
        $setShopContext($primaryShop, $altLang);
        $scAlt = new ProductSearchContext($context);
        $altPriceWord = (string) $context->getTranslator()->trans('Price', [], 'Modules.Facetedsearch.Shop');
        $altEncoded = "{$altPriceWord}-{$currSign}-{$midLow}-{$midHigh}";
        $resAlt = $redisProvider->runQuery($scAlt, (new ProductSearchQuery())->setQueryType('category')->setIdCategory($primaryCat)->setEncodedFacets($altEncoded)->setResultsPerPage(24)->setPage(1));
        $pfAlt = $findPriceFacet($resAlt);
        $fltAlt = $pfAlt ? ($pfAlt->getFilters()[0] ?? null) : null;
        if ($resAlt->getTotalProductsCount() > 0 && $fltAlt && $fltAlt->isActive() && $fltAlt->getValue() == [$midLow, $midHigh]) {
            $passes++;
            echo sprintf("[PASS] %-48s filtered=%d/%d\n", "Localized price filter ({$altEncoded})", $resAlt->getTotalProductsCount(), $resFull->getTotalProductsCount());
        } else {
            $failures++;
            echo "[FAIL] Localized price filter ({$altEncoded}) failed\n";
        }
        $setShopContext($primaryShop, $enLang);
    }

    // Empty category hides price slider
    if ($emptyCat > 0) {
        $resEmpty = $redisProvider->runQuery($scPrimary, (new ProductSearchQuery())->setQueryType('category')->setIdCategory($emptyCat)->setResultsPerPage(24)->setPage(1));
        $pfEmpty = $findPriceFacet($resEmpty);
        if ($pfEmpty === null || !$pfEmpty->isDisplayed()) {
            $passes++;
            echo "[PASS] Empty category cat={$emptyCat} hides price slider\n";
        } else {
            $failures++;
            echo "[FAIL] Empty category cat={$emptyCat} should hide price slider\n";
        }
    }
} finally {
    Configuration::updateGlobalValue('PS_RFS_PRICE_FILTER_ENABLED', $origPriceSliderFlag !== '' ? $origPriceSliderFlag : '1');
    Configuration::updateGlobalValue('PS_RFS_AVAILABILITY_RADIO', $origAvailRadioFlag !== '' ? $origAvailRadioFlag : '1');
}

// 5. Fail-open FLUSHDB on isolated Redis DB -> hookProductSearchProvider returns null -> rebuild -> active again
if ($noFlush) {
    echo "[SKIP] Fail-open FLUSHDB skipped (--no-flush)\n";
} elseif ($redis->flushDatabase()) {
    $setShopContext($primaryShop, $enLang);
    $probeQuery = (new ProductSearchQuery())->setQueryType('category')->setIdCategory($primaryCat);
    $hookAfterFlush = $psRedis->hookProductSearchProvider(['query' => $probeQuery]);
    if ($hookAfterFlush === null) {
        $passes++;
        echo "[PASS] Fail-open after FLUSHDB: hookProductSearchProvider() returned null\n";
    } else {
        $failures++;
        echo "[FAIL] Expected null from hookProductSearchProvider() after FLUSHDB\n";
    }
    foreach ($shopIdsList as $sId) {
        $builder->rebuildShop($sId);
    }
    $hookAfterRebuild = $psRedis->hookProductSearchProvider(['query' => $probeQuery]);
    if ($hookAfterRebuild instanceof RedisSearchProvider) {
        $passes++;
        echo "[PASS] Recovery after rebuild: hookProductSearchProvider() returned RedisSearchProvider\n";
    } else {
        $failures++;
        echo "[FAIL] Expected RedisSearchProvider after rebuild\n";
    }
} else {
    $failures++;
    echo "[FAIL] flushDatabase() returned false\n";
}

echo sprintf("\n=== SUMMARY: %d passed, %d failed ===\n", $passes, $failures);
exit($failures > 0 ? 1 : 0);
