<?php

declare(strict_types=1);

namespace Box\Mod\Pakpay;

use Box\Mod\Invoice\InvoiceOperation;
use Box\Mod\Pakpay\Services\CheckoutRenderer;
use Box\Mod\Pakpay\Services\GithubUpdateService;
use Box\Mod\Pakpay\Services\QrCodeService;
use FOSSBilling\InformationException;
use FOSSBilling\InjectionAwareInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

class Service implements InjectionAwareInterface
{
    public const VERSION = '1.0.9';
    public const GATEWAY_CODE = 'PakPay';

    public const STATUS_PENDING_PAYMENT = 'pending_payment';
    public const STATUS_PENDING_VERIFICATION = 'pending_verification';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_FLAGGED = 'flagged';

    public const MAX_UPLOAD_BYTES = 5242880; // 5 MB

    /** @var array<string, string> */
    private const ALLOWED_RECEIPT_MIMES = [
        'image/jpeg' => 'jpg',
        'image/jpg' => 'jpg',
        'image/pjpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'application/pdf' => 'pdf',
    ];

    /** @var array<string, string> */
    private const ALLOWED_IMAGE_MIMES = [
        'image/jpeg' => 'jpg',
        'image/jpg' => 'jpg',
        'image/pjpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    /**
     * Module permissions registered in FOSSBilling Staff -> Permissions.
     *
     * @return array<string, array<string, string>>
     */
    public function getModulePermissions(): array
    {
        return [
            'view' => [
                'type' => 'bool',
                'display_name' => __trans('View PakPay'),
                'description' => __trans('Allows staff to view bank accounts and payment submissions.'),
            ],
            'manage' => [
                'type' => 'bool',
                'display_name' => __trans('Manage PakPay'),
                'description' => __trans('Allows staff to approve/decline payments, manage bank accounts, and run updates.'),
            ],
        ];
    }

    /**
     * Called automatically by FOSSBilling when the module is installed/activated.
     */
    public function install(): bool
    {
        $this->ensureTablesExist();

        return true;
    }

    public function uninstall(): bool
    {
        // Keep financial audit records intact on uninstall unless manually removed by admin.
        return true;
    }

    // =========================================================================
    // PDO Database Helpers (100% Prepared Statements)
    // =========================================================================

    protected function pdo(): \PDO
    {
        if (!$this->di instanceof \Pimple\Container) {
            throw new \RuntimeException('DI container not initialized.');
        }

        if (isset($this->di['pdo']) && $this->di['pdo'] instanceof \PDO) {
            return $this->di['pdo'];
        }

        return $this->di['db']->getPDO();
    }

    /**
     * @param array<int, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    protected function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array<int, mixed> $params
     * @return array<string, mixed>|null
     */
    protected function fetchOneRow(string $sql, array $params = []): ?array
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<int, mixed> $params
     */
    protected function fetchScalar(string $sql, array $params = []): mixed
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }

    /**
     * @param array<int, mixed> $params
     */
    protected function execSql(string $sql, array $params = []): int
    {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function insertRow(string $table, array $data): int
    {
        $cols = array_keys($data);
        $quotedCols = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $cols));
        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $sql = "INSERT INTO `{$table}` ({$quotedCols}) VALUES ({$placeholders})";

        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute(array_values($data));

        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     */
    protected function updateRow(string $table, array $data, array $where): int
    {
        $setParts = [];
        $params = [];
        foreach ($data as $col => $val) {
            $setParts[] = "`{$col}` = ?";
            $params[] = $val;
        }

        $whereParts = [];
        foreach ($where as $col => $val) {
            $whereParts[] = "`{$col}` = ?";
            $params[] = $val;
        }

        $sql = sprintf(
            'UPDATE `%s` SET %s WHERE %s',
            $table,
            implode(', ', $setParts),
            implode(' AND ', $whereParts)
        );

        return $this->execSql($sql, $params);
    }

    /**
     * Create PakPay tables idempotently and seed inactive template accounts if empty.
     */
    public function ensureTablesExist(): void
    {
        $pdo = $this->pdo();

        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `pakpay_accounts` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(120) NOT NULL,
                `badge` VARCHAR(60) DEFAULT NULL,
                `account_title` VARCHAR(160) NOT NULL,
                `account_number` VARCHAR(120) NOT NULL,
                `routing_code` VARCHAR(120) DEFAULT NULL,
                `qr_payload` TEXT DEFAULT NULL,
                `qr_image_url` VARCHAR(500) DEFAULT NULL,
                `qr_image_file` VARCHAR(255) DEFAULT NULL,
                `instructions` TEXT DEFAULT NULL,
                `currency` VARCHAR(10) NOT NULL DEFAULT 'PKR',
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `sort_order` INT NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_pakpay_accounts_active` (`is_active`, `sort_order`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `pakpay_transactions` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `invoice_id` BIGINT UNSIGNED NOT NULL,
                `client_id` BIGINT UNSIGNED DEFAULT NULL,
                `bank_account_name` VARCHAR(160) DEFAULT NULL,
                `amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                `submitted_amount` DECIMAL(12,2) DEFAULT NULL,
                `invoice_total` DECIMAL(12,2) DEFAULT NULL,
                `currency` VARCHAR(10) NOT NULL DEFAULT 'PKR',
                `is_partial` TINYINT(1) NOT NULL DEFAULT 0,
                `transaction_id` VARCHAR(150) NOT NULL,
                `sender_name` VARCHAR(150) NOT NULL,
                `sender_account` VARCHAR(150) DEFAULT NULL,
                `proof_image` VARCHAR(255) DEFAULT NULL,
                `customer_notes` TEXT DEFAULT NULL,
                `status` VARCHAR(40) NOT NULL DEFAULT 'pending_verification',
                `admin_notes` TEXT DEFAULT NULL,
                `decline_reason` TEXT DEFAULT NULL,
                `fb_transaction_id` BIGINT UNSIGNED DEFAULT NULL,
                `reviewed_by` BIGINT UNSIGNED DEFAULT NULL,
                `reviewed_at` DATETIME DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_pakpay_tx_invoice` (`invoice_id`),
                KEY `idx_pakpay_tx_client` (`client_id`),
                KEY `idx_pakpay_tx_trx` (`transaction_id`),
                KEY `idx_pakpay_tx_status` (`status`),
                KEY `idx_pakpay_tx_partial` (`is_partial`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);

        // Auto-heal any invoices previously left in non-core 'pending_verification' status
        // so they remain visible in FOSSBilling's client Unpaid list and payment flow.
        try {
            $this->execSql(
                "UPDATE `invoice` SET `status` = 'unpaid', `updated_at` = ? WHERE `status` = 'pending_verification'",
                [date('Y-m-d H:i:s')]
            );
        } catch (\Throwable) {
            // Ignore if core invoice table is unavailable in standalone tests
        }

        $count = (int) $this->fetchScalar('SELECT COUNT(*) FROM `pakpay_accounts`');
        if ($count === 0) {
            $now = gmdate('Y-m-d H:i:s');
            $templates = [
                [
                    'name' => 'Meezan Bank / Raast P2P',
                    'badge' => 'Instant Raast',
                    'account_title' => 'Merchant Account Title',
                    'account_number' => 'PK00MEZN0000000000000000',
                    'routing_code' => 'Meezan Bank Limited',
                    'currency' => 'PKR',
                    'is_active' => 0,
                    'sort_order' => 1,
                ],
                [
                    'name' => 'Easypaisa Mobile Wallet',
                    'badge' => 'Easypaisa',
                    'account_title' => 'Merchant Account Title',
                    'account_number' => '03000000000',
                    'routing_code' => null,
                    'currency' => 'PKR',
                    'is_active' => 0,
                    'sort_order' => 2,
                ],
                [
                    'name' => 'JazzCash Mobile Wallet',
                    'badge' => 'JazzCash',
                    'account_title' => 'Merchant Account Title',
                    'account_number' => '03000000000',
                    'routing_code' => null,
                    'currency' => 'PKR',
                    'is_active' => 0,
                    'sort_order' => 3,
                ],
            ];

            foreach ($templates as $tpl) {
                $this->insertRow('pakpay_accounts', $tpl + [
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    // =========================================================================
    // Storage Directories & File Security
    // =========================================================================

    public function getStorageDir(string $subdir): string
    {
        $base = defined('PATH_DATA')
            ? rtrim((string) PATH_DATA, '/\\') . '/pakpay'
            : sys_get_temp_dir() . '/fossbilling_pakpay';

        $dir = $base . '/' . trim($subdir, '/\\');
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        $htaccess = $dir . '/.htaccess';
        if (is_dir($dir) && !is_file($htaccess)) {
            @file_put_contents(
                $htaccess,
                "Require all denied\n<IfModule !mod_authz_core.c>\n    Order Deny,Allow\n    Deny from all\n</IfModule>\n"
            );
        }

        return $dir;
    }

    /**
     * Validate and securely save an uploaded file (receipt or QR image).
     *
     * @throws InformationException
     */
    protected function storeUploadedFile(UploadedFile $file, string $subdir, string $prefix, bool $allowPdf): string
    {
        if (!$file->isValid()) {
            $err = $file->getError();
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                throw new InformationException('Uploaded file exceeds the server upload size limit.');
            }
            throw new InformationException('Uploaded file is invalid or corrupted.');
        }

        if ($file->getSize() > self::MAX_UPLOAD_BYTES) {
            throw new InformationException('File size must not exceed 5 MB.');
        }

        $realPath = $file->getRealPath();
        if ($realPath === false || !is_file($realPath)) {
            throw new InformationException('Unable to read uploaded file.');
        }

        $realMime = $this->detectRealMime($realPath);
        $allowed = $allowPdf ? self::ALLOWED_RECEIPT_MIMES : self::ALLOWED_IMAGE_MIMES;

        if ($realMime === null || !array_key_exists($realMime, $allowed)) {
            $msg = $allowPdf
                ? 'Invalid receipt format. Only JPG, PNG, WEBP, GIF images or PDF files are allowed.'
                : 'Invalid QR image format. Only JPG, PNG, WEBP, or GIF images are allowed.';
            throw new InformationException($msg);
        }

        $ext = $allowed[$realMime];
        if ($ext === 'pdf') {
            $fh = @fopen($realPath, 'rb');
            $header = $fh ? @fread($fh, 5) : '';
            if ($fh) {
                @fclose($fh);
            }
            if ($header !== '%PDF-') {
                throw new InformationException('Invalid PDF receipt file.');
            }
        } elseif (@getimagesize($realPath) === false) {
            throw new InformationException('Invalid or corrupted image file.');
        }

        $dir = $this->getStorageDir($subdir);
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new InformationException('Upload storage directory is not writable on the server.');
        }

        $safeName = $prefix . '_' . bin2hex(random_bytes(16)) . '.' . $ext;
        $file->move($dir, $safeName);

        $dest = $dir . '/' . $safeName;
        if (!is_file($dest) || (int) filesize($dest) <= 0) {
            throw new InformationException('Failed to save uploaded file.');
        }

        return $safeName;
    }

    public function resolveStoredFile(string $subdir, ?string $filename): ?string
    {
        if ($filename === null || trim($filename) === '') {
            return null;
        }

        $clean = basename(str_replace('\\', '/', $filename));
        if ($clean === '' || $clean === '.' || $clean === '..' || str_contains($filename, '..')) {
            return null;
        }

        $dir = $this->getStorageDir($subdir);
        $realDir = realpath($dir);
        $candidate = realpath($dir . '/' . $clean);

        if ($realDir === false || $candidate === false || !is_file($candidate) || !is_readable($candidate)) {
            return null;
        }

        if (!str_starts_with($candidate, $realDir . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $candidate;
    }

    public function detectRealMime(string $path): ?string
    {
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = @finfo_file($finfo, $path);
                @finfo_close($finfo);
                if (is_string($detected) && $detected !== '') {
                    return $detected;
                }
            }
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'pdf' => 'application/pdf',
            default => null,
        };
    }

    // =========================================================================
    // Gateway Config & Invoice Auth Helpers
    // =========================================================================

    public function getGatewayEntity(): ?\Model_PayGateway
    {
        try {
            $gw = $this->di['db']->findOne('PayGateway', 'gateway = ?', [self::GATEWAY_CODE]);

            return $gw instanceof \Model_PayGateway ? $gw : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getGatewayConfig(): array
    {
        $gw = $this->getGatewayEntity();
        if (!$gw instanceof \Model_PayGateway) {
            return [];
        }

        $cfg = $gw->config ?? [];
        if (is_string($cfg)) {
            $decoded = json_decode($cfg, true);

            return is_array($decoded) ? $decoded : [];
        }

        return is_array($cfg) ? $cfg : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettingsPayload(): array
    {
        $gw = $this->getGatewayEntity();
        $cfg = $this->getGatewayConfig();

        return [
            'gateway_installed' => $gw instanceof \Model_PayGateway,
            'gateway_enabled' => $gw instanceof \Model_PayGateway && !empty($gw->enabled),
            'gateway_url' => $gw instanceof \Model_PayGateway
                ? (string) $this->di['url']->adminLink('invoice/gateway/' . $gw->id)
                : (string) $this->di['url']->adminLink('invoice/gateways'),
            'gateway_title' => (string) ($cfg['gateway_title'] ?? ''),
            'whatsapp_number' => (string) ($cfg['whatsapp_number'] ?? ''),
            'discord_invite' => (string) ($cfg['discord_invite'] ?? ''),
            'custom_notice' => (string) ($cfg['custom_notice'] ?? ''),
            'require_proof_image' => $this->isProofRequired($cfg) ? '1' : '0',
            'github_repo' => (string) ($cfg['github_repo'] ?? ''),
        ];
    }

    /**
     * Save PakPay gateway configuration directly into pay_gateway.config JSON.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws InformationException
     */
    public function saveGatewaySettings(array $input): array
    {
        $gw = $this->getGatewayEntity();
        if (!$gw instanceof \Model_PayGateway) {
            throw new InformationException('PakPay payment gateway is not installed yet. Install it under System -> Payment Gateways first.');
        }

        $cfg = $this->getGatewayConfig();

        $cfg['gateway_title'] = self::cleanText(isset($input['gateway_title']) ? (string) $input['gateway_title'] : null, 120);
        $cfg['whatsapp_number'] = self::cleanText(isset($input['whatsapp_number']) ? (string) $input['whatsapp_number'] : null, 40);

        $rawDiscord = trim((string) ($input['discord_invite'] ?? ''));
        if ($rawDiscord !== '' && self::sanitizeSafeHttpUrl($rawDiscord) === null) {
            throw new InformationException('Discord invite link must be a valid http:// or https:// URL.');
        }
        $cfg['discord_invite'] = $rawDiscord;

        $cfg['custom_notice'] = self::cleanText(isset($input['custom_notice']) ? (string) $input['custom_notice'] : null, 1000);
        $cfg['require_proof_image'] = (!empty($input['require_proof_image']) && (string) $input['require_proof_image'] !== '0') ? '1' : '0';

        $rawRepo = trim((string) ($input['github_repo'] ?? ''));
        if ($rawRepo !== '') {
            $normalizedRepo = GithubUpdateService::normalizeRepo($rawRepo);
            if ($normalizedRepo === null) {
                throw new InformationException('GitHub repository must be a valid owner/repo slug (e.g. Hasnain1385/Fossbilling-Payment).');
            }
            $cfg['github_repo'] = $normalizedRepo;
        } else {
            $cfg['github_repo'] = '';
        }

        $gw->config = json_encode($cfg, JSON_THROW_ON_ERROR);
        $this->di['db']->store($gw);

        return $this->getSettingsPayload();
    }

    public function findInvoiceByHash(string $hash): \Model_Invoice
    {
        $hash = trim($hash);
        if (!preg_match('/^[a-f0-9]{30,60}$/i', $hash)) {
            throw new InformationException('Invalid invoice hash.', [], 4001);
        }

        $invoice = $this->di['db']->findOne('Invoice', 'hash = ?', [$hash]);
        if (!$invoice instanceof \Model_Invoice) {
            throw new InformationException('Invoice not found.', [], 404);
        }

        return $invoice;
    }

    public function authorizeInvoiceAccess(\Model_Invoice $invoice, InvoiceOperation $op = InvoiceOperation::PAYMENT): void
    {
        $invoiceService = $this->di['mod_service']('Invoice');
        $invoiceService->checkInvoiceAuth($invoice, $op);
    }

    public function getOrCreateCsrfToken(): string
    {
        $session = $this->di['session'];
        $token = $session->get('csrf_token');
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $session->set('csrf_token', $token);
        }

        return $token;
    }

    public function validateCsrfToken(Request $request): void
    {
        $sessionToken = $this->di['session']->get('csrf_token');
        $submitted = $request->request->get('CSRFToken')
            ?? $request->headers->get('X-CSRF-TOKEN')
            ?? $request->query->get('CSRFToken');

        if (!is_string($sessionToken) || $sessionToken === '' || !is_string($submitted) || !hash_equals($sessionToken, $submitted)) {
            throw new InformationException('Invalid security token (CSRF). Please reload the page and try again.', [], 403);
        }
    }

    public function getVerifiedAmountForInvoice(int $invoiceId): float
    {
        $sum = $this->fetchScalar(
            "SELECT COALESCE(SUM(`amount`), 0) FROM `pakpay_transactions` WHERE `invoice_id` = ? AND `status` IN ('verified', 'approved', 'paid')",
            [$invoiceId]
        );

        return max(0.0, round((float) $sum, 2));
    }

    /**
     * @return array{invoice_total: float, already_paid: float, remaining_due: float, is_paid: bool, is_canceled: bool, currency: string, status: string}
     */
    public function calculateInvoiceBreakdown(\Model_Invoice $invoice): array
    {
        $this->ensureTablesExist();
        $invoiceService = $this->di['mod_service']('Invoice');
        $total = max(0.0, round((float) $invoiceService->getTotalWithTax($invoice), 2));
        $status = strtolower((string) $invoice->status);
        $isPaid = $status === \Model_Invoice::STATUS_PAID;
        $isCanceled = $status === \Model_Invoice::STATUS_CANCELED;

        $verifiedSum = $this->getVerifiedAmountForInvoice((int) $invoice->id);
        $alreadyPaid = $isPaid ? $total : min($total, $verifiedSum);
        $balanceDue = $isPaid ? 0.0 : max(0.0, round($total - $alreadyPaid, 2));

        if (!$isCanceled && !$isPaid && $total > 0 && $balanceDue <= 0.0001) {
            $isPaid = true;
        }

        return [
            'invoice_total' => $total,
            'already_paid' => $alreadyPaid,
            'remaining_due' => $balanceDue,
            'is_paid' => $isPaid,
            'is_canceled' => $isCanceled,
            'currency' => strtoupper((string) ($invoice->currency ?: 'PKR')),
            'status' => $status,
        ];
    }

    // =========================================================================
    // Sanitization Helpers
    // =========================================================================

    public static function cleanText(?string $value, int $maxLength = 150): string
    {
        if ($value === null) {
            return '';
        }

        $clean = trim(strip_tags($value));

        return mb_substr($clean, 0, $maxLength);
    }

    public static function sanitizeSafeHttpUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $url = trim($url);
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return null;
        }

        return filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }

    public static function sanitizeQrImageUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        $formatted = QrCodeService::formatImageUrl($url);

        return $formatted !== '' ? $formatted : null;
    }

    public static function sanitizeCurrency(?string $currency): string
    {
        $clean = strtoupper((string) preg_replace('/[^A-Za-z]/', '', (string) ($currency ?? 'PKR')));
        if ($clean === '' || strlen($clean) > 10) {
            return 'PKR';
        }

        return $clean;
    }

    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    // =========================================================================
    // Bank Accounts CRUD
    // =========================================================================

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getAccounts(bool $activeOnly = false): array
    {
        $this->ensureTablesExist();
        $sql = 'SELECT * FROM `pakpay_accounts`';
        if ($activeOnly) {
            $sql .= ' WHERE `is_active` = 1';
        }
        $sql .= ' ORDER BY `sort_order` ASC, `id` ASC';

        return array_map(fn (array $row): array => $this->formatAccountRow($row), $this->fetchAll($sql));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getAccount(int $id): ?array
    {
        $this->ensureTablesExist();
        $row = $this->fetchOneRow('SELECT * FROM `pakpay_accounts` WHERE `id` = ?', [$id]);

        return $row !== null ? $this->formatAccountRow($row) : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected function formatAccountRow(array $row): array
    {
        $id = (int) $row['id'];
        $hasUploadedQr = !empty($row['qr_image_file']) && $this->resolveStoredFile('qrcodes', (string) $row['qr_image_file']) !== null;
        $qrPreviewUrl = $hasUploadedQr
            ? (string) $this->di['url']->link('/pakpay/qr/' . $id)
            : (!empty($row['qr_image_url']) ? QrCodeService::formatImageUrl((string) $row['qr_image_url']) : '');

        return [
            'id' => $id,
            'name' => (string) $row['name'],
            'badge' => (string) ($row['badge'] ?? ''),
            'account_title' => (string) $row['account_title'],
            'account_number' => (string) $row['account_number'],
            'routing_code' => (string) ($row['routing_code'] ?? ''),
            'qr_payload' => (string) ($row['qr_payload'] ?? ''),
            'qr_image_url' => (string) ($row['qr_image_url'] ?? ''),
            'qr_image_file' => (string) ($row['qr_image_file'] ?? ''),
            'has_uploaded_qr' => $hasUploadedQr,
            'qr_preview_url' => $qrPreviewUrl,
            'instructions' => (string) ($row['instructions'] ?? ''),
            'currency' => (string) ($row['currency'] ?: 'PKR'),
            'is_active' => (bool) $row['is_active'],
            'sort_order' => (int) $row['sort_order'],
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    /**
     * Resolve active bank accounts matching invoice currency (or ALL) with QR data prepared.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAccountsForInvoice(float $amount, string $currency, int $invoiceId): array
    {
        $allActive = $this->getAccounts(true);
        $currencyUpper = strtoupper(trim($currency));
        $result = [];

        foreach ($allActive as $acc) {
            $accCur = strtoupper(trim((string) $acc['currency']));
            if ($accCur !== '' && $accCur !== 'ALL' && $accCur !== $currencyUpper) {
                continue;
            }

            $hasCustomPayload = trim((string) $acc['qr_payload']) !== '';
            $staticUrl = $hasCustomPayload ? null : ($acc['qr_preview_url'] !== '' ? (string) $acc['qr_preview_url'] : null);
            $payload = $hasCustomPayload ? (string) $acc['qr_payload'] : (string) $acc['account_number'];

            $qr = QrCodeService::generate(
                $hasCustomPayload ? $payload : null,
                $amount,
                $invoiceId,
                $staticUrl
            );

            $acc['qr_src'] = $qr['qr_src'];
            $acc['is_image'] = $qr['is_image'];
            $acc['needs_client_qr'] = $qr['needs_client_qr'];
            $acc['resolved_qr_payload'] = $qr['payload'];
            $result[] = $acc;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws InformationException
     */
    public function createAccount(array $data, ?UploadedFile $qrFile = null): array
    {
        $this->ensureTablesExist();

        $name = self::cleanText(isset($data['name']) ? (string) $data['name'] : null, 120);
        $title = self::cleanText(isset($data['account_title']) ? (string) $data['account_title'] : null, 160);
        $number = self::cleanText(isset($data['account_number']) ? (string) $data['account_number'] : null, 120);

        if ($name === '' || $title === '' || $number === '') {
            throw new InformationException('Account name, account title, and account number/IBAN are required.');
        }

        $qrImageFile = null;
        if ($qrFile instanceof UploadedFile) {
            $qrImageFile = $this->storeUploadedFile($qrFile, 'qrcodes', 'qr', false);
        }

        $now = gmdate('Y-m-d H:i:s');
        $id = $this->insertRow('pakpay_accounts', [
            'name' => $name,
            'badge' => self::cleanText(isset($data['badge']) ? (string) $data['badge'] : null, 60) ?: 'Active',
            'account_title' => $title,
            'account_number' => $number,
            'routing_code' => self::cleanText(isset($data['routing_code']) ? (string) $data['routing_code'] : null, 120) ?: null,
            'qr_payload' => isset($data['qr_payload']) && trim((string) $data['qr_payload']) !== '' ? mb_substr(trim((string) $data['qr_payload']), 0, 5000) : null,
            'qr_image_url' => self::sanitizeQrImageUrl(isset($data['qr_image_url']) ? (string) $data['qr_image_url'] : null),
            'qr_image_file' => $qrImageFile,
            'instructions' => self::cleanText(isset($data['instructions']) ? (string) $data['instructions'] : null, 1000) ?: null,
            'currency' => self::sanitizeCurrency(isset($data['currency']) ? (string) $data['currency'] : 'PKR'),
            'is_active' => isset($data['is_active']) ? (int) ((bool) $data['is_active']) : 1,
            'sort_order' => isset($data['sort_order']) ? (int) $data['sort_order'] : 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->getAccount($id) ?? [];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws InformationException
     */
    public function updateAccount(int $id, array $data, ?UploadedFile $qrFile = null): array
    {
        $existing = $this->getAccount($id);
        if ($existing === null) {
            throw new InformationException('Bank account not found.', [], 404);
        }

        $name = self::cleanText(isset($data['name']) ? (string) $data['name'] : $existing['name'], 120);
        $title = self::cleanText(isset($data['account_title']) ? (string) $data['account_title'] : $existing['account_title'], 160);
        $number = self::cleanText(isset($data['account_number']) ? (string) $data['account_number'] : $existing['account_number'], 120);

        if ($name === '' || $title === '' || $number === '') {
            throw new InformationException('Account name, account title, and account number/IBAN are required.');
        }

        $qrImageFile = $existing['qr_image_file'] !== '' ? (string) $existing['qr_image_file'] : null;
        if (!empty($data['remove_qr_file']) && $qrImageFile !== null) {
            $oldPath = $this->resolveStoredFile('qrcodes', $qrImageFile);
            if ($oldPath !== null) {
                @unlink($oldPath);
            }
            $qrImageFile = null;
        }

        if ($qrFile instanceof UploadedFile) {
            $newFile = $this->storeUploadedFile($qrFile, 'qrcodes', 'qr', false);
            if ($qrImageFile !== null) {
                $oldPath = $this->resolveStoredFile('qrcodes', $qrImageFile);
                if ($oldPath !== null) {
                    @unlink($oldPath);
                }
            }
            $qrImageFile = $newFile;
        }

        $qrImageUrl = array_key_exists('qr_image_url', $data)
            ? self::sanitizeQrImageUrl((string) $data['qr_image_url'])
            : ($existing['qr_image_url'] !== '' ? (string) $existing['qr_image_url'] : null);

        $this->updateRow('pakpay_accounts', [
            'name' => $name,
            'badge' => self::cleanText(isset($data['badge']) ? (string) $data['badge'] : $existing['badge'], 60) ?: 'Active',
            'account_title' => $title,
            'account_number' => $number,
            'routing_code' => array_key_exists('routing_code', $data)
                ? (self::cleanText((string) $data['routing_code'], 120) ?: null)
                : ($existing['routing_code'] !== '' ? (string) $existing['routing_code'] : null),
            'qr_payload' => array_key_exists('qr_payload', $data)
                ? (trim((string) $data['qr_payload']) !== '' ? mb_substr(trim((string) $data['qr_payload']), 0, 5000) : null)
                : ($existing['qr_payload'] !== '' ? (string) $existing['qr_payload'] : null),
            'qr_image_url' => $qrImageUrl,
            'qr_image_file' => $qrImageFile,
            'instructions' => array_key_exists('instructions', $data)
                ? (self::cleanText((string) $data['instructions'], 1000) ?: null)
                : ($existing['instructions'] !== '' ? (string) $existing['instructions'] : null),
            'currency' => array_key_exists('currency', $data)
                ? self::sanitizeCurrency((string) $data['currency'])
                : (string) $existing['currency'],
            'is_active' => array_key_exists('is_active', $data)
                ? (int) ((bool) $data['is_active'])
                : (int) ((bool) $existing['is_active']),
            'sort_order' => array_key_exists('sort_order', $data)
                ? (int) $data['sort_order']
                : (int) $existing['sort_order'],
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => $id]);

        return $this->getAccount($id) ?? [];
    }

    public function deleteAccount(int $id): bool
    {
        $existing = $this->getAccount($id);
        if ($existing === null) {
            throw new InformationException('Bank account not found.', [], 404);
        }

        if ($existing['qr_image_file'] !== '') {
            $oldPath = $this->resolveStoredFile('qrcodes', (string) $existing['qr_image_file']);
            if ($oldPath !== null) {
                @unlink($oldPath);
            }
        }

        return $this->execSql('DELETE FROM `pakpay_accounts` WHERE `id` = ?', [$id]) > 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function toggleAccount(int $id): array
    {
        $existing = $this->getAccount($id);
        if ($existing === null) {
            throw new InformationException('Bank account not found.', [], 404);
        }

        $newState = $existing['is_active'] ? 0 : 1;
        $this->updateRow('pakpay_accounts', [
            'is_active' => $newState,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => $id]);

        return $this->getAccount($id) ?? [];
    }

    // =========================================================================
    // Transactions & Customer Proof Submission
    // =========================================================================

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getTransactionsForInvoice(int $invoiceId): array
    {
        $this->ensureTablesExist();
        $rows = $this->fetchAll(
            'SELECT * FROM `pakpay_transactions` WHERE `invoice_id` = ? ORDER BY `id` DESC',
            [$invoiceId]
        );

        return array_map(fn (array $row): array => $this->formatTransactionRow($row), $rows);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getTransaction(int $id): ?array
    {
        $this->ensureTablesExist();
        $row = $this->fetchOneRow('SELECT * FROM `pakpay_transactions` WHERE `id` = ?', [$id]);

        return $row !== null ? $this->formatTransactionRow($row) : null;
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function getTransactions(array $filters = [], int $limit = 100): array
    {
        $this->ensureTablesExist();
        $limit = max(1, min(200, $limit));

        $where = [];
        $params = [];

        $status = strtolower(trim((string) ($filters['status'] ?? 'all')));
        if ($status === 'pending') {
            $where[] = "`status` IN ('pending_verification', 'pending', 'under_review')";
        } elseif ($status === 'verified') {
            $where[] = "`status` IN ('verified', 'approved', 'paid')";
        } elseif ($status === 'declined') {
            $where[] = "`status` = 'declined'";
        } elseif ($status === 'flagged') {
            $where[] = "`status` = 'flagged'";
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . self::escapeLike($search) . '%';
            $where[] = "(`invoice_id` LIKE ? OR `transaction_id` LIKE ? OR `sender_name` LIKE ? OR `bank_account_name` LIKE ?)";
            array_push($params, $like, $like, $like, $like);
        }

        $sql = 'SELECT * FROM `pakpay_transactions`';
        if (!empty($where)) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY `id` DESC LIMIT ' . $limit;

        $formatted = array_map(fn (array $row): array => $this->formatTransactionRow($row), $this->fetchAll($sql, $params));

        $invoiceIds = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) $r['invoice_id'], $formatted))));
        $invoiceMap = [];
        if (!empty($invoiceIds)) {
            try {
                foreach ($invoiceIds as $invId) {
                    $inv = $this->di['db']->findOne('Invoice', 'id = ?', [$invId]);
                    if ($inv instanceof \Model_Invoice) {
                        $nr = (string) ($inv->serie_nr ?: ($inv->nr ?: $invId));
                        $invoiceMap[$invId] = $this->calculateInvoiceBreakdown($inv) + [
                            'nr' => $nr,
                            'hash' => (string) ($inv->hash ?? ''),
                        ];
                    }
                }
            } catch (\Throwable) {
                // Non-fatal
            }
        }

        foreach ($formatted as &$item) {
            $inv = $invoiceMap[(int) $item['invoice_id']] ?? null;
            $item['invoice_nr'] = $inv['nr'] ?? ('#' . $item['invoice_id']);
            $item['invoice_status'] = $inv['status'] ?? null;
            $item['invoice_remaining'] = $inv['remaining_due'] ?? null;
            $item['invoice_total_live'] = $inv['invoice_total'] ?? $item['invoice_total'];
            $item['invoice_url'] = (string) $this->di['url']->adminLink('invoice/manage/' . (int) $item['invoice_id']);
        }
        unset($item);

        return $formatted;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMetrics(): array
    {
        $this->ensureTablesExist();

        $pending = (int) $this->fetchScalar("SELECT COUNT(*) FROM `pakpay_transactions` WHERE `status` IN ('pending_verification', 'pending', 'under_review')");
        $verified = (int) $this->fetchScalar("SELECT COUNT(*) FROM `pakpay_transactions` WHERE `status` IN ('verified', 'approved', 'paid')");
        $declined = (int) $this->fetchScalar("SELECT COUNT(*) FROM `pakpay_transactions` WHERE `status` = 'declined'");
        $total = (int) $this->fetchScalar('SELECT COUNT(*) FROM `pakpay_transactions`');
        $volumeRows = $this->fetchAll("SELECT `currency`, SUM(`amount`) AS total FROM `pakpay_transactions` WHERE `status` IN ('verified', 'approved', 'paid') GROUP BY `currency` ORDER BY total DESC");

        $byCurrency = [];
        foreach ($volumeRows as $row) {
            $cur = strtoupper((string) ($row['currency'] ?: 'PKR'));
            $byCurrency[$cur] = round((float) $row['total'], 2);
        }

        $primaryCurrency = array_key_first($byCurrency) ?? 'PKR';
        $primaryTotal = $byCurrency[$primaryCurrency] ?? 0.0;

        return [
            'pending_count' => $pending,
            'verified_count' => $verified,
            'declined_count' => $declined,
            'total_count' => $total,
            'verified_currency' => $primaryCurrency,
            'verified_total' => $primaryTotal,
            'verified_total_formatted' => number_format($primaryTotal, 2),
            'verified_by_currency' => $byCurrency,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected function formatTransactionRow(array $row): array
    {
        $id = (int) $row['id'];
        $status = (string) ($row['status'] ?? self::STATUS_PENDING_VERIFICATION);
        $isPartial = (bool) ($row['is_partial'] ?? false);
        $proofFile = (string) ($row['proof_image'] ?? '');
        $hasProof = $proofFile !== '' && $this->resolveStoredFile('proofs', $proofFile) !== null;
        $isPdf = $proofFile !== '' && str_ends_with(strtolower($proofFile), '.pdf');

        return [
            'id' => $id,
            'invoice_id' => (int) $row['invoice_id'],
            'client_id' => $row['client_id'] !== null ? (int) $row['client_id'] : null,
            'bank_account_name' => (string) ($row['bank_account_name'] ?: 'Bank Transfer'),
            'amount' => round((float) $row['amount'], 2),
            'amount_formatted' => number_format((float) $row['amount'], 2),
            'submitted_amount' => $row['submitted_amount'] !== null ? round((float) $row['submitted_amount'], 2) : round((float) $row['amount'], 2),
            'invoice_total' => $row['invoice_total'] !== null ? round((float) $row['invoice_total'], 2) : null,
            'currency' => (string) ($row['currency'] ?: 'PKR'),
            'is_partial' => $isPartial,
            'transaction_id' => (string) $row['transaction_id'],
            'sender_name' => (string) $row['sender_name'],
            'sender_account' => (string) ($row['sender_account'] ?? ''),
            'proof_image' => $proofFile,
            'proof_exists' => $hasProof,
            'proof_is_pdf' => $isPdf,
            'proof_url' => $hasProof ? (string) $this->di['url']->adminLink('pakpay/receipt/' . $id) : '',
            'customer_notes' => (string) ($row['customer_notes'] ?? ''),
            'status' => $status,
            'status_label' => self::getStatusLabel($status, $isPartial),
            'is_pending' => in_array($status, [self::STATUS_PENDING_VERIFICATION, 'pending', 'under_review'], true),
            'is_verified' => in_array($status, [self::STATUS_VERIFIED, 'approved', 'paid'], true),
            'is_declined' => $status === self::STATUS_DECLINED,
            'is_flagged' => $status === self::STATUS_FLAGGED,
            'admin_notes' => (string) ($row['admin_notes'] ?? ''),
            'decline_reason' => (string) ($row['decline_reason'] ?? ''),
            'fb_transaction_id' => $row['fb_transaction_id'] !== null ? (int) $row['fb_transaction_id'] : null,
            'reviewed_by' => $row['reviewed_by'] !== null ? (int) $row['reviewed_by'] : null,
            'reviewed_at' => $row['reviewed_at'] !== null ? (string) $row['reviewed_at'] : null,
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    public static function getStatusLabel(string $status, bool $isPartial = false): string
    {
        if (in_array($status, [self::STATUS_VERIFIED, 'approved', 'paid'], true) && $isPartial) {
            return 'Verified (Partial)';
        }

        return match ($status) {
            self::STATUS_PENDING_PAYMENT => 'Pending Payment',
            self::STATUS_PENDING_VERIFICATION, 'pending', 'under_review' => 'Pending Verification',
            self::STATUS_VERIFIED, 'approved', 'paid' => 'Verified',
            self::STATUS_DECLINED => 'Declined',
            self::STATUS_FLAGGED => 'Action Required',
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }

    /**
     * Submit customer payment proof for an invoice.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws InformationException
     */
    public function submitProof(\Model_Invoice $invoice, array $input, ?UploadedFile $proofFile = null): array
    {
        $this->ensureTablesExist();

        $breakdown = $this->calculateInvoiceBreakdown($invoice);
        if ($breakdown['is_canceled']) {
            throw new InformationException('This invoice is canceled and cannot accept payments.');
        }
        if ($breakdown['is_paid'] || $breakdown['remaining_due'] <= 0.0001) {
            throw new InformationException('This invoice is already paid and cannot accept new payment proofs.');
        }

        $config = $this->getGatewayConfig();
        $requireProof = $this->isProofRequired($config);

        $trxId = self::cleanText(isset($input['transaction_id']) ? (string) $input['transaction_id'] : null, 100);
        $senderName = self::cleanText(isset($input['sender_name']) ? (string) $input['sender_name'] : null, 150);
        $bankName = self::cleanText(isset($input['bank_account_name']) ? (string) $input['bank_account_name'] : null, 150) ?: 'Bank Transfer / Raast';
        $senderAccount = self::cleanText(isset($input['sender_account']) ? (string) $input['sender_account'] : null, 150) ?: null;
        $notes = self::cleanText(isset($input['customer_notes']) ? (string) $input['customer_notes'] : null, 1000) ?: null;

        if ($trxId === '') {
            throw new InformationException('Please enter the Transaction ID (TRX / UTR / Reference Number).');
        }
        if ($senderName === '') {
            throw new InformationException('Please enter the Sender Name or Mobile Number used to send payment.');
        }

        $remainingDue = $breakdown['remaining_due'];
        $currency = $breakdown['currency'];

        $rawAmount = $input['amount'] ?? '';
        if ($rawAmount === '' || $rawAmount === null) {
            $submittedAmount = $remainingDue;
        } else {
            if (!is_numeric($rawAmount)) {
                throw new InformationException('Please enter a valid payment amount.');
            }
            $submittedAmount = round((float) $rawAmount, 2);
        }

        if ($submittedAmount <= 0) {
            throw new InformationException('Payment amount must be greater than zero.');
        }
        if ($submittedAmount > ($remainingDue + 0.01)) {
            throw new InformationException(sprintf(
                'Payment amount cannot exceed the remaining invoice balance of %s %s.',
                $currency,
                number_format($remainingDue, 2)
            ));
        }

        if ($requireProof && !$proofFile instanceof UploadedFile) {
            throw new InformationException('Please upload a payment screenshot or PDF receipt.');
        }

        $invoiceId = (int) $invoice->id;
        $storedProof = null;
        if ($proofFile instanceof UploadedFile) {
            $storedProof = $this->storeUploadedFile($proofFile, 'proofs', 'proof_' . $invoiceId, true);
        }

        $isPartial = ($submittedAmount < ($remainingDue - 0.01)) || ($breakdown['already_paid'] > 0.01);
        $now = gmdate('Y-m-d H:i:s');

        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $dup = $this->fetchScalar(
                "SELECT `id` FROM `pakpay_transactions` WHERE `invoice_id` = ? AND `transaction_id` = ? AND `status` IN ('pending_verification', 'pending', 'under_review', 'verified', 'approved', 'paid') FOR UPDATE",
                [$invoiceId, $trxId]
            );
            if ($dup !== false && $dup !== null) {
                throw new InformationException('This Transaction ID has already been submitted for this invoice.');
            }

            $txId = $this->insertRow('pakpay_transactions', [
                'invoice_id' => $invoiceId,
                'client_id' => $invoice->client_id !== null ? (int) $invoice->client_id : null,
                'bank_account_name' => $bankName,
                'amount' => $submittedAmount,
                'submitted_amount' => $submittedAmount,
                'invoice_total' => $breakdown['invoice_total'],
                'currency' => $currency,
                'is_partial' => $isPartial ? 1 : 0,
                'transaction_id' => $trxId,
                'sender_name' => $senderName,
                'sender_account' => $senderAccount,
                'proof_image' => $storedProof,
                'customer_notes' => $notes,
                'status' => self::STATUS_PENDING_VERIFICATION,
                'admin_notes' => null,
                'decline_reason' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->syncInvoiceStatus($invoiceId);

        return $this->getTransaction($txId) ?? [];
    }

    /**
     * Keep core FOSSBilling invoice.status at 'unpaid' while proofs are pending
     * so invoices remain visible on FOSSBilling's client /invoice Unpaid tab
     * (which only queries status="unpaid" and status="paid") and the payment
     * method picker stays accessible until an admin verifies full payment.
     * Any legacy 'pending_verification' value is normalized back to 'unpaid'.
     */
    public function syncInvoiceStatus(int $invoiceId): void
    {
        $invoice = $this->di['db']->findOne('Invoice', 'id = ?', [$invoiceId]);
        if (!$invoice instanceof \Model_Invoice) {
            return;
        }

        $current = strtolower((string) $invoice->status);
        $targetStatus = self::resolveInvoiceStatus($current, 0);
        if ($targetStatus !== $current) {
            $invoice->status = $targetStatus;
            $invoice->updated_at = date('Y-m-d H:i:s');
            $this->di['db']->store($invoice);
        }
    }

    /**
     * Normalize non-core 'pending_verification' invoice status back to 'unpaid'.
     * Pending verification state is tracked in `pakpay_transactions`.
     */
    public static function resolveInvoiceStatus(string $currentStatus, int $pendingCount): string
    {
        $current = strtolower(trim($currentStatus));
        if (in_array($current, ['paid', 'canceled', 'refunded'], true)) {
            return $current;
        }

        if ($current === self::STATUS_PENDING_VERIFICATION) {
            return 'unpaid';
        }

        return $current;
    }

    /**
     * Build real-time status snapshot for customer checkout polling.
     *
     * @return array<string, mixed>
     */
    public function getInvoiceStatusSnapshot(\Model_Invoice $invoice): array
    {
        $invoiceId = (int) $invoice->id;
        $breakdown = $this->calculateInvoiceBreakdown($invoice);
        $txs = $this->getTransactionsForInvoice($invoiceId);

        $pendingTxs = array_values(array_filter($txs, static fn (array $t): bool => $t['is_pending']));
        $verifiedSum = 0.0;
        $pendingSum = 0.0;
        foreach ($txs as $t) {
            if ($t['is_verified']) {
                $verifiedSum += (float) $t['amount'];
            } elseif ($t['is_pending']) {
                $pendingSum += (float) $t['amount'];
            }
        }

        $activeTx = $pendingTxs[0] ?? ($txs[0] ?? null);

        return [
            'is_paid' => $breakdown['is_paid'],
            'is_canceled' => $breakdown['is_canceled'],
            'has_pending' => count($pendingTxs) > 0,
            'has_transaction' => count($txs) > 0,
            'invoice_total' => $breakdown['invoice_total'],
            'already_paid' => $breakdown['already_paid'],
            'remaining' => $breakdown['remaining_due'],
            'verified_total' => round($verifiedSum, 2),
            'pending_total' => round($pendingSum, 2),
            'status' => $activeTx !== null ? $activeTx['status'] : self::STATUS_PENDING_PAYMENT,
            'status_label' => $activeTx !== null ? $activeTx['status_label'] : 'Pending Payment',
            'admin_notes' => $activeTx !== null ? $activeTx['admin_notes'] : null,
            'decline_reason' => $activeTx !== null ? $activeTx['decline_reason'] : null,
            'redirect_url' => (string) $this->di['url']->link('invoice/' . $invoice->hash),
        ];
    }

    // =========================================================================
    // Admin Verification (Full, Partial & Downgrade Support)
    // =========================================================================

    /**
     * Approve a PakPay transaction (full, partial, or downgrade-adjusted).
     * Integrates directly with FOSSBilling 0.8.9 RedBeanPHP Invoice/Transaction models.
     *
     * @return array<string, mixed>
     * @throws InformationException
     */
    public function approveTransaction(int $id, ?int $adminId = null, ?float $approvedAmount = null, ?string $adminNote = null): array
    {
        $tx = $this->getTransaction($id);
        if ($tx === null) {
            throw new InformationException('Transaction not found.', [], 404);
        }
        if ($tx['is_verified']) {
            throw new InformationException("Transaction #{$id} is already verified.");
        }

        $invoiceId = (int) $tx['invoice_id'];
        $invoice = $this->di['db']->findOne('Invoice', 'id = ?', [$invoiceId]);
        if (!$invoice instanceof \Model_Invoice) {
            throw new InformationException("Invoice #{$invoiceId} not found.");
        }

        $breakdown = $this->calculateInvoiceBreakdown($invoice);
        if ($breakdown['is_canceled']) {
            throw new InformationException("Invoice #{$invoiceId} is canceled and cannot be approved.");
        }

        $amount = $approvedAmount !== null ? round($approvedAmount, 2) : (float) $tx['amount'];
        if ($amount <= 0) {
            throw new InformationException('Approved amount must be greater than zero.');
        }

        $currency = $breakdown['currency'];
        $remaining = $breakdown['remaining_due'];
        $notes = [];
        if ($adminNote !== null && trim($adminNote) !== '') {
            $notes[] = self::cleanText($adminNote, 500);
        } elseif ($tx['admin_notes'] !== '') {
            $notes[] = (string) $tx['admin_notes'];
        }

        $gateway = $this->getGatewayEntity();
        if (!$gateway instanceof \Model_PayGateway) {
            throw new InformationException('PakPay payment gateway is not installed/enabled in Payment Gateways.');
        }

        $amountForInvoice = $amount;
        $isPartial = false;
        $fbTxId = null;

        if ($breakdown['is_paid'] || $remaining <= 0.0001) {
            $amountForInvoice = 0.0;
            $notes[] = sprintf(
                'Invoice #%d already had 0.00 remaining (downgrade or prior settlement). %s %s recorded as excess.',
                $invoiceId,
                $currency,
                number_format($amount, 2)
            );
        } elseif ($amount > ($remaining + 0.01)) {
            $amountForInvoice = $remaining;
            $excess = round($amount - $remaining, 2);
            $notes[] = sprintf(
                'Applied %s %s to Invoice #%d; excess %s %s (downgrade / credit adjustment).',
                $currency,
                number_format($amountForInvoice, 2),
                $invoiceId,
                $currency,
                number_format($excess, 2)
            );
        } elseif ($amount < ($remaining - 0.01)) {
            $isPartial = true;
            $newRemaining = round($remaining - $amountForInvoice, 2);
            $notes[] = sprintf(
                'Partial payment of %s %s verified. Remaining balance: %s %s.',
                $currency,
                number_format($amountForInvoice, 2),
                $currency,
                number_format($newRemaining, 2)
            );
        }

        if ($amountForInvoice > 0.0) {
            $fbTxId = $this->createCoreTransaction(
                $invoice,
                $gateway,
                $amountForInvoice,
                $currency,
                (string) $tx['transaction_id'],
                $isPartial
                    ? sprintf('PakPay partial payment (%s) TRX: %s', (string) $tx['bank_account_name'], (string) $tx['transaction_id'])
                    : sprintf('PakPay payment (%s) TRX: %s', (string) $tx['bank_account_name'], (string) $tx['transaction_id'])
            );

            if (!$isPartial) {
                if ((int) $invoice->gateway_id !== (int) $gateway->id) {
                    $invoice->gateway_id = (int) $gateway->id;
                    $invoice->updated_at = date('Y-m-d H:i:s');
                    $this->di['db']->store($invoice);
                }

                $invoiceService = $this->di['mod_service']('Invoice');
                $invoiceService->markAsPaid($invoice, false, true);

                // Credit client wallet if this is an Add Funds / Deposit invoice
                if (method_exists($invoiceService, 'isInvoiceTypeDeposit') && $invoiceService->isInvoiceTypeDeposit($invoice)) {
                    $client = $this->di['db']->findOne('Client', 'id = ?', [(int) $invoice->client_id]);
                    if ($client instanceof \Model_Client) {
                        $this->di['mod_service']('Client')->addFunds(
                            $client,
                            $breakdown['invoice_total'],
                            'Added funds via PakPay (TRX: ' . (string) $tx['transaction_id'] . ')',
                            [
                                'type' => 'transaction',
                                'rel_id' => $fbTxId,
                            ]
                        );
                    }
                }
            }
        }

        $now = gmdate('Y-m-d H:i:s');
        $this->updateRow('pakpay_transactions', [
            'amount' => $amount,
            'submitted_amount' => $tx['submitted_amount'],
            'invoice_total' => $breakdown['invoice_total'],
            'is_partial' => $isPartial ? 1 : 0,
            'status' => self::STATUS_VERIFIED,
            'admin_notes' => !empty($notes) ? implode(' | ', array_unique($notes)) : null,
            'decline_reason' => null,
            'fb_transaction_id' => $fbTxId,
            'reviewed_by' => $adminId,
            'reviewed_at' => $now,
            'updated_at' => $now,
        ], ['id' => $id]);

        if ($isPartial) {
            $this->syncInvoiceStatus($invoiceId);
        }

        $freshInvoice = $this->di['db']->findOne('Invoice', 'id = ?', [$invoiceId]);
        $after = $freshInvoice instanceof \Model_Invoice
            ? $this->calculateInvoiceBreakdown($freshInvoice)
            : ['remaining_due' => 0.0, 'is_paid' => !$isPartial];
        $updated = $this->getTransaction($id) ?? [];

        return [
            'transaction' => $updated,
            'invoice_remaining' => $after['remaining_due'],
            'invoice_paid' => $after['is_paid'],
            'message' => $isPartial || !$after['is_paid']
                ? sprintf('Partial payment of %s %s verified. Remaining balance: %s %s.', $currency, number_format($amount, 2), $currency, number_format($after['remaining_due'], 2))
                : sprintf('Invoice #%d verified and marked as PAID!', $invoiceId),
        ];
    }

    /**
     * Create a FOSSBilling 0.8.9 core Transaction row.
     */
    protected function createCoreTransaction(
        \Model_Invoice $invoice,
        \Model_PayGateway $gateway,
        float $amount,
        string $currency,
        string $txnId,
        string $note
    ): int {
        $tx = $this->di['db']->dispense('Transaction');
        $tx->invoice_id = (int) $invoice->id;
        $tx->gateway_id = (int) $gateway->id;
        $tx->txn_id = $txnId;
        $tx->amount = number_format($amount, 2, '.', '');
        $tx->currency = $currency;
        $tx->status = \Model_Transaction::STATUS_PROCESSED;
        $tx->note = $note;
        $tx->type = 'PakPay Manual Verification';
        $tx->created_at = date('Y-m-d H:i:s');
        $tx->updated_at = date('Y-m-d H:i:s');

        return (int) $this->di['db']->store($tx);
    }

    /**
     * @return array<string, mixed>
     * @throws InformationException
     */
    public function declineTransaction(int $id, ?string $reason = null, ?int $adminId = null): array
    {
        $tx = $this->getTransaction($id);
        if ($tx === null) {
            throw new InformationException('Transaction not found.', [], 404);
        }
        if ($tx['is_verified']) {
            throw new InformationException('Verified transactions cannot be declined.');
        }

        $cleanReason = self::cleanText($reason, 500) ?: 'Transaction details could not be verified.';
        $now = gmdate('Y-m-d H:i:s');
        $this->updateRow('pakpay_transactions', [
            'status' => self::STATUS_DECLINED,
            'decline_reason' => $cleanReason,
            'reviewed_by' => $adminId,
            'reviewed_at' => $now,
            'updated_at' => $now,
        ], ['id' => $id]);

        $this->syncInvoiceStatus((int) $tx['invoice_id']);

        return $this->getTransaction($id) ?? [];
    }

    /**
     * @return array<string, mixed>
     * @throws InformationException
     */
    public function flagTransaction(int $id, string $note, ?int $adminId = null): array
    {
        $tx = $this->getTransaction($id);
        if ($tx === null) {
            throw new InformationException('Transaction not found.', [], 404);
        }
        if ($tx['is_verified']) {
            throw new InformationException('Verified transactions cannot be flagged.');
        }

        $cleanNote = self::cleanText($note, 500);
        if ($cleanNote === '') {
            throw new InformationException('Please enter an action-required note.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $this->updateRow('pakpay_transactions', [
            'status' => self::STATUS_FLAGGED,
            'admin_notes' => $cleanNote,
            'reviewed_by' => $adminId,
            'reviewed_at' => $now,
            'updated_at' => $now,
        ], ['id' => $id]);

        $this->syncInvoiceStatus((int) $tx['invoice_id']);

        return $this->getTransaction($id) ?? [];
    }

    // =========================================================================
    // GitHub In-Place Updates
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    public function checkUpdates(): array
    {
        $config = $this->getGatewayConfig();
        $repo = isset($config['github_repo']) ? (string) $config['github_repo'] : null;

        return GithubUpdateService::checkForUpdates($repo, self::VERSION);
    }

    /**
     * @return array{success: bool, message: string, output: ?string}
     */
    public function applyUpdate(): array
    {
        $config = $this->getGatewayConfig();
        $repo = isset($config['github_repo']) ? (string) $config['github_repo'] : null;
        $result = GithubUpdateService::applyUpdateInPlace($repo);
        if ($result['success']) {
            $this->ensureTablesExist();
        }

        return $result;
    }

    // =========================================================================
    // Checkout Rendering
    // =========================================================================

    /**
     * @param array<string, mixed> $config
     */
    public function renderCheckoutHtml(\Model_Invoice $invoice, array $config): string
    {
        $this->ensureTablesExist();

        $invoiceId = (int) $invoice->id;
        $invoiceHash = (string) $invoice->hash;
        $invoiceNr = (string) ($invoice->serie_nr ?: ($invoice->nr ?: $invoiceId));
        $breakdown = $this->calculateInvoiceBreakdown($invoice);
        $accounts = $this->getAccountsForInvoice($breakdown['remaining_due'], $breakdown['currency'], $invoiceId);
        $transactions = $this->getTransactionsForInvoice($invoiceId);

        $pendingTxs = array_values(array_filter($transactions, static fn (array $t): bool => $t['is_pending']));
        $flaggedTx = null;
        $declinedTx = null;
        foreach ($transactions as $t) {
            if ($flaggedTx === null && $t['is_flagged']) {
                $flaggedTx = $t;
            }
            if ($declinedTx === null && $t['is_declined']) {
                $declinedTx = $t;
            }
        }
        $latestTx = $pendingTxs[0] ?? ($transactions[0] ?? null);
        $pendingSum = round(array_sum(array_column($pendingTxs, 'amount')), 2);

        $rawPhone = isset($config['whatsapp_number']) ? (string) $config['whatsapp_number'] : '';
        $cleanPhone = (string) preg_replace('/[^0-9]/', '', $rawPhone);
        $whatsappPrePayUrl = null;
        $whatsappPostPayUrl = null;

        if ($cleanPhone !== '') {
            $remFormatted = number_format($breakdown['remaining_due'], 2);
            $postAmount = ($latestTx !== null && (float) $latestTx['amount'] > 0)
                ? number_format((float) $latestTx['amount'], 2)
                : $remFormatted;

            $preMsg = sprintf(
                'Assalam-o-Alaikum! I have a query regarding Invoice #%s (%s %s).',
                $invoiceNr,
                $remFormatted,
                $breakdown['currency']
            );
            $whatsappPrePayUrl = 'https://wa.me/' . $cleanPhone . '?text=' . rawurlencode($preMsg);

            $postMsg = sprintf(
                "Assalam-o-Alaikum! I have sent payment for Invoice #%s (%s %s).\nTRX ID: %s\nSender: %s",
                $invoiceNr,
                $postAmount,
                $breakdown['currency'],
                $latestTx !== null ? (string) $latestTx['transaction_id'] : '[TRX]',
                $latestTx !== null ? (string) $latestTx['sender_name'] : 'Customer'
            );
            $whatsappPostPayUrl = 'https://wa.me/' . $cleanPhone . '?text=' . rawurlencode($postMsg);
        }

        $discordInvite = self::sanitizeSafeHttpUrl(isset($config['discord_invite']) ? (string) $config['discord_invite'] : null);
        $gatewayTitle = self::cleanText(isset($config['gateway_title']) ? (string) $config['gateway_title'] : null, 120) ?: 'Bank Transfer & QR Pay';
        $customNotice = self::cleanText(isset($config['custom_notice']) ? (string) $config['custom_notice'] : null, 1000);
        $requireProof = $this->isProofRequired($config);

        $url = $this->di['url'];

        return CheckoutRenderer::render([
            'invoice_id' => $invoiceId,
            'invoice_nr' => $invoiceNr,
            'invoice_hash' => $invoiceHash,
            'invoice_url' => (string) $url->link('invoice/' . $invoiceHash),
            'submit_url' => (string) $url->link('pakpay/submit/' . $invoiceHash),
            'status_url' => (string) $url->link('pakpay/status/' . $invoiceHash),
            'qrcode_js_url' => (string) $url->link('/library/Payment/Adapter/PakPay/qrcode.min.js'),
            'csrf_token' => $this->getOrCreateCsrfToken(),
            'breakdown' => $breakdown,
            'accounts' => $accounts,
            'transactions' => $transactions,
            'pending_transactions' => $pendingTxs,
            'pending_sum' => $pendingSum,
            'flagged_transaction' => $flaggedTx,
            'declined_transaction' => $declinedTx,
            'gateway_title' => $gatewayTitle,
            'custom_notice' => $customNotice,
            'require_proof_image' => $requireProof,
            'whatsapp_pre_url' => $whatsappPrePayUrl,
            'whatsapp_post_url' => $whatsappPostPayUrl,
            'discord_url' => $discordInvite,
        ]);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function isProofRequired(array $config): bool
    {
        if (!array_key_exists('require_proof_image', $config) || $config['require_proof_image'] === null || $config['require_proof_image'] === '') {
            return true;
        }

        return !in_array($config['require_proof_image'], ['0', 0, false, 'false', 'no'], true);
    }
}
