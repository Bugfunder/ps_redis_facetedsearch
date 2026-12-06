<?php

declare(strict_types=1);

namespace PsRedisFacetedSearch\Shadow;

use PrestaShop\PrestaShop\Core\Product\Search\Facet;
use PrestaShop\PrestaShop\Core\Product\Search\Filter;
use PrestaShop\PrestaShop\Core\Product\Search\ProductSearchResult;

/**
 * Compares ProductSearchResult objects from native ps_facetedsearch and RedisSearchProvider
 * and logs structured JSONL parity mismatches during shadow runs or automated parity tests.
 */
class ParityComparator
{
    /**
     * @return array{
     *   equal: bool,
     *   diffs: array<int, array<string, mixed>>,
     *   summary: array<string, int>
     * }
     */
    public function compare(ProductSearchResult $expected, ProductSearchResult $actual): array
    {
        $diffs = [];

        $expTotal = (int) $expected->getTotalProductsCount();
        $actTotal = (int) $actual->getTotalProductsCount();
        if ($expTotal !== $actTotal) {
            $diffs[] = [
                'type' => 'total_count',
                'expected' => $expTotal,
                'actual' => $actTotal,
            ];
        }

        $expProducts = $this->normalizeProducts($expected->getProducts());
        $actProducts = $this->normalizeProducts($actual->getProducts());
        if ($expProducts !== $actProducts) {
            $diffs[] = [
                'type' => 'products',
                'expected_count' => count($expProducts),
                'actual_count' => count($actProducts),
                'expected' => $expProducts,
                'actual' => $actProducts,
            ];
        }

        $expFacets = $this->normalizeFacets($expected);
        $actFacets = $this->normalizeFacets($actual);
        if ($expFacets !== $actFacets) {
            $diffs[] = $this->buildFacetDiff($expFacets, $actFacets);
        }

        return [
            'equal' => $diffs === [],
            'diffs' => $diffs,
            'summary' => [
                'expected_total' => $expTotal,
                'actual_total' => $actTotal,
                'expected_page_count' => count($expProducts),
                'actual_page_count' => count($actProducts),
                'expected_facets' => count($expFacets),
                'actual_facets' => count($actFacets),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $comparison
     * @param array<string, mixed> $contextMeta
     */
    public function logDiff(array $comparison, array $contextMeta = [], ?string $logFile = null): void
    {
        if (!empty($comparison['equal'])) {
            return;
        }

        $target = $logFile;
        if ($target === null || $target === '') {
            $root = defined('_PS_ROOT_DIR_') ? _PS_ROOT_DIR_ : dirname(__DIR__, 4);
            $target = rtrim($root, '/') . '/var/logs/ps_redis_facetedsearch_shadow.log';
        }

        $payload = json_encode([
            'ts' => date('c'),
            'context' => $contextMeta,
            'summary' => $comparison['summary'] ?? [],
            'diffs' => $comparison['diffs'] ?? [],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($payload !== false) {
            @file_put_contents($target, $payload . "\n", FILE_APPEND | LOCK_EX);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $products
     * @return array<int, array{id_product:int, id_product_attribute:int}>
     */
    private function normalizeProducts(array $products): array
    {
        $out = [];
        foreach ($products as $p) {
            $out[] = [
                'id_product' => (int) ($p['id_product'] ?? 0),
                'id_product_attribute' => (int) ($p['id_product_attribute'] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeFacets(ProductSearchResult $result): array
    {
        $collection = $result->getFacetCollection();
        if ($collection === null) {
            return [];
        }

        $out = [];
        foreach ($collection->getFacets() as $facet) {
            if (!$facet instanceof Facet || !$facet->isDisplayed()) {
                continue;
            }
            $filtersOut = [];
            foreach ($facet->getFilters() as $filter) {
                if (!$filter instanceof Filter || !$filter->isDisplayed()) {
                    continue;
                }
                $val = $filter->getValue();
                $filtersOut[] = [
                    'label' => (string) $filter->getLabel(),
                    'type' => (string) $filter->getType(),
                    'value' => is_array($val) ? array_map('strval', $val) : (string) $val,
                    'magnitude' => (int) $filter->getMagnitude(),
                    'active' => (bool) $filter->isActive(),
                    'nextEncodedFacets' => (string) $filter->getNextEncodedFacets(),
                ];
            }

            $out[] = [
                'type' => (string) $facet->getType(),
                'label' => (string) $facet->getLabel(),
                'widgetType' => (string) $facet->getWidgetType(),
                'multiple' => (bool) $facet->isMultipleSelectionAllowed(),
                'filters' => $filtersOut,
            ];
        }

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $expected
     * @param array<int, array<string, mixed>> $actual
     * @return array<string, mixed>
     */
    private function buildFacetDiff(array $expected, array $actual): array
    {
        $mismatches = [];
        $max = max(count($expected), count($actual));
        for ($i = 0; $i < $max; $i++) {
            $e = $expected[$i] ?? null;
            $a = $actual[$i] ?? null;
            if ($e !== $a) {
                $mismatches[] = [
                    'index' => $i,
                    'expected' => $e,
                    'actual' => $a,
                ];
            }
        }

        return [
            'type' => 'facets',
            'mismatches' => $mismatches,
        ];
    }
}
