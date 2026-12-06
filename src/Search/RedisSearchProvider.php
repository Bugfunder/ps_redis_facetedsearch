<?php

declare(strict_types=1);

namespace PsRedisFacetedSearch\Search;

use Configuration;
use Context;
use Group;
use KSamuel\FacetedSearch\Filter\FilterInterface;
use KSamuel\FacetedSearch\Filter\ValueFilter;
use KSamuel\FacetedSearch\Filter\ValueIntersectionFilter;
use KSamuel\FacetedSearch\Index\Factory as IndexFactory;
use KSamuel\FacetedSearch\Index\IndexInterface;
use KSamuel\FacetedSearch\Query\AggregationQuery;
use KSamuel\FacetedSearch\Query\SearchQuery;
use Module;
use PrestaShop\Module\FacetedSearch\Definition\Availability;
use PrestaShop\Module\FacetedSearch\Filters;
use PrestaShop\Module\FacetedSearch\Product\CoreSearchBackport;
use PrestaShop\Module\FacetedSearch\Product\SearchFactory;
use PrestaShop\Module\FacetedSearch\Product\SearchProvider as NativeSearchProvider;
use PrestaShop\Module\FacetedSearch\URLSerializer;
use PrestaShop\PrestaShop\Core\Localization\Locale;
use PrestaShop\PrestaShop\Core\Product\Search\FacetCollection;
use PrestaShop\PrestaShop\Core\Product\Search\FacetsRendererInterface;
use PrestaShop\PrestaShop\Core\Product\Search\ProductSearchContext;
use PrestaShop\PrestaShop\Core\Product\Search\ProductSearchProviderInterface;
use PrestaShop\PrestaShop\Core\Product\Search\ProductSearchQuery;
use PrestaShop\PrestaShop\Core\Product\Search\ProductSearchResult;
use PrestaShop\PrestaShop\Core\Product\Search\SortOrder;
use Ps_Facetedsearch;
use PsRedisFacetedSearch\Index\IndexBuilder;
use PsRedisFacetedSearch\Redis\RedisClient;
use PsRedisFacetedSearch\Shadow\ParityComparator;
use Throwable;
use Tools;

/**
 * Redis + k-samuel/faceted-search implementation of PrestaShop's ProductSearchProviderInterface
 * and FacetsRendererInterface, preserving parity with ps_facetedsearch v5.1.0 with fail-open fallback.
 */
class RedisSearchProvider implements ProductSearchProviderInterface, FacetsRendererInterface
{
    private Module $module;
    private Ps_Facetedsearch $psFacetedSearch;
    private RedisClient $redis;
    private IndexBuilder $indexBuilder;
    private ParityComparator $comparator;

    public function __construct(
        Module $module,
        Ps_Facetedsearch $psFacetedSearch,
        RedisClient $redis,
        IndexBuilder $indexBuilder,
        ParityComparator $comparator
    ) {
        $this->module = $module;
        $this->psFacetedSearch = $psFacetedSearch;
        $this->redis = $redis;
        $this->indexBuilder = $indexBuilder;
        $this->comparator = $comparator;
    }

    public function runQuery(
        ProductSearchContext $context,
        ProductSearchQuery $query
    ): ProductSearchResult {
        $this->ensureFacetedSearchAutoloaded();

        $psContext = $this->psFacetedSearch->getContext() ?: Context::getContext();
        $idShop = (int) ($context->getIdShop() ?: $psContext->shop->id);
        $idLang = (int) ($context->getIdLang() ?: $psContext->language->id);
        $t0 = microtime(true);

        try {
            $genRaw = $this->redis->getRaw(RedisClient::keyGen($idShop));
            $gen = $genRaw !== null ? (int) $genRaw : 0;
            if ($gen <= 0) {
                return $this->delegateToNative($context, $query, 'missing_generation');
            }

            $kIdx = RedisClient::keyIdx($idShop, $gen);
            $kPrice = RedisClient::keyPrice($idShop, $gen);
            $kOv = RedisClient::keyPriceOverrides($idShop, $gen);
            $kCombos = RedisClient::keyCombos($idShop, $gen);
            $kSort = RedisClient::keySort($idShop, $gen);
            $kMeta = RedisClient::keyMeta($idShop, $idLang);

            $loaded = $this->redis->mGet([$kIdx, $kPrice, $kOv, $kCombos, $kSort, $kMeta]);

            $idxData = $loaded[$kIdx] ?? null;
            $prices = $loaded[$kPrice] ?? null;
            $priceOverrides = is_array($loaded[$kOv] ?? null) ? $loaded[$kOv] : [];
            $combos = is_array($loaded[$kCombos] ?? null) ? $loaded[$kCombos] : [];
            $sort = $loaded[$kSort] ?? null;
            $meta = $loaded[$kMeta] ?? null;

            if (!is_array($idxData) || !is_array($prices) || !is_array($sort)) {
                return $this->delegateToNative($context, $query, 'missing_index_payload');
            }

            if (!is_array($meta)) {
                $meta = $this->indexBuilder->buildAndCacheMeta($idShop, $idLang);
            }

            $result = $this->executeSearch(
                $psContext,
                $idShop,
                $idLang,
                $query,
                $idxData,
                $prices,
                $priceOverrides,
                $combos,
                $sort,
                $meta
            );

            $elapsedUs = (int) round((microtime(true) - $t0) * 1000000);
            $qType = (string) $query->getQueryType();
            $idCat = (int) $query->getIdCategory();
            $facets = trim((string) $query->getEncodedFacets());
            $hasFilters = ($facets !== '');
            if ($qType === 'category') {
                $scope = 'category:' . $idCat;
            } elseif ($qType === 'manufacturer') {
                $scope = 'manufacturer:' . (int) $query->getIdManufacturer();
            } elseif ($qType === 'supplier') {
                $scope = 'supplier:' . (int) $query->getIdSupplier();
            } elseif ($qType === 'search') {
                $searchRaw = trim((string) $query->getSearchString());
                $searchShort = function_exists('mb_substr') ? mb_substr($searchRaw, 0, 60, 'UTF-8') : substr($searchRaw, 0, 60);
                $scope = 'search:' . $searchShort;
            } else {
                $scope = $qType !== '' ? $qType : 'catalog';
            }
            $signature = $hasFilters ? ($scope . ' | ' . $facets) : $scope;
            $sortObj = $query->getSortOrder();
            $sortStr = $sortObj ? ($sortObj->getField() . ':' . $sortObj->getDirection()) : 'position:asc';
            $facetsShort = function_exists('mb_substr') ? mb_substr($facets, 0, 140, 'UTF-8') : substr($facets, 0, 140);
            $this->redis->recordQueryMetrics(
                $idShop,
                [
                    'ts' => time(),
                    'scope' => $scope,
                    'type' => $qType,
                    'id_cat' => $idCat,
                    'facets' => $facetsShort,
                    'sort' => $sortStr,
                    'total' => (int) $result->getTotalProductsCount(),
                    'ms' => round($elapsedUs / 1000, 2),
                    'lang' => $idLang,
                ],
                $signature,
                $hasFilters,
                $elapsedUs
            );

            if ((int) Configuration::get('PS_RFS_SHADOW_MODE') === 1) {
                $this->runShadowComparison($context, $query, $result, $idShop, $idLang);
            }

            return $result;
        } catch (Throwable $e) {
            $this->redis->incrStat($idShop, 'errors');
            return $this->delegateToNative($context, $query, 'exception:' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $idxData
     * @param array<int, array> $prices
     * @param array<int, bool> $priceOverrides
     * @param array<int, array> $combos
     * @param array<string, mixed> $sort
     * @param array<string, mixed> $meta
     */
    private function executeSearch(
        Context $psContext,
        int $idShop,
        int $idLang,
        ProductSearchQuery $query,
        array $idxData,
        array $prices,
        array $priceOverrides,
        array $combos,
        array $sort,
        array $meta
    ): ProductSearchResult {
        // 1. Dynamically materialize "new" products using live PS_NB_DAYS_NEW_PRODUCT window
        //    in a dedicated field `extras_new` so it ANDs with `sale`/`discount` highlights.
        $nbDaysNew = (int) Configuration::get('PS_NB_DAYS_NEW_PRODUCT');
        $newCutoff = date(
            'Y-m-d 00:00:00',
            strtotime($nbDaysNew > 0 ? '-' . ($nbDaysNew - 1) . ' days' : '+ 1 days')
        );
        $newProductIds = [];
        foreach (($sort['date_add'] ?? []) as $idP => $dateAdd) {
            if ((string) $dateAdd > $newCutoff) {
                $newProductIds[] = (int) $idP;
            }
        }
        if ($newProductIds !== []) {
            $idxData['extras_new'] = ['new' => $newProductIds];
        }

        $searchEngine = (new IndexFactory())->create(IndexFactory::ARRAY_STORAGE);
        $searchEngine->setData($idxData);

        $urlSerializer = new URLSerializer();
        $dataAccessor = new Filters\DataAccessor($this->psFacetedSearch->getDatabase());
        $filterProvider = new Filters\Provider($this->psFacetedSearch->getDatabase());
        $converter = new Filters\Converter(
            $psContext,
            $this->psFacetedSearch->getDatabase(),
            $urlSerializer,
            $dataAccessor,
            $filterProvider
        );

        $selectedFilters = $converter->createFacetedSearchFiltersFromQuery($query);

        $queryType = (string) $query->getQueryType();
        $rawIdCat = (int) $query->getIdCategory();
        $templateKey = $queryType . ':' . ($queryType === 'category' ? $rawIdCat : 0);
        $configuredFilters = $meta['filter_templates'][$templateKey] ?? $filterProvider->getFiltersForQuery($query, $idShop);

        if ((bool) Configuration::getGlobalValue('PS_RFS_PRICE_FILTER_ENABLED')
            && $configuredFilters !== []
            && !$this->hasConfiguredType($configuredFilters, 'price')
        ) {
            $priceTemplate = [
                'type' => 'price',
                'id_value' => null,
                'filter_show_limit' => 0,
                'filter_type' => Filters\Converter::WIDGET_TYPE_SLIDER,
            ];
            if (($configuredFilters[0]['type'] ?? '') === 'availability') {
                array_splice($configuredFilters, 1, 0, [$priceTemplate]);
            } else {
                array_unshift($configuredFilters, $priceTemplate);
            }

            if (empty($selectedFilters['price']) && $query->getEncodedFacets() !== '') {
                $receivedFilters = $urlSerializer->unserialize($query->getEncodedFacets());
                $priceLabel = $psContext->getTranslator()->trans('Price', [], 'Modules.Facetedsearch.Shop');
                if (isset($receivedFilters[$priceLabel][1], $receivedFilters[$priceLabel][2])) {
                    $from = (string) $receivedFilters[$priceLabel][1];
                    $to = (string) $receivedFilters[$priceLabel][2];
                    if ($from !== '' || $to !== '') {
                        $selectedFilters['price'] = [$from, $to];
                    }
                }
            }
        }

        // 2. Customer groups & controller scope
        $userGroups = [];
        if (Group::isFeatureActive()) {
            $userGroups = ($psContext->customer && $psContext->customer->isLogged())
                ? array_map('intval', $psContext->customer->getGroups())
                : [(int) Configuration::get('PS_UNIDENTIFIED_GROUP')];
        }

        $idCategory = $rawIdCat > 0 ? $rawIdCat : (int) Configuration::get('PS_HOME_CATEGORY');
        $fullTree = (bool) Configuration::get('PS_LAYERED_FULL_TREE');
        $byDefCat = (bool) Configuration::get('PS_LAYERED_FILTER_BY_DEFAULT_CATEGORY');

        $scopeFiltersNoCat = [];
        if ($userGroups !== []) {
            $scopeFiltersNoCat[] = new ValueFilter('grp', $userGroups);
        }

        $scopeFilters = $scopeFiltersNoCat;
        $postScopeIntersect = null;

        switch ($queryType) {
            case 'category':
                if (empty($selectedFilters['category'])) {
                    $scopeFilters[] = new ValueFilter($fullTree ? 'cat_tree' : 'cat_direct', [$idCategory]);
                    if ($byDefCat) {
                        $scopeFilters[] = new ValueFilter('cat_default', [$idCategory]);
                    }
                }
                break;

            case 'manufacturer':
                $scopeFilters[] = new ValueFilter('manuf', [(int) $query->getIdManufacturer()]);
                break;

            case 'supplier':
                $scopeFilters[] = new ValueFilter('supp', [(int) $query->getIdSupplier()]);
                break;

            case 'new-products':
                $scopeFilters[] = new ValueFilter('extras_new', ['new']);
                break;

            case 'prices-drop':
                $scopeFilters[] = new ValueFilter('extras', ['discount']);
                break;

            case 'best-sales':
                $salesMap = $sort['sales'] ?? [];
                $postScopeIntersect = [];
                foreach ($salesMap as $idP => $qtySold) {
                    if ((int) $qtySold > 0) {
                        $postScopeIntersect[(int) $idP] = true;
                    }
                }
                break;

            case 'search':
                $pool = (new CoreSearchBackport())->getProductPool($query);
                $postScopeIntersect = [];
                foreach ($pool as $idP) {
                    $postScopeIntersect[(int) $idP] = true;
                }
                break;
        }

        $baseScopeIds = $searchEngine->query((new SearchQuery())->filters($scopeFilters));
        if ($postScopeIntersect !== null) {
            $baseScopeIds = $this->intersectWithMap($baseScopeIds, $postScopeIntersect);
        }

        // 3. Build discrete user facet filters
        /** @var array<string, FilterInterface> $userFilters */
        $userFilters = [];

        if (!empty($selectedFilters['category'])) {
            $userFilters['cat_direct'] = new ValueFilter('cat_direct', array_map('intval', $selectedFilters['category']));
        }
        if (!empty($selectedFilters['manufacturer'])) {
            $userFilters['manuf'] = new ValueFilter('manuf', array_map('intval', array_values($selectedFilters['manufacturer'])));
        }
        if (!empty($selectedFilters['condition']) && count($selectedFilters['condition']) < 3) {
            $userFilters['cond'] = new ValueFilter('cond', array_map('strval', $selectedFilters['condition']));
        }
        if (!empty($selectedFilters['availability'])) {
            $userFilters['avail'] = new ValueFilter('avail', array_map('intval', $selectedFilters['availability']));
        }
        if (!empty($selectedFilters['extras'])) {
            if (in_array('new', $selectedFilters['extras'], true)) {
                $userFilters['extras_new'] = new ValueFilter('extras_new', ['new']);
            }
            $hlValues = array_values(array_intersect($selectedFilters['extras'], ['sale', 'discount']));
            if ($hlValues !== []) {
                $userFilters['extras'] = new ValueFilter('extras', $hlValues);
            }
        }
        if (!empty($selectedFilters['id_attribute_group'])) {
            foreach ($selectedFilters['id_attribute_group'] as $agId => $attrIds) {
                $agId = (int) $agId;
                $userFilters["ag_{$agId}"] = new ValueFilter("ag_{$agId}", array_map('intval', $attrIds));
            }
        }
        if (!empty($selectedFilters['id_feature'])) {
            foreach ($selectedFilters['id_feature'] as $fId => $fvIds) {
                $fId = (int) $fId;
                $isAnd = ($selectedFilters['id_feature_operator'][$fId] ?? '') === 'and';
                if ($isAnd) {
                    $userFilters["f_{$fId}"] = (new ValueIntersectionFilter("f_{$fId}", array_map('intval', $fvIds)))
                        ->selfFiltering(true);
                } else {
                    $userFilters["f_{$fId}"] = new ValueFilter("f_{$fId}", array_map('intval', $fvIds));
                }
            }
        }

        $filterList = array_values($userFilters);

        // 4. Pre-range IDs for price/weight slider bounds (Block::ignorePriceAndWeightFilters)
        $hasPriceSlider = $this->hasConfiguredType($configuredFilters, 'price');
        $hasWeightSlider = $this->hasConfiguredType($configuredFilters, 'weight');
        $needPriceEval = $hasPriceSlider
            || !empty($selectedFilters['price'])
            || ($query->getSortOrder() && $query->getSortOrder()->getField() === 'price');

        $priceEvaluator = $needPriceEval
            ? new PriceEvaluator($psContext, $meta, $prices, $priceOverrides, $combos)
            : null;

        $preRangeMatchingIds = ($baseScopeIds !== [] && ($hasPriceSlider || $hasWeightSlider))
            ? $searchEngine->query((new SearchQuery())->inRecords($baseScopeIds)->filters($filterList))
            : [];

        // 5. Apply price and weight range filters onto baseScopeIds -> rangeScopedIds
        $rangeScopedIds = $baseScopeIds;
        if (!empty($selectedFilters['price']) && $priceEvaluator !== null) {
            $rangeScopedIds = $priceEvaluator->filterByRange(
                $rangeScopedIds,
                (float) $selectedFilters['price'][0],
                (float) $selectedFilters['price'][1]
            );
        }
        if (!empty($selectedFilters['weight'])) {
            $rangeScopedIds = $this->filterByWeight(
                $rangeScopedIds,
                $prices,
                $selectedFilters['weight'][0] ?? null,
                $selectedFilters['weight'][1] ?? null
            );
        }

        // 6. Couple combination attributes and per-combination stock just like MySQL.php
        //    (WHERE pa.id_product_attribute = pac.id_product_attribute = sa.id_product_attribute).
        $selectedAttrGroups = !empty($selectedFilters['id_attribute_group']) && is_array($selectedFilters['id_attribute_group'])
            ? $selectedFilters['id_attribute_group']
            : [];
        $selectedAvail = !empty($selectedFilters['availability']) && is_array($selectedFilters['availability'])
            ? array_map('intval', $selectedFilters['availability'])
            : [];
        $psOrderOutOfStock = (bool) Configuration::get('PS_ORDER_OUT_OF_STOCK');
        $needComboCoupling = (count($selectedAttrGroups) >= 2)
            || ($selectedAttrGroups !== [] && $selectedAvail !== []);

        $coupledRangeIds = $rangeScopedIds;
        if ($needComboCoupling) {
            $coupledRangeIds = $this->filterIdsByComboConditions(
                $rangeScopedIds,
                $selectedAttrGroups,
                $selectedAvail,
                $combos,
                $psOrderOutOfStock
            );
            if ($preRangeMatchingIds !== []) {
                $preRangeMatchingIds = $this->filterIdsByComboConditions(
                    $preRangeMatchingIds,
                    $selectedAttrGroups,
                    $selectedAvail,
                    $combos,
                    $psOrderOutOfStock
                );
            }
        }

        if ($coupledRangeIds === []) {
            $matchingIds = [];
            $totalCount = 0;
            $aggValues = [];
        } else {
            $matchingIds = $searchEngine->query((new SearchQuery())->inRecords($coupledRangeIds)->filters($filterList));
            $totalCount = count($matchingIds);

            $aggQuery = (new AggregationQuery())
                ->inRecords($coupledRangeIds)
                ->filters($filterList)
                ->countItems(true)
                ->selfFiltering(false);
            $aggValues = $searchEngine->aggregation($aggQuery)->getValues();
        }

        if ($selectedAvail !== [] || $selectedAttrGroups !== []) {
            $configuredAttrGroupIds = [];
            foreach ($configuredFilters as $cf) {
                if (($cf['type'] ?? '') === 'id_attribute_group' && !empty($cf['id_value'])) {
                    $configuredAttrGroupIds[(int) $cf['id_value']] = true;
                }
            }
            foreach (array_keys($configuredAttrGroupIds) as $agId) {
                $hasOtherGroup = false;
                foreach (array_keys($selectedAttrGroups) as $selAgId) {
                    if ((int) $selAgId !== $agId) {
                        $hasOtherGroup = true;
                        break;
                    }
                }
                if ($selectedAvail !== [] || $hasOtherGroup) {
                    $aggValues["ag_{$agId}"] = $this->computeCoupledAttributeCounts(
                        $searchEngine,
                        $rangeScopedIds,
                        $userFilters,
                        $agId,
                        $selectedAttrGroups,
                        $selectedAvail,
                        $combos,
                        $meta['attributes'][$agId] ?? [],
                        $psOrderOutOfStock
                    );
                }
            }
        }

        if ($selectedAttrGroups !== []) {
            $aggValues['avail'] = $this->computeCoupledAvailabilityCounts(
                $searchEngine,
                $rangeScopedIds,
                $userFilters,
                $selectedAttrGroups,
                $combos,
                $psOrderOutOfStock
            );
        }

        $comboStockFilter = (bool) Configuration::get('PS_RFS_COMBO_STOCK_FILTER') || $needComboCoupling;

        // On FULL_TREE=0 category pages, Block::getCategoriesBlock resets id_category from initialPopulation
        $catBlockAggValues = $aggValues['cat_direct'] ?? [];
        if (!$fullTree && $queryType === 'category' && $this->hasConfiguredType($configuredFilters, 'category')) {
            $catBlockAggValues = $this->computeRelaxedCategoryCounts(
                $searchEngine,
                $scopeFiltersNoCat,
                $userFilters,
                $selectedFilters,
                $priceEvaluator,
                $prices
            );
        }

        // 7. Build $filterBlocks matching ps_facetedsearch/src/Filters/Block.php
        $filterBlocks = $this->buildFilterBlocks(
            $psContext,
            $query,
            $configuredFilters,
            $selectedFilters,
            $aggValues,
            $catBlockAggValues,
            $preRangeMatchingIds,
            $totalCount,
            $priceEvaluator,
            $prices,
            $meta,
            $userGroups,
            $idCategory
        );

        $facets = $converter->getFacetsFromFilterBlocks($filterBlocks);
        $this->labelRangeFilters($psContext, $facets);
        $this->addEncodedFacetsToFilters($urlSerializer, $facets);
        $this->hideUselessFacets($facets, $totalCount);

        $facetCollection = new FacetCollection();
        $facetCollection->setFacets($facets);

        $activeFacetFilters = $urlSerializer->getActiveFacetFiltersFromFacets($facets);

        // 8. Sort & paginate matching product IDs
        $sortOrder = $query->getSortOrder();
        if ($sortOrder === null) {
            $defaultDir = ($queryType === 'search') ? 'desc' : 'asc';
            $sortOrder = new SortOrder('product', 'position', $defaultDir);
        }

        $sortedIds = $this->sortProductIds(
            $matchingIds,
            $sortOrder,
            $idCategory,
            $idLang,
            $sort,
            $priceEvaluator
        );

        $resultsPerPage = max(1, (int) $query->getResultsPerPage());
        $page = max(1, (int) $query->getPage());
        $offset = ($page - 1) * $resultsPerPage;
        $pageIds = array_slice($sortedIds, $offset, $resultsPerPage);

        $passComboIds = !empty($selectedFilters['id_attribute_group']);
        $productsOut = [];
        foreach ($pageIds as $idP) {
            $row = ['id_product' => $idP];
            if ($passComboIds) {
                $idPa = $this->resolveCombinationId(
                    $idP,
                    $selectedFilters['id_attribute_group'],
                    $combos[$idP] ?? [],
                    $comboStockFilter
                );
                if ($idPa > 0) {
                    $row['id_product_attribute'] = $idPa;
                }
            }
            $productsOut[] = $row;
        }

        $result = new ProductSearchResult();
        $result
            ->setProducts($productsOut)
            ->setTotalProductsCount($totalCount)
            ->setAvailableSortOrders($this->getAvailableSortOrders($query))
            ->setCurrentSortOrder($sortOrder)
            ->setFacetCollection($facetCollection)
            ->setEncodedFacets($urlSerializer->serialize($activeFacetFilters));

        return $result;
    }

    public function renderFacets(ProductSearchContext $context, ProductSearchResult $result): string
    {
        list($activeFilters, $displayedFacets, $facetsVar) = $this->prepareActiveFiltersForRender($result);

        if (empty($facetsVar)) {
            return '';
        }

        $psContext = $this->psFacetedSearch->getContext() ?: Context::getContext();
        $language = $psContext->language;

        $psContext->smarty->assign([
            'show_quantities' => Configuration::get('PS_LAYERED_SHOW_QTIES'),
            // Pass Language as array matching SearchProvider (#41846) for Hummingbird/classic slider compatibility
            'language' => [
                'id' => (int) $language->id,
                'name' => $language->name,
                'iso_code' => $language->iso_code,
                'locale' => $language->locale,
                'language_code' => $language->language_code,
                'active' => $language->active,
                'is_rtl' => $language->is_rtl,
                'date_format_lite' => $language->date_format_lite,
                'date_format_full' => $language->date_format_full,
            ],
            'facets' => $facetsVar,
            'js_enabled' => $this->psFacetedSearch->isAjax(),
            'displayedFacets' => $displayedFacets,
            'activeFilters' => $activeFilters,
            'sort_order' => $result->getCurrentSortOrder() ? $result->getCurrentSortOrder()->toString() : '',
            'clear_all_link' => $this->updateQueryString([
                'q' => null,
                'page' => null,
            ]),
        ]);

        static $renderedCache = [];
        $cacheKey = (int) $language->id . '_' . (int) $psContext->shop->id . '_' . md5(serialize($displayedFacets) . serialize($activeFilters));
        if (isset($renderedCache[$cacheKey])) {
            return $renderedCache[$cacheKey];
        }

        $html = (string) $this->psFacetedSearch->fetch(
            'module:ps_facetedsearch/views/templates/front/catalog/facets.tpl'
        );
        $renderedCache[$cacheKey] = $html;

        return $html;
    }

    public function renderActiveFilters(ProductSearchContext $context, ProductSearchResult $result): string
    {
        list($activeFilters) = $this->prepareActiveFiltersForRender($result);

        $psContext = $this->psFacetedSearch->getContext() ?: Context::getContext();
        $psContext->smarty->assign([
            'activeFilters' => $activeFilters,
            'clear_all_link' => $this->updateQueryString([
                'q' => null,
                'page' => null,
            ]),
        ]);

        return (string) $this->psFacetedSearch->fetch(
            'module:ps_facetedsearch/views/templates/front/catalog/active-filters.tpl'
        );
    }

    /**
     * @param array<int, array<string, mixed>> $configuredFilters
     * @param array<string, mixed> $selectedFilters
     * @param array<string, array<int|string, int>> $aggValues
     * @param array<int|string, int> $catBlockAggValues
     * @param array<int, int> $preRangeMatchingIds
     * @param array<int, array> $prices
     * @param array<string, mixed> $meta
     * @param array<int, int> $userGroups
     * @return array<int, array<string, mixed>>
     */
    private function buildFilterBlocks(
        Context $psContext,
        ProductSearchQuery $query,
        array $configuredFilters,
        array $selectedFilters,
        array $aggValues,
        array $catBlockAggValues,
        array $preRangeMatchingIds,
        int $totalCount,
        ?PriceEvaluator $priceEvaluator,
        array $prices,
        array $meta,
        array $userGroups,
        int $idCategory
    ): array {
        $filterBlocks = [];
        $translator = $psContext->getTranslator();
        $psStockManagement = (bool) Configuration::get('PS_STOCK_MANAGEMENT');
        $queryType = (string) $query->getQueryType();

        foreach ($configuredFilters as $filter) {
            $type = (string) $filter['type'];
            $showLimit = (int) ($filter['filter_show_limit'] ?? 0);
            $widgetType = (int) ($filter['filter_type'] ?? 0);

            switch ($type) {
                case 'price':
                    if (!Group::getCurrent()->show_prices || $priceEvaluator === null) {
                        break;
                    }
                    list($minP, $maxP) = $priceEvaluator->getMinMaxRange($preRangeMatchingIds);
                    $selectedValue = null;
                    if (!empty($selectedFilters['price'])) {
                        $vMin = (float) $selectedFilters['price'][0];
                        $vMax = (float) $selectedFilters['price'][1];
                        if ($maxP > $minP && $vMin <= $maxP && $vMax >= $minP) {
                            $selectedValue = [max($minP, $vMin), min($maxP, $vMax)];
                        } else {
                            $selectedValue = [$vMin, $vMax];
                        }
                    }
                    $filterBlocks[] = [
                        'type_lite' => 'price',
                        'type' => 'price',
                        'id_key' => 0,
                        'name' => $translator->trans('Price', [], 'Modules.Facetedsearch.Shop'),
                        'max' => $maxP,
                        'min' => $minP,
                        'unit' => $psContext->currency->sign,
                        'specifications' => $this->preparePriceSpecifications($psContext),
                        'filter_show_limit' => $showLimit,
                        'filter_type' => Filters\Converter::WIDGET_TYPE_SLIDER,
                        'value' => $selectedValue,
                        'nbr' => $totalCount,
                    ];
                    break;

                case 'weight':
                    list($minW, $maxW) = $this->getMinMaxWeight($preRangeMatchingIds, $prices);
                    if (empty($minW) && empty($maxW)) {
                        break;
                    }
                    $filterBlocks[] = [
                        'type_lite' => 'weight',
                        'type' => 'weight',
                        'id_key' => 0,
                        'name' => $translator->trans('Weight', [], 'Modules.Facetedsearch.Shop'),
                        'max' => $maxW,
                        'min' => $minW,
                        'unit' => Configuration::get('PS_WEIGHT_UNIT'),
                        'specifications' => null,
                        'filter_show_limit' => $showLimit,
                        'filter_type' => Filters\Converter::WIDGET_TYPE_SLIDER,
                        'value' => !empty($selectedFilters['weight']) ? array_map('floatval', $selectedFilters['weight']) : null,
                        'nbr' => $totalCount,
                    ];
                    break;

                case 'condition':
                    $condCounts = $aggValues['cond'] ?? [];
                    $condArray = [
                        'new' => ['name' => $translator->trans('New', [], 'Modules.Facetedsearch.Shop'), 'nbr' => (int) ($condCounts['new'] ?? 0)],
                        'used' => ['name' => $translator->trans('Used', [], 'Modules.Facetedsearch.Shop'), 'nbr' => (int) ($condCounts['used'] ?? 0)],
                        'refurbished' => ['name' => $translator->trans('Refurbished', [], 'Modules.Facetedsearch.Shop'), 'nbr' => (int) ($condCounts['refurbished'] ?? 0)],
                    ];
                    foreach ($condArray as $condKey => &$info) {
                        if (!empty($selectedFilters['condition']) && in_array($condKey, $selectedFilters['condition'], true)) {
                            $info['checked'] = true;
                        }
                    }
                    unset($info);
                    $filterBlocks[] = [
                        'type_lite' => 'condition',
                        'type' => 'condition',
                        'id_key' => 0,
                        'name' => $translator->trans('Condition', [], 'Modules.Facetedsearch.Shop'),
                        'values' => $condArray,
                        'filter_show_limit' => $showLimit,
                        'filter_type' => $widgetType,
                    ];
                    break;

                case 'availability':
                    $availOptions = [];
                    if ($psStockManagement) {
                        $availCounts = $aggValues['avail'] ?? [];
                        $availOptions = [
                            Availability::IN_STOCK => [
                                'name' => $translator->trans('In stock', [], 'Modules.Facetedsearch.Shop'),
                                'nbr' => (int) ($availCounts[Availability::IN_STOCK] ?? 0),
                            ],
                            Availability::AVAILABLE => [
                                'name' => $translator->trans('Available', [], 'Modules.Facetedsearch.Shop'),
                                'nbr' => (int) ($availCounts[Availability::AVAILABLE] ?? 0),
                            ],
                            Availability::NOT_AVAILABLE => [
                                'name' => $translator->trans('Not available', [], 'Modules.Facetedsearch.Shop'),
                                'nbr' => (int) ($availCounts[Availability::NOT_AVAILABLE] ?? 0),
                            ],
                        ];
                        if (!empty($selectedFilters['availability'])) {
                            foreach ($availOptions as $k => &$opt) {
                                if (in_array($k, $selectedFilters['availability'], true)) {
                                    $opt['checked'] = true;
                                }
                            }
                            unset($opt);
                        }
                        if ($availOptions[Availability::AVAILABLE]['nbr'] === $availOptions[Availability::IN_STOCK]['nbr']) {
                            unset($availOptions[Availability::AVAILABLE]);
                        }
                    }
                    $filterBlocks[] = [
                        'type_lite' => 'availability',
                        'type' => 'availability',
                        'id_key' => 0,
                        'name' => $translator->trans('Availability', [], 'Modules.Facetedsearch.Shop'),
                        'values' => $availOptions,
                        'filter_show_limit' => $showLimit,
                        'filter_type' => (bool) Configuration::getGlobalValue('PS_RFS_AVAILABILITY_RADIO')
                            ? Filters\Converter::WIDGET_TYPE_RADIO
                            : $widgetType,
                    ];
                    break;

                case 'extras':
                    $hlCounts = $aggValues['extras'] ?? [];
                    $newCounts = $aggValues['extras_new'] ?? [];
                    $extrasOptions = [
                        'sale' => [
                            'name' => $translator->trans('On sale', [], 'Modules.Facetedsearch.Shop'),
                            'nbr' => (int) ($hlCounts['sale'] ?? 0),
                        ],
                    ];
                    if ($queryType !== 'new-products') {
                        $extrasOptions['new'] = [
                            'name' => $translator->trans('New product', [], 'Modules.Facetedsearch.Shop'),
                            'nbr' => (int) ($newCounts['new'] ?? 0),
                        ];
                    }
                    if ($queryType !== 'prices-drop') {
                        $extrasOptions['discount'] = [
                            'name' => $translator->trans('Discounted', [], 'Modules.Facetedsearch.Shop'),
                            'nbr' => (int) ($hlCounts['discount'] ?? 0),
                        ];
                    }
                    if (!empty($selectedFilters['extras'])) {
                        foreach ($extrasOptions as $k => &$opt) {
                            if (in_array($k, $selectedFilters['extras'], true)) {
                                $opt['checked'] = true;
                            }
                        }
                        unset($opt);
                    }
                    $filterBlocks[] = [
                        'type_lite' => 'extras',
                        'type' => 'extras',
                        'id_key' => 0,
                        'name' => $translator->trans('Selections', [], 'Modules.Facetedsearch.Shop'),
                        'values' => $extrasOptions,
                        'filter_show_limit' => $showLimit,
                        'filter_type' => $widgetType,
                    ];
                    break;

                case 'manufacturer':
                    $manufacturers = $meta['manufacturers'] ?? [];
                    if ($manufacturers === []) {
                        break;
                    }
                    $manCounts = $aggValues['manuf'] ?? [];
                    $manArray = [];
                    foreach ($manCounts as $mId => $cnt) {
                        $mId = (int) $mId;
                        if (empty($manufacturers[$mId])) {
                            continue;
                        }
                        $entry = [
                            'name' => (string) $manufacturers[$mId],
                            'nbr' => (int) $cnt,
                        ];
                        if (!empty($selectedFilters['manufacturer']) && in_array($mId, array_map('intval', $selectedFilters['manufacturer']), true)) {
                            $entry['checked'] = true;
                        }
                        $manArray[$mId] = $entry;
                    }
                    $filterBlocks[] = [
                        'type_lite' => 'manufacturer',
                        'type' => 'manufacturer',
                        'id_key' => 0,
                        'name' => $translator->trans('Brand', [], 'Modules.Facetedsearch.Shop'),
                        'values' => $manArray,
                        'filter_show_limit' => $showLimit,
                        'filter_type' => $widgetType,
                    ];
                    break;

                case 'id_attribute_group':
                    $agId = (int) ($filter['id_value'] ?? 0);
                    $agInfo = $meta['attribute_groups'][$agId] ?? null;
                    $attrs = $meta['attributes'][$agId] ?? [];
                    if ($agInfo === null || $attrs === []) {
                        break;
                    }
                    $agCounts = $aggValues["ag_{$agId}"] ?? [];
                    $selectedIds = isset($selectedFilters['id_attribute_group'][$agId])
                        ? array_map('intval', $selectedFilters['id_attribute_group'][$agId])
                        : [];

                    $values = [];
                    foreach ($attrs as $aId => $attr) {
                        $aId = (int) $aId;
                        if (!isset($agCounts[$aId]) || (int) $agCounts[$aId] <= 0) {
                            continue;
                        }
                        $valEntry = [
                            'name' => (string) $attr['name'],
                            'nbr' => (int) $agCounts[$aId],
                            'url_name' => $attr['url_name'],
                            'meta_title' => $attr['meta_title'],
                        ];
                        if (!empty($agInfo['is_color_group'])) {
                            $valEntry['color'] = (string) $attr['color'];
                        }
                        if (in_array($aId, $selectedIds, true)) {
                            $valEntry['checked'] = true;
                        }
                        $values[$aId] = $valEntry;
                    }
                    if ($values !== []) {
                        $filterBlocks[] = [
                            'type_lite' => 'id_attribute_group',
                            'type' => 'id_attribute_group',
                            'id_key' => $agId,
                            'name' => (string) $agInfo['attribute_group_name'],
                            'is_color_group' => (bool) $agInfo['is_color_group'],
                            'values' => $values,
                            'url_name' => $agInfo['url_name'],
                            'meta_title' => $agInfo['meta_title'],
                            'filter_show_limit' => $showLimit,
                            'filter_type' => $widgetType,
                        ];
                    }
                    break;

                case 'id_feature':
                    $fId = (int) ($filter['id_value'] ?? 0);
                    $fInfo = $meta['features'][$fId] ?? null;
                    $fvs = $meta['feature_values'][$fId] ?? [];
                    if ($fInfo === null || $fvs === []) {
                        break;
                    }
                    $fCounts = $aggValues["f_{$fId}"] ?? [];
                    $selectedIds = isset($selectedFilters['id_feature'][$fId])
                        ? array_map('intval', $selectedFilters['id_feature'][$fId])
                        : [];

                    $values = [];
                    $sortNames = [];
                    foreach ($fCounts as $fvId => $cnt) {
                        $fvId = (int) $fvId;
                        $cnt = (int) $cnt;
                        if ($cnt <= 0 || !isset($fvs[$fvId]['value'])) {
                            continue;
                        }
                        $fv = $fvs[$fvId];
                        $valEntry = [
                            'nbr' => $cnt,
                            'name' => (string) $fv['value'],
                            'url_name' => $fv['url_name'],
                            'meta_title' => $fv['meta_title'],
                            'position' => (int) ($fv['position'] ?? 0),
                        ];
                        if (in_array($fvId, $selectedIds, true)) {
                            $valEntry['checked'] = true;
                        }
                        $values[$fvId] = $valEntry;
                        $sortNames[$fvId] = (string) $fv['value'];
                    }
                    if ($values !== []) {
                        natcasesort($sortNames);
                        $sortedValues = [];
                        foreach ($sortNames as $fvId => $_) {
                            $sortedValues[$fvId] = $values[$fvId];
                        }
                        $filterBlocks[] = [
                            'type_lite' => 'id_feature',
                            'type' => 'id_feature',
                            'id_key' => $fId,
                            'values' => $sortedValues,
                            'name' => (string) $fInfo['name'],
                            'url_name' => $fInfo['url_name'],
                            'meta_title' => $fInfo['meta_title'],
                            'filter_show_limit' => $showLimit,
                            'filter_type' => $widgetType,
                        ];
                    }
                    break;

                case 'category':
                    $catsMeta = $meta['categories'] ?? [];
                    $parent = $catsMeta[$idCategory] ?? null;
                    $depth = (int) Configuration::get('PS_LAYERED_FILTER_CATEGORY_DEPTH', null, null, null, 1);
                    $catArray = [];
                    if ($parent !== null) {
                        $pNleft = (int) $parent['nleft'];
                        $pNright = (int) $parent['nright'];
                        $pDepth = (int) $parent['level_depth'];
                        $selectedCats = !empty($selectedFilters['category']) ? array_map('intval', $selectedFilters['category']) : [];

                        foreach ($catsMeta as $cId => $catInfo) {
                            $cId = (int) $cId;
                            if (empty($catBlockAggValues[$cId])) {
                                continue;
                            }
                            if ((int) $catInfo['nleft'] <= $pNleft || (int) $catInfo['nright'] >= $pNright) {
                                continue;
                            }
                            if ($depth > 0 && (int) $catInfo['level_depth'] > $pDepth + $depth) {
                                continue;
                            }
                            if ($userGroups !== [] && array_intersect($userGroups, $catInfo['groups'] ?? []) === []) {
                                continue;
                            }
                            $entry = [
                                'name' => (string) $catInfo['name'],
                                'nbr' => (int) $catBlockAggValues[$cId],
                            ];
                            if (in_array($cId, $selectedCats, true)) {
                                $entry['checked'] = true;
                            }
                            $catArray[$cId] = $entry;
                        }
                    }
                    $filterBlocks[] = [
                        'type_lite' => 'category',
                        'type' => 'category',
                        'id_key' => 0,
                        'name' => $translator->trans('Categories', [], 'Modules.Facetedsearch.Shop'),
                        'values' => $catArray,
                        'filter_show_limit' => $showLimit,
                        'filter_type' => $widgetType,
                    ];
                    break;
            }
        }

        return $filterBlocks;
    }

    /**
     * Mirror Block::getCategoriesBlock() on FULL_TREE=0 shops where id_category
     * is reset from initialPopulation before aggregating subcategory counts.
     *
     * @param array<int, FilterInterface> $scopeFiltersNoCat
     * @param array<string, FilterInterface> $userFilters
     * @param array<string, mixed> $selectedFilters
     * @param array<int, array> $prices
     * @return array<int|string, int>
     */
    private function computeRelaxedCategoryCounts(
        IndexInterface $searchEngine,
        array $scopeFiltersNoCat,
        array $userFilters,
        array $selectedFilters,
        ?PriceEvaluator $priceEvaluator,
        array $prices
    ): array {
        $baseNoCat = $searchEngine->query((new SearchQuery())->filters($scopeFiltersNoCat));
        if (!empty($selectedFilters['price']) && $priceEvaluator !== null) {
            $baseNoCat = $priceEvaluator->filterByRange(
                $baseNoCat,
                (float) $selectedFilters['price'][0],
                (float) $selectedFilters['price'][1]
            );
        }
        if (!empty($selectedFilters['weight'])) {
            $baseNoCat = $this->filterByWeight(
                $baseNoCat,
                $prices,
                $selectedFilters['weight'][0] ?? null,
                $selectedFilters['weight'][1] ?? null
            );
        }
        $nonCatFilters = $userFilters;
        unset($nonCatFilters['cat_direct']);

        if ($baseNoCat === []) {
            return [];
        }

        $res = $searchEngine->aggregation(
            (new AggregationQuery())
                ->inRecords($baseNoCat)
                ->filters(array_values($nonCatFilters))
                ->countItems(true)
                ->selfFiltering(false)
        )->getValues();

        return $res['cat_direct'] ?? [];
    }

    /**
     * @param array<int, int> $ids
     * @param array<string, mixed> $sort
     * @return array<int, int>
     */
    private function sortProductIds(
        array $ids,
        SortOrder $sortOrder,
        int $idCategory,
        int $idLang,
        array $sort,
        ?PriceEvaluator $priceEvaluator
    ): array {
        if (count($ids) <= 1) {
            return array_values($ids);
        }

        $showOosLast = (bool) Configuration::get('PS_LAYERED_FILTER_SHOW_OUT_OF_STOCK_LAST');
        $stockFlags = $sort['stock_flag'] ?? [];
        $field = $sortOrder->getField();
        $dir = strtolower((string) $sortOrder->getDirection()) === 'desc' ? 'desc' : 'asc';
        $mult = $dir === 'asc' ? 1 : -1;

        $keys = [];
        switch ($field) {
            case 'position':
                $catPosMap = $sort['cat_pos'][$idCategory] ?? [];
                foreach ($ids as $idP) {
                    $keys[$idP] = isset($catPosMap[$idP]) ? (int) $catPosMap[$idP] : null;
                }
                usort($ids, static function (int $a, int $b) use ($keys, $mult, $showOosLast, $stockFlags): int {
                    if ($showOosLast) {
                        $sa = (int) ($stockFlags[$a] ?? 0);
                        $sb = (int) ($stockFlags[$b] ?? 0);
                        if ($sa !== $sb) {
                            return $sa <=> $sb;
                        }
                    }
                    $pa = $keys[$a];
                    $pb = $keys[$b];
                    if ($pa !== null || $pb !== null) {
                        if ($pa === null) {
                            return 1;
                        }
                        if ($pb === null) {
                            return -1;
                        }
                        if ($pa !== $pb) {
                            return ($pa <=> $pb) * $mult;
                        }
                    }
                    return $b <=> $a;
                });
                return $ids;

            case 'price':
                foreach ($ids as $idP) {
                    $keys[$idP] = $priceEvaluator !== null ? $priceEvaluator->getSortPrice($idP, $dir) : 0.0;
                }
                usort($ids, static function (int $a, int $b) use ($keys, $mult, $showOosLast, $stockFlags): int {
                    if ($showOosLast) {
                        $sa = (int) ($stockFlags[$a] ?? 0);
                        $sb = (int) ($stockFlags[$b] ?? 0);
                        if ($sa !== $sb) {
                            return $sa <=> $sb;
                        }
                    }
                    $cmp = $keys[$a] <=> $keys[$b];
                    return $cmp !== 0 ? $cmp * $mult : ($b <=> $a);
                });
                return $ids;

            case 'name':
                $names = $sort['name'][$idLang] ?? [];
                foreach ($ids as $idP) {
                    $keys[$idP] = mb_strtolower((string) ($names[$idP] ?? ''), 'UTF-8');
                }
                usort($ids, static function (int $a, int $b) use ($keys, $mult, $showOosLast, $stockFlags): int {
                    if ($showOosLast) {
                        $sa = (int) ($stockFlags[$a] ?? 0);
                        $sb = (int) ($stockFlags[$b] ?? 0);
                        if ($sa !== $sb) {
                            return $sa <=> $sb;
                        }
                    }
                    $cmp = strcmp($keys[$a], $keys[$b]);
                    return $cmp !== 0 ? $cmp * $mult : ($b <=> $a);
                });
                return $ids;

            case 'date_add':
                $dates = $sort['date_add'] ?? [];
                foreach ($ids as $idP) {
                    $keys[$idP] = (string) ($dates[$idP] ?? '');
                }
                usort($ids, static function (int $a, int $b) use ($keys, $mult, $showOosLast, $stockFlags): int {
                    if ($showOosLast) {
                        $sa = (int) ($stockFlags[$a] ?? 0);
                        $sb = (int) ($stockFlags[$b] ?? 0);
                        if ($sa !== $sb) {
                            return $sa <=> $sb;
                        }
                    }
                    $cmp = strcmp($keys[$a], $keys[$b]);
                    return $cmp !== 0 ? $cmp * $mult : ($b <=> $a);
                });
                return $ids;

            case 'sales':
                $sales = $sort['sales'] ?? [];
                foreach ($ids as $idP) {
                    $keys[$idP] = (int) ($sales[$idP] ?? 0);
                }
                usort($ids, static function (int $a, int $b) use ($keys, $mult, $showOosLast, $stockFlags): int {
                    if ($showOosLast) {
                        $sa = (int) ($stockFlags[$a] ?? 0);
                        $sb = (int) ($stockFlags[$b] ?? 0);
                        if ($sa !== $sb) {
                            return $sa <=> $sb;
                        }
                    }
                    $cmp = $keys[$a] <=> $keys[$b];
                    return $cmp !== 0 ? $cmp * $mult : ($b <=> $a);
                });
                return $ids;

            case 'reference':
                $refs = $sort['reference'] ?? [];
                foreach ($ids as $idP) {
                    $keys[$idP] = mb_strtolower((string) ($refs[$idP] ?? ''), 'UTF-8');
                }
                usort($ids, static function (int $a, int $b) use ($keys, $mult, $showOosLast, $stockFlags): int {
                    if ($showOosLast) {
                        $sa = (int) ($stockFlags[$a] ?? 0);
                        $sb = (int) ($stockFlags[$b] ?? 0);
                        if ($sa !== $sb) {
                            return $sa <=> $sb;
                        }
                    }
                    $cmp = strcmp($keys[$a], $keys[$b]);
                    return $cmp !== 0 ? $cmp * $mult : ($b <=> $a);
                });
                return $ids;

            default:
                usort($ids, static function (int $a, int $b) use ($mult, $showOosLast, $stockFlags): int {
                    if ($showOosLast) {
                        $sa = (int) ($stockFlags[$a] ?? 0);
                        $sb = (int) ($stockFlags[$b] ?? 0);
                        if ($sa !== $sb) {
                            return $sa <=> $sb;
                        }
                    }
                    return ($a <=> $b) * $mult;
                });
                return $ids;
        }
    }

    /**
     * Filter product IDs so all active attribute groups and availability conditions
     * are satisfied by at least one single combination (mirroring MySQL pac<->sa join).
     *
     * @param array<int, int> $ids
     * @param array<int, array<int, int>> $selectedAttrGroups
     * @param array<int, int> $selectedAvail
     * @param array<int, array> $combos
     * @return array<int, int>
     */
    private function filterIdsByComboConditions(
        array $ids,
        array $selectedAttrGroups,
        array $selectedAvail,
        array $combos,
        bool $psOrderOutOfStock
    ): array {
        $groupSets = [];
        foreach ($selectedAttrGroups as $attrIds) {
            $groupSets[] = array_flip(array_map('intval', $attrIds));
        }
        $availSet = $selectedAvail !== [] ? array_flip($selectedAvail) : [];

        $out = [];
        foreach ($ids as $idP) {
            $list = $combos[$idP] ?? null;
            if (empty($list)) {
                if ($groupSets === []) {
                    $out[] = $idP;
                }
                continue;
            }
            $matched = false;
            foreach ($list as $c) {
                if ($availSet !== [] && !$this->comboMatchesAvail($c, $availSet, $psOrderOutOfStock)) {
                    continue;
                }
                if ($groupSets !== []) {
                    $cAttrs = array_flip(array_map('intval', $c[1]));
                    $ok = true;
                    foreach ($groupSets as $gSet) {
                        if (array_intersect_key($cAttrs, $gSet) === []) {
                            $ok = false;
                            break;
                        }
                    }
                    if (!$ok) {
                        continue;
                    }
                }
                $matched = true;
                break;
            }
            if ($matched) {
                $out[] = $idP;
            }
        }
        return $out;
    }

    /**
     * @param array<int, int> $rangeScopedIds
     * @param array<string, FilterInterface> $userFilters
     * @param array<int, array<int, int>> $selectedAttrGroups
     * @param array<int, int> $selectedAvail
     * @param array<int, array> $combos
     * @param array<int, array<string, mixed>> $groupAttributes
     * @return array<int, int>
     */
    private function computeCoupledAttributeCounts(
        IndexInterface $searchEngine,
        array $rangeScopedIds,
        array $userFilters,
        int $targetAgId,
        array $selectedAttrGroups,
        array $selectedAvail,
        array $combos,
        array $groupAttributes,
        bool $psOrderOutOfStock
    ): array {
        $relaxedFilters = $userFilters;
        unset($relaxedFilters["ag_{$targetAgId}"], $relaxedFilters['avail']);
        foreach (array_keys($selectedAttrGroups) as $agId) {
            unset($relaxedFilters["ag_{$agId}"]);
        }

        $otherGroups = [];
        foreach ($selectedAttrGroups as $agId => $attrIds) {
            if ((int) $agId !== $targetAgId) {
                $otherGroups[] = array_flip(array_map('intval', $attrIds));
            }
        }
        $availSet = $selectedAvail !== [] ? array_flip($selectedAvail) : [];

        if ($rangeScopedIds === []) {
            return [];
        }

        $candIds = $searchEngine->query(
            (new SearchQuery())->inRecords($rangeScopedIds)->filters(array_values($relaxedFilters))
        );

        $counts = [];
        foreach ($candIds as $idP) {
            $list = $combos[$idP] ?? null;
            if (empty($list)) {
                continue;
            }
            $seenForProduct = [];
            foreach ($list as $c) {
                if ($availSet !== [] && !$this->comboMatchesAvail($c, $availSet, $psOrderOutOfStock)) {
                    continue;
                }
                $cAttrs = array_map('intval', $c[1]);
                if ($otherGroups !== []) {
                    $cAttrSet = array_flip($cAttrs);
                    $ok = true;
                    foreach ($otherGroups as $gSet) {
                        if (array_intersect_key($cAttrSet, $gSet) === []) {
                            $ok = false;
                            break;
                        }
                    }
                    if (!$ok) {
                        continue;
                    }
                }
                foreach ($cAttrs as $aId) {
                    if (isset($groupAttributes[$aId])) {
                        $seenForProduct[$aId] = true;
                    }
                }
            }
            foreach (array_keys($seenForProduct) as $aId) {
                $counts[$aId] = ($counts[$aId] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * @param array<int, int> $rangeScopedIds
     * @param array<string, FilterInterface> $userFilters
     * @param array<int, array<int, int>> $selectedAttrGroups
     * @param array<int, array> $combos
     * @return array<int, int>
     */
    private function computeCoupledAvailabilityCounts(
        IndexInterface $searchEngine,
        array $rangeScopedIds,
        array $userFilters,
        array $selectedAttrGroups,
        array $combos,
        bool $psOrderOutOfStock
    ): array {
        $relaxedFilters = $userFilters;
        unset($relaxedFilters['avail']);
        $groupSets = [];
        foreach ($selectedAttrGroups as $agId => $attrIds) {
            unset($relaxedFilters["ag_{$agId}"]);
            $groupSets[] = array_flip(array_map('intval', $attrIds));
        }

        $counts = [
            Availability::NOT_AVAILABLE => 0,
            Availability::AVAILABLE => 0,
            Availability::IN_STOCK => 0,
        ];
        if ($rangeScopedIds === []) {
            return $counts;
        }

        $candIds = $searchEngine->query(
            (new SearchQuery())->inRecords($rangeScopedIds)->filters(array_values($relaxedFilters))
        );

        foreach ($candIds as $idP) {
            $list = $combos[$idP] ?? null;
            if (empty($list)) {
                continue;
            }
            $hasInStock = false;
            $hasAvailable = false;
            $hasNotAvailable = false;

            foreach ($list as $c) {
                $cAttrSet = array_flip(array_map('intval', $c[1]));
                $ok = true;
                foreach ($groupSets as $gSet) {
                    if (array_intersect_key($cAttrSet, $gSet) === []) {
                        $ok = false;
                        break;
                    }
                }
                if (!$ok) {
                    continue;
                }
                $qty = (int) $c[2];
                $oos = (int) $c[3];
                $allowOos = ($oos === 2) ? $psOrderOutOfStock : ($oos === 1);
                if ($qty > 0) {
                    $hasInStock = true;
                    $hasAvailable = true;
                } elseif ($allowOos) {
                    $hasAvailable = true;
                } else {
                    $hasNotAvailable = true;
                }
            }

            if ($hasInStock) {
                $counts[Availability::IN_STOCK]++;
            }
            if ($hasAvailable) {
                $counts[Availability::AVAILABLE]++;
            }
            if ($hasNotAvailable) {
                $counts[Availability::NOT_AVAILABLE]++;
            }
        }

        return $counts;
    }

    /**
     * @param array<int, int> $availSet
     */
    private function comboMatchesAvail(array $combo, array $availSet, bool $psOrderOutOfStock): bool
    {
        $qty = (int) $combo[2];
        $oos = (int) $combo[3];
        $allowOos = ($oos === 2) ? $psOrderOutOfStock : ($oos === 1);

        if (isset($availSet[Availability::IN_STOCK]) && $qty > 0) {
            return true;
        }
        if (isset($availSet[Availability::AVAILABLE]) && ($qty > 0 || $allowOos)) {
            return true;
        }
        if (isset($availSet[Availability::NOT_AVAILABLE]) && $qty <= 0 && !$allowOos) {
            return true;
        }
        return false;
    }

    /**
     * @param array<int, array<int, int>> $selectedAttrGroups
     * @param array<int, array> $productCombos
     */
    private function resolveCombinationId(
        int $idProduct,
        array $selectedAttrGroups,
        array $productCombos,
        bool $preferInStock
    ): int {
        if ($productCombos === []) {
            return 0;
        }

        $groupSets = [];
        foreach ($selectedAttrGroups as $attrIds) {
            $groupSets[] = array_flip(array_map('intval', $attrIds));
        }

        $bestFullInStock = 0;
        $bestFullDefault = 0;
        $bestFullAny = 0;
        $bestPartial = 0;

        foreach ($productCombos as $c) {
            $idPa = (int) $c[0];
            $cAttrs = array_flip(array_map('intval', $c[1]));
            $qty = (int) $c[2];
            $defOn = !empty($c[5]);

            $matchedCount = 0;
            foreach ($groupSets as $gSet) {
                if (array_intersect_key($cAttrs, $gSet) !== []) {
                    $matchedCount++;
                }
            }

            if ($matchedCount === count($groupSets)) {
                if ($bestFullAny === 0) {
                    $bestFullAny = $idPa;
                }
                if ($defOn && $bestFullDefault === 0) {
                    $bestFullDefault = $idPa;
                }
                if ($qty > 0 && $bestFullInStock === 0) {
                    $bestFullInStock = $idPa;
                }
            } elseif ($matchedCount > 0 && $bestPartial === 0) {
                $bestPartial = $idPa;
            }
        }

        if ($preferInStock && $bestFullInStock > 0) {
            return $bestFullInStock;
        }
        if ($bestFullDefault > 0) {
            return $bestFullDefault;
        }
        if ($bestFullAny > 0) {
            return $bestFullAny;
        }
        return $bestPartial;
    }

    /**
     * @param array<int, int> $ids
     * @param array<int, array> $prices
     * @return array{0:float, 1:float}
     */
    private function getMinMaxWeight(array $ids, array $prices): array
    {
        if ($ids === []) {
            return [0.0, 0.0];
        }
        $min = null;
        $max = null;
        foreach ($ids as $idP) {
            $w = (float) ($prices[$idP][5] ?? 0.0);
            if ($min === null || $w < $min) {
                $min = $w;
            }
            if ($max === null || $w > $max) {
                $max = $w;
            }
        }
        return [
            $min !== null ? $min : 0.0,
            $max !== null ? $max : 0.0,
        ];
    }

    /**
     * @param array<int, int> $ids
     * @param array<int, array> $prices
     * @param mixed $minRaw
     * @param mixed $maxRaw
     * @return array<int, int>
     */
    private function filterByWeight(array $ids, array $prices, $minRaw, $maxRaw): array
    {
        $hasMin = ($minRaw !== null && $minRaw !== '');
        $hasMax = ($maxRaw !== null && $maxRaw !== '');
        if (!$hasMin && !$hasMax) {
            return $ids;
        }
        $minW = $hasMin ? (float) $minRaw : null;
        $maxW = $hasMax ? (float) $maxRaw : null;

        $out = [];
        foreach ($ids as $idP) {
            $w = (float) ($prices[$idP][5] ?? 0.0);
            if ($minW !== null && $w < $minW) {
                continue;
            }
            if ($maxW !== null && $w > $maxW) {
                continue;
            }
            $out[] = $idP;
        }
        return $out;
    }

    /**
     * @param array<int, int> $ids
     * @param array<int, bool> $map
     * @return array<int, int>
     */
    private function intersectWithMap(array $ids, array $map): array
    {
        $out = [];
        foreach ($ids as $idP) {
            if (isset($map[$idP])) {
                $out[] = $idP;
            }
        }
        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $configuredFilters
     */
    private function hasConfiguredType(array $configuredFilters, string $type): bool
    {
        foreach ($configuredFilters as $f) {
            if (($f['type'] ?? '') === $type) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveLocale(Context $psContext): ?Locale
    {
        $locale = $psContext->getCurrentLocale();
        if ($locale instanceof Locale) {
            return $locale;
        }
        try {
            $resolved = Tools::getContextLocale($psContext);
            return $resolved instanceof Locale ? $resolved : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function preparePriceSpecifications(Context $psContext): array
    {
        $locale = $this->resolveLocale($psContext);
        $iso = (string) ($psContext->currency->iso_code ?? 'EUR');
        $sign = (string) ($psContext->currency->sign ?? '€');

        if ($locale !== null) {
            $priceSpec = $locale->getPriceSpecification($iso);
            $symbolList = $priceSpec->getSymbolsByNumberingSystem(Locale::NUMBERING_SYSTEM_LATIN);

            $symbol = [
                $symbolList->getDecimal(),
                $symbolList->getGroup(),
                $symbolList->getList(),
                $symbolList->getPercentSign(),
                $symbolList->getMinusSign(),
                $symbolList->getPlusSign(),
                $symbolList->getExponential(),
                $symbolList->getSuperscriptingExponent(),
                $symbolList->getPerMille(),
                $symbolList->getInfinity(),
                $symbolList->getNaN(),
            ];

            return array_merge(['symbol' => $symbol], $priceSpec->toArray());
        }

        // Fallback only when running outside PrestaShop FrontController/Kernel (e.g. standalone CLI)
        $symbol = ['.', ',', ';', '%', '-', '+', 'E', '×', '‰', '∞', 'NaN'];
        return [
            'symbol' => $symbol,
            'currencyCode' => $iso,
            'currencySymbol' => $sign,
            'positivePattern' => '¤#,##0.00',
            'negativePattern' => '-¤#,##0.00',
            'maxFractionDigits' => 2,
            'minFractionDigits' => 2,
            'groupingUsed' => true,
            'primaryGroupSize' => 3,
            'secondaryGroupSize' => 3,
        ];
    }

    /**
     * @return array<int, SortOrder>
     */
    private function getAvailableSortOrders(ProductSearchQuery $query): array
    {
        $sortSalesDesc = new SortOrder('product', 'sales', 'desc');
        $sortPosAsc = new SortOrder('product', 'position', ($query->getQueryType() == 'search' ? 'desc' : 'asc'));
        $sortNameAsc = new SortOrder('product', 'name', 'asc');
        $sortNameDesc = new SortOrder('product', 'name', 'desc');
        $sortPriceAsc = new SortOrder('product', 'price', 'asc');
        $sortPriceDesc = new SortOrder('product', 'price', 'desc');
        $sortDateAsc = new SortOrder('product', 'date_add', 'asc');
        $sortDateDesc = new SortOrder('product', 'date_add', 'desc');
        $sortRefAsc = new SortOrder('product', 'reference', 'asc');
        $sortRefDesc = new SortOrder('product', 'reference', 'desc');
        $translator = $this->psFacetedSearch->getTranslator();

        return [
            $sortSalesDesc->setLabel($translator->trans('Best sales', [], 'Shop.Theme.Catalog')),
            $sortPosAsc->setLabel($translator->trans('Relevance', [], 'Shop.Theme.Catalog')),
            $sortNameAsc->setLabel($translator->trans('Name, A to Z', [], 'Shop.Theme.Catalog')),
            $sortNameDesc->setLabel($translator->trans('Name, Z to A', [], 'Shop.Theme.Catalog')),
            $sortPriceAsc->setLabel($translator->trans('Price, low to high', [], 'Shop.Theme.Catalog')),
            $sortPriceDesc->setLabel($translator->trans('Price, high to low', [], 'Shop.Theme.Catalog')),
            $sortRefAsc->setLabel($translator->trans('Reference, A to Z', [], 'Shop.Theme.Catalog')),
            $sortRefDesc->setLabel($translator->trans('Reference, Z to A', [], 'Shop.Theme.Catalog')),
            $sortDateAsc->setLabel($translator->trans('Date added, oldest to newest', [], 'Shop.Theme.Catalog')),
            $sortDateDesc->setLabel($translator->trans('Date added, newest to oldest', [], 'Shop.Theme.Catalog')),
        ];
    }

    /**
     * @param array<int, \PrestaShop\PrestaShop\Core\Product\Search\Facet> $facets
     */
    private function labelRangeFilters(Context $psContext, array $facets): void
    {
        $locale = $this->resolveLocale($psContext);
        foreach ($facets as $facet) {
            if (!in_array($facet->getType(), Filters\Converter::RANGE_FILTERS, true)) {
                continue;
            }
            foreach ($facet->getFilters() as $filter) {
                $filterValue = $filter->getValue();
                $min = empty($filterValue[0]) ? $facet->getProperty('min') : $filterValue[0];
                $max = empty($filterValue[1]) ? $facet->getProperty('max') : $filterValue[1];
                if ($facet->getType() === 'weight') {
                    $unit = Configuration::get('PS_WEIGHT_UNIT');
                    $filter->setLabel(
                        sprintf(
                            '%1$s %2$s - %3$s %4$s',
                            ($locale ? $locale->formatNumber($min) : number_format((float) $min, 2)),
                            $unit,
                            ($locale ? $locale->formatNumber($max) : number_format((float) $max, 2)),
                            $unit
                        )
                    );
                } elseif ($facet->getType() === 'price') {
                    $filter->setLabel(
                        sprintf(
                            '%1$s - %2$s',
                            ($locale ? $locale->formatPrice($min, $psContext->currency->iso_code) : ($psContext->currency->sign . number_format((float) $min, 2))),
                            ($locale ? $locale->formatPrice($max, $psContext->currency->iso_code) : ($psContext->currency->sign . number_format((float) $max, 2)))
                        )
                    );
                }
            }
        }
    }

    /**
     * @param array<int, \PrestaShop\PrestaShop\Core\Product\Search\Facet> $facets
     */
    private function addEncodedFacetsToFilters(URLSerializer $urlSerializer, array $facets): void
    {
        $originalFacetFilters = $urlSerializer->getActiveFacetFiltersFromFacets($facets);

        foreach ($facets as $facet) {
            $activeFacetFilters = $originalFacetFilters;
            if (!$facet->isMultipleSelectionAllowed() && !$facet->getProperty('range')) {
                foreach ($facet->getFilters() as $filter) {
                    if ($filter->isActive()) {
                        $activeFacetFilters = $urlSerializer->removeFilterFromFacetFilters(
                            $originalFacetFilters,
                            $filter,
                            $facet
                        );
                        break;
                    }
                }
            }

            foreach ($facet->getFilters() as $filter) {
                if ($filter->isActive() || $facet->getProperty('range')) {
                    $facetFilters = $urlSerializer->removeFilterFromFacetFilters(
                        $activeFacetFilters,
                        $filter,
                        $facet
                    );
                } else {
                    $facetFilters = $urlSerializer->addFilterToFacetFilters(
                        $activeFacetFilters,
                        $filter,
                        $facet
                    );
                }

                $filter->setNextEncodedFacets(
                    $urlSerializer->serialize($facetFilters)
                );
            }
        }
    }

    /**
     * @param array<int, \PrestaShop\PrestaShop\Core\Product\Search\Facet> $facets
     */
    private function hideUselessFacets(array $facets, int $totalProducts): void
    {
        foreach ($facets as $facet) {
            if ($facet->getWidgetType() === 'slider') {
                $facet->setDisplayed(
                    $facet->getProperty('min') != $facet->getProperty('max')
                );
                continue;
            }

            $totalFacetProducts = 0;
            $usefulFiltersCount = 0;
            foreach ($facet->getFilters() as $filter) {
                if ($filter->getMagnitude() > 0 && $filter->isDisplayed()) {
                    $totalFacetProducts += $filter->getMagnitude();
                    ++$usefulFiltersCount;
                }
            }

            $facet->setDisplayed(
                $usefulFiltersCount > 1
                || (
                    count($facet->getFilters()) === 1
                    && $totalFacetProducts < $totalProducts
                    && $usefulFiltersCount > 0
                )
                || ($usefulFiltersCount === 1 && ($facet->getType() == 'availability' || $facet->getType() == 'extras'))
            );
        }
    }

    /**
     * @return array{0:array, 1:array, 2:array}|null
     */
    private function prepareActiveFiltersForRender(ProductSearchResult $result): ?array
    {
        $facetCollection = $result->getFacetCollection();
        if (empty($facetCollection)) {
            return null;
        }

        $facetsVar = [];
        foreach ($facetCollection->getFacets() as $facet) {
            $facetsArray = $facet->toArray();
            foreach ($facetsArray['filters'] as &$filter) {
                $filter['facetLabel'] = $facet->getLabel();
                if ($filter['nextEncodedFacets'] || $facet->getWidgetType() === 'slider') {
                    $filter['nextEncodedFacetsURL'] = $this->updateQueryString([
                        'q' => $filter['nextEncodedFacets'],
                        'page' => null,
                    ]);
                } else {
                    $filter['nextEncodedFacetsURL'] = $this->updateQueryString([
                        'q' => null,
                    ]);
                }
            }
            unset($filter);
            $facetsVar[] = $facetsArray;
        }

        $displayedFacets = [];
        $activeFilters = [];
        foreach ($facetsVar as $facet) {
            if (!empty($facet['displayed'])) {
                $displayedFacets[] = $facet;
            }
            foreach ($facet['filters'] as $filter) {
                if (!empty($filter['active'])) {
                    $activeFilters[] = $filter;
                }
            }
        }

        return [$activeFilters, $displayedFacets, $facetsVar];
    }

    /**
     * @param array<string, string|null> $extraParams
     */
    private function updateQueryString(array $extraParams = []): string
    {
        $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $httpHost = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $uriWithoutParams = explode('?', $requestUri)[0];
        $url = Tools::getCurrentUrlProtocolPrefix() . $httpHost . $uriWithoutParams;
        $params = [];
        $paramsFromUri = '';
        if (strpos($requestUri, '?') !== false) {
            $paramsFromUri = explode('?', $requestUri)[1];
        }
        parse_str($paramsFromUri, $params);

        foreach ($extraParams as $key => $value) {
            if (null === $value) {
                unset($params[$key]);
            } else {
                $params[$key] = $value;
            }
        }

        foreach ($params as $key => $param) {
            if ('' === $param) {
                unset($params[$key]);
            }
        }

        $queryString = str_replace('%2F', '/', http_build_query($params, '', '&'));

        return $url . ($queryString ? "?$queryString" : '');
    }

    private function buildNativeProvider(): NativeSearchProvider
    {
        $urlSerializer = new URLSerializer();
        $dataAccessor = new Filters\DataAccessor($this->psFacetedSearch->getDatabase());
        $provider = new Filters\Provider($this->psFacetedSearch->getDatabase());

        return new NativeSearchProvider(
            $this->psFacetedSearch,
            new Filters\Converter(
                $this->psFacetedSearch->getContext(),
                $this->psFacetedSearch->getDatabase(),
                $urlSerializer,
                $dataAccessor,
                $provider
            ),
            $urlSerializer,
            $dataAccessor,
            new SearchFactory(),
            $provider
        );
    }

    private function delegateToNative(
        ProductSearchContext $context,
        ProductSearchQuery $query,
        string $reason
    ): ProductSearchResult {
        $idShop = (int) ($context->getIdShop() ?: $this->psFacetedSearch->getContext()->shop->id);
        $this->redis->incrStat($idShop, 'fallbacks');
        return $this->buildNativeProvider()->runQuery($context, $query);
    }

    private function runShadowComparison(
        ProductSearchContext $context,
        ProductSearchQuery $query,
        ProductSearchResult $actual,
        int $idShop,
        int $idLang
    ): void {
        try {
            $expected = $this->buildNativeProvider()->runQuery($context, $query);
            $comparison = $this->comparator->compare($expected, $actual);
            if (!$comparison['equal']) {
                $this->comparator->logDiff($comparison, [
                    'shop_id' => $idShop,
                    'lang_id' => $idLang,
                    'query_type' => $query->getQueryType(),
                    'id_category' => $query->getIdCategory(),
                    'encoded_facets' => $query->getEncodedFacets(),
                    'sort' => $query->getSortOrder() ? $query->getSortOrder()->toString() : '',
                    'page' => $query->getPage(),
                    'per_page' => $query->getResultsPerPage(),
                ]);
            }
        } catch (Throwable $e) {
            // Shadow check must never disturb live storefront requests
        }
    }

    private function ensureFacetedSearchAutoloaded(): void
    {
        if (!class_exists(URLSerializer::class)) {
            $autoload = _PS_MODULE_DIR_ . 'ps_facetedsearch/vendor/autoload.php';
            if (is_file($autoload)) {
                require_once $autoload;
            }
        }
    }
}
