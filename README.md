<p align="center">
  <img src="./logo.png" width="120" height="120" alt="PakPay Logo">
</p>

<h1 align="center">PakPay for FOSSBilling</h1>

<p align="center">
  <strong>Minimal Pakistani Bank Transfer, Mobile Wallet & QR Payment Gateway for FOSSBilling 0.8.x</strong><br>
  Raast P2P &bull; Meezan Bank &bull; Easypaisa &bull; JazzCash &bull; SadaPay &bull; NayaPay
</p>

<p align="center">
  <a href="https://github.com/Hasnain1385/Fossbilling-Payment/releases"><img src="https://img.shields.io/badge/version-1.0.9-10b981?style=flat-square" alt="Version 1.0.9"></a>
  <img src="https://img.shields.io/badge/FOSSBilling-0.8.x-2563eb?style=flat-square" alt="FOSSBilling 0.8.x">
  <img src="https://img.shields.io/badge/PHP-8.2%2B-777bb4?style=flat-square" alt="PHP 8.2+">
  <a href="./LICENSE"><img src="https://img.shields.io/badge/license-MIT-slate?style=flat-square" alt="MIT License"></a>
</p>

---

**PakPay** brings the full functionality of [PakPay for Paymenter](https://github.com/Hasnain1385/Paymenter_Payment) to **FOSSBilling 0.8.x** with a minimal, clean interface, native Tabler/Bootstrap 5 admin integration, zero external CDN dependencies, and hardened security.

## Features

- **Multiple Bank Accounts & Mobile Wallets**
  - Add, edit, delete, toggle, and reorder unlimited accounts (`pakpay_accounts`).
  - Currency matching (`PKR`, `USD`, `EUR`, or `ALL`).
  - Pre-seeds 3 **inactive** Pakistani starter templates (Meezan Bank / Raast P2P, Easypaisa, JazzCash).
- **Static Scanned & Dynamic QR Codes**
  - Upload static scanned QR images directly from mobile banking apps (stored safely in `data/pakpay/qrcodes/` and streamed via `/pakpay/qr/:id`) or provide an `https://` URL.
  - Optional dynamic `qr_payload` with `{amount}` and `{invoice_id}` placeholders, rendered offline via bundled MIT `qrcode.min.js` (or `chillerlan/php-qrcode` / `endroid/qr-code` if installed).
  - Click-to-enlarge QR lightbox modal.
- **Minimal Checkout & WhatsApp/Discord Support**
  - Clean light/dark-adaptive card layout showing invoice number, status badge, amount due (and total/paid breakdown for partial payments).
  - **Chat on WhatsApp** (pre-payment query) and **Join Discord** buttons (hidden if empty).
  - Collapsible bank accordion with **1-click Copy** for Account Number / IBAN / Raast ID and Transfer Reference (`INV-...`).
  - Post-payment **Send Screenshot on WhatsApp** button and **5-second live status polling**.
- **Partial Payments & Downgrade Support**
  - Editable amount field prefilled with remaining due and live balance hint.
  - Multiple split submissions with per-invoice payment history.
  - **Partial approvals** record a `STATUS_PROCESSED` FOSSBilling `Transaction` so `balance_due` reduces natively while leaving the invoice open.
  - **Full settlements** execute through FOSSBilling's atomic `Invoice\Service::approveOfflineTransaction()` pipeline (credit lock, invoice lock, wallet consumption, deposit crediting, activation queue, paid email).
  - Overpayments after server downgrades apply only the remaining due and log the excess in admin notes.
- **Native Admin Hub (`Invoices → PakPay`)**
  - Three focused tabs: **Verifications**, **Bank Accounts**, and **Updates**.
  - Live summary strip (Pending, Verified Volume, Verified Count, Total).
  - Filter by status (`All`, `Pending`, `Verified`, `Declined`) and search by invoice, TRX ID, sender, or bank.
  - **Approve** (editable amount + note), **Flag** (action required), **Decline** (with reason), and **Receipt Preview** modal (inline image/PDF + download).
- **In-Place GitHub Updates**
  - Set `github_repo` (`owner/repo`, e.g. `Hasnain1385/Fossbilling-Payment`) in **System → Payment Gateways → PakPay**.
  - Checks releases, tags, and commits; applies updates in-place while preserving `data/pakpay/` uploads.

---

## Status Lifecycle

`Pending Payment` → `Pending Verification` → `Verified` (or `Verified (Partial)`)  
Submissions can also transition to `Action Required` (flagged with admin note) or `Declined` (with reason).

---

## Installation

### 1. Copy Files
Copy both directories into your FOSSBilling 0.8.x root directory:

```bash
cp -r modules/Pakpay /path/to/fossbilling/modules/
cp -r library/Payment/Adapter/PakPay /path/to/fossbilling/library/Payment/Adapter/
```

Ensure the web server user can write to `data/pakpay/` (created automatically on first use).

### 2. Activate & Configure
1. **Extensions → Overview**: Find **PakPay** and click **Activate / Install**. (Creates `pakpay_accounts` and `pakpay_transactions` tables automatically.)
2. **System → Payment Gateways**: Install **PakPay**, enable it, and configure:
   - **Gateway Display Name**
   - **Support WhatsApp Number** (e.g. `+923001234567`)
   - **Discord Server Invite Link** (e.g. `https://discord.gg/yourserver`)
   - **Checkout Payment Notice**
   - **Require Screenshot Receipt Upload** (`Yes` / `No`)
   - **GitHub Repository (Updates)** (optional: `Hasnain1385/Fossbilling-Payment`)
3. **Invoices → PakPay → Bank Accounts**: Edit the templates or add your real bank/wallet accounts and QR images, then toggle them **Active**.

---

## Security

| Threat Vector | Mitigation |
| :--- | :--- |
| **SQL Injection** | 100% parameterized Doctrine DBAL queries, escaped `LIKE` wildcards, strict integer casting. |
| **XSS & URI Injection** | `htmlspecialchars` in checkout HTML, explicit attribute-safe escaping (`escapeText` + `safeUrl`) in admin JS, `JSON_HEX_TAG` on server-injected JSON, and strict `http`/`https`/local URL validation. |
| **Malicious File Uploads** | 5 MB limit, `finfo_file` real MIME check, `getimagesize()` / `%PDF-` magic-byte checks, random filenames, `.htaccess` blocking execution, `realpath()` containment checks. |
| **Receipt Exposure** | Stored outside public web directories under `data/pakpay/proofs/`, served only to authorized admins with `X-Content-Type-Options: nosniff` and `Content-Security-Policy: sandbox`. |
| **Auth, CSRF & Duplicates** | Enforces `is_admin_logged` + `pakpay` (`view`/`manage`) permissions, FOSSBilling `checkInvoiceAuth()`, session CSRF checks with `hash_equals()`, and transactional duplicate TRX protection. |
| **Supply-Chain / Zip Slip** | GitHub updater enforces strict `owner/repo` slug validation, TLS verification, Zip Slip entry checks, and symlink skipping. |

---

## Automated Tests

Run the standalone verification suite:

```bash
php tests/PakPayTest.php
```

---

## Cleaning Up Test Records (CLI)

Use [scripts/clean-test-records.php](scripts/clean-test-records.php) in guided interactive mode (auto-detects `config.php`, lists records, previews before deleting) or with non-interactive flags:

```bash
# Guided interactive mode (recommended)
php scripts/clean-test-records.php --root=/path/to/fossbilling

# List all submissions
php scripts/clean-test-records.php --root=/path/to/fossbilling --list

# Delete specific record IDs (dry-run first, then add --confirm)
php scripts/clean-test-records.php --root=/path/to/fossbilling --ids=1,2
php scripts/clean-test-records.php --root=/path/to/fossbilling --ids=1,2 --also-core-tx --confirm

# Delete all submissions for a test invoice or TRX ID
php scripts/clean-test-records.php --root=/path/to/fossbilling --invoice=42 --also-core-tx --confirm
php scripts/clean-test-records.php --root=/path/to/fossbilling --trx=TEST123 --confirm
```

---

## Project Layout

```text
.
├── library/Payment/Adapter/PakPay/
│   ├── PakPay.php            # FOSSBilling 0.8.x payment adapter
│   ├── logo.png              # Gateway emblem
│   └── qrcode.min.js         # Local MIT QR generator (offline dynamic QRs)
├── modules/Pakpay/
│   ├── Api/                  # Admin & Guest JSON APIs
│   ├── Controller/           # Admin & Client HTTP routes and file streaming
│   ├── Services/             # QrCodeService, GithubUpdateService, CheckoutRenderer
│   ├── templates/admin/      # Minimal Tabler/Bootstrap 5 admin hub
│   ├── Service.php           # Core business logic & DB schema management
│   ├── composer.json
│   ├── icon.svg
│   └── manifest.json
├── tests/
│   └── PakPayTest.php        # Standalone verification suite
├── logo.png
├── logo.svg
├── CHANGELOG.md
├── LICENSE
└── README.md
```

---

## Credits & License

Built by **Nain Digital Services ([Hasnain1385](https://github.com/Hasnain1385))** — released under the [MIT License](LICENSE).
