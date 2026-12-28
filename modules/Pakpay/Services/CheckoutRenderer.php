<?php

declare(strict_types=1);

namespace Box\Mod\Pakpay\Services;

class CheckoutRenderer
{
    private static function e(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Render checkout HTML inside FOSSBilling's Huraga banklink card.
     * Uses Bootstrap 5.3 theme variables (var(--bs-*)) so it inherits the active
     * FOSSBilling theme and light/dark mode (data-bs-theme) with strict layout rules
     * that prevent box overlap at every viewport width.
     *
     * @param array<string, mixed> $ctx
     */
    public static function render(array $ctx): string
    {
        $invoiceId = (int) ($ctx['invoice_id'] ?? 0);
        $invoiceNr = self::e($ctx['invoice_nr'] ?? $invoiceId);
        $invoiceUrl = self::e($ctx['invoice_url'] ?? '#');
        $submitUrl = self::e($ctx['submit_url'] ?? '');
        $statusUrl = self::e($ctx['status_url'] ?? '');
        $qrJsUrl = self::e($ctx['qrcode_js_url'] ?? '');
        $csrfToken = self::e($ctx['csrf_token'] ?? '');

        $breakdown = is_array($ctx['breakdown'] ?? null) ? $ctx['breakdown'] : [];
        $rawTotal = (float) ($breakdown['invoice_total'] ?? 0.0);
        $rawPaid = (float) ($breakdown['already_paid'] ?? 0.0);
        $rawRemaining = (float) ($breakdown['remaining_due'] ?? 0.0);
        $isPaid = (bool) ($breakdown['is_paid'] ?? false);
        $isCanceled = (bool) ($breakdown['is_canceled'] ?? false);
        $currency = self::e($breakdown['currency'] ?? 'PKR');

        $accounts = is_array($ctx['accounts'] ?? null) ? $ctx['accounts'] : [];
        $transactions = is_array($ctx['transactions'] ?? null) ? $ctx['transactions'] : [];
        $pendingTxs = is_array($ctx['pending_transactions'] ?? null) ? $ctx['pending_transactions'] : [];
        $pendingSum = (float) ($ctx['pending_sum'] ?? 0.0);
        $flaggedTx = is_array($ctx['flagged_transaction'] ?? null) ? $ctx['flagged_transaction'] : null;
        $declinedTx = is_array($ctx['declined_transaction'] ?? null) ? $ctx['declined_transaction'] : null;

        $isPendingVerif = !$isPaid && !$isCanceled && count($pendingTxs) > 0;
        $isFlagged = !$isPaid && !$isCanceled && !$isPendingVerif && $flaggedTx !== null;
        $isDeclined = !$isPaid && !$isCanceled && !$isPendingVerif && $declinedTx !== null;
        $uncoveredDue = max(0.0, round($rawRemaining - $pendingSum, 2));
        $defaultPayAmount = $uncoveredDue > 0.01 ? $uncoveredDue : $rawRemaining;
        $defaultBankName = !empty($accounts) ? (string) ($accounts[0]['name'] ?? 'Bank Transfer / Raast') : 'Bank Transfer / Raast';

        $gatewayTitle = self::e($ctx['gateway_title'] ?? 'Bank Transfer & QR Pay');
        $customNotice = self::e($ctx['custom_notice'] ?? '');
        $requireProof = (bool) ($ctx['require_proof_image'] ?? true);
        $waPreUrl = isset($ctx['whatsapp_pre_url']) && is_string($ctx['whatsapp_pre_url']) ? self::e($ctx['whatsapp_pre_url']) : '';
        $waPostUrl = isset($ctx['whatsapp_post_url']) && is_string($ctx['whatsapp_post_url']) ? self::e($ctx['whatsapp_post_url']) : '';
        $discordUrl = isset($ctx['discord_url']) && is_string($ctx['discord_url']) ? self::e($ctx['discord_url']) : '';

        $hasClientQr = false;
        foreach ($accounts as $acc) {
            if (!empty($acc['needs_client_qr']) && !empty($acc['resolved_qr_payload'])) {
                $hasClientQr = true;
                break;
            }
        }

        if ($isPaid) {
            $statusBadge = '<span class="pp-badge pp-badge-success">Paid</span>';
        } elseif ($isCanceled) {
            $statusBadge = '<span class="pp-badge pp-badge-muted">Canceled</span>';
        } elseif ($isPendingVerif) {
            $statusBadge = '<span class="pp-badge pp-badge-warning">Pending Verification</span>';
        } elseif ($rawPaid > 0.01) {
            $statusBadge = '<span class="pp-badge pp-badge-info">Partially Paid</span>';
        } else {
            $statusBadge = '<span class="pp-badge pp-badge-muted">Pending Payment</span>';
        }

        ob_start();
        ?>
<div class="pp-wrap" id="ppCheckoutRoot"
     data-status-url="<?= $statusUrl ?>"
     data-csrf="<?= $csrfToken ?>"
     data-pending="<?= $isPendingVerif ? '1' : '0' ?>">
    <style>
        .pp-wrap, .pp-wrap *, .pp-wrap *::before, .pp-wrap *::after {
            box-sizing: border-box;
        }
        .pp-wrap {
            width: 100%;
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 1.25rem;
            color: var(--bs-body-color, inherit);
        }
        .pp-section {
            width: 100%;
            min-width: 0;
            padding: 1.25rem;
            border: 1px solid var(--bs-border-color, rgba(128, 128, 128, 0.25));
            border-radius: var(--bs-border-radius, 0.5rem);
            background-color: var(--bs-body-bg, transparent);
        }
        .pp-header {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: flex-start;
            gap: 1rem;
        }
        .pp-header-left, .pp-header-right { min-width: 0; }
        .pp-header-left { flex: 1 1 240px; }
        .pp-header-right { flex: 0 0 auto; text-align: right; }
        @media (max-width: 575.98px) {
            .pp-header-right { text-align: left; }
        }
        .pp-eyebrow {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.5rem;
            margin-bottom: 0.35rem;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--bs-secondary-color, #6c757d);
        }
        .pp-title {
            margin: 0;
            font-size: 1.25rem;
            font-weight: 700;
            line-height: 1.3;
            overflow-wrap: anywhere;
        }
        .pp-amount-label {
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--bs-secondary-color, #6c757d);
        }
        .pp-amount {
            font-size: 1.75rem;
            font-weight: 700;
            line-height: 1.2;
            white-space: nowrap;
        }
        .pp-amount-cur {
            font-size: 0.95rem;
            font-weight: 600;
            color: var(--bs-secondary-color, #6c757d);
            margin-right: 0.25rem;
        }
        .pp-subline {
            margin-top: 0.25rem;
            font-size: 0.8rem;
            color: var(--bs-secondary-color, #6c757d);
        }
        .pp-badge {
            display: inline-block;
            padding: 0.2em 0.6em;
            font-size: 0.72rem;
            font-weight: 600;
            line-height: 1.2;
            border-radius: 999px;
            border: 1px solid transparent;
            white-space: nowrap;
        }
        .pp-badge-success {
            background: rgba(var(--bs-success-rgb, 25, 135, 84), 0.14);
            color: var(--bs-success, #198754);
            border-color: rgba(var(--bs-success-rgb, 25, 135, 84), 0.28);
        }
        .pp-badge-warning {
            background: rgba(var(--bs-warning-rgb, 255, 193, 7), 0.18);
            color: var(--bs-warning-text-emphasis, #997404);
            border-color: rgba(var(--bs-warning-rgb, 255, 193, 7), 0.35);
        }
        .pp-badge-info {
            background: rgba(var(--bs-info-rgb, 13, 202, 240), 0.14);
            color: var(--bs-info-text-emphasis, #055160);
            border-color: rgba(var(--bs-info-rgb, 13, 202, 240), 0.3);
        }
        .pp-badge-danger {
            background: rgba(var(--bs-danger-rgb, 220, 53, 69), 0.14);
            color: var(--bs-danger, #dc3545);
            border-color: rgba(var(--bs-danger-rgb, 220, 53, 69), 0.28);
        }
        .pp-badge-muted {
            background: var(--bs-tertiary-bg, rgba(128, 128, 128, 0.1));
            color: var(--bs-secondary-color, #6c757d);
            border-color: var(--bs-border-color, rgba(128, 128, 128, 0.25));
        }
        .pp-support {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 0.625rem;
            margin-top: 1rem;
            padding-top: 1rem;
            border-top: 1px solid var(--bs-border-color, rgba(128, 128, 128, 0.25));
        }
        .pp-notice {
            margin-top: 1rem;
            padding: 0.75rem 0.9rem;
            border: 1px solid var(--bs-border-color, rgba(128, 128, 128, 0.25));
            border-radius: var(--bs-border-radius, 0.375rem);
            background-color: var(--bs-tertiary-bg, rgba(128, 128, 128, 0.06));
            color: var(--bs-secondary-color, #6c757d);
            font-size: 0.875rem;
            overflow-wrap: anywhere;
        }
        .pp-section-title {
            margin: 0 0 0.75rem 0;
            font-size: 0.78rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--bs-secondary-color, #6c757d);
        }
        .pp-acc-list {
            display: flex;
            flex-direction: column;
            gap: 0.625rem;
        }
        .pp-acc {
            width: 100%;
            min-width: 0;
            border: 1px solid var(--bs-border-color, rgba(128, 128, 128, 0.25));
            border-radius: var(--bs-border-radius, 0.5rem);
            background-color: var(--bs-body-bg, transparent);
            overflow: hidden;
        }
        .pp-acc.is-open {
            border-color: var(--bs-primary, #0d6efd);
        }
        .pp-acc-trigger {
            width: 100%;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            padding: 0.85rem 1rem;
            background: transparent;
            border: 0;
            color: inherit;
            text-align: left;
            cursor: pointer;
            font: inherit;
        }
        .pp-acc-trigger:hover {
            background-color: var(--bs-tertiary-bg, rgba(128, 128, 128, 0.06));
        }
        .pp-acc-trigger-main {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.5rem;
            min-width: 0;
        }
        .pp-acc-index {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 1.65rem;
            height: 1.65rem;
            flex-shrink: 0;
            border-radius: var(--bs-border-radius-sm, 0.375rem);
            border: 1px solid var(--bs-border-color, rgba(128, 128, 128, 0.25));
            background-color: var(--bs-tertiary-bg, rgba(128, 128, 128, 0.08));
            font-size: 0.78rem;
            font-weight: 700;
        }
        .pp-acc-name {
            font-weight: 600;
            overflow-wrap: anywhere;
        }
        .pp-acc-chevron {
            width: 16px;
            height: 16px;
            flex-shrink: 0;
            color: var(--bs-secondary-color, #6c757d);
            transition: transform 0.2s ease;
        }
        .pp-acc.is-open .pp-acc-chevron {
            transform: rotate(180deg);
            color: var(--bs-primary, #0d6efd);
        }
        .pp-acc-panel {
            display: none;
            padding: 1rem;
            border-top: 1px solid var(--bs-border-color, rgba(128, 128, 128, 0.25));
            background-color: var(--bs-tertiary-bg, rgba(128, 128, 128, 0.04));
        }
        .pp-acc.is-open .pp-acc-panel {
            display: block;
        }
        .pp-acc-grid {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 172px;
            gap: 1.25rem;
            align-items: start;
        }
        @media (max-width: 639.98px) {
            .pp-acc-grid {
                grid-template-columns: minmax(0, 1fr);
            }
        }
        .pp-details {
            display: flex;
            flex-direction: column;
            gap: 0.75rem;
            min-width: 0;
        }
        .pp-detail-label {
            font-size: 0.7rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--bs-secondary-color, #6c757d);
            margin-bottom: 0.15rem;
        }
        .pp-detail-value {
            font-weight: 600;
            overflow-wrap: anywhere;
        }
        .pp-copy-group {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.5rem;
        }
        .pp-code {
            display: inline-block;
            max-width: 100%;
            padding: 0.3rem 0.6rem;
            border: 1px solid var(--bs-border-color, rgba(128, 128, 128, 0.25));
            border-radius: var(--bs-border-radius-sm, 0.375rem);
            background-color: var(--bs-body-bg, transparent);
            color: var(--bs-body-color, inherit);
            font-family: var(--bs-font-monospace, ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace);
            font-size: 0.9rem;
            font-weight: 700;
            overflow-wrap: anywhere;
            user-select: all;
        }
        .pp-qr-col {
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            gap: 0.4rem;
            min-width: 0;
        }
        .pp-qr-frame {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 160px;
            height: 160px;
            padding: 8px;
            background: #ffffff;
            border: 1px solid var(--bs-border-color, rgba(128, 128, 128, 0.25));
            border-radius: var(--bs-border-radius, 0.5rem);
            cursor: pointer;
            overflow: hidden;
        }
        .pp-qr-frame img, .pp-qr-frame svg {
            width: 142px;
            height: 142px;
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
            display: block;
        }
        .pp-qr-placeholder {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 160px;
            height: 120px;
            padding: 0.75rem;
            border: 1px dashed var(--bs-border-color, rgba(128, 128, 128, 0.35));
            border-radius: var(--bs-border-radius, 0.5rem);
            background-color: var(--bs-body-bg, transparent);
            color: var(--bs-secondary-color, #6c757d);
            font-size: 0.8rem;
        }
        .pp-history-list {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
        }
        .pp-history-row {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 0.5rem;
            padding: 0.65rem 0.85rem;
            border: 1px solid var(--bs-border-color, rgba(128, 128, 128, 0.25));
            border-radius: var(--bs-border-radius, 0.375rem);
            background-color: var(--bs-tertiary-bg, rgba(128, 128, 128, 0.04));
            font-size: 0.875rem;
        }
        .pp-history-meta {
            min-width: 0;
            overflow-wrap: anywhere;
        }
        .pp-form-row {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 0.875rem;
        }
        @media (max-width: 575.98px) {
            .pp-form-row {
                grid-template-columns: minmax(0, 1fr);
            }
        }
        .pp-field {
            min-width: 0;
            margin-bottom: 0.875rem;
        }
        .pp-qr-modal {
            position: fixed;
            inset: 0;
            z-index: 1080;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 1rem;
            background: rgba(0, 0, 0, 0.65);
        }
        .pp-qr-modal.is-open { display: flex; }
        .pp-qr-modal-box {
            width: 100%;
            max-width: 340px;
            padding: 1rem;
            border-radius: var(--bs-border-radius-lg, 0.5rem);
            border: 1px solid var(--bs-border-color, rgba(128, 128, 128, 0.25));
            background-color: var(--bs-body-bg, #ffffff);
            color: var(--bs-body-color, #212529);
        }
        .pp-qr-modal-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            padding-bottom: 0.65rem;
            margin-bottom: 0.85rem;
            border-bottom: 1px solid var(--bs-border-color, rgba(128, 128, 128, 0.25));
        }
        .pp-qr-modal-canvas {
            display: inline-flex;
            padding: 10px;
            background: #ffffff;
            border: 1px solid var(--bs-border-color, rgba(128, 128, 128, 0.25));
            border-radius: var(--bs-border-radius, 0.5rem);
        }
        .pp-qr-modal-canvas img, .pp-qr-modal-canvas svg {
            width: 240px;
            height: 240px;
            object-fit: contain;
            display: block;
        }
    </style>

    <!-- Summary Section -->
    <div class="pp-section">
        <div class="pp-header">
            <div class="pp-header-left">
                <div class="pp-eyebrow">
                    <span>Invoice #<?= $invoiceNr ?></span>
                    <?= $statusBadge ?>
                </div>
                <h3 class="pp-title"><?= $gatewayTitle ?></h3>
            </div>
            <div class="pp-header-right">
                <div class="pp-amount-label"><?= $rawPaid > 0.01 ? 'Remaining Due' : 'Amount Due' ?></div>
                <div class="pp-amount">
                    <span class="pp-amount-cur"><?= $currency ?></span><?= number_format($rawRemaining, 2) ?>
                </div>
                <?php if ($rawPaid > 0.01): ?>
                    <div class="pp-subline">
                        Total: <?= $currency ?> <?= number_format($rawTotal, 2) ?> &middot; Paid: <?= $currency ?> <?= number_format($rawPaid, 2) ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($waPreUrl !== '' || $discordUrl !== ''): ?>
            <div class="pp-support">
                <?php if ($waPreUrl !== ''): ?>
                    <a class="btn btn-success w-100" href="<?= $waPreUrl ?>" target="_blank" rel="noopener noreferrer">Chat on WhatsApp</a>
                <?php endif; ?>
                <?php if ($discordUrl !== ''): ?>
                    <a class="btn btn-outline-primary w-100" href="<?= $discordUrl ?>" target="_blank" rel="noopener noreferrer">Join Discord</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($customNotice !== ''): ?>
            <div class="pp-notice"><?= $customNotice ?></div>
        <?php endif; ?>
    </div>

    <?php if (!$isPaid && !$isCanceled): ?>
        <!-- Payment Methods -->
        <div class="pp-section">
            <div class="pp-section-title">Select Payment Method</div>
            <?php if (empty($accounts)): ?>
                <div class="text-center text-body-secondary py-3">
                    No active payment accounts configured yet. Please contact support.
                </div>
            <?php else: ?>
                <div class="pp-acc-list" id="ppAccountsAccordion">
                    <?php foreach ($accounts as $idx => $acc): ?>
                        <?php
                        $isOpen = $idx === 0;
                        $accName = self::e($acc['name'] ?? '');
                        $accBadge = self::e($acc['badge'] ?? '');
                        $accTitle = self::e($acc['account_title'] ?? '');
                        $accNum = self::e($acc['account_number'] ?? '');
                        $accRouting = self::e($acc['routing_code'] ?? '');
                        $accInstr = self::e($acc['instructions'] ?? '');
                        $qrSrc = self::e($acc['qr_src'] ?? '');
                        $needsClientQr = !empty($acc['needs_client_qr']) && !empty($acc['resolved_qr_payload']);
                        $clientPayload = self::e($acc['resolved_qr_payload'] ?? '');
                        $refCode = 'INV-' . $invoiceNr;
                        ?>
                        <div class="pp-acc <?= $isOpen ? 'is-open' : '' ?>" data-bank-name="<?= $accName ?>">
                            <button type="button" class="pp-acc-trigger" aria-expanded="<?= $isOpen ? 'true' : 'false' ?>">
                                <span class="pp-acc-trigger-main">
                                    <span class="pp-acc-index"><?= $idx + 1 ?></span>
                                    <span class="pp-acc-name"><?= $accName ?></span>
                                    <?php if ($accBadge !== ''): ?>
                                        <span class="pp-badge pp-badge-info"><?= $accBadge ?></span>
                                    <?php endif; ?>
                                </span>
                                <svg class="pp-acc-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                            </button>
                            <div class="pp-acc-panel">
                                <div class="pp-acc-grid">
                                    <div class="pp-details">
                                        <div>
                                            <div class="pp-detail-label">Account Title</div>
                                            <div class="pp-detail-value"><?= $accTitle ?></div>
                                        </div>
                                        <div>
                                            <div class="pp-detail-label">Account Number / IBAN / Raast ID</div>
                                            <div class="pp-copy-group">
                                                <span class="pp-code"><?= $accNum ?></span>
                                                <button type="button" class="btn btn-sm btn-outline-secondary pp-copy-btn" data-copy="<?= $accNum ?>">Copy</button>
                                            </div>
                                        </div>
                                        <?php if ($accRouting !== ''): ?>
                                            <div>
                                                <div class="pp-detail-label">Bank / Branch</div>
                                                <div class="pp-detail-value"><?= $accRouting ?></div>
                                            </div>
                                        <?php endif; ?>
                                        <div>
                                            <div class="pp-detail-label">Transfer Reference</div>
                                            <div class="pp-copy-group">
                                                <span class="pp-code"><?= $refCode ?></span>
                                                <button type="button" class="btn btn-sm btn-outline-secondary pp-copy-btn" data-copy="<?= $refCode ?>">Copy</button>
                                            </div>
                                        </div>
                                        <?php if ($accInstr !== ''): ?>
                                            <div class="pp-notice" style="margin-top: 0;"><?= $accInstr ?></div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="pp-qr-col pp-qr-wrap">
                                        <?php if ($qrSrc !== ''): ?>
                                            <div class="pp-qr-frame" data-qr-open="1" data-qr-title="<?= $accName ?>">
                                                <img src="<?= $qrSrc ?>" alt="QR Code">
                                            </div>
                                            <span class="small text-body-secondary" style="cursor: pointer;" data-qr-open="1" data-qr-title="<?= $accName ?>">Click to enlarge</span>
                                        <?php elseif ($needsClientQr): ?>
                                            <div class="pp-qr-frame pp-client-qr" data-payload="<?= $clientPayload ?>" data-qr-open="1" data-qr-title="<?= $accName ?>"></div>
                                            <span class="small text-body-secondary" style="cursor: pointer;" data-qr-open="1" data-qr-title="<?= $accName ?>">Scan to Pay</span>
                                        <?php else: ?>
                                            <div class="pp-qr-placeholder">Manual Transfer</div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- Payment History -->
    <?php if (count($transactions) > 0 && (count($transactions) > 1 || $rawPaid > 0.01 || array_filter($transactions, static fn (array $t): bool => !empty($t['is_partial'])))): ?>
        <div class="pp-section">
            <div class="pp-section-title">Payment History</div>
            <div class="pp-history-list">
                <?php foreach ($transactions as $t): ?>
                    <?php
                    $badgeCls = $t['is_verified'] ? 'pp-badge-success' : ($t['is_pending'] ? 'pp-badge-warning' : ($t['is_declined'] ? 'pp-badge-danger' : 'pp-badge-info'));
                    ?>
                    <div class="pp-history-row">
                        <div class="pp-history-meta">
                            <strong><?= self::e($t['currency']) ?> <?= number_format((float) $t['amount'], 2) ?></strong>
                            <span class="text-body-secondary font-monospace ms-2">TRX: <?= self::e($t['transaction_id']) ?></span>
                            <?php if ($t['decline_reason'] !== '' || $t['admin_notes'] !== ''): ?>
                                <div class="small text-body-secondary mt-1"><?= self::e($t['decline_reason'] !== '' ? $t['decline_reason'] : $t['admin_notes']) ?></div>
                            <?php endif; ?>
                        </div>
                        <span class="pp-badge <?= $badgeCls ?>"><?= self::e($t['status_label']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- Status / Proof Submission -->
    <div class="pp-section">
        <?php if ($isPaid): ?>
            <div class="text-center py-3">
                <div class="h4 text-success mb-1">Payment Verified</div>
                <p class="text-body-secondary small mb-3">Your payment has been confirmed and this invoice is paid.</p>
                <a href="<?= $invoiceUrl ?>" class="btn btn-primary">View Invoice</a>
            </div>
        <?php elseif ($isCanceled): ?>
            <div class="alert alert-danger mb-0" role="alert">
                This invoice is canceled and can no longer accept payments.
            </div>
        <?php else: ?>
            <?php if ($isPendingVerif): ?>
                <div class="alert alert-warning mb-3" role="alert">
                    <div class="fw-bold mb-1">Verification in Progress</div>
                    <?php foreach ($pendingTxs as $pTx): ?>
                        <div class="small">Submitted <strong><?= self::e($pTx['currency']) ?> <?= number_format((float) $pTx['amount'], 2) ?></strong> (TRX: <span class="font-monospace"><?= self::e($pTx['transaction_id']) ?></span>)</div>
                    <?php endforeach; ?>
                    <div class="small mt-2">
                        <?php if ($uncoveredDue > 0.01): ?>
                            Remaining uncovered balance: <strong><?= $currency ?> <?= number_format($uncoveredDue, 2) ?></strong>. You can submit another partial proof below.
                        <?php else: ?>
                            This page updates automatically once reviewed.
                        <?php endif; ?>
                    </div>
                    <?php if ($waPostUrl !== ''): ?>
                        <div class="mt-2">
                            <a class="btn btn-success btn-sm" href="<?= $waPostUrl ?>" target="_blank" rel="noopener noreferrer">Send Screenshot on WhatsApp</a>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if ($uncoveredDue <= 0.01): ?>
                    <div class="text-center mb-2">
                        <button type="button" class="btn btn-link btn-sm text-body-secondary" id="ppToggleExtraForm">Submit another split/partial payment proof</button>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <div id="ppFormWrap" style="<?= ($isPendingVerif && $uncoveredDue <= 0.01) ? 'display:none;' : '' ?>">
                <?php if ($isFlagged && $flaggedTx !== null): ?>
                    <div class="alert alert-info mb-3" role="alert">
                        <strong>Action Required:</strong> <?= self::e($flaggedTx['admin_notes'] !== '' ? $flaggedTx['admin_notes'] : 'Please check your transaction details and submit updated proof.') ?>
                    </div>
                <?php elseif ($isDeclined && $declinedTx !== null): ?>
                    <div class="alert alert-danger mb-3" role="alert">
                        <strong>Previous Submission Declined:</strong> <?= self::e($declinedTx['decline_reason'] !== '' ? $declinedTx['decline_reason'] : 'Transaction details could not be verified.') ?>
                    </div>
                <?php endif; ?>

                <div class="pp-section-title" style="margin-bottom: 0.25rem;">Confirm Payment</div>
                <p class="small text-body-secondary mb-3">Enter your transaction reference after making the transfer.</p>

                <div id="ppFormAlert" class="alert d-none" role="alert"></div>

                <form id="ppProofForm" action="<?= $submitUrl ?>" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="CSRFToken" value="<?= $csrfToken ?>">
                    <input type="hidden" name="bank_account_name" id="ppSelectedBank" value="<?= self::e($defaultBankName) ?>">

                    <div class="pp-field">
                        <label class="form-label" for="ppAmount">Amount Paid (<?= $currency ?>) <span class="text-body-secondary fw-normal small">(Editable for partial payment)</span></label>
                        <input class="form-control font-monospace fw-semibold" id="ppAmount" type="number" name="amount" step="0.01" min="0.01"
                               max="<?= number_format($rawRemaining, 2, '.', '') ?>"
                               value="<?= number_format($defaultPayAmount, 2, '.', '') ?>"
                               data-remaining="<?= number_format($rawRemaining, 2, '.', '') ?>"
                               data-currency="<?= $currency ?>">
                        <div class="form-text" id="ppAmountHint">
                            <?php if ($defaultPayAmount < ($rawRemaining - 0.01)): ?>
                                Partial payment: <?= $currency ?> <?= number_format(max(0.0, $rawRemaining - $defaultPayAmount), 2) ?> will remain due after verification.
                            <?php else: ?>
                                Full remaining balance prefilled. Change only if you paid a partial amount.
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="pp-form-row">
                        <div class="pp-field">
                            <label class="form-label" for="ppTrx">Transaction ID (TRX / UTR) *</label>
                            <input class="form-control font-monospace" id="ppTrx" type="text" name="transaction_id" required maxlength="100" placeholder="e.g. 1928374652">
                        </div>
                        <div class="pp-field">
                            <label class="form-label" for="ppSender">Sender Name or Mobile *</label>
                            <input class="form-control" id="ppSender" type="text" name="sender_name" required maxlength="150" placeholder="e.g. Ali or 03001234567">
                        </div>
                    </div>

                    <div class="pp-field">
                        <label class="form-label" for="ppProof">Receipt Screenshot / PDF <?= $requireProof ? '*' : '(Optional)' ?></label>
                        <input class="form-control" id="ppProof" type="file" name="proof_image" <?= $requireProof ? 'required' : '' ?> accept="image/jpeg,image/png,image/webp,image/gif,application/pdf">
                        <div class="form-text">Max 5 MB. Accepted: JPG, PNG, WEBP, GIF, PDF.</div>
                    </div>

                    <div class="pp-field">
                        <label class="form-label" for="ppNote">Note (Optional)</label>
                        <input class="form-control" id="ppNote" type="text" name="customer_notes" maxlength="1000" placeholder="e.g. Paid half now">
                    </div>

                    <button type="submit" class="btn btn-primary w-100" id="ppSubmitBtn">Submit Payment Details</button>
                </form>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Theme-aware QR Lightbox -->
<div class="pp-qr-modal" id="ppQrModal" role="dialog" aria-modal="true">
    <div class="pp-qr-modal-box">
        <div class="pp-qr-modal-head">
            <strong id="ppQrModalTitle">QR Code</strong>
            <button type="button" class="btn-close" id="ppQrModalClose" aria-label="Close"></button>
        </div>
        <div class="text-center">
            <div class="pp-qr-modal-canvas" id="ppQrModalBody"></div>
            <div class="small text-body-secondary mt-2">Scan with your mobile banking app.</div>
        </div>
    </div>
</div>

<?php if ($hasClientQr && $qrJsUrl !== ''): ?>
<script src="<?= $qrJsUrl ?>"></script>
<?php endif; ?>
<script>
(function () {
    var root = document.getElementById('ppCheckoutRoot');
    if (!root) return;

    var statusUrl = root.getAttribute('data-status-url') || '';
    var csrf = root.getAttribute('data-csrf') || '';
    var isPending = root.getAttribute('data-pending') === '1';

    if (typeof window.qrcode === 'function') {
        root.querySelectorAll('.pp-client-qr').forEach(function (el) {
            var payload = el.getAttribute('data-payload') || '';
            if (!payload) return;
            try {
                var qr = window.qrcode(0, 'M');
                qr.addData(payload);
                qr.make();
                el.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 2, scalable: true });
            } catch (e) {
                el.textContent = 'QR unavailable';
            }
        });
    }

    var items = root.querySelectorAll('.pp-acc');
    var bankInput = document.getElementById('ppSelectedBank');
    items.forEach(function (item) {
        var btn = item.querySelector('.pp-acc-trigger');
        if (!btn) return;
        btn.addEventListener('click', function () {
            var wasOpen = item.classList.contains('is-open');
            items.forEach(function (other) {
                other.classList.remove('is-open');
                var ob = other.querySelector('.pp-acc-trigger');
                if (ob) ob.setAttribute('aria-expanded', 'false');
            });
            if (!wasOpen) {
                item.classList.add('is-open');
                btn.setAttribute('aria-expanded', 'true');
                if (bankInput) bankInput.value = item.getAttribute('data-bank-name') || '';
            }
        });
    });

    function copyText(text, btn) {
        if (!text) return;
        function done() {
            if (!btn) return;
            var orig = btn.getAttribute('data-orig') || btn.textContent;
            btn.setAttribute('data-orig', orig);
            btn.textContent = 'Copied';
            setTimeout(function () { btn.textContent = orig; }, 1400);
        }
        function fallback() {
            try {
                var ta = document.createElement('textarea');
                ta.value = text;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
                done();
            } catch (e) {}
        }
        if (navigator.clipboard && window.isSecureContext && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done).catch(fallback);
        } else {
            fallback();
        }
    }

    root.querySelectorAll('.pp-copy-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            copyText(btn.getAttribute('data-copy') || '', btn);
        });
    });

    var modal = document.getElementById('ppQrModal');
    var modalTitle = document.getElementById('ppQrModalTitle');
    var modalBody = document.getElementById('ppQrModalBody');
    var modalClose = document.getElementById('ppQrModalClose');

    function closeModal() {
        if (modal) modal.classList.remove('is-open');
        if (modalBody) modalBody.innerHTML = '';
    }
    if (modalClose) modalClose.addEventListener('click', closeModal);
    if (modal) modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });

    root.querySelectorAll('[data-qr-open]').forEach(function (el) {
        el.addEventListener('click', function () {
            var wrap = el.closest('.pp-qr-wrap');
            if (!wrap || !modal || !modalBody) return;
            var frame = wrap.querySelector('.pp-qr-frame');
            if (!frame || !frame.firstElementChild) return;
            modalBody.innerHTML = '';
            modalBody.appendChild(frame.firstElementChild.cloneNode(true));
            if (modalTitle) modalTitle.textContent = el.getAttribute('data-qr-title') || 'QR Code';
            modal.classList.add('is-open');
        });
    });

    var amtInput = document.getElementById('ppAmount');
    var amtHint = document.getElementById('ppAmountHint');
    if (amtInput && amtHint) {
        amtInput.addEventListener('input', function () {
            var maxDue = parseFloat(amtInput.getAttribute('data-remaining') || '0');
            var cur = amtInput.getAttribute('data-currency') || '';
            var val = parseFloat(amtInput.value || '0');
            amtHint.classList.remove('text-danger', 'text-warning', 'text-success');
            if (isNaN(val) || val <= 0) {
                amtHint.textContent = 'Enter a valid amount up to ' + cur + ' ' + maxDue.toFixed(2) + '.';
            } else if (val > maxDue + 0.01) {
                amtHint.textContent = 'Amount cannot exceed remaining due (' + cur + ' ' + maxDue.toFixed(2) + ').';
                amtHint.classList.add('text-danger');
            } else if (maxDue - val >= 0.01) {
                amtHint.textContent = 'Partial payment: ' + cur + ' ' + (maxDue - val).toFixed(2) + ' will remain due after verification.';
                amtHint.classList.add('text-warning');
            } else {
                amtHint.textContent = 'Full remaining balance selected.';
                amtHint.classList.add('text-success');
            }
        });
    }

    var toggleBtn = document.getElementById('ppToggleExtraForm');
    var formWrap = document.getElementById('ppFormWrap');
    if (toggleBtn && formWrap) {
        toggleBtn.addEventListener('click', function () {
            formWrap.style.display = formWrap.style.display === 'none' ? 'block' : 'none';
        });
    }

    var form = document.getElementById('ppProofForm');
    var submitBtn = document.getElementById('ppSubmitBtn');
    var formAlert = document.getElementById('ppFormAlert');

    function showAlert(msg, isError) {
        if (!formAlert) return;
        formAlert.textContent = msg;
        formAlert.className = 'alert ' + (isError ? 'alert-danger' : 'alert-success');
    }

    if (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.textContent = 'Submitting...';
            }
            if (formAlert) formAlert.className = 'alert d-none';

            fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
            })
            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
            .then(function (res) {
                if (res.ok && res.body && res.body.success) {
                    showAlert(res.body.message || 'Payment proof submitted!', false);
                    setTimeout(function () { window.location.reload(); }, 900);
                } else {
                    showAlert((res.body && res.body.message) || 'Could not submit payment proof.', true);
                    if (submitBtn) {
                        submitBtn.disabled = false;
                        submitBtn.textContent = 'Submit Payment Details';
                    }
                }
            })
            .catch(function () {
                showAlert('Network error while submitting payment proof. Please try again.', true);
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Submit Payment Details';
                }
            });
        });
    }

    if (isPending && statusUrl) {
        var timer = setInterval(function () {
            fetch(statusUrl, { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) {
                if (!data) return;
                if (data.is_paid || !data.has_pending || data.status === 'verified') {
                    clearInterval(timer);
                    window.location.reload();
                }
            })
            .catch(function () {});
        }, 5000);
    }
})();
</script>
        <?php
        return (string) ob_get_clean();
    }
}
