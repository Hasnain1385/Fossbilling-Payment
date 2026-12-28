<?php

declare(strict_types=1);

namespace Box\Mod\Pakpay\Services;

class QrCodeService
{
    /**
     * Resolve QR source for a bank account.
     * Priority:
     *   1. Static scanned QR image (uploaded or safe URL)
     *   2. Server-side QR library (chillerlan/php-qrcode or endroid/qr-code) if installed
     *   3. Client-side offline SVG rendering flag via bundled qrcode.min.js
     *
     * @return array{qr_src: string, payload: string, is_image: bool, needs_client_qr: bool}
     */
    public static function generate(
        ?string $payload,
        float|int|string|null $amount = null,
        string|int|null $invoiceId = null,
        ?string $staticImageUrl = null
    ): array {
        // 1. Merchant's static scanned QR image takes top priority
        if ($staticImageUrl !== null && trim($staticImageUrl) !== '') {
            $formatted = self::formatImageUrl($staticImageUrl);
            if ($formatted !== '') {
                return [
                    'qr_src' => $formatted,
                    'payload' => $payload ?? '',
                    'is_image' => true,
                    'needs_client_qr' => false,
                ];
            }
        }

        // 2. Dynamic QR from custom payload
        if ($payload !== null && trim($payload) !== '') {
            $finalPayload = self::preparePayload($payload, $amount, $invoiceId);
            if ($finalPayload === '') {
                return [
                    'qr_src' => '',
                    'payload' => '',
                    'is_image' => false,
                    'needs_client_qr' => false,
                ];
            }

            try {
                if (class_exists(\chillerlan\QRCode\QRCode::class) && class_exists(\chillerlan\QRCode\QROptions::class)) {
                    $options = new \chillerlan\QRCode\QROptions([
                        'outputBase64' => true,
                        'scale' => 6,
                    ]);
                    $dataUri = (new \chillerlan\QRCode\QRCode($options))->render($finalPayload);

                    return [
                        'qr_src' => (string) $dataUri,
                        'payload' => $finalPayload,
                        'is_image' => false,
                        'needs_client_qr' => false,
                    ];
                }

                if (class_exists(\Endroid\QrCode\QrCode::class) && class_exists(\Endroid\QrCode\Writer\SvgWriter::class)) {
                    $writer = new \Endroid\QrCode\Writer\SvgWriter();
                    $qrCode = \Endroid\QrCode\QrCode::create($finalPayload);
                    $result = $writer->write($qrCode);

                    return [
                        'qr_src' => (string) $result->getDataUri(),
                        'payload' => $finalPayload,
                        'is_image' => false,
                        'needs_client_qr' => false,
                    ];
                }
            } catch (\Throwable) {
                // Fall back to client-side rendering
            }

            return [
                'qr_src' => '',
                'payload' => $finalPayload,
                'is_image' => false,
                'needs_client_qr' => true,
            ];
        }

        return [
            'qr_src' => '',
            'payload' => '',
            'is_image' => false,
            'needs_client_qr' => false,
        ];
    }

    /**
     * Replace dynamic placeholders ({amount}, {invoice_id}, {invoice_number}) in QR payloads.
     */
    public static function preparePayload(string $raw, float|int|string|null $amount = null, string|int|null $invoiceId = null): string
    {
        $safeAmount = is_numeric($amount) ? number_format(max(0.0, (float) $amount), 2, '.', '') : '0.00';
        $safeInvoiceId = is_numeric($invoiceId)
            ? (string) (int) $invoiceId
            : (string) preg_replace('/[^A-Za-z0-9\-_]/', '', (string) ($invoiceId ?? ''));

        $payload = str_replace(
            ['{amount}', '{invoice_id}', '{invoice_number}'],
            [$safeAmount, $safeInvoiceId, $safeInvoiceId],
            $raw
        );

        return trim($payload);
    }

    /**
     * Validate and normalize QR image URLs.
     * Allows only http/https URLs, base64 raster image data URIs, or traversal-free local absolute paths.
     */
    public static function formatImageUrl(string $path): string
    {
        $path = trim($path);
        if ($path === '' || str_contains($path, '..') || str_contains($path, "\0") || str_contains($path, '\\')) {
            return '';
        }

        if (preg_match('#^https?://#i', $path)) {
            return filter_var($path, FILTER_VALIDATE_URL) !== false ? $path : '';
        }

        if (preg_match('#^data:image/(png|jpeg|jpg|gif|webp);base64,[A-Za-z0-9+/=]+$#i', $path)) {
            return $path;
        }

        // Reject any other scheme (javascript:, vbscript:, data:text/html, file:, etc.)
        if (preg_match('#^[a-z][a-z0-9+\-.]*:#i', $path)) {
            return '';
        }

        // Reject protocol-relative URLs (//evil.example/x.png)
        if (str_starts_with($path, '//')) {
            return '';
        }

        return '/' . ltrim($path, '/');
    }

    /**
     * Build standard UPI payment URI.
     */
    public static function buildUpiPayload(
        string $upiId,
        string $name,
        float|int|string|null $amount = null,
        string|int|null $invoiceId = null,
        string $currency = 'PKR'
    ): string {
        $params = [
            'pa' => $upiId,
            'pn' => $name,
            'cu' => strtoupper($currency),
        ];

        if ($amount !== null && is_numeric($amount) && (float) $amount > 0) {
            $params['am'] = number_format((float) $amount, 2, '.', '');
        }

        if ($invoiceId !== null && $invoiceId !== '') {
            $params['tn'] = 'INV-' . $invoiceId;
        }

        return 'upi://pay?' . http_build_query($params);
    }

    /**
     * Build standard European EPC QR payload for SEPA credit transfers.
     */
    public static function buildSepaPayload(
        string $iban,
        string $bic,
        string $name,
        float|int|string|null $amount = null,
        string|int|null $invoiceId = null
    ): string {
        $cleanIban = (string) preg_replace('/\s+/', '', strtoupper($iban));
        $cleanBic = (string) preg_replace('/\s+/', '', strtoupper($bic));
        $cleanAmount = ($amount !== null && is_numeric($amount) && (float) $amount > 0)
            ? 'EUR' . number_format((float) $amount, 2, '.', '')
            : '';
        $ref = ($invoiceId !== null && $invoiceId !== '') ? 'INV-' . $invoiceId : 'INVOICE';

        return "BCD\n002\n1\nSCT\n{$cleanBic}\n{$name}\n{$cleanIban}\n{$cleanAmount}\n\n{$ref}";
    }
}
