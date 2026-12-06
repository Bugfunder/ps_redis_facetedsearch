<?php

declare(strict_types=1);

namespace PsRedisFacetedSearch\Search;

use Configuration;
use Context;
use Group;
use Product;
use Tools;

/**
 * Evaluates per-visitor product prices from cached tax-excluded base vectors
 * and falls back to Product::getPriceStatic() only for flagged override IDs.
 */
class PriceEvaluator
{
    /** @var array<int, array{0:float|int,1:float|int,2:float|int,3:int,4:float|int,5:float}> */
    private array $prices;

    /** @var array<int, bool> */
    private array $priceOverrides;

    /** @var array<int, array<int, array>> */
    private array $combos;

    /** @var array<int, array<int, float>> */
    private array $taxRates;

    /** @var array<int, array<string, float|int>> */
    private array $groups;

    /** @var array<int, array<int, float>> */
    private array $prodGrpReductions;

    private int $idCountry;
    private float $conversionRate;
    private int $idGroup;
    private int $idCustomer;
    private bool $useTax;
    private bool $rounding;
    private int $decimals;
    private bool $groupFeatureActive;
    private float $defaultGroupReduction;

    /** @var array<int, array{min:float, max:float, def:float}> */
    private array $cache = [];

    /**
     * @param array<string, mixed> $meta
     * @param array<int, array{0:float|int,1:float|int,2:float|int,3:int,4:float|int,5:float}> $prices
     * @param array<int, bool> $priceOverrides
     * @param array<int, array<int, array>> $combos
     */
    public function __construct(
        Context $context,
        array $meta,
        array $prices,
        array $priceOverrides,
        array $combos = [],
        ?bool $useTax = null,
        ?bool $rounding = null
    ) {
        $this->prices = $prices;
        $this->priceOverrides = $priceOverrides;
        $this->combos = $combos;
        $this->taxRates = is_array($meta['tax_rates'] ?? null) ? $meta['tax_rates'] : [];
        $this->groups = is_array($meta['groups'] ?? null) ? $meta['groups'] : [];
        $this->prodGrpReductions = is_array($meta['product_group_reductions'] ?? null)
            ? $meta['product_group_reductions']
            : [];

        $this->idCountry = isset($context->country->id) && (int) $context->country->id > 0
            ? (int) $context->country->id
            : (int) Configuration::get('PS_COUNTRY_DEFAULT');

        $rate = isset($context->currency->conversion_rate) ? (float) $context->currency->conversion_rate : 1.0;
        $this->conversionRate = $rate > 0.0 ? $rate : 1.0;

        $this->idCustomer = isset($context->customer->id) ? (int) $context->customer->id : 0;
        if (isset($context->customer->id_default_group) && (int) $context->customer->id_default_group > 0) {
            $this->idGroup = (int) $context->customer->id_default_group;
        } else {
            $this->idGroup = (int) (Group::getCurrent()->id ?? Configuration::get('PS_UNIDENTIFIED_GROUP'));
        }

        $priceDisplayMethod = (int) ($this->groups[$this->idGroup]['price_display_method'] ?? 0);
        if ($useTax !== null) {
            $this->useTax = $useTax;
        } else {
            $psTaxEnabled = (bool) Configuration::get('PS_TAX');
            $filterUseTax = (bool) Configuration::get('PS_LAYERED_FILTER_PRICE_USETAX');
            $this->useTax = $psTaxEnabled && $filterUseTax && ($priceDisplayMethod !== 1);
        }

        $this->rounding = $rounding !== null
            ? $rounding
            : (bool) Configuration::get('PS_LAYERED_FILTER_PRICE_ROUNDING');

        $this->decimals = (int) (Configuration::get('PS_PRICE_DISPLAY_PRECISION') ?: 2);
        $this->groupFeatureActive = class_exists('Group') ? Group::isFeatureActive() : true;
        $this->defaultGroupReduction = $this->groupFeatureActive
            ? ((float) ($this->groups[$this->idGroup]['reduction'] ?? 0.0) / 100.0)
            : 0.0;
    }

    public function isUseTax(): bool
    {
        return $this->useTax;
    }

    public function isRounding(): bool
    {
        return $this->rounding;
    }

    public function getTaxRateForProduct(int $idProduct): float
    {
        if (!$this->useTax) {
            return 0.0;
        }
        $row = $this->prices[$idProduct] ?? null;
        if ($row === null) {
            return 0.0;
        }
        $trg = (int) $row[3];
        if ($trg <= 0) {
            return 0.0;
        }
        return (float) ($this->taxRates[$trg][$this->idCountry] ?? 0.0);
    }

    /**
     * Evaluate [min, max, def] visitor-currency price for one product.
     *
     * @return array{min:float, max:float, def:float}
     */
    public function evaluate(int $idProduct): array
    {
        if (isset($this->cache[$idProduct])) {
            return $this->cache[$idProduct];
        }

        if (isset($this->priceOverrides[$idProduct])) {
            return $this->cache[$idProduct] = $this->evaluateOverride($idProduct);
        }

        $row = $this->prices[$idProduct] ?? null;
        if ($row === null) {
            return $this->cache[$idProduct] = ['min' => 0.0, 'max' => 0.0, 'def' => 0.0];
        }

        $trg = (int) $row[3];
        $taxRate = ($this->useTax && $trg > 0) ? (float) ($this->taxRates[$trg][$this->idCountry] ?? 0.0) : 0.0;
        $taxMult = 1.0 + ($taxRate / 100.0);

        if ($this->groupFeatureActive) {
            $grpRed = $this->prodGrpReductions[$this->idGroup][$idProduct] ?? $this->defaultGroupReduction;
        } else {
            $grpRed = 0.0;
        }

        $mult = $this->conversionRate * $taxMult * (1.0 - $grpRed);

        $min = Tools::ps_round(((float) $row[0]) * $mult, $this->decimals);
        $max = Tools::ps_round(((float) $row[1]) * $mult, $this->decimals);
        $def = Tools::ps_round(((float) $row[2]) * $mult, $this->decimals);

        return $this->cache[$idProduct] = [
            'min' => $min,
            'max' => $max,
            'def' => $def,
        ];
    }

    /**
     * Fallback via PrestaShop core pricing only for products flagged with non-linear
     * specific prices (e.g., tax-included fixed amount reductions or per-customer/combo tiers).
     *
     * @return array{min:float, max:float, def:float}
     */
    private function evaluateOverride(int $idProduct): array
    {
        $custParam = $this->idCustomer > 0 ? $this->idCustomer : null;
        $def = (float) Product::getPriceStatic(
            $idProduct,
            $this->useTax,
            null,
            $this->decimals,
            null,
            false,
            true,
            1,
            false,
            $custParam
        );

        $comboList = $this->combos[$idProduct] ?? null;
        if (empty($comboList)) {
            return ['min' => $def, 'max' => $def, 'def' => $def];
        }

        $min = null;
        $max = null;
        foreach ($comboList as $combo) {
            $idPa = (int) $combo[0];
            $p = (float) Product::getPriceStatic(
                $idProduct,
                $this->useTax,
                $idPa,
                $this->decimals,
                null,
                false,
                true,
                1,
                false,
                $custParam
            );
            if ($min === null || $p < $min) {
                $min = $p;
            }
            if ($max === null || $p > $max) {
                $max = $p;
            }
        }

        return [
            'min' => $min ?? $def,
            'max' => $max ?? $def,
            'def' => $def,
        ];
    }

    /**
     * @param array<int, int> $productIds
     * @return array{0:float, 1:float} [floorMin, ceilMax]
     */
    public function getMinMaxRange(array $productIds): array
    {
        if ($productIds === []) {
            return [0.0, 0.0];
        }

        $min = null;
        $max = null;
        foreach ($productIds as $idP) {
            $p = $this->evaluate((int) $idP);
            $price = $p['def'];
            if ($min === null || $price < $min) {
                $min = $price;
            }
            if ($max === null || $price > $max) {
                $max = $price;
            }
        }

        return [
            $min !== null ? floor($min) : 0.0,
            $max !== null ? ceil($max) : 0.0,
        ];
    }

    /**
     * Filter product IDs by selected price slider [min, max] against each
     * product's displayed default price ($p['def']).
     *
     * @param array<int, int> $productIds
     * @return array<int, int>
     */
    public function filterByRange(array $productIds, float $minFilter, float $maxFilter): array
    {
        if ($productIds === []) {
            return [];
        }

        $out = [];
        foreach ($productIds as $idP) {
            $idP = (int) $idP;
            $p = $this->evaluate($idP);
            $price = $p['def'];
            if ($price >= $minFilter && $price <= $maxFilter) {
                $out[] = $idP;
            }
        }

        return $out;
    }

    public function getSortPrice(int $idProduct, string $direction = 'asc'): float
    {
        $p = $this->evaluate($idProduct);
        return strtolower($direction) === 'asc' ? $p['min'] : $p['max'];
    }
}
