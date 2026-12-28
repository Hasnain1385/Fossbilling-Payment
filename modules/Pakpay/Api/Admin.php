<?php

declare(strict_types=1);

namespace Box\Mod\Pakpay\Api;

use Box\Mod\Pakpay\Service;
use FOSSBilling\Api\AbstractApi;
use FOSSBilling\InformationException;

class Admin extends AbstractApi
{
    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function metrics(array $data = []): array
    {
        $this->checkPermissions('pakpay', 'view');

        /** @var Service $service */
        $service = $this->getService();

        return $service->getMetrics();
    }

    /**
     * @param array<string, mixed> $data
     * @return array<int, array<string, mixed>>
     */
    public function account_list(array $data = []): array
    {
        $this->checkPermissions('pakpay', 'view');

        /** @var Service $service */
        $service = $this->getService();

        return $service->getAccounts(false);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function account_get(array $data): array
    {
        $this->checkPermissions('pakpay', 'view');

        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            throw new InformationException('Account ID is required.');
        }

        /** @var Service $service */
        $service = $this->getService();
        $account = $service->getAccount($id);
        if ($account === null) {
            throw new InformationException('Bank account not found.', [], 404);
        }

        return $account;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function account_toggle(array $data): array
    {
        $this->checkPermissions('pakpay', 'manage');

        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            throw new InformationException('Account ID is required.');
        }

        /** @var Service $service */
        $service = $this->getService();

        return $service->toggleAccount($id);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function account_delete(array $data): bool
    {
        $this->checkPermissions('pakpay', 'manage');

        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            throw new InformationException('Account ID is required.');
        }

        /** @var Service $service */
        $service = $this->getService();

        return $service->deleteAccount($id);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function transaction_list(array $data = []): array
    {
        $this->checkPermissions('pakpay', 'view');

        /** @var Service $service */
        $service = $this->getService();
        $limit = isset($data['limit']) ? (int) $data['limit'] : 100;

        return [
            'transactions' => $service->getTransactions($data, $limit),
            'metrics' => $service->getMetrics(),
            'synced_at' => gmdate('H:i:s'),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function transaction_get(array $data): array
    {
        $this->checkPermissions('pakpay', 'view');

        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            throw new InformationException('Transaction ID is required.');
        }

        /** @var Service $service */
        $service = $this->getService();
        $tx = $service->getTransaction($id);
        if ($tx === null) {
            throw new InformationException('Transaction not found.', [], 404);
        }

        return $tx;
    }

    /**
     * Approve a payment proof (full, partial, or downgrade-adjusted).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function transaction_approve(array $data): array
    {
        $this->checkPermissions('pakpay', 'manage');

        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            throw new InformationException('Transaction ID is required.');
        }

        $approvedAmount = null;
        if (isset($data['approved_amount']) && $data['approved_amount'] !== '' && $data['approved_amount'] !== null) {
            if (!is_numeric($data['approved_amount'])) {
                throw new InformationException('Approved amount must be a valid number.');
            }
            $approvedAmount = (float) $data['approved_amount'];
        }

        $adminNote = isset($data['admin_notes']) ? (string) $data['admin_notes'] : null;
        $identity = $this->getIdentity();
        $adminId = ($identity !== null && isset($identity->id)) ? (int) $identity->id : null;

        /** @var Service $service */
        $service = $this->getService();

        return $service->approveTransaction($id, $adminId, $approvedAmount, $adminNote);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function transaction_decline(array $data): array
    {
        $this->checkPermissions('pakpay', 'manage');

        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            throw new InformationException('Transaction ID is required.');
        }

        $reason = isset($data['reason']) ? (string) $data['reason'] : null;
        $identity = $this->getIdentity();
        $adminId = ($identity !== null && isset($identity->id)) ? (int) $identity->id : null;

        /** @var Service $service */
        $service = $this->getService();

        return $service->declineTransaction($id, $reason, $adminId);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function transaction_flag(array $data): array
    {
        $this->checkPermissions('pakpay', 'manage');

        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            throw new InformationException('Transaction ID is required.');
        }

        $note = isset($data['note']) ? (string) $data['note'] : '';
        $identity = $this->getIdentity();
        $adminId = ($identity !== null && isset($identity->id)) ? (int) $identity->id : null;

        /** @var Service $service */
        $service = $this->getService();

        return $service->flagTransaction($id, $note, $adminId);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function settings_get(array $data = []): array
    {
        $this->checkPermissions('pakpay', 'view');

        /** @var Service $service */
        $service = $this->getService();

        return $service->getSettingsPayload();
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function settings_save(array $data): array
    {
        $this->checkPermissions('pakpay', 'manage');

        /** @var Service $service */
        $service = $this->getService();

        return $service->saveGatewaySettings($data);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updates_check(array $data = []): array
    {
        $this->checkPermissions('pakpay', 'manage');

        /** @var Service $service */
        $service = $this->getService();

        return $service->checkUpdates();
    }

    /**
     * @param array<string, mixed> $data
     * @return array{success: bool, message: string, output: ?string}
     */
    public function updates_apply(array $data = []): array
    {
        $this->checkPermissions('pakpay', 'manage');

        /** @var Service $service */
        $service = $this->getService();

        return $service->applyUpdate();
    }
}
