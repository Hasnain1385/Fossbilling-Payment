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
     * Render checkout HTML using FOSSBilling's native Bootstrap 5 / Tabler classes
     * so it inherits the active theme and light/dark mode (data-bs-theme) automatically.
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
            $statusBadge = '<span class="badge bg-success-lt text-success">Paid</span>';
        } elseif ($isCanceled) {
            $statusBadge = '<span class="badge bg-secondary-lt text-secondary">Canceled</span>';
        } elseif ($isPendingVerif) {
            $statusBadge = '<span class="badge bg-warning-lt text-warning">Pending Verification</span>';
        } elseif ($rawPaid > 0.01) {
            $statusBadge = '<span class="badge bg-info-lt text-info">Partially Paid</span>';
        } else {
            $statusBadge = '<span class="badge bg-secondary-lt text-secondary">Pending Payment</span>';
        }

        ob_start();
        ?>
<div class="mx-auto" style="max-width: 720px;" id="ppCheckoutRoot"
     data-status-url="<?= $statusUrl ?>"
     data-csrf="<?= $csrfToken ?>"
     data-pending="<?= $isPendingVerif ? '1' : '0' ?>">
    <style>
        .pp-qr-box { cursor: pointer; }
        .pp-qr-box img, .pp-qr-box svg { width: 136px; height: 136px; object-fit: contain; display: block; }
        #ppQrModalBody img, #ppQrModalBody svg { width: 240px; height: 240px; object-fit: contain; display: block; margin: 0 auto; }
        .pp-qr-modal { position: fixed; inset: 0; z-index: 1080; background: rgba(0, 0, 0, 0.65); }
    </style>

    <!-- Header Summary Card -->
    <div class="card mb-3">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <span class="text-body-secondary small fw-semibold text-uppercase">Invoice #<?= $invoiceNr ?></span>
                        <?= $statusBadge ?>
                    </div>
                    <h3 class="h4 mb-0"><?= $gatewayTitle ?></h3>
                </div>
                <div class="text-sm-end">
                    <div class="text-body-secondary small fw-semibold text-uppercase"><?= $rawPaid > 0.01 ? 'Remaining Due' : 'Amount Due' ?></div>
                    <div class="h2 mb-0 fw-bold">
                        <span class="fs-6 fw-semibold text-body-secondary me-1"><?= $currency ?></span><?= number_format($rawRemaining, 2) ?>
                    </div>
                    <?php if ($rawPaid > 0.01): ?>
                        <div class="small text-body-secondary mt-1">
                            Total: <?= $currency ?> <?= number_format($rawTotal, 2) ?> &middot; Paid: <?= $currency ?> <?= number_format($rawPaid, 2) ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($waPreUrl !== '' || $discordUrl !== ''): ?>
                <div class="d-flex flex-wrap gap-2 mt-3 pt-3 border-top">
                    <?php if ($waPreUrl !== ''): ?>
                        <a class="btn btn-success flex-fill" href="<?= $waPreUrl ?>" target="_blank" rel="noopener noreferrer">Chat on WhatsApp</a>
                    <?php endif; ?>
                    <?php if ($discordUrl !== ''): ?>
                        <a class="btn btn-outline-primary flex-fill" href="<?= $discordUrl ?>" target="_blank" rel="noopener noreferrer">Join Discord</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($customNotice !== ''): ?>
                <div class="mt-3 p-2 px-3 rounded border bg-body-tertiary small text-body-secondary">
                    <?= $customNotice ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$isPaid && !$isCanceled): ?>
        <!-- Bank Accounts Accordion -->
        <div class="mb-3">
            <div class="small fw-semibold text-body-secondary text-uppercase mb-2 px-1">Select Payment Method</div>
            <?php if (empty($accounts)): ?>
                <div class="card">
                    <div class="card-body text-center text-body-secondary py-4">
                        No active payment accounts configured yet. Please contact support.
                    </div>
                </div>
            <?php else: ?>
                <div class="accordion" id="ppAccountsAccordion">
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
                        <div class="accordion-item pp-acc" data-bank-name="<?= $accName ?>">
                            <h2 class="accordion-header">
                                <button type="button" class="accordion-button <?= $isOpen ? '' : 'collapsed' ?>" aria-expanded="<?= $isOpen ? 'true' : 'false' ?>">
                                    <span class="badge bg-body-tertiary text-body border me-2"><?= $idx + 1 ?></span>
                                    <span class="fw-semibold"><?= $accName ?></span>
                                    <?php if ($accBadge !== ''): ?>
                                        <span class="badge bg-primary-lt text-primary ms-2"><?= $accBadge ?></span>
                                    <?php endif; ?>
                                </button>
                            </h2>
                            <div class="accordion-collapse collapse <?= $isOpen ? 'show' : '' ?>">
                                <div class="accordion-body bg-body-tertiary">
                                    <div class="row g-3 align-items-center">
                                        <div class="col">
                                            <div class="mb-2">
                                                <div class="small text-body-secondary text-uppercase fw-semibold" style="font-size: 0.7rem;">Account Title</div>
                                                <div class="fw-semibold"><?= $accTitle ?></div>
                                            </div>
                                            <div class="mb-2">
                                                <div class="small text-body-secondary text-uppercase fw-semibold" style="font-size: 0.7rem;">Account Number / IBAN / Raast ID</div>
                                                <div class="d-flex flex-wrap align-items-center gap-2 mt-1">
                                                    <code class="px-2 py-1 rounded border bg-body text-body fw-bold user-select-all text-break"><?= $accNum ?></code>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary pp-copy-btn" data-copy="<?= $accNum ?>">Copy</button>
                                                </div>
                                            </div>
                                            <?php if ($accRouting !== ''): ?>
                                                <div class="mb-2">
                                                    <div class="small text-body-secondary text-uppercase fw-semibold" style="font-size: 0.7rem;">Bank / Branch</div>
                                                    <div><?= $accRouting ?></div>
                                                </div>
                                            <?php endif; ?>
                                            <div>
                                                <div class="small text-body-secondary text-uppercase fw-semibold" style="font-size: 0.7rem;">Transfer Reference</div>
                                                <div class="d-flex flex-wrap align-items-center gap-2 mt-1">
                                                    <code class="px-2 py-1 rounded border bg-body text-body fw-semibold user-select-all"><?= $refCode ?></code>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary pp-copy-btn" data-copy="<?= $refCode ?>">Copy</button>
                                                </div>
                                            </div>
                                            <?php if ($accInstr !== ''): ?>
                                                <div class="mt-2 p-2 rounded border bg-body small text-body-secondary"><?= $accInstr ?></div>
                                            <?php endif; ?>
                                        </div>
                                        <div class="col-12 col-sm-auto text-center pp-qr-wrap">
                                            <?php if ($qrSrc !== ''): ?>
                                                <div class="pp-qr-box pp-qr-frame bg-white border rounded p-2 d-inline-flex align-items-center justify-content-center" data-qr-open="1" data-qr-title="<?= $accName ?>">
                                                    <img src="<?= $qrSrc ?>" alt="QR Code">
                                                </div>
                                                <div class="small text-body-secondary mt-1" style="cursor: pointer;" data-qr-open="1" data-qr-title="<?= $accName ?>">Click to enlarge</div>
                                            <?php elseif ($needsClientQr): ?>
                                                <div class="pp-qr-box pp-qr-frame pp-client-qr bg-white border rounded p-2 d-inline-flex align-items-center justify-content-center" data-payload="<?= $clientPayload ?>" data-qr-open="1" data-qr-title="<?= $accName ?>"></div>
                                                <div class="small text-body-secondary mt-1" style="cursor: pointer;" data-qr-open="1" data-qr-title="<?= $accName ?>">Scan to Pay</div>
                                            <?php else: ?>
                                                <div class="border rounded bg-body d-inline-flex align-items-center justify-content-center text-body-secondary small p-3" style="width: 136px; height: 100px; border-style: dashed !important;">
                                                    Manual Transfer
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- Payment History (when multiple or partial submissions exist) -->
    <?php if (count($transactions) > 0 && (count($transactions) > 1 || $rawPaid > 0.01 || array_filter($transactions, static fn (array $t): bool => !empty($t['is_partial'])))): ?>
        <div class="card mb-3">
            <div class="card-header py-2">
                <h4 class="card-title small text-uppercase text-body-secondary mb-0">Payment History</h4>
            </div>
            <div class="list-group list-group-flush">
                <?php foreach ($transactions as $t): ?>
                    <?php
                    $badgeCls = $t['is_verified'] ? 'bg-success-lt text-success' : ($t['is_pending'] ? 'bg-warning-lt text-warning' : ($t['is_declined'] ? 'bg-danger-lt text-danger' : 'bg-info-lt text-info'));
                    ?>
                    <div class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2 py-2">
                        <div class="small">
                            <strong><?= self::e($t['currency']) ?> <?= number_format((float) $t['amount'], 2) ?></strong>
                            <span class="text-body-secondary font-monospace ms-2">TRX: <?= self::e($t['transaction_id']) ?></span>
                            <?php if ($t['decline_reason'] !== '' || $t['admin_notes'] !== ''): ?>
                                <div class="text-body-secondary mt-1"><?= self::e($t['decline_reason'] !== '' ? $t['decline_reason'] : $t['admin_notes']) ?></div>
                            <?php endif; ?>
                        </div>
                        <span class="badge <?= $badgeCls ?>"><?= self::e($t['status_label']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- Status / Proof Form Card -->
    <div class="card">
        <div class="card-body">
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
                    <div class="alert alert-warning" role="alert">
                        <div class="fw-bold mb-1">Verification in Progress</div>
                        <?php foreach ($pendingTxs as $pTx): ?>
                            <div class="small">Submitted <strong><?= self::e($pTx['currency']) ?> <?= number_format((float) $pTx['amount'], 2) ?></strong> (TRX: <span class="font-monospace"><?= self::e($pTx['transaction_id']) ?></span>)</div>
                        <?php endforeach; ?>
                        <div class="small text-body-secondary mt-2">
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
                        <div class="alert alert-info" role="alert">
                            <strong>Action Required:</strong> <?= self::e($flaggedTx['admin_notes'] !== '' ? $flaggedTx['admin_notes'] : 'Please check your transaction details and submit updated proof.') ?>
                        </div>
                    <?php elseif ($isDeclined && $declinedTx !== null): ?>
                        <div class="alert alert-danger" role="alert">
                            <strong>Previous Submission Declined:</strong> <?= self::e($declinedTx['decline_reason'] !== '' ? $declinedTx['decline_reason'] : 'Transaction details could not be verified.') ?>
                        </div>
                    <?php endif; ?>

                    <h4 class="mb-1">Confirm Payment</h4>
                    <p class="small text-body-secondary mb-3">Enter your transaction reference after making the transfer.</p>

                    <div id="ppFormAlert" class="alert d-none" role="alert"></div>

                    <form id="ppProofForm" action="<?= $submitUrl ?>" method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="CSRFToken" value="<?= $csrfToken ?>">
                        <input type="hidden" name="bank_account_name" id="ppSelectedBank" value="<?= self::e($defaultBankName) ?>">

                        <div class="mb-3">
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

                        <div class="row g-3 mb-3">
                            <div class="col-sm-6">
                                <label class="form-label" for="ppTrx">Transaction ID (TRX / UTR) *</label>
                                <input class="form-control font-monospace" id="ppTrx" type="text" name="transaction_id" required maxlength="100" placeholder="e.g. 1928374652">
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label" for="ppSender">Sender Name or Mobile *</label>
                                <input class="form-control" id="ppSender" type="text" name="sender_name" required maxlength="150" placeholder="e.g. Ali or 03001234567">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="ppProof">Receipt Screenshot / PDF <?= $requireProof ? '*' : '(Optional)' ?></label>
                            <input class="form-control" id="ppProof" type="file" name="proof_image" <?= $requireProof ? 'required' : '' ?> accept="image/jpeg,image/png,image/webp,image/gif,application/pdf">
                            <div class="form-text">Max 5 MB. Accepted: JPG, PNG, WEBP, GIF, PDF.</div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="ppNote">Note (Optional)</label>
                            <input class="form-control" id="ppNote" type="text" name="customer_notes" maxlength="1000" placeholder="e.g. Paid half now">
                        </div>

                        <button type="submit" class="btn btn-primary w-100" id="ppSubmitBtn">Submit Payment Details</button>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Theme-aware QR Lightbox -->
<div class="pp-qr-modal d-none align-items-center justify-content-center p-3" id="ppQrModal" role="dialog" aria-modal="true">
    <div class="modal-dialog modal-sm w-100 m-0" style="max-width: 340px;">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="ppQrModalTitle">QR Code</h5>
                <button type="button" class="btn-close" id="ppQrModalClose" aria-label="Close"></button>
            </div>
            <div class="modal-body text-center">
                <div class="bg-white border rounded p-2 d-inline-block" id="ppQrModalBody"></div>
                <div class="small text-body-secondary mt-2">Scan with your mobile banking app.</div>
            </div>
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

    // Native Bootstrap accordion toggling (works even without bootstrap.Collapse JS)
    var items = root.querySelectorAll('.pp-acc');
    var bankInput = document.getElementById('ppSelectedBank');
    items.forEach(function (item) {
        var btn = item.querySelector('.accordion-button');
        var panel = item.querySelector('.accordion-collapse');
        if (!btn || !panel) return;
        btn.addEventListener('click', function () {
            var wasOpen = panel.classList.contains('show');
            items.forEach(function (other) {
                var ob = other.querySelector('.accordion-button');
                var op = other.querySelector('.accordion-collapse');
                if (ob) { ob.classList.add('collapsed'); ob.setAttribute('aria-expanded', 'false'); }
                if (op) op.classList.remove('show');
            });
            if (!wasOpen) {
                btn.classList.remove('collapsed');
                btn.setAttribute('aria-expanded', 'true');
                panel.classList.add('show');
                if (bankInput) bankInput.value = item.getAttribute('data-bank-name') || '';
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

    // QR lightbox modal
    var modal = document.getElementById('ppQrModal');
    var modalTitle = document.getElementById('ppQrModalTitle');
    var modalBody = document.getElementById('ppQrModalBody');
    var modalClose = document.getElementById('ppQrModalClose');

    function closeModal() {
        if (modal) { modal.classList.add('d-none'); modal.classList.remove('d-flex'); }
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
            modal.classList.remove('d-none');
            modal.classList.add('d-flex');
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
