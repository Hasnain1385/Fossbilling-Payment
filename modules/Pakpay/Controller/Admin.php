<?php

declare(strict_types=1);

namespace Box\Mod\Pakpay\Controller;

use Box\Mod\Pakpay\Service;
use FOSSBilling\InformationException;
use FOSSBilling\InjectionAwareInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class Admin implements InjectionAwareInterface
{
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
     * Register PakPay link directly under Invoices in FOSSBilling admin sidebar.
     *
     * @return array<string, mixed>
     */
    public function fetchNavigation(): array
    {
        return [
            'subpages' => [
                [
                    'location' => 'invoice',
                    'label' => __trans('PakPay'),
                    'uri' => $this->di['url']->adminLink('pakpay'),
                    'index' => 450,
                    'class' => '',
                ],
            ],
        ];
    }

    public function register(\Box_App &$app): void
    {
        $app->get('/pakpay', 'get_index', [], static::class);
        $app->get('/pakpay/', 'get_index', [], static::class);
        $app->get('/pakpay/index', 'get_index', [], static::class);
        $app->get('/extension/settings/pakpay', 'get_extension_settings', [], static::class);
        $app->get('/pakpay/receipt/:id', 'get_receipt', ['id' => '[0-9]+'], static::class);
        $app->post('/pakpay/account/save', 'post_account_save', [], static::class);
    }

    /**
     * Redirect Extensions -> Overview gear link (/admin/extension/settings/pakpay)
     * directly to the unified PakPay hub (/admin/pakpay?tab=settings).
     */
    public function get_extension_settings(\Box_App $app): Response
    {
        $this->di['is_admin_logged'];

        return $app->redirect('pakpay?tab=settings');
    }

    public function get_index(\Box_App $app): string
    {
        $this->di['is_admin_logged'];
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('pakpay', 'view');

        /** @var Service $service */
        $service = $this->di['mod_service']('Pakpay');
        $service->ensureTablesExist();

        $tab = (string) $app->getRequest()->query->get('tab', 'transactions');
        if (!in_array($tab, ['transactions', 'accounts', 'settings', 'updates'], true)) {
            $tab = 'transactions';
        }

        $status = (string) $app->getRequest()->query->get('status', 'all');
        $search = (string) $app->getRequest()->query->get('search', '');

        $settings = $service->getSettingsPayload();

        $transactions = $service->getTransactions(['status' => $status, 'search' => $search], 100);
        $accounts = $service->getAccounts(false);
        $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;

        return $app->render('mod_pakpay_index', [
            'tab' => $tab,
            'current_status' => $status,
            'current_status_json' => json_encode($status, $jsonFlags),
            'search' => $search,
            'version' => Service::VERSION,
            'metrics' => $service->getMetrics(),
            'transactions' => $transactions,
            'transactions_json' => json_encode($transactions, $jsonFlags),
            'accounts' => $accounts,
            'accounts_json' => json_encode($accounts, $jsonFlags),
            'settings' => $settings,
            'gateway_installed' => $settings['gateway_installed'],
            'gateway_enabled' => $settings['gateway_enabled'],
            'gateway_url' => $settings['gateway_url'],
            'github_repo' => $settings['github_repo'],
            'csrf_token' => $service->getOrCreateCsrfToken(),
            'save_account_url' => $this->di['url']->adminLink('pakpay/account/save'),
        ]);
    }

    /**
     * Save (create or update) a bank account with optional static QR image upload.
     */
    public function post_account_save(\Box_App $app): Response
    {
        $this->di['is_admin_logged'];
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('pakpay', 'manage');

        $request = $app->getRequest();
        /** @var Service $service */
        $service = $this->di['mod_service']('Pakpay');

        try {
            $service->validateCsrfToken($request);

            $id = (int) $request->request->get('id', 0);
            $data = [
                'name' => (string) $request->request->get('name', ''),
                'badge' => (string) $request->request->get('badge', ''),
                'account_title' => (string) $request->request->get('account_title', ''),
                'account_number' => (string) $request->request->get('account_number', ''),
                'routing_code' => (string) $request->request->get('routing_code', ''),
                'currency' => (string) $request->request->get('currency', 'PKR'),
                'qr_image_url' => (string) $request->request->get('qr_image_url', ''),
                'qr_payload' => (string) $request->request->get('qr_payload', ''),
                'instructions' => (string) $request->request->get('instructions', ''),
                'sort_order' => (int) $request->request->get('sort_order', 0),
                'is_active' => $request->request->get('is_active') !== '0' && $request->request->has('is_active'),
                'remove_qr_file' => $request->request->get('remove_qr_file') === '1',
            ];

            $uploaded = $request->files->get('qr_image_file');
            $qrFile = $uploaded instanceof UploadedFile ? $uploaded : null;

            if ($id > 0) {
                $account = $service->updateAccount($id, $data, $qrFile);
                $message = "Account '{$account['name']}' updated.";
            } else {
                $account = $service->createAccount($data, $qrFile);
                $message = "Account '{$account['name']}' added.";
            }

            return new JsonResponse([
                'success' => true,
                'message' => $message,
                'account' => $account,
            ]);
        } catch (InformationException $e) {
            return new JsonResponse(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable) {
            return new JsonResponse(['success' => false, 'message' => 'Failed to save bank account.'], 500);
        }
    }

    /**
     * Securely stream or download an uploaded payment receipt for authenticated admins only.
     */
    public function get_receipt(\Box_App $app, string $id): Response
    {
        $this->di['is_admin_logged'];
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('pakpay', 'view');

        /** @var Service $service */
        $service = $this->di['mod_service']('Pakpay');
        $tx = $service->getTransaction((int) $id);
        if ($tx === null || $tx['proof_image'] === '') {
            return new Response('Receipt not found.', 404);
        }

        $filePath = $service->resolveStoredFile('proofs', (string) $tx['proof_image']);
        if ($filePath === null) {
            return new Response('Receipt file missing on server.', 404);
        }

        $mime = $service->detectRealMime($filePath) ?? 'application/octet-stream';
        $filename = basename($filePath);
        $download = $app->getRequest()->query->getBoolean('download', false);

        $response = new BinaryFileResponse($filePath);
        $response->headers->set('Content-Type', $mime);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "sandbox; default-src 'none'; img-src 'self'; style-src 'unsafe-inline'");
        $response->headers->set('Cache-Control', 'private, max-age=300');
        $response->setContentDisposition(
            $download ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE,
            $filename
        );

        return $response;
    }
}
