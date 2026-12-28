<?php

declare(strict_types=1);

namespace Box\Mod\Pakpay\Controller;

use Box\Mod\Invoice\InvoiceOperation;
use Box\Mod\Pakpay\Service;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\Http\App;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class Client implements InjectionAwareInterface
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

    public function register(App &$app): void
    {
        $app->post('/pakpay/submit/:hash', 'post_submit', ['hash' => '[a-fA-F0-9]{30,60}'], static::class);
        $app->get('/pakpay/status/:hash', 'get_status', ['hash' => '[a-fA-F0-9]{30,60}'], static::class);
        $app->get('/pakpay/qr/:id', 'get_qr', ['id' => '[0-9]+'], static::class);
    }

    /**
     * Handle customer payment proof submission (supports multipart file upload + partial payments).
     */
    public function post_submit(App $app, string $hash): Response
    {
        $request = $app->getRequest();
        /** @var Service $service */
        $service = $this->di['mod_service']('Pakpay');

        try {
            $service->validateCsrfToken($request);

            $invoice = $service->findInvoiceByHash($hash);
            $service->authorizeInvoiceAccess($invoice, InvoiceOperation::PAYMENT);

            $uploaded = $request->files->get('proof_image');
            $proofFile = $uploaded instanceof UploadedFile ? $uploaded : null;

            $tx = $service->submitProof($invoice, [
                'amount' => $request->request->get('amount', ''),
                'transaction_id' => $request->request->get('transaction_id', ''),
                'sender_name' => $request->request->get('sender_name', ''),
                'sender_account' => $request->request->get('sender_account', ''),
                'bank_account_name' => $request->request->get('bank_account_name', ''),
                'customer_notes' => $request->request->get('customer_notes', ''),
            ], $proofFile);

            return new JsonResponse([
                'success' => true,
                'message' => 'Payment proof submitted! Status updated to Pending Verification.',
                'transaction' => [
                    'id' => $tx['id'],
                    'amount' => $tx['amount'],
                    'currency' => $tx['currency'],
                    'transaction_id' => $tx['transaction_id'],
                    'status' => $tx['status'],
                    'status_label' => $tx['status_label'],
                ],
            ]);
        } catch (InformationException $e) {
            $code = (int) $e->getCode();
            $status = ($code === 403 || $code === 404) ? $code : 422;

            return new JsonResponse(['success' => false, 'message' => $e->getMessage()], $status);
        } catch (\Throwable) {
            return new JsonResponse(['success' => false, 'message' => 'Unable to submit payment proof right now. Please try again.'], 500);
        }
    }

    /**
     * Real-time status polling endpoint for customer checkout.
     */
    public function get_status(App $app, string $hash): Response
    {
        /** @var Service $service */
        $service = $this->di['mod_service']('Pakpay');

        try {
            $invoice = $service->findInvoiceByHash($hash);
            $service->authorizeInvoiceAccess($invoice, InvoiceOperation::READ);

            return new JsonResponse($service->getInvoiceStatusSnapshot($invoice));
        } catch (InformationException $e) {
            $code = (int) $e->getCode();
            $status = ($code === 403 || $code === 404) ? $code : 400;

            return new JsonResponse(['success' => false, 'message' => $e->getMessage()], $status);
        }
    }

    /**
     * Stream an uploaded static QR image for active bank accounts (or admins previewing inactive ones).
     */
    public function get_qr(App $app, string $id): Response
    {
        /** @var Service $service */
        $service = $this->di['mod_service']('Pakpay');
        $account = $service->getAccount((int) $id);
        if ($account === null || $account['qr_image_file'] === '') {
            return new Response('QR image not found.', 404);
        }

        if (!$account['is_active'] && !$this->di['auth']->isAdminLoggedIn()) {
            return new Response('QR image not available.', 404);
        }

        $filePath = $service->resolveStoredFile('qrcodes', (string) $account['qr_image_file']);
        if ($filePath === null) {
            return new Response('QR image file missing.', 404);
        }

        $mime = $service->detectRealMime($filePath) ?? 'image/png';
        if (!str_starts_with($mime, 'image/')) {
            return new Response('Invalid QR image.', 404);
        }

        $response = new BinaryFileResponse($filePath);
        $response->headers->set('Content-Type', $mime);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'public, max-age=3600');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, basename($filePath));

        return $response;
    }
}
