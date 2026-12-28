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
     * Render minimal, self-contained checkout HTML (light/dark aware, zero external CDN dependencies).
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

        // Status pill
        if ($isPaid) {
            $statusPill = '<span class="pp-pill pp-pill-green">Paid</span>';
        } elseif ($isCanceled) {
            $statusPill = '<span class="pp-pill pp-pill-muted">Canceled</span>';
        } elseif ($isPendingVerif) {
            $statusPill = '<span class="pp-pill pp-pill-amber">Pending Verification</span>';
        } elseif ($rawPaid > 0.01) {
            $statusPill = '<span class="pp-pill pp-pill-blue">Partially Paid</span>';
        } else {
            $statusPill = '<span class="pp-pill pp-pill-muted">Pending Payment</span>';
        }

        ob_start();
        ?>
<div class="pp-root" id="ppCheckoutRoot"
     data-status-url="<?= $statusUrl ?>"
     data-csrf="<?= $csrfToken ?>"
     data-pending="<?= $isPendingVerif ? '1' : '0' ?>">
    <style>
        .pp-root {
            --pp-bg: #ffffff;
            --pp-surface: #f8fafc;
            --pp-border: #e2e8f0;
            --pp-text: #0f172a;
            --pp-muted: #64748b;
            --pp-accent: #10b981;
            --pp-accent-dark: #059669;
            --pp-amber: #d97706;
            --pp-danger: #dc2626;
            --pp-info: #0284c7;
            --pp-input-bg: #ffffff;
            --pp-input-border: #cbd5e1;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            color: var(--pp-text);
            max-width: 680px;
            margin: 0 auto;
            font-size: 14px;
            line-height: 1.5;
        }
        [data-bs-theme="dark"] .pp-root,
        .dark .pp-root {
            --pp-bg: #111827;
            --pp-surface: #1f2937;
            --pp-border: #374151;
            --pp-text: #f3f4f6;
            --pp-muted: #9ca3af;
            --pp-input-bg: #0f172a;
            --pp-input-border: #374151;
        }
        .pp-card {
            background: var(--pp-bg);
            border: 1px solid var(--pp-border);
            border-radius: 12px;
            padding: 18px 20px;
            margin-bottom: 14px;
        }
        .pp-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            flex-wrap: wrap;
            gap: 12px;
        }
        .pp-meta {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 12px;
            font-weight: 600;
            color: var(--pp-muted);
            margin-bottom: 2px;
        }
        .pp-title {
            font-size: 17px;
            font-weight: 700;
            color: var(--pp-text);
            margin: 0;
        }
        .pp-amount-wrap { text-align: right; }
        .pp-amount-label {
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--pp-muted);
            font-weight: 600;
        }
        .pp-amount {
            font-size: 24px;
            font-weight: 800;
            color: var(--pp-text);
            letter-spacing: -0.02em;
        }
        .pp-amount small {
            font-size: 13px;
            font-weight: 600;
            color: var(--pp-muted);
            margin-right: 4px;
        }
        .pp-subline {
            font-size: 11px;
            color: var(--pp-muted);
            margin-top: 2px;
        }
        .pp-pill {
            display: inline-block;
            font-size: 11px;
            font-weight: 600;
            padding: 2px 8px;
            border-radius: 999px;
        }
        .pp-pill-green { background: rgba(16, 185, 129, 0.14); color: #059669; }
        .pp-pill-amber { background: rgba(245, 158, 11, 0.15); color: #b45309; }
        .pp-pill-blue { background: rgba(59, 130, 246, 0.14); color: #2563eb; }
        .pp-pill-red { background: rgba(239, 68, 68, 0.14); color: #dc2626; }
        .pp-pill-muted { background: var(--pp-surface); color: var(--pp-muted); border: 1px solid var(--pp-border); }
        .pp-support {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 14px;
            padding-top: 14px;
            border-top: 1px solid var(--pp-border);
        }
        .pp-btn-wa, .pp-btn-discord {
            flex: 1;
            min-width: 170px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            padding: 9px 14px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            color: #ffffff !important;
            text-decoration: none !important;
            transition: opacity 0.15s;
        }
        .pp-btn-wa { background: #22c55e; }
        .pp-btn-discord { background: #5865f2; }
        .pp-btn-wa:hover, .pp-btn-discord:hover { opacity: 0.92; }
        .pp-notice {
            margin-top: 12px;
            padding: 9px 12px;
            border-radius: 8px;
            background: var(--pp-surface);
            border: 1px solid var(--pp-border);
            font-size: 12px;
            color: var(--pp-muted);
        }
        .pp-section-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--pp-muted);
            margin: 0 0 8px 2px;
        }
        .pp-acc {
            background: var(--pp-bg);
            border: 1px solid var(--pp-border);
            border-radius: 10px;
            margin-bottom: 8px;
            overflow: hidden;
        }
        .pp-acc.is-open { border-color: var(--pp-accent); }
        .pp-acc-head {
            width: 100%;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 12px 16px;
            background: none;
            border: 0;
            cursor: pointer;
            color: var(--pp-text);
            text-align: left;
            font: inherit;
        }
        .pp-acc-head:hover { background: var(--pp-surface); }
        .pp-acc-title-wrap { display: flex; align-items: center; gap: 10px; }
        .pp-acc-num {
            width: 26px;
            height: 26px;
            border-radius: 6px;
            border: 1px solid var(--pp-border);
            background: var(--pp-surface);
            color: var(--pp-accent);
            font-size: 12px;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .pp-acc-name { font-size: 14px; font-weight: 600; color: var(--pp-text); }
        .pp-acc-badge { font-size: 11px; font-weight: 600; color: var(--pp-accent); margin-left: 6px; }
        .pp-chevron {
            width: 16px;
            height: 16px;
            color: var(--pp-muted);
            transition: transform 0.2s;
            flex-shrink: 0;
        }
        .pp-acc.is-open .pp-chevron { transform: rotate(180deg); color: var(--pp-accent); }
        .pp-acc-body {
            display: none;
            padding: 16px;
            border-top: 1px solid var(--pp-border);
            background: var(--pp-surface);
        }
        .pp-acc.is-open .pp-acc-body { display: block; }
        .pp-acc-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 16px;
            align-items: center;
        }
        @media (min-width: 580px) {
            .pp-acc-grid { grid-template-columns: 1fr 164px; }
        }
        .pp-field-row { margin-bottom: 10px; }
        .pp-field-row:last-child { margin-bottom: 0; }
        .pp-field-lbl {
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--pp-muted);
            margin-bottom: 2px;
        }
        .pp-val { font-size: 13px; font-weight: 600; color: var(--pp-text); word-break: break-word; }
        .pp-copy-row { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
        .pp-mono {
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 13px;
            font-weight: 700;
            background: var(--pp-bg);
            border: 1px solid var(--pp-border);
            padding: 4px 8px;
            border-radius: 6px;
            color: var(--pp-text);
            user-select: all;
            word-break: break-all;
        }
        .pp-mono-accent { color: var(--pp-accent-dark); }
        .pp-copy-btn {
            background: var(--pp-bg);
            border: 1px solid var(--pp-border);
            color: var(--pp-muted);
            border-radius: 6px;
            padding: 4px 9px;
            font-size: 11px;
            font-weight: 600;
            cursor: pointer;
            font-family: inherit;
        }
        .pp-copy-btn:hover { border-color: var(--pp-accent); color: var(--pp-accent-dark); }
        .pp-qr-wrap { display: flex; flex-direction: column; align-items: center; gap: 6px; text-align: center; }
        .pp-qr-frame {
            background: #ffffff;
            border: 1px solid var(--pp-border);
            border-radius: 10px;
            padding: 8px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .pp-qr-frame img, .pp-qr-frame svg {
            width: 132px;
            height: 132px;
            object-fit: contain;
            display: block;
        }
        .pp-qr-hint { font-size: 11px; color: var(--pp-muted); cursor: pointer; }
        .pp-qr-empty {
            width: 132px;
            height: 100px;
            border: 1px dashed var(--pp-border);
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 11px;
            color: var(--pp-muted);
            padding: 8px;
        }
        .pp-banner {
            padding: 12px 14px;
            border-radius: 9px;
            font-size: 13px;
            margin-bottom: 14px;
            border: 1px solid transparent;
        }
        .pp-banner-amber { background: rgba(245, 158, 11, 0.1); border-color: rgba(245, 158, 11, 0.35); color: var(--pp-text); }
        .pp-banner-info { background: rgba(2, 132, 199, 0.1); border-color: rgba(2, 132, 199, 0.3); color: var(--pp-info); }
        .pp-banner-red { background: rgba(220, 38, 38, 0.1); border-color: rgba(220, 38, 38, 0.3); color: var(--pp-danger); }
        .pp-banner-green { background: rgba(16, 185, 129, 0.1); border-color: rgba(16, 185, 129, 0.3); color: var(--pp-text); text-align: center; padding: 20px; }
        .pp-form-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 10px;
            margin-bottom: 10px;
        }
        @media (min-width: 540px) {
            .pp-form-grid-2 { grid-template-columns: 1fr 1fr; }
        }
        .pp-label {
            display: block;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            color: var(--pp-muted);
            margin-bottom: 4px;
        }
        .pp-input {
            width: 100%;
            background: var(--pp-input-bg);
            border: 1px solid var(--pp-input-border);
            color: var(--pp-text);
            border-radius: 8px;
            padding: 8px 11px;
            font-size: 13px;
            font-family: inherit;
            box-sizing: border-box;
        }
        .pp-input:focus { outline: none; border-color: var(--pp-accent); }
        .pp-hint { font-size: 11px; color: var(--pp-muted); margin-top: 3px; }
        .pp-submit {
            width: 100%;
            background: var(--pp-accent);
            color: #ffffff;
            border: 0;
            border-radius: 8px;
            padding: 10px 16px;
            font-size: 14px;
            font-weight: 700;
            cursor: pointer;
            font-family: inherit;
            transition: background 0.15s;
        }
        .pp-submit:hover { background: var(--pp-accent-dark); }
        .pp-submit:disabled { opacity: 0.65; cursor: not-allowed; }
        .pp-link-btn {
            background: none;
            border: 0;
            padding: 0;
            color: var(--pp-muted);
            font-size: 12px;
            text-decoration: underline;
            cursor: pointer;
            font-family: inherit;
        }
        .pp-history-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            padding: 9px 12px;
            border: 1px solid var(--pp-border);
            background: var(--pp-surface);
            border-radius: 8px;
            font-size: 12px;
            margin-bottom: 6px;
        }
        .pp-history-item:last-child { margin-bottom: 0; }
        .pp-modal {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 9999;
            background: rgba(0, 0, 0, 0.8);
            align-items: center;
            justify-content: center;
            padding: 16px;
        }
        .pp-modal-inner {
            background: #ffffff;
            color: #0f172a;
            border-radius: 12px;
            padding: 18px;
            max-width: 340px;
            width: 100%;
            text-align: center;
        }
        .pp-modal-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-bottom: 10px;
            margin-bottom: 12px;
            border-bottom: 1px solid #e2e8f0;
            font-weight: 700;
            font-size: 14px;
        }
        .pp-modal-close {
            background: none;
            border: 0;
            font-size: 20px;
            line-height: 1;
            cursor: pointer;
            color: #64748b;
        }
        #ppQrModalBody img, #ppQrModalBody svg {
            width: 240px;
            height: 240px;
            object-fit: contain;
            display: block;
            margin: 0 auto;
        }
    </style>

    <!-- Header Summary Card -->
    <div class="pp-card">
        <div class="pp-header">
            <div>
                <div class="pp-meta">
                    <span>Invoice #<?= $invoiceNr ?></span>
                    <?= $statusPill ?>
                </div>
                <h2 class="pp-title"><?= $gatewayTitle ?></h2>
            </div>
            <div class="pp-amount-wrap">
                <div class="pp-amount-label"><?= $rawPaid > 0.01 ? 'Remaining Due' : 'Amount Due' ?></div>
                <div class="pp-amount"><small><?= $currency ?></small><?= number_format($rawRemaining, 2) ?></div>
                <?php if ($rawPaid > 0.01): ?>
                    <div class="pp-subline">Total: <?= $currency ?> <?= number_format($rawTotal, 2) ?> &middot; Paid: <?= $currency ?> <?= number_format($rawPaid, 2) ?></div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($waPreUrl !== '' || $discordUrl !== ''): ?>
            <div class="pp-support">
                <?php if ($waPreUrl !== ''): ?>
                    <a class="pp-btn-wa" href="<?= $waPreUrl ?>" target="_blank" rel="noopener noreferrer">Chat on WhatsApp</a>
                <?php endif; ?>
                <?php if ($discordUrl !== ''): ?>
                    <a class="pp-btn-discord" href="<?= $discordUrl ?>" target="_blank" rel="noopener noreferrer">Join Discord</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($customNotice !== ''): ?>
            <div class="pp-notice"><?= $customNotice ?></div>
        <?php endif; ?>
    </div>

    <?php if (!$isPaid && !$isCanceled): ?>
        <!-- Bank Accounts Accordion -->
        <div style="margin-bottom: 14px;">
            <div class="pp-section-label">Select Payment Method</div>
            <?php if (empty($accounts)): ?>
                <div class="pp-card" style="text-align:center; color: var(--pp-muted);">
                    No active payment accounts configured yet. Please contact support.
                </div>
            <?php else: ?>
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
                        <button type="button" class="pp-acc-head" aria-expanded="<?= $isOpen ? 'true' : 'false' ?>">
                            <span class="pp-acc-title-wrap">
                                <span class="pp-acc-num"><?= $idx + 1 ?></span>
                                <span>
                                    <span class="pp-acc-name"><?= $accName ?></span>
                                    <?php if ($accBadge !== ''): ?>
                                        <span class="pp-acc-badge"><?= $accBadge ?></span>
                                    <?php endif; ?>
                                </span>
                            </span>
                            <svg class="pp-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                        </button>
                        <div class="pp-acc-body">
                            <div class="pp-acc-grid">
                                <div>
                                    <div class="pp-field-row">
                                        <div class="pp-field-lbl">Account Title</div>
                                        <div class="pp-val"><?= $accTitle ?></div>
                                    </div>
                                    <div class="pp-field-row">
                                        <div class="pp-field-lbl">Account Number / IBAN / Raast ID</div>
                                        <div class="pp-copy-row">
                                            <span class="pp-mono pp-mono-accent" data-copy-target="1"><?= $accNum ?></span>
                                            <button type="button" class="pp-copy-btn" data-copy="<?= $accNum ?>">Copy</button>
                                        </div>
                                    </div>
                                    <?php if ($accRouting !== ''): ?>
                                        <div class="pp-field-row">
                                            <div class="pp-field-lbl">Bank / Branch</div>
                                            <div class="pp-val"><?= $accRouting ?></div>
                                        </div>
                                    <?php endif; ?>
                                    <div class="pp-field-row">
                                        <div class="pp-field-lbl">Transfer Reference</div>
                                        <div class="pp-copy-row">
                                            <span class="pp-mono" data-copy-target="1"><?= $refCode ?></span>
                                            <button type="button" class="pp-copy-btn" data-copy="<?= $refCode ?>">Copy</button>
                                        </div>
                                    </div>
                                    <?php if ($accInstr !== ''): ?>
                                        <div class="pp-notice" style="margin-top: 10px;"><?= $accInstr ?></div>
                                    <?php endif; ?>
                                </div>
                                <div class="pp-qr-wrap">
                                    <?php if ($qrSrc !== ''): ?>
                                        <div class="pp-qr-frame" data-qr-open="1" data-qr-title="<?= $accName ?>">
                                            <img src="<?= $qrSrc ?>" alt="QR Code">
                                        </div>
                                        <div class="pp-qr-hint" data-qr-open="1" data-qr-title="<?= $accName ?>">Click to enlarge</div>
                                    <?php elseif ($needsClientQr): ?>
                                        <div class="pp-qr-frame pp-client-qr" data-payload="<?= $clientPayload ?>" data-qr-open="1" data-qr-title="<?= $accName ?>"></div>
                                        <div class="pp-qr-hint" data-qr-open="1" data-qr-title="<?= $accName ?>">Scan to Pay</div>
                                    <?php else: ?>
                                        <div class="pp-qr-empty">Manual Transfer</div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- Payment History (when multiple or partial submissions exist) -->
    <?php if (count($transactions) > 0 && (count($transactions) > 1 || $rawPaid > 0.01 || array_filter($transactions, static fn (array $t): bool => !empty($t['is_partial'])))): ?>
        <div class="pp-card">
            <div class="pp-section-label" style="margin-bottom: 10px;">Payment History</div>
            <?php foreach ($transactions as $t): ?>
                <?php
                $badgeCls = $t['is_verified'] ? 'pp-pill-green' : ($t['is_pending'] ? 'pp-pill-amber' : ($t['is_declined'] ? 'pp-pill-red' : 'pp-pill-blue'));
                ?>
                <div class="pp-history-item">
                    <div>
                        <strong><?= self::e($t['currency']) ?> <?= number_format((float) $t['amount'], 2) ?></strong>
                        <span style="color: var(--pp-muted); font-family: monospace; margin-left: 6px;">TRX: <?= self::e($t['transaction_id']) ?></span>
                        <?php if ($t['decline_reason'] !== '' || $t['admin_notes'] !== ''): ?>
                            <div style="color: var(--pp-muted); margin-top: 2px;"><?= self::e($t['decline_reason'] !== '' ? $t['decline_reason'] : $t['admin_notes']) ?></div>
                        <?php endif; ?>
                    </div>
                    <span class="pp-pill <?= $badgeCls ?>"><?= self::e($t['status_label']) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- Status / Proof Form Card -->
    <div class="pp-card">
        <?php if ($isPaid): ?>
            <div class="pp-banner pp-banner-green" style="margin-bottom: 0;">
                <div style="font-size: 16px; font-weight: 700; margin-bottom: 4px;">Payment Verified</div>
                <div style="font-size: 13px; color: var(--pp-muted); margin-bottom: 12px;">Your payment has been confirmed and this invoice is paid.</div>
                <a href="<?= $invoiceUrl ?>" class="pp-submit" style="display:inline-block; width:auto; text-decoration:none; padding:8px 18px;">View Invoice</a>
            </div>
        <?php elseif ($isCanceled): ?>
            <div class="pp-banner pp-banner-red" style="margin-bottom: 0;">
                This invoice is canceled and can no longer accept payments.
            </div>
        <?php else: ?>
            <?php if ($isPendingVerif): ?>
                <div class="pp-banner pp-banner-amber">
                    <div style="font-weight: 700; color: var(--pp-amber); margin-bottom: 4px;">Verification in Progress</div>
                    <?php foreach ($pendingTxs as $pTx): ?>
                        <div>Submitted <strong><?= self::e($pTx['currency']) ?> <?= number_format((float) $pTx['amount'], 2) ?></strong> (TRX: <span style="font-family:monospace;"><?= self::e($pTx['transaction_id']) ?></span>)</div>
                    <?php endforeach; ?>
                    <div class="pp-hint" style="margin-top: 6px;">
                        <?php if ($uncoveredDue > 0.01): ?>
                            Remaining uncovered balance: <strong><?= $currency ?> <?= number_format($uncoveredDue, 2) ?></strong>. You can submit another partial proof below.
                        <?php else: ?>
                            This page updates automatically once reviewed.
                        <?php endif; ?>
                    </div>
                    <?php if ($waPostUrl !== ''): ?>
                        <div style="margin-top: 10px;">
                            <a class="pp-btn-wa" href="<?= $waPostUrl ?>" target="_blank" rel="noopener noreferrer" style="flex:0; width:auto;">Send Screenshot on WhatsApp</a>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if ($uncoveredDue <= 0.01): ?>
                    <div style="text-align:center; margin-bottom: 10px;">
                        <button type="button" class="pp-link-btn" id="ppToggleExtraForm">Submit another split/partial payment proof</button>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <div id="ppFormWrap" style="<?= ($isPendingVerif && $uncoveredDue <= 0.01) ? 'display:none;' : '' ?>">
                <?php if ($isFlagged && $flaggedTx !== null): ?>
                    <div class="pp-banner pp-banner-info">
                        <strong>Action Required:</strong> <?= self::e($flaggedTx['admin_notes'] !== '' ? $flaggedTx['admin_notes'] : 'Please check your transaction details and submit updated proof.') ?>
                    </div>
                <?php elseif ($isDeclined && $declinedTx !== null): ?>
                    <div class="pp-banner pp-banner-red">
                        <strong>Previous Submission Declined:</strong> <?= self::e($declinedTx['decline_reason'] !== '' ? $declinedTx['decline_reason'] : 'Transaction details could not be verified.') ?>
                    </div>
                <?php endif; ?>

                <div style="font-size: 15px; font-weight: 700; margin-bottom: 2px;">Confirm Payment</div>
                <div style="font-size: 12px; color: var(--pp-muted); margin-bottom: 12px;">Enter your transaction reference after making the transfer.</div>

                <div id="ppFormAlert" class="pp-banner" style="display:none;"></div>

                <form id="ppProofForm" action="<?= $submitUrl ?>" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="CSRFToken" value="<?= $csrfToken ?>">
                    <input type="hidden" name="bank_account_name" id="ppSelectedBank" value="<?= self::e($defaultBankName) ?>">

                    <div class="pp-form-grid">
                        <div>
                            <label class="pp-label" for="ppAmount">Amount Paid (<?= $currency ?>) <span style="font-weight:500; text-transform:none;">(Editable for partial payment)</span></label>
                            <input class="pp-input" id="ppAmount" type="number" name="amount" step="0.01" min="0.01"
                                   max="<?= number_format($rawRemaining, 2, '.', '') ?>"
                                   value="<?= number_format($defaultPayAmount, 2, '.', '') ?>"
                                   data-remaining="<?= number_format($rawRemaining, 2, '.', '') ?>"
                                   data-currency="<?= $currency ?>"
                                   style="font-family:monospace; font-weight:700;">
                            <div class="pp-hint" id="ppAmountHint">
                                <?php if ($defaultPayAmount < ($rawRemaining - 0.01)): ?>
                                    Partial payment: <?= $currency ?> <?= number_format(max(0.0, $rawRemaining - $defaultPayAmount), 2) ?> will remain due after verification.
                                <?php else: ?>
                                    Full remaining balance prefilled. Change only if you paid a partial amount.
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="pp-form-grid pp-form-grid-2">
                        <div>
                            <label class="pp-label" for="ppTrx">Transaction ID (TRX / UTR) *</label>
                            <input class="pp-input" id="ppTrx" type="text" name="transaction_id" required maxlength="100" placeholder="e.g. 1928374652" style="font-family:monospace;">
                        </div>
                        <div>
                            <label class="pp-label" for="ppSender">Sender Name or Mobile *</label>
                            <input class="pp-input" id="ppSender" type="text" name="sender_name" required maxlength="150" placeholder="e.g. Ali or 03001234567">
                        </div>
                    </div>

                    <div class="pp-form-grid">
                        <div>
                            <label class="pp-label" for="ppProof">Receipt Screenshot / PDF <?= $requireProof ? '*' : '(Optional)' ?></label>
                            <input class="pp-input" id="ppProof" type="file" name="proof_image" <?= $requireProof ? 'required' : '' ?> accept="image/jpeg,image/png,image/webp,image/gif,application/pdf" style="padding: 6px;">
                            <div class="pp-hint">Max 5 MB. Accepted: JPG, PNG, WEBP, GIF, PDF.</div>
                        </div>
                    </div>

                    <div class="pp-form-grid">
                        <div>
                            <label class="pp-label" for="ppNote">Note (Optional)</label>
                            <input class="pp-input" id="ppNote" type="text" name="customer_notes" maxlength="1000" placeholder="e.g. Paid half now">
                        </div>
                    </div>

                    <button type="submit" class="pp-submit" id="ppSubmitBtn">Submit Payment Details</button>
                </form>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="pp-modal" id="ppQrModal">
    <div class="pp-modal-inner">
        <div class="pp-modal-head">
            <span id="ppQrModalTitle">QR Code</span>
            <button type="button" class="pp-modal-close" id="ppQrModalClose" aria-label="Close">&times;</button>
        </div>
        <div id="ppQrModalBody"></div>
        <div style="font-size:11px; color:#64748b; margin-top:10px;">Scan with your mobile banking app.</div>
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

    // Render client-side SVG QRs via local qrcode.min.js when dynamic payload is set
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

    // Accordion toggle
    var accs = root.querySelectorAll('.pp-acc');
    var bankInput = document.getElementById('ppSelectedBank');
    accs.forEach(function (acc) {
        var head = acc.querySelector('.pp-acc-head');
        if (!head) return;
        head.addEventListener('click', function () {
            var wasOpen = acc.classList.contains('is-open');
            accs.forEach(function (other) {
                other.classList.remove('is-open');
                var oh = other.querySelector('.pp-acc-head');
                if (oh) oh.setAttribute('aria-expanded', 'false');
            });
            if (!wasOpen) {
                acc.classList.add('is-open');
                head.setAttribute('aria-expanded', 'true');
                if (bankInput) bankInput.value = acc.getAttribute('data-bank-name') || '';
            }
        });
    });

    // Copy helper with fallback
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

    // QR lightbox
    var modal = document.getElementById('ppQrModal');
    var modalTitle = document.getElementById('ppQrModalTitle');
    var modalBody = document.getElementById('ppQrModalBody');
    var modalClose = document.getElementById('ppQrModalClose');

    function closeModal() {
        if (modal) modal.style.display = 'none';
        if (modalBody) modalBody.innerHTML = '';
    }
    if (modalClose) modalClose.addEventListener('click', closeModal);
    if (modal) modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });

    root.querySelectorAll('[data-qr-open]').forEach(function (el) {
        el.addEventListener('click', function () {
            var wrap = el.closest('.pp-qr-wrap');
            if (!wrap || !modal || !modalBody) return;
            var frame = wrap.querySelector('.pp-qr-frame');
            if (!frame) return;
            var clone = frame.firstElementChild ? frame.firstElementChild.cloneNode(true) : null;
            if (!clone) return;
            modalBody.innerHTML = '';
            modalBody.appendChild(clone);
            if (modalTitle) modalTitle.textContent = el.getAttribute('data-qr-title') || 'QR Code';
            modal.style.display = 'flex';
        });
    });

    // Partial payment live hint
    var amtInput = document.getElementById('ppAmount');
    var amtHint = document.getElementById('ppAmountHint');
    if (amtInput && amtHint) {
        amtInput.addEventListener('input', function () {
            var maxDue = parseFloat(amtInput.getAttribute('data-remaining') || '0');
            var cur = amtInput.getAttribute('data-currency') || '';
            var val = parseFloat(amtInput.value || '0');
            if (isNaN(val) || val <= 0) {
                amtHint.textContent = 'Enter a valid amount up to ' + cur + ' ' + maxDue.toFixed(2) + '.';
                amtHint.style.color = '';
            } else if (val > maxDue + 0.01) {
                amtHint.textContent = 'Amount cannot exceed remaining due (' + cur + ' ' + maxDue.toFixed(2) + ').';
                amtHint.style.color = '#dc2626';
            } else if (maxDue - val >= 0.01) {
                amtHint.textContent = 'Partial payment: ' + cur + ' ' + (maxDue - val).toFixed(2) + ' will remain due after verification.';
                amtHint.style.color = '#d97706';
            } else {
                amtHint.textContent = 'Full remaining balance selected.';
                amtHint.style.color = '#059669';
            }
        });
    }

    // Extra partial proof toggle
    var toggleBtn = document.getElementById('ppToggleExtraForm');
    var formWrap = document.getElementById('ppFormWrap');
    if (toggleBtn && formWrap) {
        toggleBtn.addEventListener('click', function () {
            formWrap.style.display = formWrap.style.display === 'none' ? 'block' : 'none';
        });
    }

    // Proof submission via fetch (keeps fields intact on validation error)
    var form = document.getElementById('ppProofForm');
    var submitBtn = document.getElementById('ppSubmitBtn');
    var formAlert = document.getElementById('ppFormAlert');

    function showAlert(msg, isError) {
        if (!formAlert) return;
        formAlert.textContent = msg;
        formAlert.className = 'pp-banner ' + (isError ? 'pp-banner-red' : 'pp-banner-green');
        formAlert.style.display = 'block';
    }

    if (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.textContent = 'Submitting...';
            }
            if (formAlert) formAlert.style.display = 'none';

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

    // Real-time status polling when a proof is pending verification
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
