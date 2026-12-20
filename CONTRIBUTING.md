# Contributing to StockOps

Thank you for helping improve **StockOps - Multi-Supplier Stock Sync for WooCommerce**! All contributions stay 100% open-source under GPL-2.0-or-later with zero paid feature locks or telemetry.

## Ways to Contribute

- **Report Bugs:** Open a [Bug Report](.github/ISSUE_TEMPLATE/bug_report.md) with your WordPress, WooCommerce, and PHP versions plus steps to reproduce.
- **Suggest Improvements:** Open a [Feature Request](.github/ISSUE_TEMPLATE/feature_request.md) describing the merchant workflow problem you want to solve.
- **Submit Pull Requests:** Fork the repository, create a feature branch from `main`, and open a PR using the pull request template.

## Coding & Quality Standards

Please ensure every pull request follows these non-negotiable standards:

1. **PHP 8.1+ Strict Typing:** Every PHP file must include `declare(strict_types=1);` and `defined( 'ABSPATH' ) || exit;`.
2. **WordPress Coding Standards & Plugin Check (PCP):**
   - Escape all output (`esc_html`, `esc_attr`, `esc_url`).
   - Sanitize and validate all input (`sanitize_text_field`, `sanitize_key`, `esc_url_raw`, `absint`).
   - Use `$wpdb->prepare()` (with `%i` for table/column identifiers) for database queries.
   - Enforce `current_user_can()` and nonce verification on every state-changing endpoint or form.
   - Wrap template files inside local-scope closures so no unprefixed global variables leak.
3. **WooCommerce HPOS Compatibility:** Always use `wc_get_product()`, `wc_get_order()`, and `wc_update_product_stock()` - never query `wp_posts` directly for orders.
4. **UI Consistency:** Keep all admin interfaces strictly light-themed using native WordPress and WooCommerce styling (no dark sections or dark panels).
5. **Punctuation Style:** Prefer short `-` hyphens over long em-dashes in UI copy and documentation.

## Core Invariants (Must Never Break)

Any inventory math or commit change must preserve all 5 release guarantees:

1. **Shared Warehouse Deduplication:** Two feeds mapped to the same physical Warehouse Group (`8` and `8`) must resolve to `8`, not `16`. Independent warehouses sum (`8 + 8 = 16`).
2. **The Deciding Test:** Reported `3`, store sells `1`, same file repeated keeps `2`. Next file reporting `2` without confirming the sale holds for review (`unconfirmed_sale`). Confirmed `2` stays at `2`.
3. **Partial File & Missing Row Safety:** Incomplete/truncated CSVs block the run; missing rows never default to `0`.
4. **Checkout Conflict Protection:** A concurrent checkout during approval rejects the stale commit (`stale_conflict`), preserves the live order deduction, and recalculates.
5. **Refund Without Return:** A refund without restocking checked must never increment stock; confirmed restocks are recorded once.

## Local Testing Setup

1. Clone this repo into a local WordPress + WooCommerce environment (such as WordPress Studio, LocalWP, or Docker) with WordPress 6.4+, WooCommerce 8.0+, and HPOS enabled.
2. Run WordPress **Plugin Check (PCP)** across all categories (`General`, `Plugin Repo`, `Security`, `Performance`, `Accessibility`) and verify **0 errors and 0 warnings**.
