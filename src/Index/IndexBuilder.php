<?php

declare(strict_types=1);

namespace PsRedisFacetedSearch\Index;

use Configuration;
use Db;
use KSamuel\FacetedSearch\Index\Factory as IndexFactory;
use Language;
use PsRedisFacetedSearch\Redis\RedisClient;
use Shop;
use StockAvailable;

/**
 * Builds blue/green Redis DB 5 faceted search indexes, sidecar price/combination/sort vectors,
 * localized catalog metadata caches, and applies mutex-protected single-product incremental patches.
 */
class IndexBuilder
{
    private Db $db;
    private RedisClient $redis;

    public function __construct(Db $db, RedisClient $redis)
    {
        $this->db = $db;
        $this->redis = $redis;
    }

    /**
     * Full atomic blue/green rebuild for one operational shop.
     *
     * @return array<string, mixed>
     */
    public function rebuildShop(int $idShop): array
    {
        $t0 = microtime(true);
        $oldGen = (int) ($this->redis->getRaw(RedisClient::keyGen($idShop)) ?? 0);
        $newGen = $oldGen + 1;

        $dataset = $this->buildDataset($idShop, null);

        $index = (new IndexFactory())->create(IndexFactory::ARRAY_STORAGE);
        $storage = $index->getStorage();
        foreach ($dataset["records"] as $idProduct => $fields) {
            $storage->addRecord((int) $idProduct, $fields);
        }
        $storage->optimize();
        $exportedIdx = $storage->export();

        $okIdx = $this->redis->set(RedisClient::keyIdx($idShop, $newGen), $exportedIdx);
        $okPrice = $this->redis->set(RedisClient::keyPrice($idShop, $newGen), $dataset["prices"]);
        $okOv = $this->redis->set(RedisClient::keyPriceOverrides($idShop, $newGen), $dataset["price_overrides"]);
        $okCombos = $this->redis->set(RedisClient::keyCombos($idShop, $newGen), $dataset["combos"]);
        $okSort = $this->redis->set(RedisClient::keySort($idShop, $newGen), $dataset["sort"]);

        if (!$okIdx || !$okPrice || !$okOv || !$okCombos || !$okSort) {
            throw new \RuntimeException("Failed writing Redis DB {$this->redis->getDbIndex()} keys for shop {$idShop}: " . ($this->redis->getLastError() ?? "unknown error"));
        }

        if ($dataset["next_price_change"] !== null) {
            $this->redis->setRaw(RedisClient::keyPriceNextChange($idShop), (string) $dataset["next_price_change"]);
        } else {
            $this->redis->del([RedisClient::keyPriceNextChange($idShop)]);
        }

        // Atomic swap to new generation
        $this->redis->setRaw(RedisClient::keyGen($idShop), (string) $newGen);

        // Expire previous generation after grace window so in-flight requests finish cleanly
        if ($oldGen > 0) {
            foreach ($this->generationKeys($idShop, $oldGen) as $oldKey) {
                $this->redis->expire($oldKey, 60);
            }
        }

        // Rebuild localized metadata cache for all active languages of this shop
        $langs = $this->getActiveShopLanguageIds($idShop);
        foreach ($langs as $idLang) {
            $this->buildAndCacheMeta($idShop, $idLang);
        }

        $elapsedMs = round((microtime(true) - $t0) * 1000, 2);
        $this->redis->setIndexInfo($idShop, [
            'products_indexed' => (string) count($dataset['records']),
            'combinations_indexed' => (string) $dataset['combo_count'],
            'price_overrides' => (string) count($dataset['price_overrides']),
            'categories_indexed' => (string) count($exportedIdx['cat_direct'] ?? []),
            'languages' => implode(',', $langs),
            'elapsed_ms' => (string) $elapsedMs,
            'built_at' => date('Y-m-d H:i:s'),
        ]);
        return [
            "shop_id" => $idShop,
            "generation" => $newGen,
            "previous_generation" => $oldGen,
            "products_indexed" => count($dataset["records"]),
            "combinations_indexed" => $dataset["combo_count"],
            "price_overrides_count" => count($dataset["price_overrides"]),
            "languages_cached" => $langs,
            "elapsed_ms" => $elapsedMs,
        ];
    }

    /**
     * Incrementally patch or delete a single product in the active Redis generation.
     */
    public function patchProduct(int $idProduct, int $idShop): bool
    {
        if ($idProduct <= 0 || $idShop <= 0) {
            return false;
        }
        $genRaw = $this->redis->getRaw(RedisClient::keyGen($idShop));
        $gen = $genRaw !== null ? (int) $genRaw : 0;
        if ($gen <= 0) {
            return false;
        }

        $lockKey = RedisClient::keyLock($idShop);
        $token = null;
        for ($i = 0; $i < 10; $i++) {
            $token = $this->redis->acquireLock($lockKey, 3000);
            if ($token !== null) {
                break;
            }
            usleep(15000);
        }
        if ($token === null) {
            return false;
        }

        try {
            // Re-read active generation after acquiring mutex in case a rebuild just completed
            $gen = (int) ($this->redis->getRaw(RedisClient::keyGen($idShop)) ?? 0);
            if ($gen <= 0) {
                return false;
            }

            $keys = $this->generationKeys($idShop, $gen);
            $loaded = $this->redis->mGet($keys);
            $kIdx = $keys[0];
            $kPrice = $keys[1];
            $kOv = $keys[2];
            $kCombos = $keys[3];
            $kSort = $keys[4];

            if (!is_array($loaded[$kIdx]) || !is_array($loaded[$kPrice]) || !is_array($loaded[$kCombos]) || !is_array($loaded[$kSort])) {
                return false;
            }

            $index = (new IndexFactory())->create(IndexFactory::ARRAY_STORAGE);
            $storage = $index->getStorage();
            $storage->setData($loaded[$kIdx]);

            $prices = $loaded[$kPrice];
            $overrides = is_array($loaded[$kOv]) ? $loaded[$kOv] : [];
            $combos = $loaded[$kCombos];
            $sort = $loaded[$kSort];

            $dataset = $this->buildDataset($idShop, $idProduct);

            if (!isset($dataset["records"][$idProduct])) {
                // Inactive, deleted, or hidden from catalog
                $storage->deleteRecord($idProduct);
                unset($prices[$idProduct], $overrides[$idProduct], $combos[$idProduct]);
                unset($sort["date_add"][$idProduct], $sort["sales"][$idProduct], $sort["reference"][$idProduct], $sort["stock_flag"][$idProduct]);
                if (isset($sort["name"]) && is_array($sort["name"])) {
                    foreach ($sort["name"] as $langId => $map) {
                        unset($sort["name"][$langId][$idProduct]);
                    }
                }
                if (isset($sort["cat_pos"]) && is_array($sort["cat_pos"])) {
                    foreach ($sort["cat_pos"] as $catId => $map) {
                        unset($sort["cat_pos"][$catId][$idProduct]);
                    }
                }
            } else {
                $storage->replaceRecord($idProduct, $dataset["records"][$idProduct]);
                $prices[$idProduct] = $dataset["prices"][$idProduct];
                if (isset($dataset["price_overrides"][$idProduct])) {
                    $overrides[$idProduct] = $dataset["price_overrides"][$idProduct];
                } else {
                    unset($overrides[$idProduct]);
                }
                if (isset($dataset["combos"][$idProduct])) {
                    $combos[$idProduct] = $dataset["combos"][$idProduct];
                } else {
                    unset($combos[$idProduct]);
                }
                $sort["date_add"][$idProduct] = $dataset["sort"]["date_add"][$idProduct] ?? 0;
                $sort["sales"][$idProduct] = $dataset["sort"]["sales"][$idProduct] ?? 0;
                $sort["reference"][$idProduct] = $dataset["sort"]["reference"][$idProduct] ?? "";
                $sort["stock_flag"][$idProduct] = $dataset["sort"]["stock_flag"][$idProduct] ?? 0;

                if (isset($dataset["sort"]["name"]) && is_array($dataset["sort"]["name"])) {
                    foreach ($dataset["sort"]["name"] as $langId => $map) {
                        if (isset($map[$idProduct])) {
                            $sort["name"][$langId][$idProduct] = $map[$idProduct];
                        }
                    }
                }
                // Replace category positions for this product cleanly
                if (isset($sort["cat_pos"]) && is_array($sort["cat_pos"])) {
                    foreach ($sort["cat_pos"] as $catId => $map) {
                        unset($sort["cat_pos"][$catId][$idProduct]);
                    }
                }
                if (isset($dataset["sort"]["cat_pos"]) && is_array($dataset["sort"]["cat_pos"])) {
                    foreach ($dataset["sort"]["cat_pos"] as $catId => $map) {
                        if (isset($map[$idProduct])) {
                            $sort["cat_pos"][$catId][$idProduct] = $map[$idProduct];
                        }
                    }
                }
            }

            $this->redis->set($kIdx, $storage->export());
            $this->redis->set($kPrice, $prices);
            $this->redis->set($kOv, $overrides);
            $this->redis->set($kCombos, $combos);
            $this->redis->set($kSort, $sort);
            $this->redis->incrStat($idShop, "patches");

            return true;
        } finally {
            $this->redis->releaseLock($lockKey, $token);
        }
    }

    /**
     * Build and cache localized metadata (tax matrix, attribute/feature labels & swatches,
     * categories & group permissions, customer group reductions, and ps_layered_category templates).
     *
     * @return array<string, mixed>
     */
    public function buildAndCacheMeta(int $idShop, int $idLang): array
    {
        $prefix = _DB_PREFIX_;

        // 1. Attribute groups (for this shop, ordered like DataAccessor::getAttributesGroups)
        $agRows = $this->db->executeS(
            "SELECT ag.id_attribute_group, agl.public_name AS attribute_group_name, agl.name AS internal_name, "
            . "ag.is_color_group, ag.position, "
            . "IF(liaglv.url_name IS NULL OR liaglv.url_name = '', NULL, liaglv.url_name) AS url_name, "
            . "IF(liaglv.meta_title IS NULL OR liaglv.meta_title = '', NULL, liaglv.meta_title) AS meta_title "
            . "FROM {$prefix}attribute_group ag "
            . "INNER JOIN {$prefix}attribute_group_shop ags ON (ags.id_attribute_group = ag.id_attribute_group AND ags.id_shop = {$idShop}) "
            . "LEFT JOIN {$prefix}attribute_group_lang agl ON (agl.id_attribute_group = ag.id_attribute_group AND agl.id_lang = {$idLang}) "
            . "LEFT JOIN {$prefix}layered_indexable_attribute_group_lang_value liaglv ON (liaglv.id_attribute_group = ag.id_attribute_group AND liaglv.id_lang = {$idLang}) "
            . "GROUP BY ag.id_attribute_group ORDER BY ag.position ASC"
        ) ?: [];

        $attributeGroups = [];
        foreach ($agRows as $r) {
            $agId = (int) $r["id_attribute_group"];
            $attributeGroups[$agId] = [
                "id_attribute_group" => $agId,
                "attribute_group_name" => (string) ($r["attribute_group_name"] ?? $r["internal_name"] ?? ""),
                "is_color_group" => (int) ($r["is_color_group"] ?? 0),
                "url_name" => $r["url_name"] !== null ? (string) $r["url_name"] : null,
                "meta_title" => $r["meta_title"] !== null ? (string) $r["meta_title"] : null,
                "position" => (int) ($r["position"] ?? 0),
            ];
        }

        // 2. Attributes (ordered like DataAccessor::getAttributes: agl.name ASC, a.position ASC)
        $attrRows = $this->db->executeS(
            "SELECT DISTINCT a.id_attribute, a.color, a.position, al.name, agl.id_attribute_group, "
            . "IF(lialv.url_name IS NULL OR lialv.url_name = '', NULL, lialv.url_name) AS url_name, "
            . "IF(lialv.meta_title IS NULL OR lialv.meta_title = '', NULL, lialv.meta_title) AS meta_title "
            . "FROM {$prefix}attribute_group ag "
            . "INNER JOIN {$prefix}attribute_group_lang agl ON (ag.id_attribute_group = agl.id_attribute_group AND agl.id_lang = {$idLang}) "
            . "INNER JOIN {$prefix}attribute a ON (a.id_attribute_group = ag.id_attribute_group) "
            . "INNER JOIN {$prefix}attribute_lang al ON (a.id_attribute = al.id_attribute AND al.id_lang = {$idLang}) "
            . "INNER JOIN {$prefix}attribute_group_shop ags ON (ags.id_attribute_group = ag.id_attribute_group AND ags.id_shop = {$idShop}) "
            . "INNER JOIN {$prefix}attribute_shop ash ON (ash.id_attribute = a.id_attribute AND ash.id_shop = {$idShop}) "
            . "LEFT JOIN {$prefix}layered_indexable_attribute_lang_value lialv ON (a.id_attribute = lialv.id_attribute AND lialv.id_lang = {$idLang}) "
            . "ORDER BY agl.name ASC, a.position ASC"
        ) ?: [];

        $attributesByGroup = [];
        foreach ($attrRows as $r) {
            $agId = (int) $r["id_attribute_group"];
            $aId = (int) $r["id_attribute"];
            $hasTexture = defined("_PS_COL_IMG_DIR_") && @file_exists(_PS_COL_IMG_DIR_ . $aId . ".jpg");
            $attributesByGroup[$agId][$aId] = [
                "id_attribute" => $aId,
                "id_attribute_group" => $agId,
                "name" => (string) ($r["name"] ?? ""),
                "color" => (string) ($r["color"] ?? ""),
                "has_texture" => $hasTexture,
                "url_name" => $r["url_name"] !== null ? (string) $r["url_name"] : null,
                "meta_title" => $r["meta_title"] !== null ? (string) $r["meta_title"] : null,
                "position" => (int) ($r["position"] ?? 0),
            ];
        }

        // 3. Features & feature values
        $featRows = $this->db->executeS(
            "SELECT DISTINCT f.id_feature, f.position, fl.name, "
            . "IF(liflv.url_name IS NULL OR liflv.url_name = '', NULL, liflv.url_name) AS url_name, "
            . "IF(liflv.meta_title IS NULL OR liflv.meta_title = '', NULL, liflv.meta_title) AS meta_title "
            . "FROM {$prefix}feature f "
            . "INNER JOIN {$prefix}feature_shop fs ON (fs.id_feature = f.id_feature AND fs.id_shop = {$idShop}) "
            . "LEFT JOIN {$prefix}feature_lang fl ON (f.id_feature = fl.id_feature AND fl.id_lang = {$idLang}) "
            . "LEFT JOIN {$prefix}layered_indexable_feature_lang_value liflv ON (f.id_feature = liflv.id_feature AND liflv.id_lang = {$idLang}) "
            . "ORDER BY f.position ASC"
        ) ?: [];

        $features = [];
        foreach ($featRows as $r) {
            $fId = (int) $r["id_feature"];
            $features[$fId] = [
                "id_feature" => $fId,
                "name" => (string) ($r["name"] ?? ""),
                "url_name" => $r["url_name"] !== null ? (string) $r["url_name"] : null,
                "meta_title" => $r["meta_title"] !== null ? (string) $r["meta_title"] : null,
                "position" => (int) ($r["position"] ?? 0),
            ];
        }

        $fvRows = $this->db->executeS(
            "SELECT v.id_feature_value, v.id_feature, vl.value, "
            . "IF(lifvlv.url_name IS NULL OR lifvlv.url_name = '', NULL, lifvlv.url_name) AS url_name, "
            . "IF(lifvlv.meta_title IS NULL OR lifvlv.meta_title = '', NULL, lifvlv.meta_title) AS meta_title "
            . "FROM {$prefix}feature_value v "
            . "LEFT JOIN {$prefix}feature_value_lang vl ON (v.id_feature_value = vl.id_feature_value AND vl.id_lang = {$idLang}) "
            . "LEFT JOIN {$prefix}layered_indexable_feature_value_lang_value lifvlv ON (v.id_feature_value = lifvlv.id_feature_value AND lifvlv.id_lang = {$idLang}) "
            . "ORDER BY vl.value ASC"
        ) ?: [];

        $featureValues = [];
        foreach ($fvRows as $r) {
            $fId = (int) $r["id_feature"];
            $fvId = (int) $r["id_feature_value"];
            $featureValues[$fId][$fvId] = [
                "id_feature_value" => $fvId,
                "id_feature" => $fId,
                "value" => (string) ($r["value"] ?? ""),
                "url_name" => $r["url_name"] !== null ? (string) $r["url_name"] : null,
                "meta_title" => $r["meta_title"] !== null ? (string) $r["meta_title"] : null,
                "position" => isset($r["position"]) ? (int) $r["position"] : 0,
            ];
        }

        // 4. Categories (active = 1, matching Category::getAllCategoriesName + group restrictions)
        $catRows = $this->db->executeS(
            "SELECT c.id_category, c.id_parent, c.nleft, c.nright, c.level_depth, COALESCE(cs.position, c.position) AS position, cl.name "
            . "FROM {$prefix}category c "
            . "LEFT JOIN {$prefix}category_shop cs ON (cs.id_category = c.id_category AND cs.id_shop = {$idShop}) "
            . "LEFT JOIN {$prefix}category_lang cl ON (cl.id_category = c.id_category AND cl.id_lang = {$idLang} AND cl.id_shop = {$idShop}) "
            . "WHERE c.active = 1 "
            . "ORDER BY c.nleft ASC, position ASC"
        ) ?: [];

        $catGroupRows = $this->db->executeS("SELECT id_category, id_group FROM {$prefix}category_group") ?: [];
        $catGroups = [];
        foreach ($catGroupRows as $cg) {
            $catGroups[(int) $cg["id_category"]][] = (int) $cg["id_group"];
        }

        $categories = [];
        foreach ($catRows as $r) {
            $cId = (int) $r["id_category"];
            $categories[$cId] = [
                "id_category" => $cId,
                "id_parent" => (int) $r["id_parent"],
                "name" => (string) ($r["name"] ?? ""),
                "nleft" => (int) $r["nleft"],
                "nright" => (int) $r["nright"],
                "level_depth" => (int) $r["level_depth"],
                "position" => (int) $r["position"],
                "groups" => $catGroups[$cId] ?? [],
            ];
        }

        // 5. Manufacturers
        $manRows = $this->db->executeS(
            "SELECT DISTINCT m.id_manufacturer, m.name "
            . "FROM {$prefix}manufacturer m "
            . "INNER JOIN {$prefix}manufacturer_shop ms ON (ms.id_manufacturer = m.id_manufacturer AND ms.id_shop = {$idShop}) "
            . "ORDER BY m.name ASC"
        ) ?: [];
        $manufacturers = [];
        foreach ($manRows as $r) {
            $manufacturers[(int) $r["id_manufacturer"]] = (string) $r["name"];
        }

        // 6. Customer groups (reduction & price display method)
        $grpRows = $this->db->executeS("SELECT id_group, reduction, price_display_method FROM {$prefix}group") ?: [];
        $groups = [];
        foreach ($grpRows as $r) {
            $groups[(int) $r["id_group"]] = [
                "reduction" => (float) $r["reduction"],
                "price_display_method" => (int) $r["price_display_method"],
            ];
        }

        // 6b. Category-level product group reductions cache (B2B wholesale overrides)
        $pgrRows = $this->db->executeS("SELECT id_group, id_product, reduction FROM {$prefix}product_group_reduction_cache") ?: [];
        $productGroupReductions = [];
        foreach ($pgrRows as $r) {
            $productGroupReductions[(int) $r["id_group"]][(int) $r["id_product"]] = (float) $r["reduction"];
        }

        // 7. Tax rates matrix: tax_rates[id_tax_rules_group][id_country] = float rate (percentage e.g. 21.0)
        $taxRows = $this->db->executeS(
            "SELECT tr.id_tax_rules_group, tr.id_country, t.rate "
            . "FROM {$prefix}tax_rule tr "
            . "INNER JOIN {$prefix}tax t ON (t.id_tax = tr.id_tax AND t.active = 1) "
            . "WHERE tr.id_state = 0 "
            . "ORDER BY tr.id_tax_rules_group ASC, tr.id_country ASC, tr.id_tax_rule ASC"
        ) ?: [];
        $taxRates = [];
        foreach ($taxRows as $r) {
            $trg = (int) $r["id_tax_rules_group"];
            $ctry = (int) $r["id_country"];
            if (!isset($taxRates[$trg][$ctry])) {
                $taxRates[$trg][$ctry] = (float) $r["rate"];
            }
        }

        // 8. Configured layered filters per (controller, id_category)
        $lcRows = $this->db->executeS(
            "SELECT controller, id_category, `type`, id_value, filter_show_limit, filter_type "
            . "FROM {$prefix}layered_category "
            . "WHERE id_shop = {$idShop} "
            . "GROUP BY controller, id_category, `type`, id_value "
            . "ORDER BY position ASC"
        ) ?: [];
        $filterTemplates = [];
        foreach ($lcRows as $r) {
            $key = (string) $r["controller"] . ":" . (int) $r["id_category"];
            $filterTemplates[$key][] = [
                "type" => (string) $r["type"],
                "id_value" => $r["id_value"] !== null ? (int) $r["id_value"] : null,
                "filter_show_limit" => (int) ($r["filter_show_limit"] ?? 0),
                "filter_type" => (int) ($r["filter_type"] ?? 0),
            ];
        }

        $meta = [
            "shop_id" => $idShop,
            "lang_id" => $idLang,
            "built_at" => time(),
            "attribute_groups" => $attributeGroups,
            "attributes" => $attributesByGroup,
            "features" => $features,
            "feature_values" => $featureValues,
            "categories" => $categories,
            "manufacturers" => $manufacturers,
            "groups" => $groups,
            "product_group_reductions" => $productGroupReductions,
            "tax_rates" => $taxRates,
            "filter_templates" => $filterTemplates,
        ];

        $this->redis->set(RedisClient::keyMeta($idShop, $idLang), $meta);
        return $meta;
    }

    public function invalidateMeta(int $idShop): void
    {
        $this->redis->delByPattern("fs:meta:s{$idShop}:*");
    }

    /**
     * Query MariaDB and assemble records + sidecars for either all products or one product.
     *
     * @return array<string, mixed>
     */
    private function buildDataset(int $idShop, ?int $onlyProductId = null): array
    {
        $prefix = _DB_PREFIX_;
        $productFilterSql = $onlyProductId !== null ? " AND p.id_product = " . (int) $onlyProductId : "";

        // Base active catalog products matching MySQL adapter addCommonFilters (active=1, visibility in both/catalog)
        $prodRows = $this->db->executeS(
            "SELECT p.id_product, p.id_manufacturer, p.id_supplier, p.reference, p.weight, p.date_add, "
            . "p.condition, ps.id_category_default, ps.on_sale, ps.price, ps.id_tax_rules_group, ps.ecotax, "
            . "COALESCE(psales.quantity, 0) AS sales "
            . "FROM {$prefix}product p "
            . "INNER JOIN {$prefix}product_shop ps ON (ps.id_product = p.id_product AND ps.id_shop = {$idShop} AND ps.active = 1 AND ps.visibility IN ('both', 'catalog')) "
            . "LEFT JOIN {$prefix}product_sale psales ON (psales.id_product = p.id_product) "
            . "WHERE 1 {$productFilterSql}"
        ) ?: [];

        if ($prodRows === []) {
            return [
                "records" => [],
                "prices" => [],
                "price_overrides" => [],
                "combos" => [],
                "sort" => ["date_add" => [], "sales" => [], "reference" => [], "stock_flag" => [], "name" => [], "cat_pos" => []],
                "next_price_change" => null,
                "combo_count" => 0,
            ];
        }

        $productIds = [];
        $prodMap = [];
        foreach ($prodRows as $r) {
            $idP = (int) $r["id_product"];
            $productIds[] = $idP;
            $prodMap[$idP] = $r;
        }
        $inSql = implode(",", $productIds);

        // Active categories + ancestors + group access
        $allCats = $this->db->executeS("SELECT id_category, nleft, nright FROM {$prefix}category WHERE active = 1") ?: [];
        $catAncestors = [];
        foreach ($allCats as $c) {
            $cId = (int) $c["id_category"];
            $nl = (int) $c["nleft"];
            $nr = (int) $c["nright"];
            foreach ($allCats as $anc) {
                if ((int) $anc["nleft"] <= $nl && (int) $anc["nright"] >= $nr) {
                    $catAncestors[$cId][] = (int) $anc["id_category"];
                }
            }
        }
        $cgRows = $this->db->executeS("SELECT id_category, id_group FROM {$prefix}category_group") ?: [];
        $catGroupMap = [];
        foreach ($cgRows as $cg) {
            $catGroupMap[(int) $cg["id_category"]][] = (int) $cg["id_group"];
        }

        $cpRows = $this->db->executeS(
            "SELECT cp.id_product, cp.id_category, cp.position "
            . "FROM {$prefix}category_product cp "
            . "INNER JOIN {$prefix}category c ON (cp.id_category = c.id_category AND c.active = 1) "
            . "WHERE cp.id_product IN ({$inSql})"
        ) ?: [];

        $prodCatDirect = [];
        $prodCatTree = [];
        $prodGroups = [];
        $catPos = [];
        foreach ($cpRows as $r) {
            $idP = (int) $r["id_product"];
            $idC = (int) $r["id_category"];
            $prodCatDirect[$idP][$idC] = true;
            $catPos[$idC][$idP] = (int) $r["position"];
            foreach ($catAncestors[$idC] ?? [$idC] as $ancId) {
                $prodCatTree[$idP][$ancId] = true;
            }
            foreach ($catGroupMap[$idC] ?? [] as $gid) {
                $prodGroups[$idP][$gid] = true;
            }
        }

        // Suppliers (matching product_supplier + default id_supplier)
        $suppRows = $this->db->executeS(
            "SELECT DISTINCT id_product, id_supplier FROM {$prefix}product_supplier WHERE id_product IN ({$inSql})"
        ) ?: [];
        $prodSupps = [];
        foreach ($suppRows as $r) {
            $sId = (int) $r["id_supplier"];
            if ($sId > 0) {
                $prodSupps[(int) $r["id_product"]][$sId] = true;
            }
        }

        // Features
        $fpRows = $this->db->executeS(
            "SELECT DISTINCT id_product, id_feature, id_feature_value FROM {$prefix}feature_product WHERE id_product IN ({$inSql})"
        ) ?: [];
        $prodFeatures = [];
        foreach ($fpRows as $r) {
            $prodFeatures[(int) $r["id_product"]][(int) $r["id_feature"]][] = (int) $r["id_feature_value"];
        }

        // Combinations & attributes
        // Match MySQL.php (which joins product_attribute + product_attribute_combination + attribute)
        // while sourcing multishop price impact & default flag from product_attribute_shop when present.
        $comboRows = $this->db->executeS(
            "SELECT pa.id_product, pa.id_product_attribute, "
            . "COALESCE(pas.price, pa.price) AS pa_price, "
            . "COALESCE(pas.default_on, pa.default_on, 0) AS default_on, "
            . "pac.id_attribute, a.id_attribute_group "
            . "FROM {$prefix}product_attribute pa "
            . "LEFT JOIN {$prefix}product_attribute_shop pas ON (pas.id_product_attribute = pa.id_product_attribute AND pas.id_shop = {$idShop}) "
            . "LEFT JOIN {$prefix}product_attribute_combination pac ON (pac.id_product_attribute = pa.id_product_attribute) "
            . "LEFT JOIN {$prefix}attribute a ON (a.id_attribute = pac.id_attribute) "
            . "WHERE pa.id_product IN ({$inSql}) "
            . "ORDER BY pa.id_product ASC, pa.id_product_attribute ASC, pac.id_attribute ASC"
        ) ?: [];

        $rawCombos = [];
        $prodAttrGroups = [];
        foreach ($comboRows as $r) {
            $idP = (int) $r["id_product"];
            $idPa = (int) $r["id_product_attribute"];
            if (!isset($rawCombos[$idP][$idPa])) {
                $rawCombos[$idP][$idPa] = [
                    "attrs" => [],
                    "price_impact" => (float) $r["pa_price"],
                    "default_on" => (int) ($r["default_on"] ?? 0),
                ];
            }
            if ($r["id_attribute"] !== null && $r["id_attribute_group"] !== null) {
                $idA = (int) $r["id_attribute"];
                $idAg = (int) $r["id_attribute_group"];
                $rawCombos[$idP][$idPa]["attrs"][] = $idA;
                $prodAttrGroups[$idP][$idAg][$idA] = true;
            }
        }

        // Stock rows (respecting ShopGroup share_stock)
        $shopObj = new Shop($idShop);
        $shopGroup = $shopObj->getGroup();
        $stockWhere = (!empty($shopGroup->share_stock))
            ? "id_shop = 0 AND id_shop_group = " . (int) $shopGroup->id
            : "id_shop = {$idShop}";

        $saRows = $this->db->executeS(
            "SELECT id_product, id_product_attribute, quantity, out_of_stock "
            . "FROM {$prefix}stock_available "
            . "WHERE {$stockWhere} AND id_product IN ({$inSql})"
        ) ?: [];
        $stockMap = [];
        foreach ($saRows as $r) {
            $stockMap[(int) $r["id_product"]][(int) $r["id_product_attribute"]] = [
                "qty" => (int) $r["quantity"],
                "oos" => (int) $r["out_of_stock"],
            ];
        }

        // Active & upcoming specific prices
        $nowTs = time();
        $nowSql = date("Y-m-d H:i:s", $nowTs);
        $spRows = $this->db->executeS(
            "SELECT id_product, id_product_attribute, id_shop, id_currency, id_country, id_group, "
            . "from_quantity, price, reduction, reduction_type, reduction_tax, `from`, `to` "
            . "FROM {$prefix}specific_price "
            . "WHERE id_shop IN (0, {$idShop}) AND id_customer = 0 AND id_cart = 0 AND id_product IN ({$inSql}) "
            . "ORDER BY id_shop DESC, id_product_attribute DESC, id_specific_price DESC"
        ) ?: [];

        $nextChangeTs = null;
        $activeUniformSp = [];
        $prodHasDiscount = [];
        $priceOverrides = [];

        $defCurrency = (int) Configuration::get("PS_CURRENCY_DEFAULT");
        $defCountry = (int) Configuration::get("PS_COUNTRY_DEFAULT");
        $defGroup = (int) Configuration::get("PS_UNIDENTIFIED_GROUP");

        foreach ($spRows as $sp) {
            $fromStr = (string) ($sp["from"] ?? "0000-00-00 00:00:00");
            $toStr = (string) ($sp["to"] ?? "0000-00-00 00:00:00");

            if ($fromStr !== "0000-00-00 00:00:00") {
                $ts = strtotime($fromStr);
                if ($ts !== false && $ts > $nowTs && ($nextChangeTs === null || $ts < $nextChangeTs)) {
                    $nextChangeTs = $ts;
                }
            }
            if ($toStr !== "0000-00-00 00:00:00") {
                $ts = strtotime($toStr);
                if ($ts !== false && $ts > $nowTs && ($nextChangeTs === null || $ts < $nextChangeTs)) {
                    $nextChangeTs = $ts;
                }
            }

            $isActiveNow = ($fromStr === "0000-00-00 00:00:00" || $nowSql >= $fromStr)
                && ($toStr === "0000-00-00 00:00:00" || $nowSql <= $toStr);
            if (!$isActiveNow) {
                continue;
            }

            $idP = (int) $sp["id_product"];
            $spCur = (int) $sp["id_currency"];
            $spCtry = (int) $sp["id_country"];
            $spGrp = (int) $sp["id_group"];
            $spFq = (int) $sp["from_quantity"];
            $red = (float) $sp["reduction"];

            // Highlight "Discounted" matches MySQL.php::getFieldMapping()[reduction]
            if ($red > 0 && $spFq === 1
                && ($spCur === 0 || $spCur === $defCurrency)
                && ($spCtry === 0 || $spCtry === $defCountry)
                && ($spGrp === 0 || $spGrp === $defGroup)
            ) {
                $prodHasDiscount[$idP] = true;
            }

            $isUniform = ($spCur === 0 && $spCtry === 0 && $spGrp === 0 && $spFq <= 1);
            $isVatIncludedAmount = ($sp["reduction_type"] === "amount" && $red > 0 && (int) $sp["reduction_tax"] === 1);
            if (!$isUniform || $isVatIncludedAmount) {
                $priceOverrides[$idP] = true;
            }
            if ($isUniform) {
                $idPa = (int) $sp["id_product_attribute"];
                if (!isset($activeUniformSp[$idP][$idPa])) {
                    $activeUniformSp[$idP][$idPa] = $sp;
                }
            }
        }

        // Localized product names for sorting across active shop languages
        $langs = $this->getActiveShopLanguageIds($idShop);
        $langIn = implode(",", $langs ?: [(int) Configuration::get("PS_LANG_DEFAULT")]);
        $nameRows = $this->db->executeS(
            "SELECT id_product, id_lang, name FROM {$prefix}product_lang "
            . "WHERE id_shop = {$idShop} AND id_lang IN ({$langIn}) AND id_product IN ({$inSql})"
        ) ?: [];
        $namesByLang = [];
        foreach ($nameRows as $r) {
            $namesByLang[(int) $r["id_lang"]][(int) $r["id_product"]] = (string) $r["name"];
        }

        $psOrderOutOfStock = (bool) Configuration::get("PS_ORDER_OUT_OF_STOCK", null, null, $idShop);

        $records = [];
        $prices = [];
        $combosOut = [];
        $sortDateAdd = [];
        $sortSales = [];
        $sortRef = [];
        $sortStockFlag = [];
        $totalComboCount = 0;

        foreach ($prodMap as $idP => $p) {
            $fields = [];

            if (!empty($prodCatDirect[$idP])) {
                $fields["cat_direct"] = array_keys($prodCatDirect[$idP]);
            }
            if (!empty($prodCatTree[$idP])) {
                $fields["cat_tree"] = array_keys($prodCatTree[$idP]);
            }
            $fields["cat_default"] = [(int) $p["id_category_default"]];

            if (!empty($prodGroups[$idP])) {
                $fields["grp"] = array_keys($prodGroups[$idP]);
            }

            if ((int) $p["id_manufacturer"] > 0) {
                $fields["manuf"] = [(int) $p["id_manufacturer"]];
            }

            $suppSet = $prodSupps[$idP] ?? [];
            if ((int) $p["id_supplier"] > 0) {
                $suppSet[(int) $p["id_supplier"]] = true;
            }
            if ($suppSet !== []) {
                $fields["supp"] = array_keys($suppSet);
            }

            $fields["cond"] = [(string) ($p["condition"] ?: "new")];

            $extras = [];
            if ((int) $p["on_sale"] === 1) {
                $extras[] = "sale";
            }
            if (!empty($prodHasDiscount[$idP])) {
                $extras[] = "discount";
            }
            if ($extras !== []) {
                $fields["extras"] = $extras;
            }

            foreach ($prodAttrGroups[$idP] ?? [] as $agId => $attrSet) {
                $fields["ag_{$agId}"] = array_keys($attrSet);
            }
            foreach ($prodFeatures[$idP] ?? [] as $fId => $fvIds) {
                $fields["f_{$fId}"] = $fvIds;
            }

            $basePriceEx = (float) $p["price"];
            $prodCombos = $rawCombos[$idP] ?? [];
            $availSet = [];
            $comboList = [];
            $minEx = null;
            $maxEx = null;
            $defEx = null;

            if ($prodCombos !== []) {
                $sumQty = 0;
                foreach ($prodCombos as $idPa => $cInfo) {
                    $st = $stockMap[$idP][$idPa] ?? ["qty" => 0, "oos" => 2];
                    $qty = (int) $st["qty"];
                    $oos = (int) $st["oos"];
                    $sumQty += $qty;

                    $allowOos = ($oos === 2) ? $psOrderOutOfStock : ($oos === 1);
                    if ($qty > 0) {
                        $availSet[2] = true; // IN_STOCK
                        $availSet[1] = true; // AVAILABLE
                    } elseif ($allowOos) {
                        $availSet[1] = true; // AVAILABLE
                    } else {
                        $availSet[0] = true; // NOT_AVAILABLE
                    }

                    $sp = $activeUniformSp[$idP][$idPa] ?? ($activeUniformSp[$idP][0] ?? null);
                    $cPriceEx = round($this->applyUniformSpecificPrice($basePriceEx, $cInfo["price_impact"], $sp), 6);
                    if ($minEx === null || $cPriceEx < $minEx) {
                        $minEx = $cPriceEx;
                    }
                    if ($maxEx === null || $cPriceEx > $maxEx) {
                        $maxEx = $cPriceEx;
                    }
                    if (!empty($cInfo["default_on"]) || $defEx === null) {
                        $defEx = $cPriceEx;
                    }

                    // Tuple: [id_pa, attrs, qty, oos, price_ex_float, default_on]
                    $comboList[] = [$idPa, $cInfo["attrs"], $qty, $oos, $cPriceEx, (int) $cInfo["default_on"]];
                    $totalComboCount++;
                }
                $combosOut[$idP] = $comboList;
                $prodSa = $stockMap[$idP][0] ?? ["oos" => 2];
                $prodAllowOos = ($prodSa["oos"] === 2) ? $psOrderOutOfStock : ((int) $prodSa["oos"] === 1);
                $sortStockFlag[$idP] = ($sumQty > 0) ? 0 : ($prodAllowOos ? 1 : 2);
            } else {
                $st = $stockMap[$idP][0] ?? ["qty" => 0, "oos" => 2];
                $qty = (int) $st["qty"];
                $oos = (int) $st["oos"];
                $allowOos = ($oos === 2) ? $psOrderOutOfStock : ($oos === 1);
                if ($qty > 0) {
                    $availSet[2] = true;
                    $availSet[1] = true;
                    $sortStockFlag[$idP] = 0;
                } elseif ($allowOos) {
                    $availSet[1] = true;
                    $sortStockFlag[$idP] = 1;
                } else {
                    $availSet[0] = true;
                    $sortStockFlag[$idP] = 2;
                }

                $sp = $activeUniformSp[$idP][0] ?? null;
                $sPriceEx = round($this->applyUniformSpecificPrice($basePriceEx, 0.0, $sp), 6);
                $minEx = $sPriceEx;
                $maxEx = $sPriceEx;
                $defEx = $sPriceEx;
            }

            if ($availSet !== []) {
                $fields["avail"] = array_keys($availSet);
            }

            $records[$idP] = $fields;
            $prices[$idP] = [
                $minEx ?? 0.0,
                $maxEx ?? 0.0,
                $defEx ?? 0.0,
                (int) $p["id_tax_rules_group"],
                round((float) $p["ecotax"], 6),
                (float) $p["weight"],
            ];

            $sortDateAdd[$idP] = (string) $p["date_add"];
            $sortSales[$idP] = (int) $p["sales"];
            $sortRef[$idP] = (string) ($p["reference"] ?? "");
        }

        return [
            "records" => $records,
            "prices" => $prices,
            "price_overrides" => $priceOverrides,
            "combos" => $combosOut,
            "sort" => [
                "date_add" => $sortDateAdd,
                "sales" => $sortSales,
                "reference" => $sortRef,
                "stock_flag" => $sortStockFlag,
                "name" => $namesByLang,
                "cat_pos" => $catPos,
            ],
            "next_price_change" => $nextChangeTs,
            "combo_count" => $totalComboCount,
        ];
    }

    /**
     * @param array<string, mixed>|null $sp
     */
    private function applyUniformSpecificPrice(float $basePriceEx, float $priceImpact, ?array $sp): float
    {
        if ($sp === null) {
            return max(0.0, $basePriceEx + $priceImpact);
        }
        $fixedPrice = (float) ($sp["price"] ?? -1);
        $spIdPa = (int) ($sp["id_product_attribute"] ?? 0);
        if ($fixedPrice >= 0.0) {
            $priceEx = $fixedPrice;
            if ($spIdPa === 0) {
                $priceEx += $priceImpact;
            }
        } else {
            $priceEx = $basePriceEx + $priceImpact;
        }
        $red = (float) ($sp["reduction"] ?? 0.0);
        if ($red > 0.0) {
            if (($sp["reduction_type"] ?? "") === "percentage") {
                $priceEx *= (1.0 - $red);
            } elseif (($sp["reduction_type"] ?? "") === "amount" && (int) ($sp["reduction_tax"] ?? 0) === 0) {
                $priceEx -= $red;
            }
        }
        return max(0.0, $priceEx);
    }

    /**
     * @return array<int, string>
     */
    private function generationKeys(int $idShop, int $gen): array
    {
        return [
            RedisClient::keyIdx($idShop, $gen),
            RedisClient::keyPrice($idShop, $gen),
            RedisClient::keyPriceOverrides($idShop, $gen),
            RedisClient::keyCombos($idShop, $gen),
            RedisClient::keySort($idShop, $gen),
        ];
    }

    /**
     * @return array<int, int>
     */
    private function getActiveShopLanguageIds(int $idShop): array
    {
        $rows = Language::getLanguages(true, $idShop);
        $ids = [];
        foreach ($rows as $l) {
            $ids[] = (int) $l["id_lang"];
        }
        if ($ids === []) {
            $ids[] = (int) Configuration::get("PS_LANG_DEFAULT", null, null, $idShop);
        }
        return array_values(array_unique($ids));
    }
}
