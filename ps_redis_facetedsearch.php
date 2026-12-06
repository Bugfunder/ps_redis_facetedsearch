<?php

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

use PrestaShop\Module\FacetedSearch\Filters\Provider as FacetedFilterProvider;
use PrestaShop\PrestaShop\Core\Product\Search\ProductSearchQuery;
use PrestaShop\PrestaShop\Core\Product\Search\SortOrder;
use PsRedisFacetedSearch\Index\IndexBuilder;
use PsRedisFacetedSearch\Redis\RedisClient;
use PsRedisFacetedSearch\Search\RedisSearchProvider;
use PsRedisFacetedSearch\Shadow\ParityComparator;

class Ps_Redis_Facetedsearch extends Module
{
    public const CONFIG_ENABLED = 'PS_RFS_ENABLED';
    public const CONFIG_SHOPS = 'PS_RFS_SHOPS';
    public const CONFIG_REDIS_DB = 'PS_RFS_REDIS_DB';
    public const CONFIG_SHADOW_MODE = 'PS_RFS_SHADOW_MODE';
    public const CONFIG_COMBO_STOCK_FILTER = 'PS_RFS_COMBO_STOCK_FILTER';
    public const CONFIG_PRICE_FILTER = 'PS_RFS_PRICE_FILTER_ENABLED';
    public const CONFIG_AVAILABILITY_RADIO = 'PS_RFS_AVAILABILITY_RADIO';

    /** @var array<int, string> */
    private const INCREMENTAL_HOOKS = [
        'productSearchProvider',
        'actionProductSave',
        'actionUpdateQuantity',
        'actionObjectProductUpdateAfter',
        'actionObjectProductDeleteAfter',
        'actionObjectCombinationSaveAfter',
        'actionObjectCombinationDeleteAfter',
        'actionObjectSpecificPriceSaveAfter',
        'actionObjectSpecificPriceDeleteAfter',
        'actionCategoryAdd',
        'actionCategoryUpdate',
        'actionCategoryDelete',
        'actionAttributeSave',
        'actionAttributeDelete',
        'actionAttributeGroupSave',
        'actionAttributeGroupDelete',
        'actionFeatureSave',
        'actionFeatureDelete',
        'actionFeatureValueSave',
        'actionFeatureValueDelete',
        'actionObjectGroupReductionSaveAfter',
        'actionObjectGroupReductionDeleteAfter',
    ];

    private ?RedisClient $redisClient = null;
    private ?IndexBuilder $indexBuilder = null;

    public function __construct()
    {
        $this->name = 'ps_redis_facetedsearch';
        $this->tab = 'front_office_features';
        $this->version = '1.1.0';
        $this->author = 'Slingomama';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => _PS_VERSION_];

        parent::__construct();

        $this->displayName = $this->trans('Redis Faceted Search', [], 'Modules.Psredisfacetedsearch.Admin');
        $this->description = $this->trans(
            'Redis DB 5 + k-samuel/faceted-search high-speed provider for PrestaShop category & catalog filtering (fail-open fallback to ps_facetedsearch).',
            [],
            'Modules.Psredisfacetedsearch.Admin'
        );
    }

    public function install(): bool
    {
        if (Shop::isFeatureActive()) {
            Shop::setContext(Shop::CONTEXT_ALL);
        }

        if (!parent::install()) {
            return false;
        }

        Configuration::updateGlobalValue(self::CONFIG_ENABLED, '1');
        $activeShops = Shop::getShops(true, null, true);
        $defaultShops = !empty($activeShops) ? implode(',', array_map('intval', $activeShops)) : '1';
        Configuration::updateGlobalValue(self::CONFIG_SHOPS, $defaultShops);
        Configuration::updateGlobalValue(self::CONFIG_REDIS_DB, '5');
        Configuration::updateGlobalValue(self::CONFIG_SHADOW_MODE, '0');
        Configuration::updateGlobalValue(self::CONFIG_COMBO_STOCK_FILTER, '0');
        Configuration::updateGlobalValue(self::CONFIG_PRICE_FILTER, '1');
        Configuration::updateGlobalValue(self::CONFIG_AVAILABILITY_RADIO, '1');

        foreach (self::INCREMENTAL_HOOKS as $hookName) {
            if (!$this->registerHook($hookName)) {
                return false;
            }
        }

        $this->moveProviderHookFirst();

        return true;
    }

    public function uninstall(): bool
    {
        Configuration::deleteByName(self::CONFIG_ENABLED);
        Configuration::deleteByName(self::CONFIG_SHOPS);
        Configuration::deleteByName(self::CONFIG_REDIS_DB);
        Configuration::deleteByName(self::CONFIG_SHADOW_MODE);
        Configuration::deleteByName(self::CONFIG_COMBO_STOCK_FILTER);
        Configuration::deleteByName(self::CONFIG_PRICE_FILTER);
        Configuration::deleteByName(self::CONFIG_AVAILABILITY_RADIO);
        Configuration::deleteByName(RedisClient::CONFIG_HOST);
        Configuration::deleteByName(RedisClient::CONFIG_PORT);
        Configuration::deleteByName(RedisClient::CONFIG_PASS);

        return parent::uninstall();
    }

    public function isUsingNewTranslationSystem(): bool
    {
        return true;
    }

    public function getRedisClient(): RedisClient
    {
        if ($this->redisClient === null) {
            $dbIndex = (int) (Configuration::get(self::CONFIG_REDIS_DB) ?: 5);
            if ($dbIndex < 0) {
                $dbIndex = 5;
            }
            $this->redisClient = new RedisClient(null, null, null, $dbIndex);
        }
        return $this->redisClient;
    }

    public function getIndexBuilder(): IndexBuilder
    {
        if ($this->indexBuilder === null) {
            $this->indexBuilder = new IndexBuilder(Db::getInstance(), $this->getRedisClient());
        }
        return $this->indexBuilder;
    }

    /**
     * @return array<int, int>
     */
    public function getEnabledShopIds(): array
    {
        $raw = (string) (Configuration::get(self::CONFIG_SHOPS) ?: '1,2');
        $parts = array_filter(array_map('trim', explode(',', $raw)), static function (string $s): bool {
            return $s !== '' && ctype_digit($s);
        });
        return array_values(array_unique(array_map('intval', $parts)));
    }

    /**
     * Fail-open search provider hook. Returns null on ANY disabled flag,
     * excluded shop, missing index generation, or Redis outage so PrestaShop
     * seamlessly falls through to native ps_facetedsearch at position 2.
     *
     * @param array<string, mixed> $params
     * @return RedisSearchProvider|null
     */
    public function hookProductSearchProvider(array $params)
    {
        try {
            if (!(bool) Configuration::get(self::CONFIG_ENABLED)) {
                return null;
            }

            $idShop = (int) $this->context->shop->id;
            if (!in_array($idShop, $this->getEnabledShopIds(), true)) {
                return null;
            }

            $psFaceted = Module::getInstanceByName('ps_facetedsearch');
            if (!$psFaceted instanceof Ps_Facetedsearch || !$psFaceted->active) {
                return null;
            }

            if (!isset($params['query']) || !$params['query'] instanceof ProductSearchQuery) {
                return null;
            }

            $query = $params['query'];
            if (empty($query->getQueryType())) {
                $query = $this->assignMissingQueryType($query);
            }

            if ($psFaceted->isControllerSupported((string) $query->getQueryType()) === false) {
                return null;
            }

            // Ensure Redis DB 5 is reachable AND this shop has an active built generation
            $redis = $this->getRedisClient();
            if (!$redis->isAvailable()) {
                return null;
            }
            $gen = (int) ($redis->getRaw(RedisClient::keyGen($idShop)) ?? 0);
            if ($gen <= 0) {
                return null;
            }

            // Mirror ps_facetedsearch/src/Hook/ProductSearch.php early exit for search controller
            if (!class_exists(FacetedFilterProvider::class)) {
                $fsAutoload = _PS_MODULE_DIR_ . 'ps_facetedsearch/vendor/autoload.php';
                if (is_file($fsAutoload)) {
                    require_once $fsAutoload;
                }
            }
            if ((string) $query->getQueryType() === 'search') {
                $provider = new FacetedFilterProvider($psFaceted->getDatabase());
                if (empty($provider->getFiltersForQuery($query, $idShop))) {
                    return null;
                }
            }

            if ((string) $query->getQueryType() === 'best-sales') {
                $query->setSortOrder(new SortOrder('product', 'sales', 'desc'));
            }

            // Register ps_facetedsearch CSS/JS assets (short-circuiting hook skips position 2)
            $controller = $this->context->controller;
            if ($controller !== null && method_exists($controller, 'registerStylesheet')) {
                $needSlider = (bool) Configuration::get('PS_USE_JQUERY_UI_SLIDER')
                    || (bool) Configuration::getGlobalValue(self::CONFIG_PRICE_FILTER);
                if ($needSlider && method_exists($controller, 'addJqueryUi')) {
                    $controller->addJqueryUi('ui.slider');
                }
                $controller->registerStylesheet(
                    'facetedsearch_front',
                    '/modules/ps_facetedsearch/views/dist/front.css'
                );
                $controller->registerJavascript(
                    'facetedsearch_front',
                    '/modules/ps_facetedsearch/views/dist/front.js',
                    ['position' => 'bottom', 'priority' => 100]
                );
            }

            return new RedisSearchProvider(
                $this,
                $psFaceted,
                $redis,
                $this->getIndexBuilder(),
                new ParityComparator()
            );
        } catch (Throwable $e) {
            // Fail-open guarantee
            return null;
        }
    }

    public function hookActionProductSave(array $params): void
    {
        $this->patchProductFromHook($params);
    }

    public function hookActionUpdateQuantity(array $params): void
    {
        $this->patchProductFromHook($params);
    }

    public function hookActionObjectProductUpdateAfter(array $params): void
    {
        $this->patchProductFromHook($params);
    }

    public function hookActionObjectProductDeleteAfter(array $params): void
    {
        $this->patchProductFromHook($params);
    }

    public function hookActionObjectCombinationSaveAfter(array $params): void
    {
        $this->patchProductFromHook($params);
    }

    public function hookActionObjectCombinationDeleteAfter(array $params): void
    {
        $this->patchProductFromHook($params);
    }

    public function hookActionObjectSpecificPriceSaveAfter(array $params): void
    {
        $this->patchOrInvalidateSpecificPrice($params);
    }

    public function hookActionObjectSpecificPriceDeleteAfter(array $params): void
    {
        $this->patchOrInvalidateSpecificPrice($params);
    }

    public function hookActionCategoryAdd(array $params): void
    {
        $this->invalidateEnabledShopsMeta();
    }

    public function hookActionCategoryUpdate(array $params): void
    {
        $this->invalidateEnabledShopsMeta();
    }

    public function hookActionCategoryDelete(array $params): void
    {
        $this->invalidateEnabledShopsMeta();
    }

    public function hookActionAttributeSave(array $params): void
    {
        $this->invalidateEnabledShopsMeta();
    }

    public function hookActionAttributeDelete(array $params): void
    {
        $this->invalidateEnabledShopsMeta();
    }

    public function hookActionAttributeGroupSave(array $params): void
    {
        $this->invalidateEnabledShopsMeta();
    }

    public function hookActionAttributeGroupDelete(array $params): void
    {
        $this->invalidateEnabledShopsMeta();
    }

    public function hookActionFeatureSave(array $params): void
    {
        $this->invalidateEnabledShopsMeta();
    }

    public function hookActionFeatureDelete(array $params): void
    {
        $this->invalidateEnabledShopsMeta();
    }

    public function hookActionFeatureValueSave(array $params): void
    {
        $this->invalidateEnabledShopsMeta();
    }

    public function hookActionFeatureValueDelete(array $params): void
    {
        $this->invalidateEnabledShopsMeta();
    }

    public function hookActionObjectGroupReductionSaveAfter(array $params): void
    {
        $this->invalidateEnabledShopsMeta();
    }

    public function hookActionObjectGroupReductionDeleteAfter(array $params): void
    {
        $this->invalidateEnabledShopsMeta();
    }

    public function getContent(): string
    {
        $output = '';

        if (Tools::isSubmit('submitRfsSettings')) {
            Configuration::updateGlobalValue(self::CONFIG_ENABLED, (string) ((int) Tools::getValue(self::CONFIG_ENABLED)));
            Configuration::updateGlobalValue(self::CONFIG_SHOPS, trim((string) Tools::getValue(self::CONFIG_SHOPS)));
            Configuration::updateGlobalValue(self::CONFIG_SHADOW_MODE, (string) ((int) Tools::getValue(self::CONFIG_SHADOW_MODE)));
            Configuration::updateGlobalValue(self::CONFIG_COMBO_STOCK_FILTER, (string) ((int) Tools::getValue(self::CONFIG_COMBO_STOCK_FILTER)));
            Configuration::updateGlobalValue(self::CONFIG_PRICE_FILTER, (string) ((int) Tools::getValue(self::CONFIG_PRICE_FILTER)));
            Configuration::updateGlobalValue(self::CONFIG_AVAILABILITY_RADIO, (string) ((int) Tools::getValue(self::CONFIG_AVAILABILITY_RADIO)));
            Configuration::updateGlobalValue(self::CONFIG_REDIS_DB, (string) max(0, (int) Tools::getValue(self::CONFIG_REDIS_DB, RedisClient::DEFAULT_DB)));
            Configuration::updateGlobalValue(RedisClient::CONFIG_HOST, trim((string) Tools::getValue(RedisClient::CONFIG_HOST)));
            $rawPort = trim((string) Tools::getValue(RedisClient::CONFIG_PORT));
            Configuration::updateGlobalValue(RedisClient::CONFIG_PORT, ($rawPort !== '' && ctype_digit($rawPort) && (int) $rawPort > 0) ? $rawPort : '');
            $rawPass = (string) Tools::getValue(RedisClient::CONFIG_PASS);
            if ($rawPass !== '' || (string) Configuration::getGlobalValue(RedisClient::CONFIG_PASS) !== '') {
                Configuration::updateGlobalValue(RedisClient::CONFIG_PASS, trim($rawPass));
            }
            $this->moveProviderHookFirst();
            $output .= $this->displayConfirmation($this->trans('Settings updated.', [], 'Admin.Notifications.Success'));
        }

        if (Tools::isSubmit('submitRfsResetStats')) {
            $this->getRedisClient()->resetStats($this->getEnabledShopIds());
            $output .= $this->displayConfirmation('Query statistics reset.');
        }

        if (Tools::isSubmit('submitRfsRebuild')) {
            try {
                $builder = $this->getIndexBuilder();
                $msgs = [];
                foreach ($this->getEnabledShopIds() as $idShop) {
                    $stats = $builder->rebuildShop($idShop);
                    $msgs[] = sprintf(
                        'Shop #%d: gen v%d, %d products, %d combos (%s ms)',
                        $idShop,
                        $stats['generation'],
                        $stats['products_indexed'],
                        $stats['combinations_indexed'],
                        $stats['elapsed_ms']
                    );
                }
                $output .= $this->displayConfirmation(implode('<br>', $msgs));
            } catch (Throwable $e) {
                $output .= $this->displayError('Redis rebuild failed: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
            }
        }

        return $output . $this->renderStatusPanel() . $this->renderConfigForm();
    }

    private function renderConfigForm(): string
    {
        $fieldsForm = [
            'form' => [
                'legend' => [
                    'title' => $this->trans('Redis Faceted Search Settings', [], 'Modules.Psredisfacetedsearch.Admin'),
                    'icon' => 'icon-cogs',
                ],
                'input' => [
                    [
                        'type' => 'switch',
                        'label' => 'Enable Redis Provider',
                        'name' => self::CONFIG_ENABLED,
                        'is_bool' => true,
                        'desc' => 'When enabled (and the Redis index DB is built), category & catalog listings serve from Redis instead of MariaDB.',
                        'values' => [
                            ['id' => 'active_on', 'value' => 1, 'label' => 'Enabled'],
                            ['id' => 'active_off', 'value' => 0, 'label' => 'Disabled'],
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => 'Enabled Shop IDs (CSV)',
                        'name' => self::CONFIG_SHOPS,
                        'desc' => 'Operational shops served by Redis (e.g. 1,2). Excluded shops fail open to ps_facetedsearch.',
                    ],
                    [
                        'type' => 'switch',
                        'label' => 'Shadow Parity Mode',
                        'name' => self::CONFIG_SHADOW_MODE,
                        'is_bool' => true,
                        'desc' => 'Also runs native ps_facetedsearch on every request and logs any diff to var/logs/ps_redis_facetedsearch_shadow.log. Keep OFF in production traffic.',
                        'values' => [
                            ['id' => 'shadow_on', 'value' => 1, 'label' => 'Enabled'],
                            ['id' => 'shadow_off', 'value' => 0, 'label' => 'Disabled'],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => 'Strict Combination Stock Filter',
                        'name' => self::CONFIG_COMBO_STOCK_FILTER,
                        'is_bool' => true,
                        'desc' => 'When OFF (default), matches native ps_facetedsearch parity. When ON, requires selected attributes AND stock on the same combination.',
                        'values' => [
                            ['id' => 'combo_on', 'value' => 1, 'label' => 'Enabled'],
                            ['id' => 'combo_off', 'value' => 0, 'label' => 'Disabled'],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => 'Enable Price Slider Filter',
                        'name' => self::CONFIG_PRICE_FILTER,
                        'is_bool' => true,
                        'desc' => 'Displays an interactive Price range slider computed dynamically from Redis (ignores empty ps_layered_price_index).',
                        'values' => [
                            ['id' => 'price_on', 'value' => 1, 'label' => 'Enabled'],
                            ['id' => 'price_off', 'value' => 0, 'label' => 'Disabled'],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => 'Availability Filter as Radio Buttons',
                        'name' => self::CONFIG_AVAILABILITY_RADIO,
                        'is_bool' => true,
                        'desc' => 'Renders the Availability facet as single-select radio buttons instead of checkboxes.',
                        'values' => [
                            ['id' => 'avail_radio_on', 'value' => 1, 'label' => 'Enabled'],
                            ['id' => 'avail_radio_off', 'value' => 0, 'label' => 'Disabled'],
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => 'Redis DB Index',
                        'name' => self::CONFIG_REDIS_DB,
                        'desc' => 'Dedicated Redis DB index for faceted search (default: 5, isolated from sessions/FPC).',
                    ],
                    [
                        'type' => 'text',
                        'label' => 'Redis Host or Socket (optional)',
                        'name' => RedisClient::CONFIG_HOST,
                        'desc' => 'Leave blank for auto-detection (PS_REDIS_PERF_REDIS_HOST, /run/redis/redis-server.sock, or 127.0.0.1).',
                    ],
                    [
                        'type' => 'text',
                        'label' => 'Redis Port (optional)',
                        'name' => RedisClient::CONFIG_PORT,
                        'desc' => 'TCP port when not using a Unix socket (default: 6379).',
                    ],
                    [
                        'type' => 'text',
                        'label' => 'Redis Password (optional)',
                        'name' => RedisClient::CONFIG_PASS,
                        'desc' => 'Leave blank if Redis does not require AUTH or inherits password from ps_redis_perf.',
                    ],
                ],
                'submit' => [
                    'title' => $this->trans('Save', [], 'Admin.Actions'),
                    'name' => 'submitRfsSettings',
                ],
                'buttons' => [
                    [
                        'type' => 'submit',
                        'title' => 'Rebuild Redis Index Now',
                        'name' => 'submitRfsRebuild',
                        'icon' => 'process-icon-refresh',
                        'class' => 'btn btn-default pull-right',
                    ],
                    [
                        'type' => 'submit',
                        'title' => 'Reset Query Stats',
                        'name' => 'submitRfsResetStats',
                        'icon' => 'process-icon-eraser',
                        'class' => 'btn btn-default pull-right',
                    ],
                ],
            ],
        ];

        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->module = $this;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitRfsSettings';
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->fields_value = [
            self::CONFIG_ENABLED => (int) Configuration::get(self::CONFIG_ENABLED),
            self::CONFIG_SHOPS => (string) Configuration::get(self::CONFIG_SHOPS),
            self::CONFIG_SHADOW_MODE => (int) Configuration::get(self::CONFIG_SHADOW_MODE),
            self::CONFIG_COMBO_STOCK_FILTER => (int) Configuration::get(self::CONFIG_COMBO_STOCK_FILTER),
            self::CONFIG_PRICE_FILTER => (int) Configuration::getGlobalValue(self::CONFIG_PRICE_FILTER),
            self::CONFIG_AVAILABILITY_RADIO => (int) Configuration::getGlobalValue(self::CONFIG_AVAILABILITY_RADIO),
            self::CONFIG_REDIS_DB => (string) ((int) (Configuration::getGlobalValue(self::CONFIG_REDIS_DB) ?: RedisClient::DEFAULT_DB)),
            RedisClient::CONFIG_HOST => (string) Configuration::getGlobalValue(RedisClient::CONFIG_HOST),
            RedisClient::CONFIG_PORT => (string) Configuration::getGlobalValue(RedisClient::CONFIG_PORT),
            RedisClient::CONFIG_PASS => (string) Configuration::getGlobalValue(RedisClient::CONFIG_PASS),
        ];

        return $helper->generateForm([$fieldsForm]);
    }

    private function renderStatusPanel(): string
    {
        $redis = $this->getRedisClient();
        $info = $redis->getDbInfo();
        $connected = !empty($info['connected']);
        $esc = static function ($val): string {
            return htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');
        };
        $badge = $connected
            ? '<span class="badge badge-success">Connected</span>'
            : '<span class="badge badge-danger">Unavailable (' . $esc($info['error'] ?? 'disconnected') . ')</span>';

        $enabledShops = $this->getEnabledShopIds();
        $catNameCache = [];
        $rowsHtml = '';
        $topFilteredRows = [];
        $topAllRows = [];
        $recentRows = [];

        foreach ($enabledShops as $idShop) {
            $gen = $connected ? ($redis->getRaw(RedisClient::keyGen($idShop)) ?? '0') : '-';
            $stats = $connected ? $redis->getStats($idShop) : [];
            $idxInfo = $connected ? $redis->getIndexInfo($idShop) : [];

            $hits = (int) ($stats['hits'] ?? 0);
            $filteredHits = (int) ($stats['filtered_hits'] ?? 0);
            $unfilteredHits = (int) ($stats['unfiltered_hits'] ?? 0);
            $totalUs = (int) ($stats['total_us'] ?? 0);
            $avgMs = $hits > 0 ? sprintf('%.2f ms', ($totalUs / $hits) / 1000) : '-';

            $productsCached = isset($idxInfo['products_indexed']) ? number_format((int) $idxInfo['products_indexed']) : '-';
            $combosCached = isset($idxInfo['combinations_indexed']) ? number_format((int) $idxInfo['combinations_indexed']) : '-';
            $catsCached = isset($idxInfo['categories_indexed']) ? number_format((int) $idxInfo['categories_indexed']) : '-';
            $overridesCached = isset($idxInfo['price_overrides']) ? number_format((int) $idxInfo['price_overrides']) : '-';
            $builtAt = !empty($idxInfo['built_at']) ? $idxInfo['built_at'] : '-';

            $rowsHtml .= sprintf(
                '<tr><td>Shop #%d</td><td>v%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%d <small class="text-muted">(%d / %d)</small></td><td>%s</td><td>%d</td><td>%d</td><td>%d</td></tr>',
                $idShop,
                $esc($gen),
                $esc($productsCached),
                $esc($combosCached),
                $esc($catsCached),
                $esc($overridesCached),
                $esc($builtAt),
                $hits,
                $filteredHits,
                $unfilteredHits,
                $esc($avgMs),
                (int) ($stats['patches'] ?? 0),
                (int) ($stats['fallbacks'] ?? 0),
                (int) ($stats['errors'] ?? 0)
            );

            if ($connected) {
                foreach ($redis->getTopQueries($idShop, true, 15) as $item) {
                    $topFilteredRows[] = ['shop' => $idShop, 'query' => $item['query'], 'hits' => $item['hits']];
                }
                foreach ($redis->getTopQueries($idShop, false, 15) as $item) {
                    $topAllRows[] = ['shop' => $idShop, 'query' => $item['query'], 'hits' => $item['hits']];
                }
                foreach ($redis->getRecentQueries($idShop, 25) as $entry) {
                    $entry['shop'] = $idShop;
                    $recentRows[] = $entry;
                }
            }
        }

        usort($topFilteredRows, static fn(array $a, array $b): int => $b['hits'] <=> $a['hits']);
        usort($topAllRows, static fn(array $a, array $b): int => $b['hits'] <=> $a['hits']);
        usort($recentRows, static fn(array $a, array $b): int => ((int) ($b['ts'] ?? 0)) <=> ((int) ($a['ts'] ?? 0)));

        $topFilteredRows = array_slice($topFilteredRows, 0, 15);
        $topAllRows = array_slice($topAllRows, 0, 15);
        $recentRows = array_slice($recentRows, 0, 25);

        $buildTopTable = function (string $title, array $items) use ($redis, $esc, &$catNameCache): string {
            $body = '';
            foreach ($items as $it) {
                $parts = explode(' | ', (string) $it['query'], 2);
                $scopeLabel = $this->resolveScopeLabel($redis, (int) $it['shop'], $parts[0], $catNameCache);
                $facetsLabel = isset($parts[1]) && $parts[1] !== '' ? $parts[1] : '(unfiltered)';
                $body .= sprintf(
                    '<tr><td>#%d</td><td>%s</td><td><code>%s</code></td><td><strong>%d</strong></td></tr>',
                    (int) $it['shop'],
                    $esc($scopeLabel),
                    $esc($facetsLabel),
                    (int) $it['hits']
                );
            }
            if ($body === '') {
                $body = '<tr><td colspan="4" class="text-muted">No queries recorded yet.</td></tr>';
            }
            return '<div class="panel">'
                . '<div class="panel-heading"><i class="icon-bar-chart"></i> ' . $esc($title) . '</div>'
                . '<table class="table table-striped"><thead><tr><th>Shop</th><th>Scope</th><th>Active Filters</th><th>Hits</th></tr></thead>'
                . '<tbody>' . $body . '</tbody></table></div>';
        };

        $recentHtml = '';
        foreach ($recentRows as $r) {
            $sId = (int) ($r['shop'] ?? 0);
            $tsStr = !empty($r['ts']) ? date('Y-m-d H:i:s', (int) $r['ts']) : '-';
            $scopeStr = $this->resolveScopeLabel($redis, $sId, (string) ($r['scope'] ?? ''), $catNameCache);
            $facetsStr = !empty($r['facets']) ? (string) $r['facets'] : '(unfiltered)';
            $recentHtml .= sprintf(
                '<tr><td>%s</td><td>#%d</td><td>%s</td><td><code>%s</code></td><td>%s</td><td>%d</td><td>%s ms</td></tr>',
                $esc($tsStr),
                $sId,
                $esc($scopeStr),
                $esc($facetsStr),
                $esc((string) ($r['sort'] ?? '-')),
                (int) ($r['total'] ?? 0),
                $esc(sprintf('%.2f', (float) ($r['ms'] ?? 0.0)))
            );
        }
        if ($recentHtml === '') {
            $recentHtml = '<tr><td colspan="7" class="text-muted">No recent queries recorded yet.</td></tr>';
        }

        $memMb = round(((int) ($info['fs_bytes'] ?? 0)) / 1048576, 3);
        $redisMemHuman = !empty($info['used_memory_human']) ? ', Redis total ' . $esc($info['used_memory_human']) : '';

        return '<div class="panel">'
            . '<div class="panel-heading"><i class="icon-dashboard"></i> Redis DB ' . (int) ($info['db'] ?? 5) . ' Index & Caching Status &nbsp; ' . $badge
            . ' &nbsp; <small>(' . (int) ($info['keys'] ?? 0) . ' keys, ' . $memMb . ' MB index' . $redisMemHuman . ')</small></div>'
            . '<div class="table-responsive"><table class="table"><thead><tr>'
            . '<th>Shop</th><th>Gen</th><th>Products Cached</th><th>Combos Cached</th><th>Categories</th><th>Price Overrides</th><th>Last Built</th>'
            . '<th>Hits <small>(Filt / Base)</small></th><th>Avg ms</th><th>Patches</th><th>Fallbacks</th><th>Errors</th>'
            . '</tr></thead><tbody>' . $rowsHtml . '</tbody></table></div></div>'
            . '<div class="row">'
            . '<div class="col-lg-6">' . $buildTopTable('Most Popular Filtered Queries (Top 15)', $topFilteredRows) . '</div>'
            . '<div class="col-lg-6">' . $buildTopTable('Most Popular All Queries (Top 15)', $topAllRows) . '</div>'
            . '</div>'
            . '<div class="panel">'
            . '<div class="panel-heading"><i class="icon-time"></i> Latest Queries (Last 25)</div>'
            . '<div class="table-responsive"><table class="table table-striped"><thead><tr>'
            . '<th>Time</th><th>Shop</th><th>Scope</th><th>Active Filters</th><th>Sort</th><th>Matches</th><th>Redis ms</th>'
            . '</tr></thead><tbody>' . $recentHtml . '</tbody></table></div></div>';
    }

    /**
     * Resolve category:<id> scopes to human-readable category names using cached fs:meta.
     *
     * @param array<int, array<int, string>> $catNameCache
     */
    private function resolveScopeLabel(RedisClient $redis, int $idShop, string $scope, array &$catNameCache): string
    {
        if (strncmp($scope, 'category:', 9) !== 0) {
            return $scope !== '' ? $scope : '-';
        }
        $idCat = (int) substr($scope, 9);
        if (!isset($catNameCache[$idShop])) {
            $idLang = (int) (Configuration::get('PS_LANG_DEFAULT', null, null, $idShop) ?: Configuration::get('PS_LANG_DEFAULT') ?: 1);
            $meta = $redis->get(RedisClient::keyMeta($idShop, $idLang));
            if (!is_array($meta) && $idLang !== 1) {
                $meta = $redis->get(RedisClient::keyMeta($idShop, 1));
            }
            $map = [];
            if (is_array($meta) && isset($meta['categories']) && is_array($meta['categories'])) {
                foreach ($meta['categories'] as $cId => $cInfo) {
                    if (!empty($cInfo['name'])) {
                        $map[(int) $cId] = (string) $cInfo['name'];
                    }
                }
            }
            $catNameCache[$idShop] = $map;
        }
        $name = $catNameCache[$idShop][$idCat] ?? '';
        return $name !== '' ? ($name . ' (#' . $idCat . ')') : $scope;
    }

    private function moveProviderHookFirst(): void
    {
        $idHook = (int) Hook::getIdByName('productSearchProvider');
        if ($idHook <= 0) {
            return;
        }
        $prevType = Shop::getContext();
        $prevId = Shop::getContextShopID();

        foreach (Shop::getShops(false, null, true) as $idShop) {
            Shop::setContext(Shop::CONTEXT_SHOP, (int) $idShop);
            $this->updatePosition($idHook, false, 1);
        }

        if ($prevType === Shop::CONTEXT_ALL) {
            Shop::setContext(Shop::CONTEXT_ALL);
        } elseif ($prevType === Shop::CONTEXT_GROUP) {
            Shop::setContext(Shop::CONTEXT_GROUP, (int) Shop::getContextShopGroupID());
        } else {
            Shop::setContext(Shop::CONTEXT_SHOP, (int) $prevId);
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    private function patchProductFromHook(array $params): void
    {
        $idProduct = 0;
        if (!empty($params['id_product'])) {
            $idProduct = (int) $params['id_product'];
        } elseif (isset($params['object'])) {
            $obj = $params['object'];
            if (isset($obj->id_product) && (int) $obj->id_product > 0) {
                $idProduct = (int) $obj->id_product;
            } elseif (isset($obj->id) && (int) $obj->id > 0) {
                $idProduct = (int) $obj->id;
            }
        }
        if ($idProduct <= 0) {
            return;
        }

        try {
            $redis = $this->getRedisClient();
            if (!$redis->isAvailable()) {
                return;
            }
            $builder = $this->getIndexBuilder();
            foreach ($this->targetShopsForHook() as $idShop) {
                $builder->patchProduct($idProduct, $idShop);
            }
        } catch (Throwable $e) {
            // Never block BO save on Redis outage
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    private function patchOrInvalidateSpecificPrice(array $params): void
    {
        $idProduct = 0;
        if (isset($params['object']) && isset($params['object']->id_product)) {
            $idProduct = (int) $params['object']->id_product;
        } elseif (!empty($params['id_product'])) {
            $idProduct = (int) $params['id_product'];
        }

        try {
            $redis = $this->getRedisClient();
            if (!$redis->isAvailable()) {
                return;
            }
            $builder = $this->getIndexBuilder();
            foreach ($this->targetShopsForHook() as $idShop) {
                if ($idProduct > 0) {
                    $builder->patchProduct($idProduct, $idShop);
                } else {
                    $builder->rebuildShop($idShop);
                }
            }
        } catch (Throwable $e) {
            // Fail-safe
        }
    }

    private function invalidateEnabledShopsMeta(): void
    {
        try {
            $redis = $this->getRedisClient();
            if (!$redis->isAvailable()) {
                return;
            }
            $builder = $this->getIndexBuilder();
            foreach ($this->getEnabledShopIds() as $idShop) {
                $builder->invalidateMeta($idShop);
            }
        } catch (Throwable $e) {
            // Fail-safe
        }
    }

    /**
     * @return array<int, int>
     */
    private function targetShopsForHook(): array
    {
        $enabled = $this->getEnabledShopIds();
        $ctxShops = Shop::getContextListShopID();
        if (is_array($ctxShops) && $ctxShops !== []) {
            $inter = array_values(array_intersect($enabled, array_map('intval', $ctxShops)));
            if ($inter !== []) {
                return $inter;
            }
        }
        return $enabled;
    }

    private function assignMissingQueryType(ProductSearchQuery $query): ProductSearchQuery
    {
        if (!empty($query->getIdCategory())) {
            $query->setQueryType('category');
        } elseif (!empty($query->getIdManufacturer())) {
            $query->setQueryType('manufacturer');
        } elseif (!empty($query->getIdSupplier())) {
            $query->setQueryType('supplier');
        } elseif (!empty($query->getSearchString()) || !empty($query->getSearchTag())) {
            $query->setQueryType('search');
        }
        return $query;
    }
}
