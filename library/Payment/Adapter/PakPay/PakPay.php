<?php

declare(strict_types=1);

/**
 * PakPay - Multi-Bank Transfer, Mobile Wallet & QR Payment Gateway for FOSSBilling 0.8.x.
 *
 * Place at: library/Payment/Adapter/PakPay/PakPay.php
 */
class Payment_Adapter_PakPay
{
    public const VERSION = '1.0.8';
    public const GATEWAY_CODE = 'PakPay';

    protected ?\Pimple\Container $di = null;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private $config = [])
    {
        if (!is_array($this->config)) {
            $this->config = [];
        }
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    /**
     * Offline/manual verification gateway: payment proof requires explicit admin approval.
     */
    public static function requiresManualApproval(): bool
    {
        return true;
    }

    /**
     * Gateway configuration schema rendered in FOSSBilling Admin -> System -> Payment Gateways.
     * Note: Bank accounts and QR codes are managed under Invoices -> PakPay -> Bank Accounts.
     *
     * @return array<string, mixed>
     */
    public static function getConfig(): array
    {
        return [
            'can_load_in_iframe' => false,
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => 'Accept Pakistani bank & mobile wallet payments (Raast, Meezan, Easypaisa, JazzCash, SadaPay, NayaPay) with scanned static QR codes, partial payment & downgrade support, WhatsApp/Discord support buttons, and manual admin verification.<br><strong>Where to add bank accounts:</strong> Activate the <strong>PakPay</strong> module under <strong>Extensions &rarr; Overview</strong>, then open <strong>Invoices &rarr; PakPay &rarr; Bank Accounts</strong>.',
            'logo' => [
                'logo' => 'logo.png',
                'height' => '50px',
                'width' => '50px',
            ],
            'form' => [
                'gateway_title' => [
                    'text', [
                        'label' => 'Gateway Display Name',
                        'description' => 'Title shown to customers during checkout (default: Bank Transfer / Mobile Wallet & QR).',
                        'required' => false,
                    ],
                ],
                'whatsapp_number' => [
                    'text', [
                        'label' => 'Support WhatsApp Number',
                        'description' => 'Official WhatsApp number with country code (e.g. +923001234567). Buttons stay hidden if empty.',
                        'required' => false,
                    ],
                ],
                'discord_invite' => [
                    'text', [
                        'label' => 'Discord Server Invite Link',
                        'description' => 'Invite URL for support/ticket channel (e.g. https://discord.gg/yourserver). Hidden if empty.',
                        'required' => false,
                    ],
                ],
                'custom_notice' => [
                    'textarea', [
                        'label' => 'Checkout Payment Notice',
                        'description' => 'Short guidance displayed above the bank accounts.',
                        'required' => false,
                    ],
                ],
                'require_proof_image' => [
                    'radio', [
                        'label' => 'Require Screenshot Receipt Upload',
                        'description' => 'Require customers to attach a payment receipt alongside their Transaction ID (TRX/UTR).',
                        'multiOptions' => [
                            '1' => 'Yes — Require receipt upload',
                            '0' => 'No — Optional',
                        ],
                        'required' => false,
                    ],
                ],
                'github_repo' => [
                    'text', [
                        'label' => 'GitHub Repository (Updates)',
                        'description' => 'Optional owner/repo slug for in-place updates (e.g. Hasnain1385/Fossbilling-Payment).',
                        'required' => false,
                    ],
                ],
            ],
        ];
    }

    /**
     * Render minimal interactive checkout HTML inside FOSSBilling invoice payment page.
     *
     * Accepts both FOSSBilling\Api\Proxy (0.8.x stable) and FOSSBilling\Core\Api\Proxy (future main).
     *
     * @throws Payment_Exception
     */
    public function getHtml($api_admin, int $invoice_id, bool $subscription): string
    {
        if (!$this->di instanceof \Pimple\Container) {
            throw new Payment_Exception('Payment adapter dependency container is not initialized.');
        }

        $invoice = $this->di['db']->findOne('Invoice', 'id = ?', [$invoice_id]);
        if (!$invoice instanceof \Model_Invoice) {
            throw new Payment_Exception('Invoice not found.');
        }

        try {
            /** @var \Box\Mod\Pakpay\Service $pakpayService */
            $pakpayService = $this->di['mod_service']('Pakpay');
        } catch (\Throwable) {
            throw new Payment_Exception('PakPay module is not installed or activated. Please enable it under Extensions -> Overview.');
        }

        return $pakpayService->renderCheckoutHtml($invoice, $this->config);
    }

    /**
     * Manual payments must be approved by an administrator via Invoices -> PakPay.
     *
     * @throws Payment_Exception
     */
    public function processTransaction($api_admin, int $id, array $data, int $gateway_id): bool
    {
        throw new Payment_Exception('PakPay payments require manual administrator verification under Invoices -> PakPay.');
    }
}
