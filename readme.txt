=== StockOps - Multi-Supplier Stock Sync for WooCommerce ===
Contributors: shubhadipbhowmikdev
Donate link: https://shubhadipbhowmik.in/
Tags: woocommerce stock sync, inventory management, supplier csv import, multi supplier inventory, stock control
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sync WooCommerce stock from supplier CSV/TSV feeds, group shared warehouses, and review changes before old files overwrite sales.

== Description ==

**StockOps - Multi-Supplier Stock Sync for WooCommerce** helps online stores that buy inventory from multiple distributors or wholesalers keep WooCommerce stock accurate without overselling or manual spreadsheet edits.

Unlike standard CSV importers that blindly overwrite product quantities, StockOps checks recent store orders, shared physical warehouses, and file completeness before proposing updates in a preview-first Review Queue.

**100% Free & Open Source:** Runs entirely on your own WordPress hosting under GPLv2 or later - no paid tiers, no license keys, no usage limits, no telemetry, and no required cloud accounts.

= Key Features =

* **Unlimited Supplier Profiles:** Upload CSV/TSV stock sheets manually or schedule automatic HTTPS feed syncs with WooCommerce Action Scheduler.
* **Protects Recent Store Sales:** Tracks local sales, cancellations, and confirmed restocks in an HPOS-safe ledger so repeated or delayed supplier files never restore already-sold units.
* **Shared Warehouse Deduplication:** Group multiple suppliers that ship from the same physical warehouse into one Warehouse Group so inventory is counted once, while summing separate warehouses accurately.
* **Exact SKU & Barcode Matching:** Match by SKU, supplier code, GTIN, UPC, EAN, or ISBN while strictly preserving leading zeros (such as `00101-KEY`). Shared variable-parent stock is safely routed to review.
* **Partial-File & Checkout Guards:** Automatically blocks truncated or incomplete CSV runs, never treats missing rows as zero stock, and rechecks live WooCommerce stock at commit time to reject stale updates if a customer checks out during approval.
* **Plain-English Review Queue & Audit Logs:** Shows `Current -> New` stock with clear explanations, redacted change history, failure email alerts, and formula-safe CSV exports.

== Installation ==

1. Ensure WooCommerce 8.0 or newer is installed and active.
2. Upload the `stockops` folder to `/wp-content/plugins/stockops` or install via the WordPress Plugins screen.
3. Activate **StockOps - Multi-Supplier Stock Sync for WooCommerce**.
4. Open **WooCommerce -> StockOps** and follow the 4-step Setup Guide (or download the built-in Sample CSV to test right away).

== Screenshots ==

1. Overview dashboard with the 4-step Setup Guide and real-world protection examples.
2. Suppliers and Shared Warehouse Groups with manual CSV upload and sample file download.
3. Inventory Review Queue showing stock deltas, plain-English calculation reasons, and sale confirmation actions.
4. Sync History and Stock Change Log with clean audit details and CSV export.

== Frequently Asked Questions ==

= Does StockOps support WooCommerce High-Performance Order Storage (HPOS)? =
Yes. StockOps uses WooCommerce CRUD and order APIs exclusively and declares full `custom_order_tables` compatibility.

= Will a partial or truncated supplier CSV zero out my store? =
No. StockOps validates file structure and row-count baselines before staging proposals, blocks incomplete runs, and never assumes a missing row means zero stock.

= Are there any paid upgrades or cloud accounts required? =
No. Every feature is completely free, open-source, and runs directly on your WordPress server. Source code and issue tracking are available on [GitHub](https://github.com/subhadipbhowmik/stockops). Built by [Shubhadip Bhowmik](https://shubhadipbhowmik.in/).

== Changelog ==

= 1.0.0 =
* Initial release with unlimited suppliers, shared warehouse deduplication, CSV/TSV uploads and HTTPS feeds, HPOS order event ledger, preview-first Review Queue, checkout conflict protection, and CSV exports.
