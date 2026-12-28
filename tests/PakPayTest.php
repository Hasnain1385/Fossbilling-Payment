<?php

declare(strict_types=1);

/**
 * Standalone Automated Verification Suite for PakPay (FOSSBilling 0.8.x).
 * Run: php tests/PakPayTest.php
 */

namespace FOSSBilling {
    interface InjectionAwareInterface
    {
        public function setDi(\Pimple\Container $di): void;
        public function getDi(): ?\Pimple\Container;
    }

    class InformationException extends \Exception
    {
        public function __construct(string $message = '', array $params = [], int $code = 0)
        {
            parent::__construct($message, $code);
        }
    }
}

namespace FOSSBilling\Api {
    class Proxy {}
}

namespace Box\Mod\Invoice {
    enum InvoiceOperation
    {
        case READ;
        case PAYMENT;
    }
}

namespace {
    class Model_Invoice
    {
        public const STATUS_UNPAID = 'unpaid';
        public const STATUS_PAID = 'paid';
        public const STATUS_CANCELED = 'canceled';
    }
    class Model_PayGateway {}
    class Model_Transaction
    {
        public const STATUS_RECEIVED = 'received';
        public const STATUS_PROCESSED = 'processed';
    }
    class Model_Client {}
}

namespace {
    if (!function_exists('__trans')) {
        function __trans(string $text): string { return $text; }
    }

    $root = dirname(__DIR__);
    require_once $root . '/modules/Pakpay/Services/QrCodeService.php';
    require_once $root . '/modules/Pakpay/Services/GithubUpdateService.php';
    require_once $root . '/modules/Pakpay/Services/CheckoutRenderer.php';
    require_once $root . '/modules/Pakpay/Service.php';
    require_once $root . '/library/Payment/Adapter/PakPay/PakPay.php';

    use Box\Mod\Pakpay\Service;
    use Box\Mod\Pakpay\Services\CheckoutRenderer;
    use Box\Mod\Pakpay\Services\GithubUpdateService;
    use Box\Mod\Pakpay\Services\QrCodeService;

    $passed = 0;
    $failed = 0;

    function assertTrue(bool $cond, string $label): void
    {
        global $passed, $failed;
        if ($cond) {
            echo "  [PASS] {$label}\n";
            $passed++;
        } else {
            echo "  [FAIL] {$label}\n";
            $failed++;
        }
    }

    function assertSame(mixed $expected, mixed $actual, string $label): void
    {
        $ok = $expected === $actual;
        assertTrue($ok, $label . ($ok ? '' : ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')'));
    }

    echo "=== PakPay for FOSSBilling 0.8.x Test Suite ===\n\n";

    // 1. Gateway adapter contract
    echo "1. Gateway Adapter Contract\n";
    assertTrue(\Payment_Adapter_PakPay::requiresManualApproval() === true, 'requiresManualApproval() returns true');
    $gwCfg = \Payment_Adapter_PakPay::getConfig();
    assertSame(true, $gwCfg['supports_one_time_payments'] ?? null, 'supports_one_time_payments enabled');
    assertSame(false, $gwCfg['supports_subscriptions'] ?? null, 'supports_subscriptions disabled');
    assertSame(false, $gwCfg['can_load_in_iframe'] ?? null, 'can_load_in_iframe disabled for clean checkout');
    assertTrue(isset($gwCfg['form']['gateway_title'], $gwCfg['form']['whatsapp_number'], $gwCfg['form']['discord_invite'], $gwCfg['form']['custom_notice'], $gwCfg['form']['require_proof_image'], $gwCfg['form']['github_repo']), 'all 6 config fields present');
    assertSame('radio', $gwCfg['form']['require_proof_image'][0] ?? null, 'require_proof_image uses radio (native FOSSBilling form type)');

    // 2. Module manifest
    echo "\n2. Module Manifest\n";
    $manifest = json_decode((string) file_get_contents($root . '/modules/Pakpay/manifest.json'), true);
    assertTrue(is_array($manifest), 'manifest.json is valid JSON');
    assertSame('pakpay', $manifest['id'] ?? null, 'manifest id is pakpay');
    assertSame('mod', $manifest['type'] ?? null, 'manifest type is mod (FOSSBilling 0.8.9)');
    assertSame('1.0.8', $manifest['version'] ?? null, 'manifest version is 1.0.8');
    assertSame('icon.svg', $manifest['icon_url'] ?? null, 'manifest icon_url is local icon.svg');

    // 3. QR Code Service
    echo "\n3. QrCodeService\n";
    $staticQr = QrCodeService::generate('upi://pay?pa=test@bank', 500, 42, 'https://example.com/qr.png');
    assertTrue($staticQr['is_image'] === true, 'static QR image takes priority');
    assertSame('https://example.com/qr.png', $staticQr['qr_src'], 'static QR URL preserved');
    assertSame(false, $staticQr['needs_client_qr'], 'static QR does not need client JS');

    $dynamicQr = QrCodeService::generate('PAY:{invoice_id}:{amount}', 1250.5, 99, null);
    assertSame('PAY:99:1250.50', $dynamicQr['payload'], 'dynamic QR substitutes {invoice_id} and {amount}');
    assertTrue($dynamicQr['needs_client_qr'] === true || $dynamicQr['qr_src'] !== '', 'dynamic QR sets client fallback or server data URI');

    assertSame('', QrCodeService::formatImageUrl('javascript:alert(1)'), 'blocks javascript: URI');
    assertSame('', QrCodeService::formatImageUrl('data:text/html;base64,PHNjcmlwdD4='), 'blocks data:text/html URI');
    assertSame('', QrCodeService::formatImageUrl('//evil.example/a.png'), 'blocks protocol-relative URL');
    assertSame('', QrCodeService::formatImageUrl('/storage/../config.php'), 'blocks path traversal');
    assertSame('/pakpay/qr/5', QrCodeService::formatImageUrl('pakpay/qr/5'), 'normalizes safe local path');
    assertSame('https://cdn.example.com/qr.png', QrCodeService::formatImageUrl('https://cdn.example.com/qr.png'), 'allows https URL');
    assertSame('upi://pay?pa=shop%40ok&pn=MyShop&cu=PKR&am=500.00&tn=INV-12', QrCodeService::buildUpiPayload('shop@ok', 'MyShop', 500, 12, 'PKR'), 'builds UPI payload');
    assertTrue(str_contains(QrCodeService::buildSepaPayload('DE89 3704', 'COBADEFF', 'Shop', 19.99, 7), 'EUR19.99'), 'builds SEPA payload');

    // 4. Sanitization Helpers
    echo "\n4. Service Sanitization & Status Labels\n";
    assertSame('Hello World', Service::cleanText('<b>Hello</b> World', 50), 'cleanText strips HTML tags');
    assertSame('PKR', Service::sanitizeCurrency('pkr'), 'sanitizeCurrency uppercases PKR');
    assertSame('PKR', Service::sanitizeCurrency('1234567890123'), 'sanitizeCurrency defaults invalid code to PKR');
    assertSame(null, Service::sanitizeSafeHttpUrl('javascript:void(0)'), 'sanitizeSafeHttpUrl rejects javascript:');
    assertSame('https://discord.gg/test', Service::sanitizeSafeHttpUrl('https://discord.gg/test'), 'sanitizeSafeHttpUrl allows https');
    assertSame('a\\%b\\_c\\\\d', Service::escapeLike('a%b_c\\d'), 'escapeLike escapes LIKE wildcards');
    assertSame('Verified (Partial)', Service::getStatusLabel('verified', true), 'partial verified status label');
    assertSame('Pending Verification', Service::getStatusLabel('pending_verification', false), 'pending status label');
    assertSame('Action Required', Service::getStatusLabel('flagged', false), 'flagged status label');
    assertSame('pending_verification', Service::resolveInvoiceStatus('unpaid', 1), 'unpaid invoice switches to pending_verification when proof submitted');
    assertSame('unpaid', Service::resolveInvoiceStatus('pending_verification', 0), 'pending_verification invoice reverts to unpaid when no pending proofs remain');
    assertSame('pending_verification', Service::resolveInvoiceStatus('pending_verification', 1), 'pending_verification stays while another proof is pending');
    assertSame('paid', Service::resolveInvoiceStatus('paid', 1), 'paid invoice status is never overwritten');
    assertSame('canceled', Service::resolveInvoiceStatus('canceled', 1), 'canceled invoice status is never overwritten');
    assertSame('refunded', Service::resolveInvoiceStatus('refunded', 0), 'refunded invoice status is never overwritten');

    // 5. GitHub Updater Security
    echo "\n5. GithubUpdateService Validation\n";
    assertSame('Hasnain1385/Fossbilling-Payment', GithubUpdateService::normalizeRepo('Hasnain1385/Fossbilling-Payment'), 'valid owner/repo accepted');
    assertSame('Hasnain1385/Fossbilling-Payment', GithubUpdateService::normalizeRepo('https://github.com/Hasnain1385/Fossbilling-Payment.git'), 'full GitHub URL normalized');
    assertSame(null, GithubUpdateService::normalizeRepo(''), 'empty repo returns null');
    assertSame(null, GithubUpdateService::normalizeRepo('https://evil.example/owner/repo'), 'non-GitHub host rejected');
    assertSame(null, GithubUpdateService::normalizeRepo('../etc/passwd'), 'traversal repo rejected');
    assertTrue(GithubUpdateService::isSafeZipEntry('repo-main/modules/Pakpay/Service.php') === true, 'normal zip entry allowed');
    assertTrue(GithubUpdateService::isSafeZipEntry('repo-main/../../evil.php') === false, 'Zip Slip traversal blocked');
    assertTrue(GithubUpdateService::isSafeZipEntry('/etc/passwd') === false, 'absolute unix path blocked');
    assertTrue(GithubUpdateService::isSafeZipEntry('C:\\Windows\\evil.php') === false, 'windows drive path blocked');
    assertTrue(GithubUpdateService::isSafeZipEntry("file\0.php") === false, 'null byte path blocked');

    // 6. Checkout Renderer (Escaping, Partial Payment & Pending Polling)
    echo "\n6. CheckoutRenderer Output & XSS Escaping\n";
    $html = CheckoutRenderer::render([
        'invoice_id' => 42,
        'invoice_nr' => 'INV-0042',
        'invoice_hash' => str_repeat('a', 32),
        'invoice_url' => '/invoice/' . str_repeat('a', 32),
        'submit_url' => '/pakpay/submit/' . str_repeat('a', 32),
        'status_url' => '/pakpay/status/' . str_repeat('a', 32),
        'qrcode_js_url' => '/library/Payment/Adapter/PakPay/qrcode.min.js',
        'csrf_token' => 'test-csrf-token',
        'breakdown' => [
            'invoice_total' => 5000.00,
            'already_paid' => 2000.00,
            'remaining_due' => 3000.00,
            'is_paid' => false,
            'is_canceled' => false,
            'currency' => 'PKR',
            'status' => 'unpaid',
        ],
        'accounts' => [
            [
                'id' => 1,
                'name' => 'Meezan <script>alert(1)</script>',
                'badge' => 'Raast',
                'account_title' => 'Test Title',
                'account_number' => 'PK00MEZN0000000000000001',
                'routing_code' => 'Meezan Bank',
                'instructions' => 'Use reference',
                'qr_src' => '',
                'needs_client_qr' => true,
                'resolved_qr_payload' => 'raast://test/3000.00',
            ],
        ],
        'transactions' => [
            [
                'id' => 10,
                'amount' => 2000.00,
                'currency' => 'PKR',
                'transaction_id' => 'TRX-PARTIAL-1',
                'is_verified' => true,
                'is_pending' => false,
                'is_declined' => false,
                'is_flagged' => false,
                'is_partial' => true,
                'status_label' => 'Verified (Partial)',
                'admin_notes' => 'Partial confirmed',
                'decline_reason' => '',
            ],
        ],
        'pending_transactions' => [],
        'pending_sum' => 0.0,
        'gateway_title' => 'PakPay Checkout',
        'custom_notice' => 'Send exact amount',
        'require_proof_image' => true,
        'whatsapp_pre_url' => 'https://wa.me/923001234567?text=Hi',
        'whatsapp_post_url' => 'https://wa.me/923001234567?text=Paid',
        'discord_url' => 'https://discord.gg/test',
    ]);

    assertTrue(!str_contains($html, '<script>alert(1)</script>'), 'XSS payload in account name is escaped');
    assertTrue(str_contains($html, '3,000.00'), 'remaining balance displayed');
    assertTrue(str_contains($html, '2,000.00'), 'already paid amount displayed');
    assertTrue(str_contains($html, 'Verified (Partial)'), 'partial payment history badge displayed');
    assertTrue(str_contains($html, 'Chat on WhatsApp'), 'pre-pay WhatsApp button displayed');
    assertTrue(str_contains($html, 'Join Discord'), 'Discord button displayed');
    assertTrue(str_contains($html, 'qrcode.min.js'), 'local qrcode.min.js included when dynamic payload needs client rendering');
    assertTrue(str_contains($html, 'name="CSRFToken" value="test-csrf-token"'), 'CSRF token hidden field present');

    $paidHtml = CheckoutRenderer::render([
        'invoice_id' => 42,
        'invoice_nr' => '42',
        'invoice_url' => '/invoice/abc',
        'breakdown' => [
            'invoice_total' => 1000.00,
            'already_paid' => 1000.00,
            'remaining_due' => 0.00,
            'is_paid' => true,
            'is_canceled' => false,
            'currency' => 'PKR',
            'status' => 'paid',
        ],
        'accounts' => [],
        'transactions' => [],
        'pending_transactions' => [],
    ]);
    assertTrue(str_contains($paidHtml, 'Payment Verified'), 'paid state shows Payment Verified card');
    assertTrue(!str_contains($paidHtml, 'id="ppProofForm"'), 'paid state hides proof submission form');

    // 7. Bundle check
    echo "\n7. Bundled Assets\n";
    assertTrue(is_file($root . '/library/Payment/Adapter/PakPay/logo.png'), 'gateway logo.png exists');
    assertTrue(is_file($root . '/library/Payment/Adapter/PakPay/qrcode.min.js'), 'local qrcode.min.js exists');
    assertTrue(is_file($root . '/modules/Pakpay/icon.svg'), 'module icon.svg exists');
    $iconSvg = (string) file_get_contents($root . '/modules/Pakpay/icon.svg');
    assertTrue(str_contains($iconSvg, 'viewBox="0 0 24 24"') && !preg_match('/\b(width|height)="\d{2,}"/', $iconSvg), 'module icon.svg scales cleanly inside 24x24 container');
    assertTrue(is_file($root . '/modules/Pakpay/templates/admin/mod_pakpay_index.html.twig'), 'admin Twig template exists');
    $settingsTpl = (string) file_get_contents($root . '/modules/Pakpay/templates/admin/mod_pakpay_settings.html.twig');
    assertTrue(!str_contains($settingsTpl, '|alink'), 'settings template uses FOSSBilling 0.8.9 |url filter instead of removed |alink');

    echo "\n=== Results: {$passed} passed, {$failed} failed ===\n";
    exit($failed > 0 ? 1 : 0);
}
