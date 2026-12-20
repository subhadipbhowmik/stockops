<p align="center">
  <img src="wporg-assets/banner-1544x500.png" alt="StockOps - Multi-Supplier Stock Sync for WooCommerce" width="100%" />
</p>

# StockOps - Multi-Supplier Stock Sync for WooCommerce

**StockOps** is a free, open-source, self-hosted WooCommerce plugin for stores that source inventory from multiple distributors or wholesalers. It ingests CSV/TSV uploads and scheduled HTTPS feeds, groups shared warehouses, protects recent local sales, and explains every proposed stock change in a preview-first Review Queue before updating WooCommerce.

- **100% Free & Open Source (GPLv2 or later)** - No paid editions, license keys, usage limits, telemetry, or external SaaS accounts.
- **Author:** [Shubhadip Bhowmik](https://shubhadipbhowmik.in/) ([WordPress.org Profile](https://profiles.wordpress.org/shubhadipbhowmikdev/))
- **Requirements:** WordPress 6.4+ | WooCommerce 8.0+ (HPOS compatible) | PHP 8.1+

---

## Why StockOps Exists

Standard WooCommerce CSV importers blindly overwrite your catalog quantities with whatever is inside the latest supplier spreadsheet. That causes three expensive mistakes:

1. **Overwriting Recent Store Sales:** A supplier sends a file saying `3` in stock. Your store sells `1` (live stock becomes `2`). The same old file arrives again still saying `3` - normal importers restore `3` and cause overselling. **StockOps keeps `2`.** If a new file arrives showing `2` without confirming whether the supplier counted your order, StockOps holds it for confirmation (`Yes, Keep 2` vs `No, Set 1`).
2. **Double-Counting Shared Warehouses:** When two suppliers pull from the same physical warehouse (`8` units), normal importers add `8 + 8 = 16`. **StockOps groups them into one Warehouse Group** and counts `8` once, while summing separate warehouses accurately (`8 + 5 = 13`).
3. **Zeroing Out Stock from Broken Files:** Partial, truncated, or malformed CSVs are blocked automatically, and missing rows **never** set product stock to zero.

---

## Key Features

- **Unlimited Supplier Profiles & Schedules:** Manual CSV/TSV uploads and scheduled HTTPS feeds (`hourly`, `twicedaily`, `daily`) powered by WooCommerce Action Scheduler.
- **Exact String Identifier Matching:** Match by `SKU`, `Supplier Code`, `GTIN` (`_global_unique_id` / meta), or `ISBN` while preserving leading zeros (such as `00101-KEY`). Variable parent products sharing stock across variations are routed safely to review.
- **HPOS-Safe Order Ledger:** Tracks sales (`woocommerce_reduce_order_stock`), cancellations (`woocommerce_restore_order_stock`), and confirmed restocks (`woocommerce_restock_refunded_item`) with unique idempotency keys. Refunds without returned stock never inflate inventory.
- **Checkout-Safe Commits:** Acquires concurrency locks (`flock()` + MySQL `GET_LOCK`), clears product caches, and compares live WooCommerce stock plus new orders at commit time. If a checkout happened during review, the stale commit is rejected and recalculated.
- **First-Install Setup Walkthrough & Sample CSV:** Includes a 4-step Setup Guide and a built-in **Download Sample CSV** button using your store's actual SKUs.
- **Clean Light-Only Admin UI & Auditability:** Native light WordPress/WooCommerce UI, redacted Sync History & Stock Change Log, failure email alerts, and formula-injection-safe CSV exports.

---

## Screenshots

| Overview & 4-Step Setup Guide | Suppliers & Shared Warehouses |
| :---: | :---: |
| ![Overview](wporg-assets/screenshot-1.png) | ![Suppliers](wporg-assets/screenshot-2.png) |

| Inventory Review Queue | Sync History & Audit Log |
| :---: | :---: |
| ![Review Queue](wporg-assets/screenshot-3.png) | ![History](wporg-assets/screenshot-4.png) |

---

## Installation

1. Download the latest `stockops.zip` from [GitHub Releases](https://github.com/subhadipbhowmik/stockops/releases).
2. In your WordPress admin dashboard, go to **Plugins -> Add New -> Upload Plugin** and upload `stockops.zip`.
3. Activate **StockOps - Multi-Supplier Stock Sync for WooCommerce** (requires WooCommerce 8.0+).
4. Open **WooCommerce -> StockOps** and follow the 4-step Setup Guide.

---

## Architecture & Developer Hooks

```text
stockops/
├── stockops.php              # Plugin bootstrap & HPOS compatibility declaration
├── uninstall.php             # Optional data cleanup (only if opted in via Settings)
├── readme.txt                # WordPress.org directory readme
├── assets/                   # Light-themed WP-native CSS & vanilla JS
├── languages/                # Translation template (.pot)
├── templates/admin/          # Closure-scoped admin views
└── src/
    ├── Autoloader.php        # Zero-vendor PSR-4 autoloader (StockOps\)
    ├── Core/                 # Bootstrap, Capabilities, Security, SchemaManager (9 tables)
    ├── Suppliers/            # PoolRepository, SupplierRepository
    ├── Ingestion/            # PrivateStorage, FeedDownloader, CsvStreamParser, FeedValidator
    ├── Mapping/              # ProductMatcher (leading-zero safe)
    ├── Orders/               # OrderEventRecorder (HPOS-safe ledger + per-pool confirmations)
    ├── Inventory/            # StockCalculator (Deciding Test + pool math), AnomalyDetector
    ├── Review/               # ReviewQueueService
    ├── Commits/              # StockCommitService (locks + compare-and-swap)
    ├── Jobs/                 # ActionSchedulerRunner
    ├── Operations/           # AuditLogger, AlertNotifier, CsvExporter
    └── Admin/                # MenuController, SettingsController, RestController
```

### Extension Hooks

- `stockops_allow_stock_writes` (`bool $allowed, int $product_id`) - Return `false` to enforce read-only mode when an external inventory system owns stock writes.
- `stockops_after_commit` (`int $review_item_id, int $product_id, int $previous_stock, int $new_stock`) - Fires after a stock quantity update is safely committed.
- `stockops_identifier_meta_keys` (`string[] $keys, string $type`) - Customize product meta keys queried for `supplier_code`, `gtin`, or `isbn`.
- `stockops_allow_unsafe_feed_urls` (`bool $allow, string $url`) - Staging/testing filter to allow non-public HTTPS feed URLs (default `false`).

---

## Contributing

Contributions, bug reports, and pull requests are very welcome! Please read [CONTRIBUTING.md](CONTRIBUTING.md) before opening a PR, and see [SECURITY.md](SECURITY.md) for responsible vulnerability reporting.

## Support & License

StockOps is licensed under the **GNU General Public License v2.0 or later** ([LICENSE](LICENSE)).

If StockOps saves your store time and prevents overselling, consider supporting its open-source maintenance via [shubhadipbhowmik.in](https://shubhadipbhowmik.in/) or starring this repository. Donors receive no exclusive features - every feature stays free for everyone.
