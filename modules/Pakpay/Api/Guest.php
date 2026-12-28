<?php

declare(strict_types=1);

namespace Box\Mod\Pakpay\Api;

use Box\Mod\Invoice\InvoiceOperation;
use Box\Mod\Pakpay\Service;
use FOSSBilling\Core\Api\AbstractApi;
use FOSSBilling\Core\Exception\InformationException;

class Guest extends AbstractApi
{
    /**
     * Poll invoice payment verification status. Enforces FOSSBilling's invoice access control.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function status(array $data): array
    {
        $hash = (string) ($data['hash'] ?? '');
        if ($hash === '') {
            throw new InformationException('Invoice hash is required.');
        }

        /** @var Service $service */
        $service = $this->getService();
        $invoice = $service->findInvoiceByHash($hash);
        $service->authorizeInvoiceAccess($invoice, InvoiceOperation::READ);

        return $service->getInvoiceStatusSnapshot($invoice);
    }
}
