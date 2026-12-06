# PrestaShop 8 Redis Faceted Search (`ps_redis_facetedsearch`)

[![PHP Lint](https://github.com/Bugfunder/ps_redis_facetedsearch/actions/workflows/lint.yml/badge.svg)](https://github.com/Bugfunder/ps_redis_facetedsearch/actions/workflows/lint.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PrestaShop 8](https://img.shields.io/badge/PrestaShop-8.x-DF0067.svg)](https://github.com/PrestaShop/PrestaShop)

A zero-override PrestaShop 8/9 module that offloads `ps_facetedsearch` filtering, aggregation, sorting, and live per-visitor price evaluation onto an isolated Redis DB powered by [`k-samuel/faceted-search`](https://github.com/k-samuel/faceted-search) — with automatic **fail-open fallback** to native `ps_facetedsearch` if Redis is unavailable or empty.

---

## Architecture Overview

```mermaid
flowchart LR
    U["Category / Search / Brand Request"] --> HK["hookProductSearchProvider (pos 1)"]
    HK -->|"Redis healthy + active gen"| RP["RedisSearchProvider (k-samuel/faceted-search)"]
    HK -.->|"Disabled / Redis down / missing gen"| NAT["Native ps_facetedsearch (pos 2 fail-open)"]
    RP --> R5["Redis DB 5 (fs:idx, fs:price, fs:combos, fs:sort, fs:meta)"]
    RP --> PE["PriceEvaluator (VAT / Currency / Group / B2B live math)"]
    PE --> R5
    BO["Product / Stock / SpecificPrice / Category Hooks"] -->|"Incremental patchProduct()"| R5
    CRON["CLI rebuild_index.php"] -->|"Atomic fs:gen swap (v+1, cleanup v-2)"| R5
```

### Redis Database Isolation

| Redis DB | Purpose | Notes |
| :--- | :--- | :--- |
| `DB 0` | PHP Sessions (`session.save_handler = redis`) | Never touched |
| `DB 1`–`DB 4` | Full-Page Microcache & Atomic Stock Reservations (`ps_redis_perf`) | Never touched |
| `DB 5` *(configurable)* | **Faceted Search Index (`fs:*`)** | Atomic generation swaps (`fs:gen:s{id}`) — readers never see partial rebuilds |

---

## Measured Multi-Shop Performance & Memory

Evaluated across a multi-shop PrestaShop 8 catalog (`1,500+` active products, heavy attribute combinations and customer-group pricing, Apache + PHP 8.4/8.5-FPM + Redis + MariaDB):

| Metric | Observed Result |
| :--- | :--- |
| **Total Redis DB 5 Memory (2 shops + all active languages)** | **`1.232 MB`** (`17` keys, `igbinary` serialized) |
| **Multi-Facet + Availability Query (`Shop 2` availability / multi-facet)** | **`~10–12 ms`** vs **`~48–55 ms`** native MySQL (`~4–5×` faster) |
| **`ps_layered_filter_block` DB Writes** | **Eliminated** (truncated to `0` rows when Redis provider handles queries) |
| **`ps_layered_price_index` Dependency** | **Optional / Unused** (`PriceEvaluator` works cleanly even with `0` rows in `ps_layered_price_index`) |
| **Automated Parity & Feature Suite (`bin/parity_test.php --no-flush`)** | **`33 / 33` checks passed, `0` failed** |

---

## Key Features

1. **Zero Core Overrides**
   - Hooks `productSearchProvider` at position `1`. Disabling the module, excluding a shop, or flushing Redis DB 5 seamlessly falls through to `ps_facetedsearch`.
2. **Atomic Generation Pointer Swaps**
   - `IndexBuilder::rebuildShop()` writes versioned keys (`fs:idx:s{id}:v{gen}`, `fs:price:...`, `fs:combos:...`, `fs:sort:...`) before updating `fs:gen:s{id}` and deleting `gen - 2`.
3. **Incremental Event Hooks**
   - Subscribes to product, stock, combination, specific price, category, attribute, feature, and group-reduction save/delete hooks to patch individual products or invalidate language metadata in real time.
4. **Live Per-Visitor `PriceEvaluator` (No `ps_layered_price_index` Maintenance)**
   - Precomputes tax-excluded product prices once per rebuild and applies visitor country VAT, active currency conversion rate, group reductions, and product-group reductions in microseconds — falling back to `Product::getPriceStatic()` only for flagged non-linear `SpecificPrice` overrides.
5. **Displayed-Price Slider Without Combination Dead Zones**
   - Optional `PS_RFS_PRICE_FILTER_ENABLED` switch injects the price slider even when `ps_layered_price_index` is empty, automatically loads jQuery UI `ui.slider`, narrows bounds to the current category or facet selection's actual displayed product prices (`def`), and clamps overlapping URL bounds cleanly.
6. **Combination + Stock Coupling & Radio Availability**
   - Couples attribute groups and per-combination stock just like `ps_facetedsearch` `MySQL.php`, and includes `PS_RFS_AVAILABILITY_RADIO` for single-select Availability filtering (`All` / `In stock` / `Not available`).

---

7. **Back Office Caching & Query Telemetry**
   - Live BO dashboard displays cached product/combination/category counts per shop, filtered vs unfiltered hit breakdown, average Redis latency (`ms`), Top 15 Most Popular Filtered Queries, Top 15 All Queries, Last 25 Recent Queries, and a one-click **Reset Query Stats** action.

---

## Installation

### Option A — Back Office ZIP Upload
Download `ps_redis_facetedsearch-v1.0.0.zip` from the [Releases](https://github.com/Bugfunder/ps_redis_facetedsearch/releases) page (includes `vendor/` autoloader) and upload via **Modules → Module Manager → Upload a module**.

### Option B — Composer / Submodule Install
```bash
cd /path/to/prestashop/modules
git clone https://github.com/Bugfunder/ps_redis_facetedsearch.git ps_redis_facetedsearch
cd ps_redis_facetedsearch
composer install --no-dev --optimize-autoloader --no-interaction
php bin/console prestashop:module install ps_redis_facetedsearch --no-interaction
```

Build the initial Redis index:
```bash
sudo -u www-data php modules/ps_redis_facetedsearch/bin/rebuild_index.php
```

---

## CLI Tools & Cron

- **Full rebuild (all enabled shops):**
  ```bash
  sudo -u www-data php modules/ps_redis_facetedsearch/bin/rebuild_index.php
  ```
- **Inspect status & memory usage:**
  ```bash
  sudo -u www-data php modules/ps_redis_facetedsearch/bin/rebuild_index.php --status
  ```
- **Run native parity & feature test suite (`--no-flush` preserves live Redis data):**
  ```bash
  sudo -u www-data php modules/ps_redis_facetedsearch/bin/parity_test.php --no-flush
  ```
- **Nightly safety rebuild cron example (`02:55`):**
  ```cron
  55 2 * * * www-data php /var/www/prestashop/html/modules/ps_redis_facetedsearch/bin/rebuild_index.php >/dev/null 2>&1
  ```

---

## Back Office Configuration

| Key | Default | Purpose |
| :--- | :--- | :--- |
| `PS_RFS_ENABLED` | `1` | Enable/disable the Redis search provider (fail-open when `0`) |
| `PS_RFS_SHOPS` | Active shop IDs | Comma-separated shop IDs served by Redis |
| `PS_RFS_SHADOW_MODE` | `0` | Compare against native `ps_facetedsearch` on live traffic and log diffs |
| `PS_RFS_COMBO_STOCK_FILTER` | `0` | Require selected attributes and stock on the same combination |
| `PS_RFS_PRICE_FILTER_ENABLED` | `1` | Dynamic Price slider using Redis vectors + jQuery UI slider loading |
| `PS_RFS_AVAILABILITY_RADIO` | `1` | Render Availability facet as single-select radio buttons |
| `PS_RFS_REDIS_DB` | `5` | Dedicated Redis DB index |
| `PS_RFS_REDIS_HOST` / `_PORT` / `_PASS` | Auto-detect | Optional override; falls back to `PS_REDIS_PERF_REDIS_*`, `/run/redis/redis-server.sock`, or `127.0.0.1:6379` |

### Theme Integration Tip (Accordion Themes)
If your theme wraps facets in an accordion (like jQuery UI `.accordion()`) or applies Bootstrap `.collapse` to `.faceted-slider`, render `$facet.widgetType == 'slider' || $facet.type == 'availability'` outside `.filter-accordion`, remove `.collapse` from `<ul class="faceted-slider">`, and add an `All` / clear radio item at the top when `$facet.type == 'availability' && $facet.widgetType == 'radio'`.

---

## License

Licensed under the [MIT License](LICENSE).
