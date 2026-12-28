<?php

declare(strict_types=1);

/**
 * PakPay - Multi-Bank Transfer, Mobile Wallet & QR Payment Gateway for FOSSBilling 0.8.x.
 *
 * Place at: library/Payment/Adapter/PakPay/PakPay.php
 */
class Payment_Adapter_PakPay
{
    public const VERSION = '1.0.0';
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
     *
     * @return array<string, mixed>
     */
    public static function getConfig(): array
    {
        return [
            'can_load_in_iframe' => false,
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => 'Accept Pakistani bank & mobile wallet payments (Raast, Meezan, Easypaisa, JazzCash, SadaPay, NayaPay) with scanned static QR codes, partial payment & downgrade support, WhatsApp/Discord support buttons, and manual admin verification.',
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
     * @throws Payment_Exception
     */
    public function getHtml(\FOSSBilling\Core\Api\Proxy $api_admin, int $invoice_id, bool $subscription): string
    {
        if (!$this->di instanceof \Pimple\Container) {
            throw new Payment_Exception('Payment adapter dependency container is not initialized.');
        }

        $invoice = $this->di['em']->getRepository(\Box\Mod\Invoice\Entity\Invoice::class)->find($invoice_id);
        if (!$invoice instanceof \Box\Mod\Invoice\Entity\Invoice) {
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
     * Support approving an offline transaction from FOSSBilling's native Admin -> Transactions view.
     *
     * @throws Payment_Exception
     */
    public function approveTransaction(\FOSSBilling\Core\Api\Proxy $api_admin, int $id, int $gateway_id): bool
    {
        if (!$this->di instanceof \Pimple\Container) {
            throw new Payment_Exception('Payment adapter dependency container is not initialized.');
        }

        $tx = $this->di['em']->getRepository(\Box\Mod\Invoice\Entity\Transaction::class)->find($id);
        if (!$tx instanceof \Box\Mod\Invoice\Entity\Transaction) {
            throw new Payment_Exception('Transaction not found.', [], 7010);
        }

        $gateway = $tx->getGateway();
        if (!$gateway instanceof \Box\Mod\Invoice\Entity\PayGateway) {
            throw new Payment_Exception('Transaction is not linked to a payment gateway.', [], 7011);
        }

        $approved = (bool) $this->di['mod_service']('Invoice')->approveOfflineTransaction($tx);

        if ($approved && $tx->getInvoice() !== null && $tx->getTxnId() !== null) {
            try {
                /** @var \Box\Mod\Pakpay\Service $pakpayService */
                $pakpayService = $this->di['mod_service']('Pakpay');
                $pakpayService->markMatchingTransactionVerified(
                    (int) $tx->getInvoice()->getId(),
                    (string) $tx->getTxnId()
                );
            } catch (\Throwable) {
                // Non-fatal sync: core invoice approval already committed.
            }
        }

        return $approved;
    }
}
