# Changelog

All notable changes to **PakPay for FOSSBilling** will be documented in this file.

## [1.0.9] - 2026-12-28

### Fixed
- Kept FOSSBilling `invoice.status` as `unpaid` while proofs are awaiting verification (tracking `pending_verification` inside `pakpay_transactions`) so invoices never disappear from FOSSBilling's client **Unpaid** tab or hide the payment button. Automatically restores any existing `pending_verification` invoices back to `unpaid`.

### Added
- Added CLI-only cleanup script (`scripts/clean-test-records.php`) with guided interactive menu mode and non-interactive flags.

## [1.0.8] - 2026-12-28

### Added
- Automatically updates FOSSBilling `invoice.status` from `unpaid` to `pending_verification` when a customer submits payment proof.
- Automatically reverts `pending_verification` back to `unpaid` when no pending proofs remain (after decline, flag, or partial approval), while full approval transitions the invoice to `paid`. Paid, canceled, and refunded invoices are never overwritten.

## [1.0.7] - 2026-12-28

### Fixed
- Replaced removed `|alink` Twig filter in `mod_pakpay_settings.html.twig` with FOSSBilling `0.8.9`'s `|url(query: ...)` filter.
- Added `/extension/settings/pakpay` route in `Controller\Admin` redirecting cleanly to `/admin/pakpay?tab=settings` so the Extensions gear icon always opens PakPay setup cleanly without a 404.

## [1.0.6] - 2026-12-28

### Fixed
- Replaced Tabler negative-margin `card-header-tabs` and Bootstrap gutter grids in admin (`mod_pakpay_index.html.twig` and `mod_pakpay_settings.html.twig`) with explicit CSS Grid layouts (`pp-adm-stats`, `pp-adm-accounts`, `pp-adm-form-grid`, `nav-pills`) so backend boxes can never overlap at any screen width.

## [1.0.5] - 2026-12-28

### Fixed
- Rebuilt checkout layout (`CheckoutRenderer.php`) with strict CSS Grid/Flexbox containment (`box-sizing: border-box`, `min-width: 0`, `overflow-wrap: anywhere`, explicit gaps) and Bootstrap 5.3 `var(--bs-*)` tokens so nothing overlaps on desktop or mobile and both light/dark modes render cleanly in Huraga.
- Replaced Tabler-only `bg-*-lt` classes in client checkout with universal theme-aware subtle badges.
- Fixed admin header wrapping, summary stat tiles, verifications table wrapping, and bank account cards (`col-12 col-md-6`, `flex-shrink-0` QR thumbnails, `text-break`) to prevent box overlap.

## [1.0.4] - 2026-12-28

### Fixed
- Replaced `modules/Pakpay/icon.svg` (which had fixed `width="512" height="512"`) with a clean `viewBox="0 0 24 24"` monochrome `currentColor` bank icon so it scales properly inside FOSSBilling's `24x24` Extensions list container.

## [1.0.3] - 2026-12-28

### Added
- Dedicated `mod_pakpay_settings.html.twig` page for **Extensions → Overview → PakPay → Settings** with full gateway settings and direct links to Bank Accounts & Verifications.
- **Settings** tab directly inside **Invoices → PakPay** backed by `pakpay/settings_get` and `pakpay/settings_save` API endpoints (synced directly with `pay_gateway.config`).

### Changed
- Removed `max-width: 720px` cap on checkout (`CheckoutRenderer.php`) and `max-width: 640px` cap on Updates tab so PakPay fills the full width of the FOSSBilling page container.

## [1.0.2] - 2026-12-28

### Changed
- Rebuilt checkout UI (`CheckoutRenderer.php`) to use FOSSBilling's native Bootstrap 5 / Tabler components (`card`, `accordion`, `alert`, `badge`, `btn`, `form-control`, `list-group`, `modal`) so it automatically inherits the active theme and light/dark mode (`data-bs-theme`).
- Made the gateway description clearly explain where to activate the module and manage bank accounts (**Invoices → PakPay → Bank Accounts**).

## [1.0.1] - 2026-12-28

### Fixed
- Aligned all module and adapter namespaces/APIs with released **FOSSBilling 0.8.9** (`FOSSBilling\Api\Proxy`, `FOSSBilling\InjectionAwareInterface`, `FOSSBilling\Api\AbstractApi`, `FOSSBilling\InformationException`, `Box_App`, RedBeanPHP `Model_Invoice` / `Model_PayGateway` / `Model_Transaction`, and `$di['pdo']`).
- Made `Payment_Adapter_PakPay::getHtml($api_admin, int $invoice_id, bool $subscription)` accept both `FOSSBilling\Api\Proxy` and future `FOSSBilling\Core\Api\Proxy`.
- Added `manifest.json` `"type": "mod"` and local `icon.svg` matching FOSSBilling 0.8.9 module loader expectations.
- Clarified in the gateway description that bank accounts, QR images, and payment proofs are managed under **Invoices → PakPay**.
- Added deposit/Add Funds wallet crediting via `Client\Service::addFunds()` when approving deposit invoices.

## [1.0.0] - 2026-12-28

### Added
- Native **FOSSBilling 0.8.x** payment gateway adapter (`library/Payment/Adapter/PakPay/PakPay.php`) with `requiresManualApproval()` and `approveTransaction()` support.
- Dedicated **PakPay** module (`modules/Pakpay/`) with Doctrine DBAL auto-migrations (`pakpay_accounts` and `pakpay_transactions`) and 3 inactive Pakistani starter templates (Meezan Bank / Raast P2P, Easypaisa, JazzCash).
- Static scanned QR image uploads (stored under `data/pakpay/qrcodes/` and streamed via `/pakpay/qr/:id`) and external `https://` QR URL support.
- Dynamic QR payload support (`{amount}`, `{invoice_id}`) with offline client-side SVG rendering via bundled MIT `qrcode.min.js` (and optional `chillerlan/php-qrcode` / `endroid/qr-code`).
- Minimal light/dark-aware checkout UI with invoice summary, pre/post-payment WhatsApp & Discord support buttons, collapsible bank accordion, 1-click copy, QR lightbox, payment history, AJAX proof submission, and 5-second live polling.
- Full **partial payment & downgrade adjustment** support integrated with FOSSBilling's `Transaction::STATUS_PROCESSED` and `Invoice\Service::approveOfflineTransaction()`.
- Native Tabler/Bootstrap 5 admin hub under **Invoices → PakPay** with **Verifications**, **Bank Accounts**, and **Updates** tabs, status filtering, search, receipt preview modal, and editable approval amount.
- Safe in-place **GitHub updater** (`owner/repo` validation, TLS verification, Zip Slip protection, symlink skipping, preserves `data/pakpay/` uploads).
- Security hardening across SQL, XSS/URI handling, attribute escaping, MIME + magic-byte upload checks, `.htaccess` script blocking, CSRF validation, and duplicate TRX protection.
- Standalone automated verification suite (`tests/PakPayTest.php` — 57 assertions).
