<?php

namespace App\Controllers\Api;

use CodeIgniter\RESTful\ResourceController;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

class CreditContractsController extends ResourceController
{
    protected $format = 'json';

    private BaseConnection $db;
    private ?array $authenticatedUser = null;

    private const VAT_RATE = 0.15;
    private const WITHHOLDING_RATE = 0.03;
    private const ROYALTY_RATE = 0.03;

    private const ATTACHMENT_DIRECTORY = 'file/credit_contract/attachments';
    private const PAYMENT_DIRECTORY = 'file/credit_contract/payment_evidence';
    private const WITHHOLDING_DIRECTORY = 'file/credit_contract/witholding';

    private const ALLOWED_ATTACHMENT_TYPES = [
        'CONTRACT',
        'PAYMENT',
        'WITHHOLDING',
    ];

    public function __construct()
    {
        $this->db = \Config\Database::connect();
    }

    /* ============================================================
     * AUTHENTICATION AND AUTHORIZATION
     * ============================================================ */

    private function authenticate(): ?ResponseInterface
    {
        $header = trim($this->request->getHeaderLine('Authorization'));

        if (!preg_match('/^Bearer\s+(.+)$/i', $header, $matches)) {
            return $this->failUnauthorized('A valid bearer token is required.');
        }

        $tokenHash = hash('sha256', trim($matches[1]));

        $session = $this->db->table('user_sessions')
            ->where('token_hash', $tokenHash)
            ->where('revoked_at', null)
            ->where('expires_at >', date('Y-m-d H:i:s'))
            ->get()
            ->getRowArray();

        if (!$session) {
            return $this->failUnauthorized('Your session is invalid or expired.');
        }

        $user = $this->db->table('users')
            ->where('id', $session['user_id'])
            ->get()
            ->getRowArray();

        if (
            !$user ||
            strtolower(trim((string) ($user['account_status'] ?? ''))) !== 'active'
        ) {
            return $this->failUnauthorized('This account is unavailable.');
        }

        $this->authenticatedUser = $user;

        $this->db->table('user_sessions')
            ->where('id', $session['id'])
            ->update(['last_used_at' => date('Y-m-d H:i:s')]);

        return null;
    }

    private function actorId(): string
    {
        return (string) ($this->authenticatedUser['id'] ?? '');
    }

    private function role(): string
    {
        return strtoupper(trim((string) ($this->authenticatedUser['role'] ?? '')));
    }

    private function isFinance(): bool
    {
        return in_array($this->role(), ['FINANCE', 'FINANCE_MANAGER'], true);
    }

    private function isSales(): bool
    {
        return in_array($this->role(), ['SALES', 'SALES_MANAGER'], true);
    }

    private function requireFinance(): ?ResponseInterface
    {
        return $this->isFinance()
            ? null
            : $this->failForbidden('Only Finance users can perform this action.');
    }

    private function requireSalesOrFinance(): ?ResponseInterface
    {
        return ($this->isSales() || $this->isFinance())
            ? null
            : $this->failForbidden('You are not authorized to perform this action.');
    }

    /* ============================================================
     * GENERAL HELPERS
     * ============================================================ */

    private function input(): array
    {
        $contentType = $this->request->getHeaderLine('Content-Type');

        if (
            stripos($contentType, 'multipart/form-data') !== false ||
            stripos($contentType, 'application/x-www-form-urlencoded') !== false
        ) {
            return $this->request->getPost() ?? [];
        }

        $rawBody = $this->request->getBody();

        if ($rawBody === '' || $rawBody === null) {
            return $this->request->getPost() ?? [];
        }

        try {
            $data = $this->request->getJSON(true);

            if (is_array($data)) {
                return $data;
            }
        } catch (\CodeIgniter\HTTP\Exceptions\HTTPException $e) {
            log_message('warning', 'Invalid JSON request body: {message}', [
                'message' => $e->getMessage(),
            ]);
        }

        $postData = $this->request->getPost();

        return is_array($postData) ? $postData : [];
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    private function validUuid($value): bool
    {
        return is_string($value) && preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $value
        ) === 1;
    }

    private function amount($value): ?float
    {
        if (!is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        if (!is_finite($number) || $number < 0) {
            return null;
        }

        return round($number, 2);
    }

    private function toDate($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $timestamp = (int) $value;

            if ($timestamp > 9999999999) {
                $timestamp = (int) floor($timestamp / 1000);
            }

            try {
                $date = new \DateTime('@' . $timestamp);
                $date->setTimezone(new \DateTimeZone(date_default_timezone_get()));

                return $date->format('Y-m-d');
            } catch (\Throwable $e) {
                return null;
            }
        }

        if (is_string($value)) {
            $value = trim($value);

            $date = \DateTime::createFromFormat('!Y-m-d', $value);

            return $date && $date->format('Y-m-d') === $value
                ? $value
                : null;
        }

        return null;
    }

    private function jsonValue($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }

        return is_array($value) ? $value : [];
    }

    private function logError(string $message, Throwable $e): void
    {
        log_message('error', $message . ': ' . $e->getMessage());
    }

    /* ============================================================
     * CREDIT CONTRACT ATTACHMENT HELPERS
     *
     * credit_contract_attachments is the primary attachment storage.
     *
     * For PAYMENT and WITHHOLDING evidence, the same UUID is also
     * inserted into attachments. This compatibility record is
     * required by the existing Sales Invoice foreign keys.
     * Both records point to the same physical file.
     * ============================================================ */

    private function attachmentDetails(
        $contractId,
        $id,
        ?string $expectedType = null
    ): ?array {
        if (!$this->validUuid($contractId) || !$this->validUuid($id)) {
            return null;
        }

        $builder = $this->db->table('credit_contract_attachments')
            ->select('id, contract_id, attachment_type, file_name, file_path, mime_type, file_size')
            ->where('id', $id)
            ->where('contract_id', $contractId);

        if ($expectedType !== null) {
            $builder->where('attachment_type', $expectedType);
        }

        $row = $builder->get()->getRowArray();

        if (!$row) {
            return null;
        }

        return [
            'id' => $row['id'],
            'fileName' => $row['file_name'],
            'fileUrl' => '/api/credit-contracts/' .
                $row['contract_id'] . '/attachments/' . $row['id'],
            'mimeType' => $row['mime_type'],
            'fileSize' => $row['file_size'] !== null
                ? (int) $row['file_size']
                : null,
            'attachmentType' => $row['attachment_type'],
        ];
    }

    private function attachmentId(
        string $contractId,
        $evidence,
        string $expectedType
    ): ?string {
        if (
            !is_array($evidence) ||
            !$this->validUuid($evidence['id'] ?? null) ||
            !in_array($expectedType, self::ALLOWED_ATTACHMENT_TYPES, true)
        ) {
            return null;
        }

        $exists = $this->db->table('credit_contract_attachments')
            ->where('id', $evidence['id'])
            ->where('contract_id', $contractId)
            ->where('attachment_type', $expectedType)
            ->countAllResults();

        return $exists > 0 ? $evidence['id'] : null;
    }

    private function attachmentMimeAllowed(
        string $contractId,
        $id,
        string $expectedType
    ): bool {
        $attachment = $this->attachmentDetails(
            $contractId,
            $id,
            $expectedType
        );

        return $attachment !== null && in_array(
            strtolower((string) $attachment['mimeType']),
            ['application/pdf', 'image/jpeg', 'image/png'],
            true
        );
    }

    /**
     * Upload payment or withholding evidence using the same physical
     * storage and database table as paper contract attachments.
     *
     * A matching attachments row is also created for Sales Invoice FK
     * compatibility. Both rows share the same UUID and physical file.
     */
    private function uploadContractEvidence(
        string $contractId,
        string $field,
        string $attachmentType
    ): ?array {
        if (!in_array($attachmentType, ['PAYMENT', 'WITHHOLDING'], true)) {
            throw new \InvalidArgumentException('Invalid evidence attachment type.');
        }

        $file = $this->request->getFile($field);

        if (!$file || !$file->isValid() || $file->hasMoved()) {
            return null;
        }

        if ($file->getSize() > 10 * 1024 * 1024) {
            throw new \RuntimeException('Files must not exceed 10 MB.');
        }

        $mime = strtolower((string) $file->getMimeType());

        $allowed = [
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
        ];

        if (!isset($allowed[$mime])) {
            throw new \RuntimeException(
                'Only PDF, JPG and PNG files are allowed.'
            );
        }

        $attachmentId = $this->uuid();
        $storedFileName = $attachmentId . '.' . $allowed[$mime];

        $relativePath = 'credit_contract/attachments/' . $storedFileName;
        $absoluteDirectory = ROOTPATH . 'file/credit_contract/attachments/';
        $absolutePath = $absoluteDirectory . $storedFileName;

        if (
            !is_dir($absoluteDirectory) &&
            !mkdir($absoluteDirectory, 0755, true) &&
            !is_dir($absoluteDirectory)
        ) {
            throw new \RuntimeException(
                'Unable to create the attachment directory.'
            );
        }

        $fileName = $file->getClientName();
        $fileSize = $file->getSize();
        $now = date('Y-m-d H:i:s');

        $file->move($absoluteDirectory, $storedFileName);

        if (!is_file($absolutePath)) {
            throw new \RuntimeException(
                'Uploaded evidence file could not be saved.'
            );
        }

        try {
            $this->db->table('credit_contract_attachments')->insert([
                'id' => $attachmentId,
                'contract_id' => $contractId,
                'attachment_type' => $attachmentType,
                'file_name' => $fileName,
                'stored_file_name' => $storedFileName,
                'file_path' => $relativePath,
                'mime_type' => $mime,
                'file_size' => $fileSize,
                'uploaded_by' => $this->actorId(),
                'created_at' => $now,
            ]);

            // Compatibility row required by sales_invoices FKs.
            $this->db->table('attachments')->insert([
                'id' => $attachmentId,
                'file_name' => $fileName,
                'storage_key' => 'file/' . $relativePath,
                'mime_type' => $mime,
                'file_size' => $fileSize,
                'uploaded_by' => $this->actorId(),
                'created_at' => $now,
            ]);
        } catch (Throwable $e) {
            if (is_file($absolutePath)) {
                @unlink($absolutePath);
            }

            throw $e;
        }

        return $this->attachmentDetails(
            $contractId,
            $attachmentId,
            $attachmentType
        );
    }

    private function deleteAttachmentFile(string $id): void
    {
        $row = $this->db->table('attachments')
            ->where('id', $id)
            ->get()
            ->getRowArray();

        if (!$row) {
            return;
        }

        $storageKey = (string) ($row['storage_key'] ?? '');

        if (
            str_starts_with($storageKey, self::ATTACHMENT_DIRECTORY . '/') ||
            str_starts_with($storageKey, self::PAYMENT_DIRECTORY . '/') ||
            str_starts_with($storageKey, self::WITHHOLDING_DIRECTORY . '/')
        ) {
            $path = ROOTPATH . $storageKey;

            if (is_file($path)) {
                unlink($path);
            }
        }

        $this->db->table('attachments')->where('id', $id)->delete();
    }

    /* ============================================================
     * CONTRACT LOOKUP AND MAPPING
     * ============================================================ */

    private function findContract(string $id, bool $lock = false): ?array
    {
        if (!$this->validUuid($id)) {
            return null;
        }

        $sql = 'SELECT * FROM credit_contracts WHERE id = ?';

        if ($lock) {
            $sql .= ' FOR UPDATE';
        }

        return $this->db->query($sql, [$id])->getRowArray() ?: null;
    }

    private function getOrders(string $contractId): array
    {
        $rows = $this->db->table('credit_contract_orders')
            ->where('contract_id', $contractId)
            ->orderBy('order_number', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            fn ($row) => $this->mapOrder($row),
            $rows
        );
    }

    private function mapOrder(array $row): array
    {
        $completedBy = $row['completed_by'] ?? null;
        $invoice = $this->invoiceForOrder((string) $row['id']);

        return [
            'id' => $row['id'],
            'creditContractId' => $row['contract_id'],
            'orderNumber' => (int) $row['order_number'],
            'aggregate' => $row['aggregate'],
            'quantity' => (float) $row['quantity'],
            'unit' => $row['unit'],
            'unitPrice' => (float) $row['unit_price'],
            'lineTotalExclVat' => (float) $row['line_total_excl_vat'],
            'lineTotalInclVat' => round(
                (float) $row['line_total_excl_vat'] * (1 + self::VAT_RATE),
                2
            ),
            'royaltyInvoiceNumber' => $row['royalty_invoice_number'],
            'orderDate' => $row['order_date'],
            'status' => $row['status'],
            'completedByUserId' => $completedBy,
            'completedByName' => $completedBy,
            'completedByEmail' => '',
            'lastEditedByUserId' => $row['last_edited_by'] ?? null,
            'editedAt' => $row['edited_at'] ?? null,
            'cancelledBy' => $row['cancelled_by'] ?? null,
            'cancelledAt' => $row['cancelled_at'] ?? null,
            'cancellationReason' => $row['cancellation_reason'] ?? null,
            'salesInvoiceId' => $invoice['id'] ?? null,
            'salesInvoiceNumber' => $invoice['invoice_number'] ?? null,
            'salesInvoiceStatus' => $invoice['status'] ?? null,
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
        ];
    }

    private function mapContract(array $row, bool $includeOrders = false): array
    {
        $invoices = $this->invoicesForContract((string) $row['id']);

        $attachments = $this->jsonValue($row['attachments'] ?? []);

        if (!is_array($attachments)) {
            $attachments = [];
        }

        $attachments = array_values(array_filter(
            array_map(static function ($attachment) {
                if (is_string($attachment) || is_numeric($attachment)) {
                    return (string) $attachment;
                }

                if (is_array($attachment)) {
                    return $attachment['id']
                        ?? $attachment['attachmentId']
                        ?? null;
                }

                return null;
            }, $attachments),
            static fn ($attachment) =>
                is_string($attachment) && trim($attachment) !== ''
        ));

        $result = [
            'id' => $row['id'],
            'contractNumber' => $row['contract_number'],
            'customer' => [
                'name' => $row['customer_name'],
                'tin' => $row['customer_tin'],
            ],
            'contractValue' => (float) $row['contract_value'],
            'fsNo' => $row['fs_no'] ?? '',
            'contractDate' => $row['contract_date'],
            'attachments' => $attachments,
            'remark' => $row['remark'],
            'location' => $row['location'] ?? null,
            'status' => $row['status'],
            'createdBy' => $row['created_by'],
            'activatedBy' => $row['activated_by'],
            'activatedAt' => $row['activated_at'],
            'finalizedBy' => $row['finalized_by'],
            'finalizedAt' => $row['finalized_at'],
            'finalizationReason' => $row['finalization_reason'],
            'cancelledBy' => $row['cancelled_by'],
            'cancelledAt' => $row['cancelled_at'],
            'cancellationReason' => $row['cancellation_reason'],
            'closedBelowValue' => false,
            'salesInvoiceId' => $invoices[0]['id'] ?? null,
            'salesInvoiceNumber' => $invoices[0]['invoice_number'] ?? null,
            'salesInvoices' => array_map(
                static fn ($invoice) => [
                    'id' => $invoice['id'],
                    'invoiceNumber' => $invoice['invoice_number'],
                    'status' => $invoice['status'],
                ],
                $invoices
            ),
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
            'version' => (int) ($row['version'] ?? 1),
        ];

        if ($includeOrders) {
            $result['orders'] = $this->getOrders($row['id']);
        }

        return $result;
    }

    private function fulfilledValue(string $contractId): float
    {
        $row = $this->db->query(
            "SELECT COALESCE(SUM(line_total_excl_vat), 0) AS subtotal
             FROM credit_contract_orders
             WHERE contract_id = ?
               AND status = 'COMPLETED'",
            [$contractId]
        )->getRowArray();

        return round(
            (float) ($row['subtotal'] ?? 0) * (1 + self::VAT_RATE),
            2
        );
    }

    private function nextOrderNumber(string $contractId): int
    {
        $row = $this->db->query(
            'SELECT COALESCE(MAX(order_number), 0) + 1 AS next_number
             FROM credit_contract_orders
             WHERE contract_id = ?',
            [$contractId]
        )->getRowArray();

        return (int) ($row['next_number'] ?? 1);
    }

    /* ============================================================
     * SALES INVOICE INTEGRATION
     * ============================================================ */

    private function nextInvoiceNumber(): string
    {
        $this->db->query('SELECT pg_advisory_xact_lock(734281)');

        $row = $this->db->query(
            "SELECT COALESCE(
                MAX(CAST(SUBSTRING(invoice_number FROM 5) AS BIGINT)),
                0
             ) AS last_number
             FROM sales_invoices
             WHERE invoice_number ~ '^INV-[0-9]+$'"
        )->getRowArray();

        return 'INV-' . str_pad(
            (string) (((int) ($row['last_number'] ?? 0)) + 1),
            5,
            '0',
            STR_PAD_LEFT
        );
    }

    private function invoiceForOrder(string $orderId): ?array
    {
        return $this->db->query(
            'SELECT si.*
             FROM sales_invoices si
             INNER JOIN sales_invoice_lines sil ON sil.invoice_id = si.id
             WHERE sil.credit_contract_order_id = ?
             ORDER BY si.created_at ASC
             LIMIT 1',
            [$orderId]
        )->getRowArray() ?: null;
    }

    private function invoicesForContract(string $contractId): array
    {
        return $this->db->query(
            'SELECT DISTINCT si.*
             FROM sales_invoices si
             INNER JOIN sales_invoice_lines sil ON sil.invoice_id = si.id
             INNER JOIN credit_contract_orders cco
                ON cco.id = sil.credit_contract_order_id
             WHERE cco.contract_id = ?
             ORDER BY si.created_at ASC',
            [$contractId]
        )->getResultArray();
    }

    /**
     * Read the contract-level withholding setting.
     *
     * Credit-contract withholding is configured once for the contract
     * and applied consistently to every linked order invoice.
     */
    private function contractWithholdingSettings(string $contractId): array
    {
        $row = $this->db->table('credit_contract_withholding_information')
            ->where('contract_id', $contractId)
            ->get()
            ->getRowArray();

        $enabled = $row
            ? filter_var($row['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)
            : false;

        $rate = $enabled
            ? (float) ($row['rate'] ?? self::WITHHOLDING_RATE)
            : 0.0;

        if ($enabled && ($rate <= 0 || $rate > 1)) {
            $rate = self::WITHHOLDING_RATE;
        }

        return [
            'enabled' => $enabled,
            'rate' => $enabled ? $rate : 0.0,
            'evidenceAttachmentId' => $row['evidence_attachment_id'] ?? null,
        ];
    }

    /**
     * Withholding is 3% of the VAT-exclusive subtotal.
     * The invoice payment due remains VAT-inclusive minus withholding.
     */
    private function calculateCreditInvoiceAmounts(
        float $subtotal,
        bool $withholdingEnabled,
        float $withholdingRate = self::WITHHOLDING_RATE
    ): array {
        $subtotal = round($subtotal, 2);
        $vat = round($subtotal * self::VAT_RATE, 2);
        $gross = round($subtotal + $vat, 2);

        $rate = $withholdingEnabled ? $withholdingRate : 0.0;
        $withholding = $withholdingEnabled
            ? round($subtotal * $rate, 2)
            : 0.0;

        return [
            'subtotal' => $subtotal,
            'vat' => $vat,
            'gross' => $gross,
            'withholdingEnabled' => $withholdingEnabled,
            'withholdingRate' => $rate,
            'withholdingAmount' => $withholding,
            'net' => round($gross - $withholding, 2),
        ];
    }

    private function createOrderInvoice(array $contract, array $order): array
    {
        $settings = $this->contractWithholdingSettings((string) $contract['id']);
        $amounts = $this->calculateCreditInvoiceAmounts(
            (float) $order['line_total_excl_vat'],
            $settings['enabled'],
            $settings['rate'] ?: self::WITHHOLDING_RATE
        );

        $subtotal = $amounts['subtotal'];
        $invoiceId = $this->uuid();
        $now = date('Y-m-d H:i:s');
        $invoiceNumber = $this->nextInvoiceNumber();

        $this->db->table('sales_invoices')->insert([
            'id' => $invoiceId,
            'invoice_number' => $invoiceNumber,
            'customer_name_snapshot' => $contract['customer_name'],
            'customer_tin_snapshot' => $contract['customer_tin'],
            'fs_no' => null,
            'contract_id' => null,
            'credit_contract_id' => $contract['id'],
            'invoice_date' => $order['order_date'],
            'subtotal_excl_vat' => $subtotal,
            'vat_rate' => self::VAT_RATE,
            'total_vat' => $amounts['vat'],
            'total_price_incl_vat' => $amounts['gross'],
            'withholding_enabled' => $amounts['withholdingEnabled'],
            'withholding_rate' => $amounts['withholdingRate'],
            'withholding_amount' => $amounts['withholdingAmount'],
            'net_amount_after_withholding' => $amounts['net'],
            'bank' => null,
            'payment_sender' => null,
            'payment_reference_number' => null,
            'payment_evidence_attachment_id' => null,
            'withholding_evidence_attachment_id' => $settings['evidenceAttachmentId'],
            'remark' => 'Credit contract ' . $contract['contract_number'] .
                ' — Order #' . $order['order_number'],
            'status' => 'PENDING_FINANCE_REVIEW',
            'created_by' => $this->actorId(),
            'created_at' => $now,
            'updated_at' => $now,
            'version' => 1,
        ]);

        $this->db->table('sales_invoice_lines')->insert([
            'id' => $this->uuid(),
            'invoice_id' => $invoiceId,
            'order_number' => 1,
            'aggregate' => $order['aggregate'],
            'quantity' => $order['quantity'],
            'unit' => $order['unit'],
            'unit_price' => $order['unit_price'],
            'line_total_excl_vat' => $subtotal,
            'royalty_order_number' => $order['order_number'],
            'royalty_invoice_number' => $order['royalty_invoice_number'],
            'contract_order_id' => null,
            'credit_contract_order_id' => $order['id'],
            'order_date' => $order['order_date'],
            'royalty_amount' => round($subtotal * self::ROYALTY_RATE, 2),
        ]);

        return $this->db->table('sales_invoices')
            ->where('id', $invoiceId)
            ->get()
            ->getRowArray();
    }

    private function updateOrderInvoice(array $order): void
    {
        $invoice = $this->invoiceForOrder((string) $order['id']);

        if (!$invoice) {
            throw new \RuntimeException(
                'The Sales Invoice for this credit contract order was not found.'
            );
        }

        if (!in_array($invoice['status'], ['DRAFT', 'REJECTED'], true)) {
            throw new \RuntimeException(
                'This order is linked to an invoice that can no longer be edited.'
            );
        }

        $settings = $this->contractWithholdingSettings((string) $order['contract_id']);
        $amounts = $this->calculateCreditInvoiceAmounts(
            (float) $order['line_total_excl_vat'],
            $settings['enabled'],
            $settings['rate'] ?: self::WITHHOLDING_RATE
        );

        $subtotal = $amounts['subtotal'];
        $now = date('Y-m-d H:i:s');

        $this->db->table('sales_invoices')
            ->where('id', $invoice['id'])
            ->update([
                'invoice_date' => $order['order_date'],
                'subtotal_excl_vat' => $subtotal,
                'vat_rate' => self::VAT_RATE,
                'total_vat' => $amounts['vat'],
                'total_price_incl_vat' => $amounts['gross'],
                'withholding_enabled' => $amounts['withholdingEnabled'],
                'withholding_rate' => $amounts['withholdingRate'],
                'withholding_amount' => $amounts['withholdingAmount'],
                'net_amount_after_withholding' => $amounts['net'],
                'withholding_evidence_attachment_id' => $settings['evidenceAttachmentId'],

                'status' => 'PENDING_FINANCE_REVIEW',
                'rejection_reason' => null,
                'updated_at' => $now,
                'version' => ((int) ($invoice['version'] ?? 1)) + 1,
            ]);

        $this->db->table('sales_invoice_lines')
            ->where('invoice_id', $invoice['id'])
            ->where('credit_contract_order_id', $order['id'])
            ->update([
                'aggregate' => $order['aggregate'],
                'quantity' => $order['quantity'],
                'unit' => $order['unit'],
                'unit_price' => $order['unit_price'],
                'line_total_excl_vat' => $subtotal,
                'royalty_order_number' => $order['order_number'],
                'royalty_invoice_number' => $order['royalty_invoice_number'],
                'order_date' => $order['order_date'],
                'royalty_amount' => round($subtotal * self::ROYALTY_RATE, 2),
            ]);

        if ($this->db->transStatus() === false) {
            throw new \RuntimeException(
                'Unable to update and resubmit the linked Sales Invoice.'
            );
        }
    }


    /* ============================================================
     * AUDIT HELPERS
     * ============================================================ */

    private function addStatusHistory(
        string $contractId,
        ?string $previous,
        string $next,
        string $action,
        ?string $reason = null
    ): void {
        $this->db->table('credit_contract_status_history')->insert([
            'id' => $this->uuid(),
            'contract_id' => $contractId,
            'previous_status' => $previous,
            'new_status' => $next,
            'action' => $action,
            'reason' => $reason,
            'actor_id' => $this->actorId(),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function addFinancialHistory(
        string $contractId,
        string $action,
        ?string $note = null,
        ?array $oldValues = null,
        ?array $newValues = null
    ): void {
        $this->db->table('credit_contract_financial_history')->insert([
            'id' => $this->uuid(),
            'contract_id' => $contractId,
            'action' => $action,
            'note' => $note,
            'old_values' => $oldValues === null ? null : json_encode($oldValues),
            'new_values' => $newValues === null ? null : json_encode($newValues),
            'actor_id' => $this->actorId(),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /* ============================================================
     * CONTRACT ATTACHMENTS
     * ============================================================ */

    public function indexAttachments($id = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireSalesOrFinance()) {
            return $response;
        }

        $contract = $this->findContract((string) $id);

        if (!$contract) {
            return $this->failNotFound('Credit contract not found.');
        }

        $rows = $this->db->table('credit_contract_attachments')
            ->where('contract_id', $id)
            ->orderBy('created_at', 'DESC')
            ->get()
            ->getResultArray();

        $data = [];

        foreach ($rows as $row) {
            $data[] = [
                'id' => $row['id'],
                'contractId' => $row['contract_id'],
                'attachmentType' => $row['attachment_type'],
                'fileName' => $row['file_name'],
                'mimeType' => $row['mime_type'],
                'fileSize' => $row['file_size'] !== null
                    ? (int) $row['file_size']
                    : null,
                'createdAt' => $row['created_at'],
                'fileUrl' => '/api/credit-contracts/' .
                    $id . '/attachments/' . $row['id'],
            ];
        }

        return $this->respond([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function uploadAttachment($id = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireFinance()) {
            return $response;
        }

        $contract = $this->findContract((string) $id, true);

        if (!$contract) {
            return $this->failNotFound('Credit contract not found.');
        }

        $input = $this->input();

        $attachmentType = strtoupper(trim((string) (
            $input['attachmentType'] ??
            $this->request->getPost('attachmentType') ??
            'CONTRACT'
        )));

        if (!in_array($attachmentType, self::ALLOWED_ATTACHMENT_TYPES, true)) {
            return $this->failValidationErrors(
                'Attachment type must be CONTRACT, PAYMENT or WITHHOLDING.'
            );
        }

        if ($attachmentType === 'CONTRACT' && $contract['status'] !== 'DRAFT') {
            return $this->fail(
                'Contract attachments can only be changed on draft contracts.',
                409
            );
        }

        if (
            in_array($attachmentType, ['PAYMENT', 'WITHHOLDING'], true) &&
            !in_array($contract['status'], ['DRAFT', 'ACTIVE'], true)
        ) {
            return $this->fail(
                'Evidence cannot be uploaded for this contract status.',
                409
            );
        }

        $file = $this->request->getFile('file');

        if (!$file || !$file->isValid() || $file->hasMoved()) {
            return $this->failValidationErrors(
                'A valid attachment file is required.'
            );
        }

        $allowedMimeTypes = [
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
        ];

        $mimeType = strtolower((string) $file->getMimeType());

        if (!isset($allowedMimeTypes[$mimeType])) {
            return $this->failValidationErrors(
                'Only PDF, JPG, and PNG files are allowed.'
            );
        }

        if ($file->getSize() > 10 * 1024 * 1024) {
            return $this->failValidationErrors(
                'Attachment size cannot exceed 10 MB.'
            );
        }

        $directory = ROOTPATH . 'file/credit_contract/attachments/';

        if (
            !is_dir($directory) &&
            !mkdir($directory, 0755, true) &&
            !is_dir($directory)
        ) {
            return $this->failServerError(
                'Unable to create attachment directory.'
            );
        }

        $attachmentId = $this->uuid();
        $storedFileName = $attachmentId . '.' . $allowedMimeTypes[$mimeType];
        $relativePath = 'credit_contract/attachments/' . $storedFileName;
        $absolutePath = $directory . $storedFileName;
        $fileName = $file->getClientName();
        $fileSize = $file->getSize();
        $now = date('Y-m-d H:i:s');

        $this->db->transBegin();

        try {
            $file->move($directory, $storedFileName);

            if (!is_file($absolutePath)) {
                throw new \RuntimeException(
                    'Uploaded attachment file could not be saved.'
                );
            }

            $this->db->table('credit_contract_attachments')->insert([
                'id' => $attachmentId,
                'contract_id' => $id,
                'attachment_type' => $attachmentType,
                'file_name' => $fileName,
                'stored_file_name' => $storedFileName,
                'file_path' => $relativePath,
                'mime_type' => $mimeType,
                'file_size' => $fileSize,
                'uploaded_by' => $this->actorId(),
                'created_at' => $now,
            ]);

            /*
             * PAYMENT and WITHHOLDING evidence also receive a
             * compatibility record for the Sales Invoice foreign keys.
             */
            if (in_array($attachmentType, ['PAYMENT', 'WITHHOLDING'], true)) {
                $this->db->table('attachments')->insert([
                    'id' => $attachmentId,
                    'file_name' => $fileName,
                    'storage_key' => 'file/' . $relativePath,
                    'mime_type' => $mimeType,
                    'file_size' => $fileSize,
                    'uploaded_by' => $this->actorId(),
                    'created_at' => $now,
                ]);
            }

            if ($attachmentType === 'CONTRACT') {
                $attachments = $this->jsonValue(
                    $contract['attachments'] ?? []
                );

                $attachments[] = $attachmentId;

                $this->db->table('credit_contracts')
                    ->where('id', $id)
                    ->update([
                        'attachments' => json_encode(
                            array_values(array_unique($attachments))
                        ),
                        'updated_at' => $now,
                        'version' => ((int) $contract['version']) + 1,
                    ]);
            }

            if ($this->db->transStatus() === false) {
                throw new \RuntimeException(
                    'Attachment database operation failed.'
                );
            }

            $this->db->transCommit();

            return $this->respondCreated([
                'success' => true,
                'message' => 'Attachment uploaded successfully.',
                'data' => [
                    'id' => $attachmentId,
                    'contractId' => $id,
                    'fileName' => $fileName,
                    'mimeType' => $mimeType,
                    'fileSize' => $fileSize,
                    'attachmentType' => $attachmentType,
                    'fileUrl' => '/api/credit-contracts/' .
                        $id . '/attachments/' . $attachmentId,
                ],
            ]);
        } catch (Throwable $e) {
            $this->db->transRollback();

            if (is_file($absolutePath)) {
                @unlink($absolutePath);
            }

            $this->logError(
                'Credit contract attachment upload failed',
                $e
            );

            return $this->failServerError(
                'Unable to upload attachment.'
            );
        }
    }

    public function showAttachment($id = null, $attachmentId = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireSalesOrFinance()) {
            return $response;
        }

        if (
            empty($id) ||
            empty($attachmentId) ||
            $id === 'undefined' ||
            $attachmentId === 'undefined'
        ) {
            return $this->failNotFound('Invalid attachment reference.');
        }

        $contract = $this->findContract((string) $id);

        if (!$contract) {
            return $this->failNotFound('Credit contract not found.');
        }

        $attachment = $this->db->table('credit_contract_attachments')
            ->where('id', $attachmentId)
            ->where('contract_id', $id)
            ->whereIn('attachment_type', self::ALLOWED_ATTACHMENT_TYPES)
            ->get()
            ->getRowArray();

        if (!$attachment) {
            return $this->failNotFound('Attachment not found.');
        }

        $expectedPrefix = 'credit_contract/attachments/';
        $relativePath = str_replace('\\', '/', $attachment['file_path']);

        if (strpos($relativePath, $expectedPrefix) !== 0) {
            return $this->failNotFound('Attachment file not found.');
        }

        $absolutePath = ROOTPATH . 'file/' . $relativePath;

        if (!is_file($absolutePath)) {
            return $this->failNotFound('Attachment file not found.');
        }

        $allowedMimeTypes = [
            'application/pdf',
            'image/jpeg',
            'image/png',
        ];

        $mimeType = strtolower(trim((string) $attachment['mime_type']));

        if (!in_array($mimeType, $allowedMimeTypes, true)) {
            return $this->fail(
                'This attachment type cannot be displayed.',
                415
            );
        }

        return $this->response
            ->download($absolutePath, null)
            ->setFileName($attachment['file_name'])
            ->setContentType($mimeType);
    }

    private function streamCreditAttachment(string $attachmentId)
    {
        $row = $this->db->table('attachments')
            ->where('id', $attachmentId)
            ->get()
            ->getRowArray();

        if (!$row) {
            return $this->failNotFound('Attachment not found.');
        }

        $storageKey = (string) ($row['storage_key'] ?? '');

        if (
            !str_starts_with($storageKey, self::ATTACHMENT_DIRECTORY . '/') &&
            !str_starts_with($storageKey, self::PAYMENT_DIRECTORY . '/') &&
            !str_starts_with($storageKey, self::WITHHOLDING_DIRECTORY . '/') &&
            !str_starts_with($storageKey, 'file/credit_contract/attachments/')
        ) {
            return $this->failNotFound('Attachment not found.');
        }

        $path = ROOTPATH . $storageKey;

        if (!is_file($path)) {
            return $this->failNotFound('Attachment file not found.');
        }

        return $this->response
            ->setHeader('Content-Type', $row['mime_type'])
            ->setHeader(
                'Content-Disposition',
                'inline; filename="' . addslashes($row['file_name']) . '"'
            )
            ->setHeader('Content-Length', (string) filesize($path))
            ->setBody(file_get_contents($path));
    }

    public function deleteAttachment($id = null, $attachmentId = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireFinance()) {
            return $response;
        }

        $this->db->transBegin();
        $absolutePath = null;

        try {
            $contract = $this->findContract((string) $id, true);

            if (!$contract) {
                $this->db->transRollback();
                return $this->failNotFound('Credit contract not found.');
            }

            $attachment = $this->db->table('credit_contract_attachments')
                ->where('id', $attachmentId)
                ->where('contract_id', $id)
                ->whereIn('attachment_type', self::ALLOWED_ATTACHMENT_TYPES)
                ->get()
                ->getRowArray();

            if (!$attachment) {
                $this->db->transRollback();
                return $this->failNotFound('Attachment not found.');
            }

            $attachmentType = strtoupper((string) $attachment['attachment_type']);

            if (
                $attachmentType === 'CONTRACT' &&
                $contract['status'] !== 'DRAFT'
            ) {
                $this->db->transRollback();
                return $this->fail(
                    'Contract attachments cannot be removed after activation.',
                    409
                );
            }

            if (
                in_array($attachmentType, ['PAYMENT', 'WITHHOLDING'], true) &&
                !in_array($contract['status'], ['DRAFT', 'ACTIVE'], true)
            ) {
                $this->db->transRollback();
                return $this->fail(
                    'Evidence cannot be removed after contract completion.',
                    409
                );
            }

            if ($attachmentType === 'PAYMENT') {
                $paymentReference = $this->db->table(
                    'credit_contract_payment_information'
                )
                    ->where('contract_id', $id)
                    ->where('evidence_attachment_id', $attachmentId)
                    ->countAllResults();

                $invoiceReference = $this->db->table('sales_invoices')
                    ->where('payment_evidence_attachment_id', $attachmentId)
                    ->countAllResults();

                if ($paymentReference > 0 || $invoiceReference > 0) {
                    $this->db->transRollback();
                    return $this->fail(
                        'This payment evidence is currently in use. Clear or replace its payment information before deleting it.',
                        409
                    );
                }
            }

            if ($attachmentType === 'WITHHOLDING') {
                $withholdingReference = $this->db->table(
                    'credit_contract_withholding_information'
                )
                    ->where('contract_id', $id)
                    ->where('evidence_attachment_id', $attachmentId)
                    ->countAllResults();

                $invoiceReference = $this->db->table('sales_invoices')
                    ->where('withholding_evidence_attachment_id', $attachmentId)
                    ->countAllResults();

                if ($withholdingReference > 0 || $invoiceReference > 0) {
                    $this->db->transRollback();
                    return $this->fail(
                        'This withholding evidence is currently in use. Clear or replace its withholding information before deleting it.',
                        409
                    );
                }
            }

            $relativePath = str_replace(
                '\\',
                '/',
                $attachment['file_path']
            );

            $expectedPrefix = 'credit_contract/attachments/';

            if (strpos($relativePath, $expectedPrefix) !== 0) {
                throw new \RuntimeException(
                    'Invalid attachment storage path.'
                );
            }

            $absolutePath = ROOTPATH . 'file/' . $relativePath;

            if ($attachmentType === 'CONTRACT') {
                $attachments = $this->jsonValue(
                    $contract['attachments'] ?? []
                );

                $attachments = array_values(array_filter(
                    $attachments,
                    static function ($item) use ($attachmentId) {
                        if (is_array($item)) {
                            $item = $item['id'] ?? $item['attachmentId'] ?? '';
                        }

                        return (string) $item !== (string) $attachmentId;
                    }
                ));

                $this->db->table('credit_contracts')
                    ->where('id', $id)
                    ->update([
                        'attachments' => json_encode($attachments),
                        'updated_at' => date('Y-m-d H:i:s'),
                        'version' => ((int) $contract['version']) + 1,
                    ]);
            }

            $this->db->table('credit_contract_attachments')
                ->where('id', $attachmentId)
                ->where('contract_id', $id)
                ->delete();

            if (in_array($attachmentType, ['PAYMENT', 'WITHHOLDING'], true)) {
                $this->db->table('attachments')
                    ->where('id', $attachmentId)
                    ->delete();
            }

            if ($this->db->transStatus() === false) {
                throw new \RuntimeException(
                    'Attachment deletion failed.'
                );
            }

            $this->db->transCommit();

            if ($absolutePath && is_file($absolutePath)) {
                @unlink($absolutePath);
            }

            return $this->respond([
                'success' => true,
                'message' => 'Attachment deleted successfully.',
                'data' => [
                    'id' => $attachmentId,
                    'attachmentType' => $attachmentType,
                ],
            ]);
        } catch (Throwable $e) {
            $this->db->transRollback();

            $this->logError(
                'Credit contract attachment delete failed',
                $e
            );

            return $this->failServerError(
                'Unable to delete attachment.'
            );
        }
    }

    /* ============================================================
     * GET /api/credit-contracts
     * ============================================================ */

    public function index()
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if (!$this->isFinance() && !$this->isSales()) {
            return $this->failForbidden(
                'You are not authorized to view credit contracts.'
            );
        }

        try {
            $builder = $this->db->table('credit_contracts');

            if (!$this->isFinance()) {
                $builder->where('status', 'ACTIVE');
            }

            $rows = $builder->orderBy('created_at', 'DESC')
                ->get()
                ->getResultArray();

            return $this->respond([
                'success' => true,
                'data' => array_map(
                    fn ($row) => $this->mapContract($row),
                    $rows
                ),
            ]);
        } catch (Throwable $e) {
            $this->logError('Credit contract list failed', $e);
            return $this->failServerError(
                'Unable to retrieve credit contracts.'
            );
        }
    }

    public function show($id = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireSalesOrFinance()) {
            return $response;
        }

        try {
            $contract = $this->findContract((string) $id);

            if (!$contract) {
                return $this->failNotFound('Credit contract not found.');
            }

            if (!$this->isFinance() && $contract['status'] !== 'ACTIVE') {
                return $this->failNotFound('Credit contract not found.');
            }

            return $this->respond([
                'success' => true,
                'data' => $this->mapContract($contract, true),
            ]);
        } catch (Throwable $e) {
            $this->logError('Credit contract show failed', $e);
            return $this->failServerError(
                'Unable to retrieve credit contract.'
            );
        }
    }

    /* ============================================================
     * CREATE CONTRACT
     * ============================================================ */

    public function create()
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireFinance()) {
            return $response;
        }

        $input = $this->input();

        $customerName = trim((string) ($input['customerName'] ?? ''));
        $tin = trim((string) ($input['tin'] ?? ''));
        $contractValue = $this->amount($input['contractValue'] ?? 0);
        $contractDate = $this->toDate($input['contractDate'] ?? null);

        if ($customerName === '' || $tin === '') {
            return $this->failValidationErrors(
                'Customer name and TIN are required.'
            );
        }

        if ($contractValue === null || $contractValue < 0) {
            return $this->failValidationErrors(
                'Contract value cannot be negative.'
            );
        }

        if ($contractDate === null) {
            return $this->failValidationErrors(
                'A valid contract date is required.'
            );
        }

        $attachments = $input['attachments'] ?? [];

        if (!is_array($attachments)) {
            return $this->failValidationErrors(
                'Attachments must be an array.'
            );
        }

        $this->db->transBegin();

        try {
            $id = $this->uuid();
            $now = date('Y-m-d H:i:s');

            $this->db->table('credit_contracts')->insert([
                'id' => $id,
                'customer_name' => $customerName,
                'customer_tin' => $tin,
                'contract_value' => $contractValue,
                'fs_no' => trim((string) ($input['fsNo'] ?? '')) ?: null,
                'contract_date' => $contractDate,
                'remark' => trim((string) ($input['remark'] ?? '')) ?: null,
                'location' => trim((string) ($input['location'] ?? '')) ?: null,
                'attachments' => json_encode([]),
                'status' => 'DRAFT',
                'created_by' => $this->actorId(),
                'created_at' => $now,
                'updated_at' => $now,
                'version' => 1,
            ]);

            $this->addStatusHistory(
                $id,
                null,
                'DRAFT',
                'CREATED',
                'Credit contract created.'
            );

            if ($this->db->transStatus() === false) {
                throw new \RuntimeException(
                    'Credit contract creation failed.'
                );
            }

            $this->db->transCommit();

            return $this->respondCreated([
                'success' => true,
                'message' => 'Credit contract created successfully.',
                'data' => $this->mapContract($this->findContract($id)),
            ]);
        } catch (Throwable $e) {
            $this->db->transRollback();

            $this->logError(
                'Credit contract create failed',
                $e
            );

            return $this->failServerError(
                'Unable to create credit contract.'
            );
        }
    }

    public function update($id = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireFinance()) {
            return $response;
        }

        $input = $this->input();
        $this->db->transBegin();

        try {
            $contract = $this->findContract((string) $id, true);

            if (!$contract) {
                $this->db->transRollback();
                return $this->failNotFound('Credit contract not found.');
            }

            if ($contract['status'] !== 'DRAFT') {
                $this->db->transRollback();
                return $this->fail(
                    'Only draft credit contracts can be edited.',
                    409
                );
            }

            $customerName = trim((string) ($input['customerName'] ?? ''));
            $tin = trim((string) ($input['tin'] ?? ''));
            $contractValue = $this->amount($input['contractValue'] ?? null);
            $contractDate = $this->toDate($input['contractDate'] ?? null);

            if (
                $customerName === '' ||
                $tin === '' ||
                $contractValue === null ||
                $contractValue <= 0 ||
                $contractDate === null
            ) {
                $this->db->transRollback();
                return $this->failValidationErrors(
                    'Customer name, TIN, valid contract value and contract date are required.'
                );
            }

            $attachments = $input['attachments']
                ?? $this->jsonValue($contract['attachments'] ?? []);

            if (!is_array($attachments)) {
                $this->db->transRollback();
                return $this->failValidationErrors(
                    'Attachments must be an array.'
                );
            }

            foreach ($attachments as $attachment) {
                $attachmentId = is_array($attachment)
                    ? ($attachment['id'] ?? null)
                    : $attachment;

                if (
                    !$this->attachmentMimeAllowed(
                        (string) $id,
                        $attachmentId,
                        'CONTRACT'
                    )
                ) {
                    $this->db->transRollback();
                    return $this->failValidationErrors(
                        'A contract attachment is invalid or unsupported.'
                    );
                }
            }

            $attachments = array_map(
                static function ($attachment) {
                    return is_array($attachment)
                        ? ($attachment['id'] ?? null)
                        : $attachment;
                },
                $attachments
            );

            $this->db->table('credit_contracts')
                ->where('id', $id)
                ->update([
                    'customer_name' => $customerName,
                    'customer_tin' => $tin,
                    'contract_value' => $contractValue,
                    'fs_no' => trim((string) ($input['fsNo'] ?? '')) ?: null,
                    'contract_date' => $contractDate,
                    'remark' => trim((string) ($input['remark'] ?? '')) ?: null,
                    'location' => array_key_exists('location', $input)
                        ? (trim((string) $input['location']) ?: null)
                        : ($contract['location'] ?? null),
                    'attachments' => json_encode($attachments),
                    'updated_at' => date('Y-m-d H:i:s'),
                    'version' => ((int) $contract['version']) + 1,
                ]);

            if ($this->db->transStatus() === false) {
                throw new \RuntimeException(
                    'Credit contract update failed.'
                );
            }

            $this->db->transCommit();

            return $this->respond([
                'success' => true,
                'message' => 'Credit contract updated successfully.',
                'data' => $this->mapContract($this->findContract((string) $id)),
            ]);
        } catch (Throwable $e) {
            $this->db->transRollback();
            $this->logError('Credit contract update failed', $e);

            return $this->failServerError(
                'Unable to update credit contract.'
            );
        }
    }

    /** Activate a draft contract or resume a paused contract. */
    public function activate($id = null)
    {
        if ($response = $this->authenticate()) return $response;
        if ($response = $this->requireFinance()) return $response;

        $this->db->transBegin();
        try {
            $contract = $this->findContract((string) $id, true);
            if (!$contract) {
                $this->db->transRollback();
                return $this->failNotFound('Credit contract not found.');
            }
            $previous = (string) ($contract['status'] ?? '');
            if (!in_array($previous, ['DRAFT', 'PAUSED'], true)) {
                $this->db->transRollback();
                return $this->fail('Only draft or paused credit contracts can be activated or resumed.', 409);
            }
            $now = date('Y-m-d H:i:s');
            $this->db->table('credit_contracts')
                ->where('id', (string) $id)
                ->where('status', $previous)
                ->update([
                    'status' => 'ACTIVE',
                    'activated_by' => $this->actorId(),
                    'activated_at' => $now,
                    'updated_at' => $now,
                    'version' => ((int) ($contract['version'] ?? 1)) + 1,
                ]);
            if ($this->db->affectedRows() !== 1) {
                throw new \RuntimeException('Contract status changed. Refresh and try again.');
            }
            $this->addStatusHistory(
                (string) $id,
                $previous,
                'ACTIVE',
                $previous === 'PAUSED' ? 'RESUMED' : 'ACTIVATED'
            );
            if ($this->db->transStatus() === false) {
                throw new \RuntimeException('Unable to save contract activation.');
            }
            $this->db->transCommit();
            return $this->respond([
                'success' => true,
                'message' => $previous === 'PAUSED' ? 'Credit contract resumed successfully.' : 'Credit contract activated successfully.',
                'data' => $this->mapContract($this->findContract((string) $id)),
            ]);
        } catch (Throwable $e) {
            $this->db->transRollback();
            $this->logError('Credit contract activation/resume failed', $e);
            return $this->failServerError('Unable to activate or resume credit contract.');
        }
    }

    /** Cancel a draft, active or paused contract only after every order and linked invoice is terminal. */
    public function cancel($id = null)
    {
        if ($response = $this->authenticate()) return $response;
        if ($response = $this->requireFinance()) return $response;

        $reason = trim((string) ($this->input()['reason'] ?? ''));
        if ($reason === '') {
            return $this->failValidationErrors('A cancellation reason is required.');
        }

        $this->db->transBegin();
        try {
            $contract = $this->findContract((string) $id, true);
            if (!$contract) {
                $this->db->transRollback();
                return $this->failNotFound('Credit contract not found.');
            }
            $previous = strtoupper(trim((string) ($contract['status'] ?? '')));
            if (!in_array($previous, ['DRAFT', 'ACTIVE', 'PAUSED'], true)) {
                $this->db->transRollback();
                return $this->fail('Only draft, active or paused contracts can be cancelled.', 409);
            }

            $orders = $this->db->table('credit_contract_orders')
                ->where('contract_id', (string) $id)
                ->orderBy('order_number', 'ASC')
                ->get()->getResultArray();
            $blocking = [];
            foreach ($orders as $order) {
                $orderStatus = strtoupper(trim((string) ($order['status'] ?? '')));
                $orderTerminal = in_array($orderStatus, ['REJECTED', 'CANCELLED'], true);
                $invoiceRows = $this->db->query(
                    'SELECT DISTINCT si.id, si.invoice_number, si.status
                     FROM sales_invoice_lines sil
                     INNER JOIN sales_invoices si ON si.id = sil.invoice_id
                     WHERE sil.credit_contract_order_id = ?',
                    [(string) $order['id']]
                )->getResultArray();

                if (!$orderTerminal) {
                    $blocking[] = '#' . ($order['order_number'] ?? $order['id']) . ' (order ' . ($orderStatus ?: 'UNKNOWN') . ')';
                }
                foreach ($invoiceRows as $invoice) {
                    $invoiceStatus = strtoupper(trim((string) ($invoice['status'] ?? '')));
                    if (!in_array($invoiceStatus, ['REJECTED', 'CANCELLED'], true)) {
                        $blocking[] = '#' . ($order['order_number'] ?? $order['id']) . ' (invoice ' . ($invoice['invoice_number'] ?? $invoice['id']) . ': ' . ($invoiceStatus ?: 'UNKNOWN') . ')';
                    }
                }
            }
            if ($blocking) {
                $this->db->transRollback();
                return $this->fail(
                    'This contract cannot be cancelled until every order and every linked Sales Invoice is rejected or cancelled. Resolve: ' . implode('; ', array_values(array_unique($blocking))),
                    409
                );
            }

            $now = date('Y-m-d H:i:s');
            $this->db->table('credit_contracts')
                ->where('id', (string) $id)
                ->where('status', $previous)
                ->update([
                    'status' => 'CANCELLED',
                    'cancelled_by' => $this->actorId(),
                    'cancelled_at' => $now,
                    'cancellation_reason' => $reason,
                    'updated_at' => $now,
                    'version' => ((int) ($contract['version'] ?? 1)) + 1,
                ]);
            if ($this->db->affectedRows() !== 1) {
                throw new \RuntimeException('Contract status changed. Refresh and try again.');
            }
            $this->addStatusHistory((string) $id, $previous, 'CANCELLED', 'CANCELLED', $reason);
            if ($this->db->transStatus() === false) {
                throw new \RuntimeException('Unable to save contract cancellation.');
            }
            $this->db->transCommit();
            return $this->respond([
                'success' => true,
                'message' => 'Credit contract cancelled.',
                'data' => $this->mapContract($this->findContract((string) $id)),
            ]);
        } catch (Throwable $e) {
            $this->db->transRollback();
            $this->logError('Credit contract cancellation failed', $e);
            return $this->failServerError('Unable to cancel credit contract.');
        }
    }

    /** Finance pauses an active contract. Sales cannot access paused contracts. */
    public function pause($id = null)
    {
        if ($response = $this->authenticate()) return $response;
        if ($response = $this->requireFinance()) return $response;

        $reason = trim((string) ($this->input()['reason'] ?? ''));
        $this->db->transBegin();
        try {
            $contract = $this->findContract((string) $id, true);
            if (!$contract) {
                $this->db->transRollback();
                return $this->failNotFound('Credit contract not found.');
            }
            if (($contract['status'] ?? '') !== 'ACTIVE') {
                $this->db->transRollback();
                return $this->fail('Only active credit contracts can be paused.', 409);
            }
            $now = date('Y-m-d H:i:s');
            $this->db->table('credit_contracts')
                ->where('id', (string) $id)
                ->where('status', 'ACTIVE')
                ->update([
                    'status' => 'PAUSED',
                    'updated_at' => $now,
                    'version' => ((int) ($contract['version'] ?? 1)) + 1,
                ]);
            if ($this->db->affectedRows() !== 1) {
                throw new \RuntimeException('Contract status changed before it could be paused.');
            }
            $this->addStatusHistory((string) $id, 'ACTIVE', 'PAUSED', 'PAUSED', $reason !== '' ? $reason : null);
            if ($this->db->transStatus() === false) {
                throw new \RuntimeException('Unable to save contract pause.');
            }
            $this->db->transCommit();
            return $this->respond([
                'success' => true,
                'message' => 'Credit contract paused successfully. Sales can no longer view or create orders against it.',
                'data' => $this->mapContract($this->findContract((string) $id)),
            ]);
        } catch (Throwable $e) {
            $this->db->transRollback();
            $this->logError('Credit contract pause failed', $e);
            return $this->failServerError('Unable to pause credit contract.');
        }
    }

    /** Close an active contract only when every eligible order is completed and its existing invoice is paid. */
    public function close($id = null)
    {
        if ($response = $this->authenticate()) return $response;
        if ($response = $this->requireFinance()) return $response;

        $reason = trim((string) ($this->input()['reason'] ?? ''));
        if ($reason === '') {
            return $this->failValidationErrors('A reason is required to close this credit contract.');
        }

        $this->db->transBegin();
        try {
            $contract = $this->findContract((string) $id, true);
            if (!$contract) {
                $this->db->transRollback();
                return $this->failNotFound('Credit contract not found.');
            }
            if (($contract['status'] ?? '') !== 'ACTIVE') {
                $this->db->transRollback();
                return $this->fail('Only active credit contracts can be closed.', 409);
            }

            $orders = $this->db->table('credit_contract_orders')
                ->where('contract_id', (string) $id)
                ->orderBy('order_number', 'ASC')
                ->get()->getResultArray();
            if (!$orders) {
                $this->db->transRollback();
                return $this->fail('A credit contract must have at least one order before it can be closed.', 409);
            }

            $eligibleInvoiceIds = [];
            $blocking = [];
            $eligibleCount = 0;
            foreach ($orders as $order) {
                $orderStatus = strtoupper(trim((string) ($order['status'] ?? '')));
                if (in_array($orderStatus, ['REJECTED', 'CANCELLED'], true)) {
                    continue;
                }
                $invoiceRows = $this->db->query(
                    'SELECT DISTINCT si.id, si.invoice_number, si.status
                     FROM sales_invoice_lines sil
                     INNER JOIN sales_invoices si ON si.id = sil.invoice_id
                     WHERE sil.credit_contract_order_id = ?',
                    [(string) $order['id']]
                )->getResultArray();

                // An order rejected/cancelled at invoice level is excluded from closure eligibility.
                if ($invoiceRows && count(array_filter($invoiceRows, static function ($invoice) {
                    return in_array(strtoupper(trim((string) ($invoice['status'] ?? ''))), ['REJECTED', 'CANCELLED'], true);
                })) === count($invoiceRows)) {
                    continue;
                }

                $eligibleCount++;
                if ($orderStatus !== 'COMPLETED') {
                    $blocking[] = '#' . ($order['order_number'] ?? $order['id']) . ' (order ' . ($orderStatus ?: 'UNKNOWN') . ')';
                    continue;
                }
                if (count($invoiceRows) !== 1) {
                    $blocking[] = '#' . ($order['order_number'] ?? $order['id']) . (empty($invoiceRows) ? ' (missing Sales Invoice)' : ' (multiple linked Sales Invoices)');
                    continue;
                }
                $invoice = $invoiceRows[0];
                $invoiceStatus = strtoupper(trim((string) ($invoice['status'] ?? '')));
                if ($invoiceStatus !== 'PAYMENT_CONFIRMED') {
                    $blocking[] = '#' . ($order['order_number'] ?? $order['id']) . ' (invoice ' . ($invoice['invoice_number'] ?? $invoice['id']) . ': ' . ($invoiceStatus ?: 'UNKNOWN') . ')';
                    continue;
                }
                $eligibleInvoiceIds[] = (string) $invoice['id'];
            }

            if ($eligibleCount === 0) {
                $this->db->transRollback();
                return $this->fail('At least one non-rejected, non-cancelled order is required before closing this contract.', 409);
            }
            if ($blocking) {
                $this->db->transRollback();
                return $this->fail(
                    'The contract cannot be closed until every eligible order is completed and its linked Sales Invoice is PAYMENT_CONFIRMED. Outstanding order(s): ' . implode('; ', $blocking),
                    409
                );
            }

            $now = date('Y-m-d H:i:s');
            $this->db->table('credit_contracts')
                ->where('id', (string) $id)
                ->where('status', 'ACTIVE')
                ->update([
                    'status' => 'COMPLETED',
                    'finalized_by' => $this->actorId(),
                    'finalized_at' => $now,
                    'finalization_reason' => $reason,
                    'updated_at' => $now,
                    'version' => ((int) ($contract['version'] ?? 1)) + 1,
                ]);
            if ($this->db->affectedRows() !== 1) {
                throw new \RuntimeException('Contract status could not be changed to COMPLETED.');
            }
            $this->addStatusHistory((string) $id, 'ACTIVE', 'COMPLETED', 'CLOSED', $reason);
            $this->addFinancialHistory(
                (string) $id,
                'CREDIT_CONTRACT_CLOSED',
                'Credit contract closed by Finance after all eligible order invoices were payment confirmed.',
                null,
                ['reason' => $reason, 'invoiceIds' => $eligibleInvoiceIds]
            );
            if ($this->db->transStatus() === false) {
                throw new \RuntimeException('Unable to save credit contract closure.');
            }
            $this->db->transCommit();
            return $this->respond([
                'success' => true,
                'message' => 'Credit contract completed successfully.',
                'data' => $this->mapContract($this->findContract((string) $id)),
            ]);
        } catch (Throwable $e) {
            $this->db->transRollback();
            $this->logError('Credit contract close failed', $e);
            return $this->failServerError('Unable to close credit contract.');
        }
    }

    /* ============================================================
     * CONTRACT DISPATCHES (CREDIT CONTRACTS)
     * ============================================================ */

    /**
     * Read the saved HATI DO number from the sales invoice line linked to an order.
     */
    private function doNumberForCreditOrder(string $orderId): ?string
    {
        $line = $this->db->table('sales_invoice_lines')
            ->select('do_number')
            ->where('credit_contract_order_id', $orderId)
            ->orderBy('created_at', 'ASC')
            ->get()
            ->getRowArray();

        if (!$line) {
            return null;
        }

        $number = trim((string) ($line['do_number'] ?? ''));

        if ($number === '') {
            return null;
        }

        // Normalize previously generated HATI-CC-023-0001 numbers for
        // display and printing without changing the saved invoice record.
        if (preg_match('/^HATI-CC-([0-9]{3})-([0-9]{4})$/', $number, $matches)) {
            return 'HATI-CC' . $matches[1] . '-' . $matches[2];
        }

        return $number;
    }

    /**
     * Return the three-digit credit-contract identifier used in HATI DO numbers.
     *
     * Examples:
     *   CC023   -> CC023
     *   CC-023  -> CC023
     *   23      -> CC023
     *
     * The resulting HATI DO format is HATI-CC023-0002:
     * exactly two hyphens, three digits after CC, and a four-digit sequence.
     */
    private function creditContractNumberSegment(string $contractNumber): string
    {
        $digits = preg_replace('/[^0-9]/', '', $contractNumber);

        if ($digits === '') {
            throw new \RuntimeException('Credit contract number does not contain a numeric identifier.');
        }

        $number = (int) $digits;

        if ($number < 1 || $number > 999) {
            throw new \RuntimeException('Credit contract number must be between 001 and 999.');
        }

        return 'CC' . str_pad((string) $number, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Allocate and persist a contract-specific HATI DO number.
     * Format: HATI-CC023-0002.
     * Must be called inside an active database transaction.
     */
    private function assignDoNumberForCreditOrder(array $contract, string $orderId): ?string
    {
        $contractId = trim((string) ($contract['id'] ?? ''));
        $contractNumber = trim((string) ($contract['contract_number'] ?? ''));

        if ($contractId === '' || $contractNumber === '') {
            throw new \RuntimeException('Credit contract ID or contract number is missing.');
        }

        $line = $this->db->table('sales_invoice_lines')
            ->select('id, do_number')
            ->where('credit_contract_order_id', $orderId)
            ->orderBy('created_at', 'ASC')
            ->get()
            ->getRowArray();

        if (!$line) {
            return null;
        }

        // Serialize allocations so concurrent orders cannot receive the same number.
        $this->db->query('SELECT pg_advisory_xact_lock(734921, 99)');

        $line = $this->db->table('sales_invoice_lines')
            ->select('id, do_number')
            ->where('id', (string) $line['id'])
            ->get()
            ->getRowArray();

        if (!$line) {
            return null;
        }

        $contractSegment = $this->creditContractNumberSegment($contractNumber);
        $prefix = 'HATI-' . $contractSegment;
        $existing = trim((string) ($line['do_number'] ?? ''));

        // Keep an already assigned number only when it exactly matches
        // HATI-CC999-9999 (three contract digits and four sequence digits).
        if (preg_match('/^' . preg_quote($prefix, '/') . '-[0-9]{4}$/', $existing)) {
            return $existing;
        }

        // Include legacy HATI-CC-023-0001 values when finding the last
        // sequence so converting to the new format never reuses a number.
        $last = $this->db->query(
            "SELECT COALESCE(
                MAX(CAST(regexp_replace(sil.do_number, '^.*-', '') AS BIGINT)),
                0
            ) AS last_number
            FROM sales_invoice_lines sil
            INNER JOIN credit_contract_orders cco
                ON cco.id = sil.credit_contract_order_id
            WHERE cco.contract_id = ?
              AND regexp_replace(sil.do_number, '^.*-', '') ~ '^[0-9]+$'",
            [$contractId]
        )->getRowArray();

        $next = ((int) ($last['last_number'] ?? 0)) + 1;
        $doNumber = $prefix . '-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);

        $this->db->table('sales_invoice_lines')
            ->where('id', (string) $line['id'])
            ->update(['do_number' => $doNumber]);

        if ($this->db->transStatus() === false) {
            throw new \RuntimeException('Unable to save the credit contract HATI DO number.');
        }

        return $doNumber;
    }

    /** Return the next contract-specific HATI DO number for a non-reserving preview. */
    private function nextCreditDoNumber(array $contract): string
    {
        $contractId = trim((string) ($contract['id'] ?? ''));
        $contractNumber = trim((string) ($contract['contract_number'] ?? ''));

        if ($contractId === '' || $contractNumber === '') {
            throw new \RuntimeException('Credit contract ID or contract number is missing.');
        }

        $contractSegment = $this->creditContractNumberSegment($contractNumber);
        $prefix = 'HATI-' . $contractSegment;
        $last = $this->db->query(
            "SELECT COALESCE(
                MAX(CAST(regexp_replace(sil.do_number, '^.*-', '') AS BIGINT)),
                0
            ) AS last_number
            FROM sales_invoice_lines sil
            INNER JOIN credit_contract_orders cco
                ON cco.id = sil.credit_contract_order_id
            WHERE cco.contract_id = ?
              AND regexp_replace(sil.do_number, '^.*-', '') ~ '^[0-9]+$'",
            [$contractId]
        )->getRowArray();

        $next = ((int) ($last['last_number'] ?? 0)) + 1;

        return $prefix . '-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    private function mapDispatch(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'contractType' => (string) $row['contract_type'],
            'contractId' => (string) ($row['credit_contract_id'] ?? ''),
            'contractOrderId' => (string) ($row['credit_contract_order_id'] ?? ''),
            'contractNumber' => (string) ($row['contract_number'] ?? ''),
            'orderReferenceNo' => (string) ($row['order_reference_no'] ?? ''),
            'deliveryNo' => (string) $row['delivery_no'],
            'doNumber' => !empty($row['credit_contract_order_id'])
                ? $this->doNumberForCreditOrder((string) $row['credit_contract_order_id'])
                : null,
            'dispatchDate' => $this->dispatchDateToEpoch($row['dispatch_date'] ?? null),
            'customerName' => (string) $row['customer_name'],
            'aggregateName' => (string) $row['aggregate_name'],
            'location' => $row['location'] ?? null,
            'truckPlateNo' => $row['truck_plate_no'] ?? null,
            'miningNo' => $row['mining_no'] ?? null,
            'cbm' => (float) $row['cbm'],
            'receivedDate' => $this->dispatchDateToEpoch($row['received_date'] ?? null),
            'receivedBy' => $row['received_by'] ?? null,
            'remark' => $row['remark'] ?? null,
            'createdAt' => !empty($row['created_at'])
                ? strtotime($row['created_at']) * 1000
                : null,
            'updatedAt' => !empty($row['updated_at'])
                ? strtotime($row['updated_at']) * 1000
                : null,
        ];
    }

    private function dispatchDateToEpoch($value): ?int
    {
        if (!$value) {
            return null;
        }

        $timestamp = strtotime((string) $value . ' 12:00:00 UTC');

        return $timestamp === false ? null : $timestamp * 1000;
    }

    /**
     * List dispatches created for one credit contract order.
     * GET /api/credit-contracts/{contractId}/orders/{orderId}/dispatches
     */
    public function orderDispatches($contractId = null, $orderId = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireSalesOrFinance()) {
            return $response;
        }

        if (!$this->validUuid($contractId) || !$this->validUuid($orderId)) {
            return $this->failValidationErrors(
                'Invalid credit contract or order ID.'
            );
        }

        $contract = $this->findContract((string) $contractId);

        if (
            !$contract ||
            (!$this->isFinance() && $contract['status'] !== 'ACTIVE')
        ) {
            return $this->failNotFound('Credit contract not found.');
        }

        $order = $this->db->table('credit_contract_orders')
            ->where('id', (string) $orderId)
            ->where('contract_id', (string) $contractId)
            ->get()
            ->getRowArray();

        if (!$order) {
            return $this->failNotFound(
                'The order does not belong to this credit contract.'
            );
        }

        $rows = $this->db->table('contract_dispatches')
            ->where('contract_type', 'CREDIT')
            ->where('credit_contract_id', (string) $contractId)
            ->where('credit_contract_order_id', (string) $orderId)
            ->orderBy('created_at', 'DESC')
            ->get()
            ->getResultArray();

        return $this->respond([
            'success' => true,
            'data' => array_map(
                fn ($row) => $this->mapDispatch($row),
                $rows
            ),
        ]);
    }

    /**
     * Create the dispatch automatically as part of the credit-order transaction.
     * Optional fields may be omitted; receiving information is always recorded later.
     */
    private function createCreditOrderDispatchRecord(
    array $contract,
    array $order,
    array $dispatchInput = []
): array {
    $contractId = (string) $contract['id'];
    $orderId = (string) $order['id'];

    $truckPlateNo = trim((string) (
        $dispatchInput['truckPlateNo'] ?? $dispatchInput['truck_plate_no'] ?? ''
    ));

    $miningNo = trim((string) (
        $dispatchInput['miningNo'] ?? $dispatchInput['mining_no'] ?? ''
    ));

    // Always use the location saved on the credit contract.
    $location = trim((string) ($contract['location'] ?? ''));

    $receivedBy = trim((string) (
        $dispatchInput['receivedBy'] ?? $dispatchInput['received_by'] ?? ''
    ));

    $remark = trim((string) ($dispatchInput['remark'] ?? ''));

    $cbm = round((float) $order['quantity'], 2);

    if (!is_finite($cbm) || $cbm <= 0) {
        throw new \DomainException(
            'The order must have a valid quantity before dispatch creation.'
        );
    }

    $doNumber = $this->assignDoNumberForCreditOrder($contract, (string) $orderId);

    if ($doNumber === null) {
        throw new \RuntimeException(
            'The sales invoice line for this credit contract order was not found.'
        );
    }

    $this->db->query('SELECT pg_advisory_xact_lock(734921, 99)');

    $lastDelivery = $this->db->query(
        "SELECT COALESCE(MAX(CAST(delivery_no AS BIGINT)), 0) AS last_number
         FROM contract_dispatches
         WHERE contract_type = 'CREDIT'
           AND credit_contract_id = ?
           AND delivery_no ~ '^[0-9]+$'",
        [$contractId]
    )->getRowArray();

    $deliveryNo = str_pad(
        (string) (((int) ($lastDelivery['last_number'] ?? 0)) + 1),
        4,
        '0',
        STR_PAD_LEFT
    );

    $localNow = new \DateTimeImmutable(
        'now',
        new \DateTimeZone('Africa/Addis_Ababa')
    );

    $now = $localNow->format('Y-m-d H:i:s');

    $this->db->table('contract_dispatches')->insert([
        'contract_type' => 'CREDIT',
        'contract_id' => null,
        'contract_order_id' => null,
        'credit_contract_id' => $contractId,
        'credit_contract_order_id' => $orderId,
        'delivery_no' => $deliveryNo,
        'dispatch_date' => $localNow->format('Y-m-d'),
        'customer_name' => (string) $contract['customer_name'],
        'aggregate_name' => (string) $order['aggregate'],

        // Contract location is used automatically.
        'location' => $location !== '' ? $location : null,

        'truck_plate_no' => $truckPlateNo !== '' ? $truckPlateNo : null,
        'mining_no' => $miningNo !== '' ? $miningNo : null,
        'cbm' => $cbm,
        'received_date' => null,

        // Save the person entered during dispatch creation.
        'received_by' => $receivedBy !== '' ? $receivedBy : null,

        'remark' => $remark !== '' ? $remark : null,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    if ($this->db->transStatus() === false) {
        throw new \RuntimeException(
            'Database transaction failed while creating the credit dispatch.'
        );
    }

    $dispatchId = $this->db->insertID();

    if (!$dispatchId) {
        throw new \RuntimeException(
            'Credit dispatch was inserted but its generated ID could not be retrieved.'
        );
    }

    $saved = $this->db->table('contract_dispatches')
        ->where('id', $dispatchId)
        ->where('contract_type', 'CREDIT')
        ->get()
        ->getRowArray();

    if (!$saved) {
        throw new \RuntimeException(
            'Credit dispatch was inserted but could not be retrieved.'
        );
    }

    return $saved;
}

    /**
     * Create a dispatch for one credit contract order.
     * Dispatch details are optional. CBM is taken from the order quantity.
     * Delivery No. and HATI DO No. are allocated per credit contract.
     * POST /api/credit-contracts/{contractId}/orders/{orderId}/dispatches
     */public function createOrderDispatch($contractId = null, $orderId = null)
{
    if ($response = $this->authenticate()) {
        return $response;
    }

    if (!$this->isSales() && !$this->isFinance()) {
        return $this->failForbidden(
            'You are not authorized to create dispatches.'
        );
    }

    if (!$this->validUuid($contractId) || !$this->validUuid($orderId)) {
        return $this->failValidationErrors(
            'Invalid credit contract or order ID.'
        );
    }

    $input = $this->input();

    // Delivery No. is entered manually by Sales.
    $deliveryNo = trim((string) (
        $input['deliveryNo'] ?? $input['delivery_no'] ?? ''
    ));

    $truckPlateNo = trim((string) (
        $input['truckPlateNo'] ?? $input['truck_plate_no'] ?? ''
    ));

    $miningNo = trim((string) (
        $input['miningNo'] ?? $input['mining_no'] ?? ''
    ));

    $receivedBy = trim((string) (
        $input['receivedBy'] ?? $input['received_by'] ?? ''
    ));

    $remark = trim((string) ($input['remark'] ?? ''));

    if ($deliveryNo === '') {
        return $this->failValidationErrors(
            'Delivery No. is required. Please enter the delivery number.'
        );
    }

    if (strlen($deliveryNo) > 50) {
        return $this->failValidationErrors(
            'Delivery No. cannot exceed 50 characters.'
        );
    }

    $this->db->transBegin();

    try {
        $contract = $this->findContract((string) $contractId, true);

        if (!$contract) {
            throw new \DomainException('Credit contract not found.');
        }

        if ($contract['status'] !== 'ACTIVE') {
            throw new \DomainException(
                'Dispatches can only be created for active credit contracts.'
            );
        }

        $order = $this->db->query(
            'SELECT * FROM credit_contract_orders
             WHERE id = ? AND contract_id = ?
             FOR UPDATE',
            [(string) $orderId, (string) $contractId]
        )->getRowArray();

        if (!$order) {
            throw new \DomainException(
                'The order does not belong to this credit contract.'
            );
        }

        $cbm = round((float) $order['quantity'], 2);

        if (!is_finite($cbm) || $cbm <= 0) {
            throw new \DomainException(
                'The order must have a valid quantity before dispatch creation.'
            );
        }

        // Keep the existing dispatch lock.
        $this->db->query(
            'SELECT pg_advisory_xact_lock(734921, 99)'
        );

        // Delivery No. must be unique within this credit contract.
        $duplicateDelivery = $this->db->table('contract_dispatches')
            ->where('contract_type', 'CREDIT')
            ->where('credit_contract_id', (string) $contractId)
            ->where('delivery_no', $deliveryNo)
            ->countAllResults();

        if ($duplicateDelivery > 0) {
            throw new \DomainException(
                'Delivery No. "' . $deliveryNo .
                '" has already been used for this credit contract. Please enter a different number.'
            );
        }

        // Allocate or reuse the contract-specific HATI DO number.
        $doNumber = $this->assignDoNumberForCreditOrder($contract, (string) $orderId);

        if ($doNumber === null) {
            throw new \RuntimeException(
                'The sales invoice line for this credit contract order was not found.'
            );
        }

        $localNow = new \DateTimeImmutable(
            'now',
            new \DateTimeZone('Africa/Addis_Ababa')
        );

        $now = $localNow->format('Y-m-d H:i:s');

        // Always take the location from the credit contract.
        $location = trim((string) ($contract['location'] ?? ''));

        $this->db->table('contract_dispatches')->insert([
            'contract_type' => 'CREDIT',
            'contract_id' => null,
            'contract_order_id' => null,
            'credit_contract_id' => (string) $contractId,
            'credit_contract_order_id' => (string) $orderId,

            // Save the exact Delivery No. entered by Sales.
            'delivery_no' => $deliveryNo,

            'dispatch_date' => $localNow->format('Y-m-d'),
            'customer_name' => (string) $contract['customer_name'],
            'aggregate_name' => (string) $order['aggregate'],
            'location' => $location !== '' ? $location : null,
            'truck_plate_no' => $truckPlateNo !== '' ? $truckPlateNo : null,
            'mining_no' => $miningNo !== '' ? $miningNo : null,
            'cbm' => $cbm,
            'received_date' => null,
            'received_by' => $receivedBy !== '' ? $receivedBy : null,
            'remark' => $remark !== '' ? $remark : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($this->db->transStatus() === false) {
            throw new \RuntimeException(
                'Database transaction failed while creating credit dispatch.'
            );
        }

        $dispatchId = $this->db->insertID();

        if (!$dispatchId) {
            throw new \RuntimeException(
                'Dispatch was created but its ID could not be retrieved.'
            );
        }

        $saved = $this->db->table('contract_dispatches')
            ->where('id', $dispatchId)
            ->where('contract_type', 'CREDIT')
            ->get()
            ->getRowArray();

        if (!$saved) {
            throw new \RuntimeException(
                'Dispatch was created but could not be retrieved.'
            );
        }

        $this->db->transCommit();

        return $this->respondCreated([
            'success' => true,
            'message' => 'Credit contract dispatch created successfully.',
            'data' => $this->mapDispatch($saved),
        ]);

    } catch (Throwable $e) {
        $this->db->transRollback();

        if ($e instanceof \DomainException) {
            return $this->fail($e->getMessage(), 422);
        }

        $this->logError(
            'Credit contract dispatch creation failed',
            $e
        );

        return $this->failServerError(
            'Unable to create credit dispatch.'
        );
    }
}

    /**
     * Record receiver details after delivery.
     * PUT /api/credit-contracts/dispatches/{dispatchId}/receiving
     */
    public function updateDispatchReceiving($dispatchId = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireSalesOrFinance()) {
            return $response;
        }

        if (!is_numeric($dispatchId) || (int) $dispatchId <= 0) {
            return $this->failValidationErrors('Invalid dispatch ID.');
        }

        $dispatch = $this->db->table('contract_dispatches')
            ->where('id', (int) $dispatchId)
            ->where('contract_type', 'CREDIT')
            ->get()
            ->getRowArray();

        if (!$dispatch) {
            return $this->failNotFound('Credit contract dispatch not found.');
        }

        $input = $this->input();

        $receivedDate = $this->toDate(
            $input['receivedDate'] ?? $input['received_date'] ?? null
        );

        $receivedBy = trim((string) (
            $input['receivedBy'] ?? $input['received_by'] ?? ''
        ));

        if (!$receivedDate) {
            return $this->failValidationErrors(
                'A valid received date is required.'
            );
        }

        if ($receivedBy === '') {
            return $this->failValidationErrors(
                'Received by is required.'
            );
        }

        $this->db->table('contract_dispatches')
            ->where('id', (int) $dispatchId)
            ->where('contract_type', 'CREDIT')
            ->update([
                'received_date' => $receivedDate,
                'received_by' => $receivedBy,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        $updated = $this->db->table('contract_dispatches')
            ->where('id', (int) $dispatchId)
            ->where('contract_type', 'CREDIT')
            ->get()
            ->getRowArray();

        if (!$updated) {
            return $this->failServerError(
                'Unable to retrieve the updated credit dispatch.'
            );
        }

        return $this->respond([
            'success' => true,
            'data' => $this->mapDispatch($updated),
        ]);
    }

    /* ============================================================
     * ORDERS
     * ============================================================ */

    public function orders($id = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireSalesOrFinance()) {
            return $response;
        }

        $contract = $this->findContract((string) $id);

        if (!$contract) {
            return $this->failNotFound('Credit contract not found.');
        }

        if (!$this->isFinance() && $contract['status'] !== 'ACTIVE') {
            return $this->failNotFound('Credit contract not found.');
        }

        return $this->respond([
            'success' => true,
            'data' => $this->getOrders((string) $id),
        ]);
    }

    
public function createOrder($id = null)
{
    if ($response = $this->authenticate()) {
        return $response;
    }

    if ($response = $this->requireSalesOrFinance()) {
        return $response;
    }

    $input = $this->input();

    $quantity = is_numeric($input['quantity'] ?? null)
        ? (float) $input['quantity']
        : 0;

    $unitPrice = $this->amount($input['unitPrice'] ?? null);
    $aggregate = trim((string) ($input['aggregate'] ?? ''));
    $orderDate = $this->toDate($input['orderDate'] ?? null);

    if (
        !in_array($aggregate, ['00', '01', '02'], true) ||
        !is_finite($quantity) ||
        $quantity <= 0 ||
        $unitPrice === null ||
        $orderDate === null
    ) {
        return $this->failValidationErrors(
            'Aggregate, positive quantity, valid unit price and order date are required.'
        );
    }

    $this->db->transBegin();

    try {
        $contract = $this->findContract((string) $id, true);

        if (!$contract) {
            $this->db->transRollback();
            return $this->failNotFound('Credit contract not found.');
        }

        if ($contract['status'] !== 'ACTIVE') {
            $this->db->transRollback();
            return $this->fail(
                'Orders can only be added to active credit contracts.',
                409
            );
        }

        $orderId = $this->uuid();
        $orderNumber = $this->nextOrderNumber((string) $id);
        $lineTotal = round($quantity * $unitPrice, 2);
        $now = date('Y-m-d H:i:s');

        $this->db->table('credit_contract_orders')->insert([
            'id' => $orderId,
            'contract_id' => $id,
            'order_number' => $orderNumber,
            'aggregate' => $aggregate,
            'quantity' => $quantity,
            'unit' => trim((string) ($input['unit'] ?? 'm³')) ?: 'm³',
            'unit_price' => $unitPrice,
            'line_total_excl_vat' => $lineTotal,
            'royalty_invoice_number' =>
                trim((string) ($input['royaltyInvoiceNumber'] ?? '')) ?: null,
            'order_date' => $orderDate,
            'status' => 'COMPLETED',
            'completed_by' => $this->actorId(),
            'royalty_source_key' => 'credit-contract-order:' . $orderId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $order = $this->db->table('credit_contract_orders')
            ->where('id', $orderId)
            ->get()
            ->getRowArray();

        if (!$order) {
            throw new \RuntimeException(
                'Unable to retrieve the saved credit order.'
            );
        }

        $invoice = $this->createOrderInvoice($contract, $order);

        // Create dispatch automatically with the order.
        $dispatchInput = is_array($input['dispatch'] ?? null)
            ? $input['dispatch']
            : [];

        $dispatch = $this->createCreditOrderDispatchRecord(
            $contract,
            $order,
            $dispatchInput
        );

        if (empty($dispatch['id'])) {
            throw new \RuntimeException(
                'Unable to retrieve the created dispatch record.'
            );
        }

        $this->db->table('credit_contract_order_history')->insert([
            'id' => $this->uuid(),
            'contract_id' => $id,
            'order_id' => $orderId,
            'action' => 'ORDER_COMPLETED',
            'old_values' => null,
            'new_values' => json_encode([
                'orderNumber' => $orderNumber,
                'aggregate' => $aggregate,
                'quantity' => $quantity,
                'unitPrice' => $unitPrice,
                'lineTotalExclVat' => $lineTotal,
                'salesInvoiceId' => $invoice['id'],
                'salesInvoiceNumber' => $invoice['invoice_number'],
                'dispatchId' => (string) $dispatch['id'],
                'deliveryNo' => (string) $dispatch['delivery_no'],
                'doNumber' => $this->doNumberForCreditOrder((string) $orderId),
            ]),
            'actor_id' => $this->actorId(),
            'created_at' => $now,
        ]);

        if ($this->db->transStatus() === false) {
            throw new \RuntimeException(
                'Unable to save credit contract order and Sales Invoice.'
            );
        }

        $this->db->transCommit();

        // Reload both records after saving.
        $order = $this->db->table('credit_contract_orders')
            ->where('id', $orderId)
            ->get()
            ->getRowArray();

        $dispatch = $this->db->table('contract_dispatches')
            ->where('id', $dispatch['id'])
            ->get()
            ->getRowArray();

        if (!$order || !$dispatch) {
            throw new \RuntimeException(
                'Unable to retrieve the saved order or dispatch record.'
            );
        }

        return $this->respondCreated([
            'success' => true,
            'message' => 'Credit contract order, Sales Invoice and dispatch were created.',
            'data' => array_merge(
                $this->mapOrder($order),
                [
                    'dispatch' => $this->mapDispatch($dispatch),
                ]
            ),
        ]);
    } catch (Throwable $e) {
        $this->db->transRollback();
        $this->logError('Credit contract order create failed', $e);

        return $this->failServerError(
            'Unable to add credit contract order.'
        );
    }
}



public function updateOrder($id = null, $orderId = null)
{
    if ($response = $this->authenticate()) {
        return $response;
    }

    if ($response = $this->requireSalesOrFinance()) {
        return $response;
    }

    if (
        !$this->validUuid($id) ||
        !$this->validUuid($orderId)
    ) {
        return $this->failValidationErrors(
            'Invalid credit contract or order ID.'
        );
    }

    $input = $this->input();

    // Payment-dialog quantity corrections use a separate transaction.
    if (filter_var(
        $input['paymentQuantityOnly'] ?? false,
        FILTER_VALIDATE_BOOLEAN
    )) {
        return $this->updatePaymentOrderQuantity(
            $id,
            $orderId,
            $input
        );
    }

    $this->db->transBegin();

    try {
        /* ----------------------------------------------------------
         * 1. Lock and validate the credit contract
         * ---------------------------------------------------------- */

        $contract = $this->findContract((string) $id, true);

        if (!$contract) {
            $this->db->transRollback();

            return $this->failNotFound(
                'Credit contract not found.'
            );
        }

        if ($contract['status'] !== 'ACTIVE') {
            $this->db->transRollback();

            return $this->fail(
                'Orders cannot be edited after the credit contract is completed.',
                409
            );
        }

        /* ----------------------------------------------------------
         * 2. Lock and validate the credit contract order
         * ---------------------------------------------------------- */

        $order = $this->db->query(
            'SELECT *
             FROM credit_contract_orders
             WHERE id = ?
               AND contract_id = ?
             FOR UPDATE',
            [(string) $orderId, (string) $id]
        )->getRowArray();

        if (!$order) {
            $this->db->transRollback();

            return $this->failNotFound(
                'Credit contract order not found.'
            );
        }

        /*
         * Do not validate the order status here.
         *
         * A rejected order may have status PENDING because its
         * previous correction was already submitted to Finance.
         *
         * We must first inspect the linked invoice status to decide
         * whether another correction is permitted.
         */

        if (
            !$this->isFinance() &&
            (string) ($order['completed_by'] ?? '') !==
                (string) $this->actorId()
        ) {
            $this->db->transRollback();

            return $this->failForbidden(
                'Only the salesperson who completed this order or Finance can edit it.'
            );
        }

        /* ----------------------------------------------------------
         * 3. Find and lock the existing Sales Invoice
         * ---------------------------------------------------------- */

        $invoice = $this->invoiceForOrder((string) $orderId);

        if (!$invoice) {
            $this->db->transRollback();

            return $this->fail(
                'The Sales Invoice linked to this credit contract order could not be found.',
                409
            );
        }

        $invoice = $this->db->query(
            'SELECT *
             FROM sales_invoices
             WHERE id = ?
             FOR UPDATE',
            [(string) $invoice['id']]
        )->getRowArray();

        if (!$invoice) {
            $this->db->transRollback();

            return $this->failNotFound(
                'The linked Sales Invoice could not be found.'
            );
        }

        $originalInvoiceStatus = strtoupper(
            trim((string) ($invoice['status'] ?? ''))
        );

        /*
         * Only DRAFT and REJECTED invoices may be corrected.
         *
         * REJECTED is deliberately allowed regardless of whether
         * the credit order currently has status COMPLETED or PENDING.
         */

        if (!in_array(
            $originalInvoiceStatus,
            ['DRAFT', 'REJECTED'],
            true
        )) {
            $this->db->transRollback();

            return $this->fail(
                'Only draft or rejected Sales Invoices can be corrected.',
                409
            );
        }

        $invoiceWasRejected =
            $originalInvoiceStatus === 'REJECTED';

        /*
         * Order status validation:
         *
         * COMPLETED + DRAFT     = allowed
         * COMPLETED + REJECTED  = allowed
         * PENDING   + REJECTED  = allowed
         *
         * PENDING + DRAFT and all other combinations are rejected.
         */

        $orderStatus = strtoupper(
            trim((string) ($order['status'] ?? ''))
        );

        $validOrderStatus =
            $orderStatus === 'COMPLETED' ||
            (
                $orderStatus === 'PENDING' &&
                $invoiceWasRejected
            );

        if (!$validOrderStatus) {
            $this->db->transRollback();

            return $this->fail(
                'This credit contract order cannot be corrected in its current status.',
                409
            );
        }

        /* ----------------------------------------------------------
         * 4. Validate corrected order information
         * ---------------------------------------------------------- */

        $quantity = is_numeric($input['quantity'] ?? null)
            ? (float) $input['quantity']
            : 0;

        $unitPrice = $this->amount(
            $input['unitPrice'] ?? null
        );

        $aggregate = trim(
            (string) ($input['aggregate'] ?? '')
        );

        $orderDate = $this->toDate(
            $input['orderDate'] ?? null
        );

        if (
            !in_array($aggregate, ['00', '01', '02'], true) ||
            !is_finite($quantity) ||
            $quantity <= 0 ||
            $unitPrice === null ||
            $orderDate === null
        ) {
            $this->db->transRollback();

            return $this->failValidationErrors(
                'Aggregate, positive quantity, valid unit price and order date are required.'
            );
        }

        $lineTotal = round($quantity * $unitPrice, 2);

        $now = date('Y-m-d H:i:s');

        /* ----------------------------------------------------------
         * 5. Capture old order values for history
         * ---------------------------------------------------------- */

        $oldValues = [
            'status' => $order['status'],
            'aggregate' => $order['aggregate'],
            'quantity' => (float) $order['quantity'],
            'unit' => $order['unit'],
            'unitPrice' => (float) $order['unit_price'],
            'lineTotalExclVat' =>
                (float) $order['line_total_excl_vat'],
            'royaltyInvoiceNumber' =>
                $order['royalty_invoice_number'] ?? null,
            'orderDate' => $order['order_date'],
            'salesInvoiceId' => $invoice['id'],
            'salesInvoiceNumber' => $invoice['invoice_number'],
            'salesInvoiceStatus' => $originalInvoiceStatus,
        ];

        /* ----------------------------------------------------------
         * 6. Update the existing credit contract order
         * ---------------------------------------------------------- */

        $orderUpdate = [
            'aggregate' => $aggregate,
            'quantity' => $quantity,
            'unit' => trim(
                (string) (
                    $input['unit'] ?? $order['unit']
                )
            ) ?: 'm³',
            'unit_price' => $unitPrice,
            'line_total_excl_vat' => $lineTotal,
            'royalty_invoice_number' => trim(
                (string) (
                    $input['royaltyInvoiceNumber']
                    ?? $order['royalty_invoice_number']
                    ?? ''
                )
            ) ?: null,
            'order_date' => $orderDate,
            'last_edited_by' => $this->actorId(),
            'edited_at' => $now,
            'updated_at' => $now,
        ];

        $this->db->table('credit_contract_orders')
            ->where('id', (string) $orderId)
            ->where('contract_id', (string) $id)
            ->update($orderUpdate);

        /* ----------------------------------------------------------
         * 7. Update existing dispatch records, if supplied
         *
         * Existing dispatch IDs, delivery numbers and relationships
         * are preserved.
         * ---------------------------------------------------------- */

        $dispatchHistory = [];

        if (array_key_exists('dispatches', $input)) {
            if (!is_array($input['dispatches'])) {
                $this->db->transRollback();

                return $this->failValidationErrors(
                    'Dispatches must be supplied as an array.'
                );
            }

            $seenDispatchIds = [];

            foreach ($input['dispatches'] as $dispatchInput) {
                if (!is_array($dispatchInput)) {
                    $this->db->transRollback();

                    return $this->failValidationErrors(
                        'Invalid dispatch information supplied.'
                    );
                }

                $dispatchId = trim(
                    (string) (
                        $dispatchInput['id']
                        ?? $dispatchInput['dispatchId']
                        ?? $dispatchInput['dispatch_id']
                        ?? ''
                    )
                );

                if (
                    $dispatchId === '' ||
                    !ctype_digit($dispatchId) ||
                    (int) $dispatchId <= 0
                ) {
                    $this->db->transRollback();

                    return $this->failValidationErrors(
                        'Every dispatch must have a valid existing dispatch ID.'
                    );
                }

                if (isset($seenDispatchIds[$dispatchId])) {
                    $this->db->transRollback();

                    return $this->failValidationErrors(
                        'Duplicate dispatch IDs were supplied.'
                    );
                }

                $seenDispatchIds[$dispatchId] = true;

                /* Lock and verify dispatch ownership. */

                $existingDispatch = $this->db->query(
                    'SELECT *
                     FROM contract_dispatches
                     WHERE id = ?
                       AND contract_type = ?
                       AND credit_contract_id = ?
                       AND credit_contract_order_id = ?
                     FOR UPDATE',
                    [
                        (int) $dispatchId,
                        'CREDIT',
                        (string) $id,
                        (string) $orderId,
                    ]
                )->getRowArray();

                if (!$existingDispatch) {
                    $this->db->transRollback();

                    return $this->failValidationErrors(
                        'One or more dispatch records do not belong to this credit contract order.'
                    );
                }

                /* Validate dispatch date. */

                $dispatchDateInput =
                    $dispatchInput['dispatchDate']
                    ?? $dispatchInput['dispatch_date']
                    ?? null;

                $dispatchDate = $this->toDate(
                    $dispatchDateInput
                );

                /* Validate CBM. */

                $cbmInput = $dispatchInput['cbm'] ?? null;

                $cbm = is_numeric($cbmInput)
                    ? (float) $cbmInput
                    : -1;

                if (
                    $dispatchDate === null ||
                    !is_finite($cbm) ||
                    $cbm <= 0
                ) {
                    $this->db->transRollback();

                    return $this->failValidationErrors(
                        'Every dispatch requires a valid dispatch date and positive CBM quantity.'
                    );
                }

                $truckPlateNo = trim(
                    (string) (
                        $dispatchInput['truckPlateNo']
                        ?? $dispatchInput['truck_plate_no']
                        ?? ''
                    )
                );

                $miningNo = trim(
                    (string) (
                        $dispatchInput['miningNo']
                        ?? $dispatchInput['mining_no']
                        ?? ''
                    )
                );

                $receivedBy = trim(
                    (string) (
                        $dispatchInput['receivedBy']
                        ?? $dispatchInput['received_by']
                        ?? ''
                    )
                );

                $remark = trim(
                    (string) (
                        $dispatchInput['remark'] ?? ''
                    )
                );

                /* Update editable dispatch information. */

                $this->db->table('contract_dispatches')
                    ->where('id', (int) $dispatchId)
                    ->where('contract_type', 'CREDIT')
                    ->where('credit_contract_id', (string) $id)
                    ->where(
                        'credit_contract_order_id',
                        (string) $orderId
                    )
                    ->update([
                        'dispatch_date' => $dispatchDate,
                        'cbm' => $cbm,
                        'truck_plate_no' =>
                            $truckPlateNo !== ''
                                ? $truckPlateNo
                                : null,
                        'mining_no' =>
                            $miningNo !== ''
                                ? $miningNo
                                : null,
                        'received_by' =>
                            $receivedBy !== ''
                                ? $receivedBy
                                : null,
                        'remark' =>
                            $remark !== ''
                                ? $remark
                                : null,
                        'updated_at' => $now,
                    ]);

                $dispatchHistory[] = [
                    'id' => (int) $dispatchId,
                    'old' => [
                        'dispatchDate' =>
                            $existingDispatch['dispatch_date'],
                        'cbm' =>
                            (float) $existingDispatch['cbm'],
                        'truckPlateNo' =>
                            $existingDispatch['truck_plate_no'] ?? null,
                        'miningNo' =>
                            $existingDispatch['mining_no'] ?? null,
                        'receivedBy' =>
                            $existingDispatch['received_by'] ?? null,
                        'remark' =>
                            $existingDispatch['remark'] ?? null,
                    ],
                    'new' => [
                        'dispatchDate' => $dispatchDate,
                        'cbm' => $cbm,
                        'truckPlateNo' =>
                            $truckPlateNo !== ''
                                ? $truckPlateNo
                                : null,
                        'miningNo' =>
                            $miningNo !== ''
                                ? $miningNo
                                : null,
                        'receivedBy' =>
                            $receivedBy !== ''
                                ? $receivedBy
                                : null,
                        'remark' =>
                            $remark !== ''
                                ? $remark
                                : null,
                    ],
                ];
            }
        }

        /* ----------------------------------------------------------
         * 8. Reload the corrected order
         * ---------------------------------------------------------- */

        $updatedOrder = $this->db->table('credit_contract_orders')
            ->where('id', (string) $orderId)
            ->where('contract_id', (string) $id)
            ->get()
            ->getRowArray();

        if (!$updatedOrder) {
            throw new \RuntimeException(
                'Unable to reload the corrected credit contract order.'
            );
        }

        /* ----------------------------------------------------------
         * 9. Update the EXISTING Sales Invoice
         *
         * updateOrderInvoice() must update the existing invoice and
         * its existing line, recalculate totals and royalty, and
         * change REJECTED to PENDING_FINANCE_REVIEW.
         *
         * Do not create a new Sales Invoice here.
         * ---------------------------------------------------------- */

        $this->updateOrderInvoice($updatedOrder);

        /* ----------------------------------------------------------
         * 10. Set the order status after resubmission
         *
         * Every rejected invoice correction returns the order to
         * PENDING while Finance reviews the existing invoice.
         *
         * This is now permitted on subsequent correction attempts
         * because section 3 explicitly allows PENDING + REJECTED.
         * ---------------------------------------------------------- */

        if ($invoiceWasRejected) {
            $this->db->table('credit_contract_orders')
                ->where('id', (string) $orderId)
                ->where('contract_id', (string) $id)
                ->update([
                    'status' => 'PENDING',
                    'updated_at' => $now,
                ]);
        }

        /* Reload order with its final status. */

        $updatedOrder = $this->db->table('credit_contract_orders')
            ->where('id', (string) $orderId)
            ->where('contract_id', (string) $id)
            ->get()
            ->getRowArray();

        if (!$updatedOrder) {
            throw new \RuntimeException(
                'Unable to retrieve the updated credit contract order.'
            );
        }

        /* ----------------------------------------------------------
         * 11. Reload all dispatches belonging to this order
         * ---------------------------------------------------------- */

        $dispatchRows = $this->db->table('contract_dispatches')
            ->where('contract_type', 'CREDIT')
            ->where('credit_contract_id', (string) $id)
            ->where('credit_contract_order_id', (string) $orderId)
            ->orderBy('created_at', 'DESC')
            ->get()
            ->getResultArray();

        /* ----------------------------------------------------------
         * 12. Record order correction history
         * ---------------------------------------------------------- */

        $historyNewValues = [
            'status' => $updatedOrder['status'],
            'aggregate' => $aggregate,
            'quantity' => $quantity,
            'unit' => $updatedOrder['unit'],
            'unitPrice' => $unitPrice,
            'lineTotalExclVat' => $lineTotal,
            'royaltyInvoiceNumber' =>
                $updatedOrder['royalty_invoice_number'] ?? null,
            'orderDate' => $orderDate,
            'salesInvoiceId' => $invoice['id'],
            'salesInvoiceNumber' => $invoice['invoice_number'],
            'previousInvoiceStatus' => $originalInvoiceStatus,
            'currentInvoiceStatus' => 'PENDING_FINANCE_REVIEW',
            'dispatches' => $dispatchHistory,
            'invoiceResubmitted' => $invoiceWasRejected,
        ];

        $this->db->table('credit_contract_order_history')->insert([
            'id' => $this->uuid(),
            'contract_id' => (string) $id,
            'order_id' => (string) $orderId,
            'action' => $invoiceWasRejected
                ? 'ORDER_CORRECTED_AND_RESUBMITTED'
                : 'ORDER_EDITED',
            'old_values' => json_encode(
                $oldValues,
                JSON_UNESCAPED_UNICODE
            ),
            'new_values' => json_encode(
                $historyNewValues,
                JSON_UNESCAPED_UNICODE
            ),
            'actor_id' => $this->actorId(),
            'created_at' => $now,
        ]);

        /* ----------------------------------------------------------
         * 13. Verify and commit transaction
         * ---------------------------------------------------------- */

        if ($this->db->transStatus() === false) {
            throw new \RuntimeException(
                'Credit contract order, dispatch or invoice update failed.'
            );
        }

        $this->db->transCommit();

        /* ----------------------------------------------------------
         * 14. Return updated order and dispatch information
         * ---------------------------------------------------------- */

        return $this->respond([
            'success' => true,
            'message' => $invoiceWasRejected
                ? 'Credit contract order corrected and resubmitted successfully. The Sales Invoice is now pending Finance review.'
                : 'Credit contract order, Sales Invoice and dispatch records updated successfully.',
            'data' => [
                'order' => $this->mapOrder($updatedOrder),
                'dispatches' => array_map(
                    fn ($dispatch) => $this->mapDispatch($dispatch),
                    $dispatchRows
                ),
                'invoiceResubmitted' => $invoiceWasRejected,
                'invoiceStatus' => 'PENDING_FINANCE_REVIEW',
            ],
        ]);

    } catch (\Throwable $e) {
        $this->db->transRollback();

        $this->logError(
            'Credit contract order update failed',
            $e
        );

        if ($e instanceof \DomainException) {
            return $this->fail($e->getMessage(), 422);
        }

        $this->logError(
            'Credit contract order update exception details',
            $e
        );

        return $this->failServerError(
            'Unable to update credit contract order.'
        );
    }
}


    /**
     * Save an order quantity from the Finance credit-payment dialog.
     * The credit order and its existing Sales Invoice are updated atomically.
     * The invoice status is preserved (PENDING_FINANCE_REVIEW or FINANCE_APPROVED).
     */
    
private function updatePaymentOrderQuantity($contractId, $orderId, array $input)
{
    if (!$this->isFinance()) {
        return $this->failForbidden(
            'Only Finance users can update order quantities from the payment dialog.'
        );
    }

    if (!$this->validUuid($contractId) || !$this->validUuid($orderId)) {
        return $this->failValidationErrors('Invalid credit contract or order ID.');
    }

    $quantity = is_numeric($input['quantity'] ?? null)
        ? (float) $input['quantity']
        : 0;

    if (!is_finite($quantity) || $quantity <= 0) {
        return $this->failValidationErrors('Quantity must be greater than zero.');
    }

    $this->db->transBegin();

    try {
        $contract = $this->findContract((string) $contractId, true);

        if (!$contract || ($contract['status'] ?? '') !== 'ACTIVE') {
            throw new \DomainException(
                'Only active credit contracts can have unpaid order quantities updated.'
            );
        }

        $order = $this->db->query(
            'SELECT *
             FROM credit_contract_orders
             WHERE id = ? AND contract_id = ?
             FOR UPDATE',
            [(string) $orderId, (string) $contractId]
        )->getRowArray();

        // Corrected and resubmitted orders may be PENDING.
        // Existing completed orders remain eligible as before.
        $orderStatus = strtoupper(trim((string) ($order['status'] ?? '')));

        if (
            !$order ||
            !in_array($orderStatus, ['COMPLETED', 'PENDING'], true)
        ) {
            throw new \DomainException(
                'Only completed or corrected pending credit contract orders can be updated.'
            );
        }

        $invoice = $this->invoiceForOrder((string) $orderId);

        if (!$invoice) {
            throw new \DomainException(
                'The Sales Invoice linked to this credit order could not be found.'
            );
        }

        $invoice = $this->db->query(
            'SELECT *
             FROM sales_invoices
             WHERE id = ?
             FOR UPDATE',
            [(string) $invoice['id']]
        )->getRowArray();

        if (!$invoice) {
            throw new \DomainException(
                'The linked Sales Invoice could not be found.'
            );
        }

        $status = strtoupper(trim((string) ($invoice['status'] ?? '')));

        if (!in_array($status, ['PENDING_FINANCE_REVIEW', 'FINANCE_APPROVED'], true)) {
            throw new \DomainException(
                'Only unpaid invoices pending Finance review or approved by Finance can have their quantity updated.'
            );
        }

        $alreadyPaid = $this->db->table('sales_invoice_payments')
            ->where('sales_invoice_id', $invoice['id'])
            ->countAllResults();

        if ($alreadyPaid > 0 || $status === 'PAYMENT_CONFIRMED') {
            throw new \DomainException(
                'An order with recorded payments cannot be changed here.'
            );
        }

        $unitPrice = (float) $order['unit_price'];

        $subtotal = round($quantity * $unitPrice, 2);
        $vat = round($subtotal * self::VAT_RATE, 2);
        $gross = round($subtotal + $vat, 2);

        $withholdingSettings = $this->contractWithholdingSettings(
            (string) $contractId
        );

        $amounts = $this->calculateCreditInvoiceAmounts(
            $subtotal,
            $withholdingSettings['enabled'],
            $withholdingSettings['rate'] ?: self::WITHHOLDING_RATE
        );

        $withholdingEnabled = $amounts['withholdingEnabled'];
        $withholdingRate = $amounts['withholdingRate'];
        $withholdingAmount = $amounts['withholdingAmount'];
        $net = $amounts['net'];
        $now = date('Y-m-d H:i:s');

        // Update the existing credit contract order.
        $this->db->table('credit_contract_orders')
            ->where('id', (string) $orderId)
            ->where('contract_id', (string) $contractId)
            ->update([
                'quantity' => $quantity,
                'line_total_excl_vat' => $subtotal,
                'updated_at' => $now,
            ]);

        // Update the existing linked Sales Invoice.
        // No new invoice is created.
        $this->db->table('sales_invoices')
            ->where('id', $invoice['id'])
            ->update([
                'subtotal_excl_vat' => $subtotal,
                'vat_rate' => self::VAT_RATE,
                'total_vat' => $vat,
                'total_price_incl_vat' => $gross,
                'withholding_enabled' => $withholdingEnabled,
                'withholding_rate' => $withholdingRate,
                'withholding_amount' => $withholdingAmount,
                'net_amount_after_withholding' => $net,
                'withholding_evidence_attachment_id' =>
                    $withholdingSettings['evidenceAttachmentId'],
                'updated_at' => $now,
                'version' => ((int) ($invoice['version'] ?? 1)) + 1,
            ]);

        // Update the existing invoice line for this credit order.
        $this->db->table('sales_invoice_lines')
            ->where('invoice_id', $invoice['id'])
            ->where('credit_contract_order_id', (string) $orderId)
            ->update([
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'line_total_excl_vat' => $subtotal,
                'royalty_amount' => round($subtotal * self::ROYALTY_RATE, 2),
            ]);

        // Record the quantity change in order history.
        $this->db->table('credit_contract_order_history')->insert([
            'id' => $this->uuid(),
            'contract_id' => (string) $contractId,
            'order_id' => (string) $orderId,
            'action' => 'PAYMENT_QUANTITY_UPDATED',
            'old_values' => json_encode([
                'quantity' => (float) $order['quantity'],
                'lineTotalExclVat' => (float) $order['line_total_excl_vat'],
                'invoiceAmount' => (float) (
                    $invoice['net_amount_after_withholding']
                    ?? $invoice['total_price_incl_vat']
                ),
            ], JSON_UNESCAPED_UNICODE),
            'new_values' => json_encode([
                'quantity' => $quantity,
                'lineTotalExclVat' => $subtotal,
                'invoiceSubtotal' => $subtotal,
                'invoiceVat' => $vat,
                'invoiceGross' => $gross,
                'invoiceWithholding' => $withholdingAmount,
                'invoiceNet' => $net,
                'invoiceStatus' => $status,
                'orderStatus' => $orderStatus,
            ], JSON_UNESCAPED_UNICODE),
            'actor_id' => $this->actorId(),
            'created_at' => $now,
        ]);

        if ($this->db->transStatus() === false) {
            throw new \RuntimeException(
                'The order quantity and linked invoice could not be saved.'
            );
        }

        $this->db->transCommit();

        $updatedOrder = $this->db->table('credit_contract_orders')
            ->where('id', (string) $orderId)
            ->get()
            ->getRowArray();

        return $this->respond([
            'success' => true,
            'message' => 'Order quantity and linked Sales Invoice updated successfully.',
            'data' => [
                'order' => $this->mapOrder($updatedOrder),
                'invoice' => [
                    'id' => $invoice['id'],
                    'invoiceNumber' => $invoice['invoice_number'],
                    'status' => $status,
                    'subtotalExclVat' => $subtotal,
                    'totalVat' => $vat,
                    'totalPriceInclVat' => $gross,
                    'netAmountAfterWithholding' => $net,
                ],
            ],
        ]);
    } catch (Throwable $e) {
        $this->db->transRollback();

        if ($e instanceof \DomainException) {
            return $this->fail($e->getMessage(), 422);
        }

        $this->logError('Credit payment quantity update failed', $e);

        return $this->failServerError(
            'Unable to update the order quantity and linked invoice.'
        );
    }
}


    public function cancelOrder($id = null, $orderId = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireFinance()) {
            return $response;
        }

        $reason = trim((string) ($this->input()['reason'] ?? ''));

        if ($reason === '') {
            return $this->failValidationErrors(
                'A cancellation reason is required.'
            );
        }

        $this->db->transBegin();

        try {
            $contract = $this->findContract((string) $id, true);

            if (!$contract) {
                $this->db->transRollback();
                return $this->failNotFound('Credit contract not found.');
            }

            if ($contract['status'] !== 'ACTIVE') {
                $this->db->transRollback();
                return $this->fail(
                    'Orders cannot be cancelled after contract completion.',
                    409
                );
            }

            $order = $this->db->table('credit_contract_orders')
                ->where('id', $orderId)
                ->where('contract_id', $id)
                ->get()
                ->getRowArray();

            if (!$order) {
                $this->db->transRollback();
                return $this->failNotFound('Credit contract order not found.');
            }

            if ($order['status'] === 'CANCELLED') {
                $this->db->transRollback();
                return $this->fail(
                    'This order is already cancelled.',
                    409
                );
            }

            $invoice = $this->invoiceForOrder((string) $orderId);

            if (
                $invoice &&
                !in_array($invoice['status'], ['DRAFT', 'REJECTED'], true)
            ) {
                $this->db->transRollback();
                return $this->fail(
                    'This order cannot be cancelled because its Sales Invoice has entered the approval workflow.',
                    409
                );
            }

            $now = date('Y-m-d H:i:s');

            $this->db->table('credit_contract_orders')
                ->where('id', $orderId)
                ->update([
                    'status' => 'CANCELLED',
                    'cancelled_by' => $this->actorId(),
                    'cancelled_at' => $now,
                    'cancellation_reason' => $reason,
                    'updated_at' => $now,
                ]);

            if ($invoice) {
                $this->db->table('sales_invoices')
                    ->where('id', $invoice['id'])
                    ->whereIn('status', ['DRAFT', 'REJECTED'])
                    ->delete();
            }

            $this->db->table('credit_contract_order_history')->insert([
                'id' => $this->uuid(),
                'contract_id' => $id,
                'order_id' => $orderId,
                'action' => 'ORDER_CANCELLED',
                'old_values' => json_encode(['status' => $order['status']]),
                'new_values' => json_encode([
                    'status' => 'CANCELLED',
                    'reason' => $reason,
                ]),
                'actor_id' => $this->actorId(),
                'created_at' => $now,
            ]);

            $this->db->transCommit();

            $updated = $this->db->table('credit_contract_orders')
                ->where('id', $orderId)
                ->get()
                ->getRowArray();

            return $this->respond([
                'success' => true,
                'message' => 'Credit contract order cancelled.',
                'data' => $this->mapOrder($updated),
            ]);
        } catch (Throwable $e) {
            $this->db->transRollback();
            $this->logError('Credit contract order cancellation failed', $e);

            return $this->failServerError(
                'Unable to cancel credit contract order.'
            );
        }
    }

    /* ============================================================
     * PAYMENT INFORMATION
     * ============================================================ */

    public function getPaymentInformation($id = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireSalesOrFinance()) {
            return $response;
        }

        if (!$this->findContract((string) $id)) {
            return $this->failNotFound('Credit contract not found.');
        }

        $payment = $this->db->table('credit_contract_payment_information')
            ->where('contract_id', $id)
            ->get()
            ->getRowArray();

        if (!$payment) {
            return $this->respond([
                'success' => true,
                'data' => null,
            ]);
        }

        return $this->respond([
            'success' => true,
            'data' => [
                'bank' => $payment['bank'],
                'paymentSender' => $payment['payment_sender'],
                'paymentAmount' => (float) $payment['payment_amount'],
                'paymentDate' => $payment['payment_date'],
                'paymentReferenceNumber' => $payment['payment_reference_number'],
                'paymentEvidence' => $this->attachmentDetails(
                    (string) $id,
                    $payment['evidence_attachment_id'],
                    'PAYMENT'
                ),
                'remark' => $payment['remark'],
                'recordedBy' => $payment['recorded_by'],
                'recordedAt' => $payment['recorded_at'],
                'updatedAt' => $payment['updated_at'],
                'confirmed' => false,
            ],
        ]);
    }

    public function savePaymentInformation($id = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireFinance()) {
            return $response;
        }

        $input = $this->input();

        $bank = trim((string) ($input['bank'] ?? ''));
        $sender = trim((string) ($input['paymentSender'] ?? ''));
        $reference = trim((string) ($input['paymentReferenceNumber'] ?? ''));
        $paymentAmount = $this->amount($input['paymentAmount'] ?? null);
        $paymentDate = !empty($input['paymentDate'])
            ? $this->toDate($input['paymentDate'])
            : null;

        if (
            $bank === '' ||
            $sender === '' ||
            $reference === '' ||
            $paymentAmount === null ||
            (!empty($input['paymentDate']) && $paymentDate === null)
        ) {
            return $this->failValidationErrors(
                'Bank, payment sender, payment reference and a valid non-negative amount are required.'
            );
        }

        $contract = $this->findContract((string) $id);

        if (!$contract) {
            return $this->failNotFound('Credit contract not found.');
        }

        $evidence = $input['paymentEvidence'] ?? null;
        $evidenceId = $this->attachmentId(
            (string) $id,
            $evidence,
            'PAYMENT'
        );

        if (
            is_array($evidence) &&
            !empty($evidence['id']) &&
            (
                $evidenceId === null ||
                !$this->attachmentMimeAllowed(
                    (string) $id,
                    $evidenceId,
                    'PAYMENT'
                )
            )
        ) {
            return $this->failValidationErrors(
                'Payment evidence must be a valid PAYMENT attachment in this credit contract.'
            );
        }

        $this->db->transBegin();

        try {
            $contract = $this->findContract((string) $id, true);

            if (!$contract) {
                $this->db->transRollback();
                return $this->failNotFound('Credit contract not found.');
            }

            if (in_array($contract['status'], ['CANCELLED', 'COMPLETED', 'INVOICED'], true)) {
                $this->db->transRollback();
                return $this->fail(
                    'Payment information cannot be changed on this contract.',
                    409
                );
            }

            $existing = $this->db->table('credit_contract_payment_information')
                ->where('contract_id', $id)
                ->get()
                ->getRowArray();

            $now = date('Y-m-d H:i:s');

            $data = [
                'bank' => $bank,
                'payment_sender' => $sender,
                'payment_amount' => $paymentAmount,
                'payment_date' => $paymentDate,
                'payment_reference_number' => $reference,
                'evidence_attachment_id' => $evidenceId,
                'remark' => trim((string) ($input['remark'] ?? '')) ?: null,
                'updated_at' => $now,
            ];

            if ($existing) {
                $this->db->table('credit_contract_payment_information')
                    ->where('contract_id', $id)
                    ->update($data);

                $action = 'PAYMENT_INFORMATION_UPDATED';
            } else {
                $data['id'] = $this->uuid();
                $data['contract_id'] = $id;
                $data['recorded_by'] = $this->actorId();
                $data['recorded_at'] = $now;

                $this->db->table('credit_contract_payment_information')
                    ->insert($data);

                $action = 'PAYMENT_INFORMATION_RECORDED';
            }

            $this->addFinancialHistory(
                (string) $id,
                $action,
                $bank . ' · ' . $reference . ' · not confirmed',
                $existing,
                $data
            );

            $this->db->transCommit();

            return $this->getPaymentInformation($id);
        } catch (Throwable $e) {
            $this->db->transRollback();
            $this->logError('Credit payment information save failed', $e);

            return $this->failServerError(
                'Unable to save payment information.'
            );
        }
    }

    public function deletePaymentInformation($id = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireFinance()) {
            return $response;
        }

        $this->db->transBegin();

        try {
            $contract = $this->findContract((string) $id, true);

            if (!$contract) {
                $this->db->transRollback();
                return $this->failNotFound('Credit contract not found.');
            }

            if (in_array($contract['status'], ['COMPLETED', 'INVOICED'], true)) {
                $this->db->transRollback();
                return $this->fail(
                    'Payment information cannot be cleared after completion.',
                    409
                );
            }

            $existing = $this->db->table('credit_contract_payment_information')
                ->where('contract_id', $id)
                ->get()
                ->getRowArray();

            if ($existing) {
                $this->db->table('credit_contract_payment_information')
                    ->where('contract_id', $id)
                    ->delete();

                $this->addFinancialHistory(
                    (string) $id,
                    'PAYMENT_INFORMATION_CLEARED',
                    $existing['bank'] . ' · ' . $existing['payment_reference_number'],
                    $existing,
                    null
                );
            }

            $this->db->transCommit();

            return $this->respond([
                'success' => true,
                'message' => 'Payment information cleared.',
                'data' => null,
            ]);
        } catch (Throwable $e) {
            $this->db->transRollback();
            $this->logError('Credit payment information delete failed', $e);

            return $this->failServerError(
                'Unable to clear payment information.'
            );
        }
    }

    /* ============================================================
     * WITHHOLDING INFORMATION
     * ============================================================ */

    public function getWithholding($id = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireSalesOrFinance()) {
            return $response;
        }

        if (!$this->findContract((string) $id)) {
            return $this->failNotFound('Credit contract not found.');
        }

        $row = $this->db->table('credit_contract_withholding_information')
            ->where('contract_id', $id)
            ->get()
            ->getRowArray();

        return $this->respond([
            'success' => true,
            'data' => [
                'enabled' => $row ? (bool) $row['enabled'] : false,
                'rate' => $row ? (float) $row['rate'] : 0,
                'evidence' => $row
                    ? $this->attachmentDetails(
                        (string) $id,
                        $row['evidence_attachment_id'],
                        'WITHHOLDING'
                    )
                    : null,
                'recordedBy' => $row['recorded_by'] ?? null,
                'recordedAt' => $row['recorded_at'] ?? null,
                'updatedAt' => $row['updated_at'] ?? null,
            ],
        ]);
    }

    public function saveWithholding($id = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireFinance()) {
            return $response;
        }

        $input = $this->input();

        $enabled = filter_var(
            $input['enabled'] ?? false,
            FILTER_VALIDATE_BOOLEAN
        );

        $contract = $this->findContract((string) $id);

        if (!$contract) {
            return $this->failNotFound('Credit contract not found.');
        }

        $evidenceId = $enabled
            ? $this->attachmentId(
                (string) $id,
                $input['evidence'] ?? null,
                'WITHHOLDING'
            )
            : null;

        if (
            $enabled &&
            (
                $evidenceId === null ||
                !$this->attachmentMimeAllowed(
                    (string) $id,
                    $evidenceId,
                    'WITHHOLDING'
                )
            )
        ) {
            return $this->failValidationErrors(
                'Withholding evidence is required and must be a valid WITHHOLDING attachment.'
            );
        }

        $this->db->transBegin();

        try {
            $contract = $this->findContract((string) $id, true);

            if (!$contract) {
                $this->db->transRollback();
                return $this->failNotFound('Credit contract not found.');
            }

            if (in_array($contract['status'], ['CANCELLED', 'COMPLETED', 'INVOICED'], true)) {
                $this->db->transRollback();
                return $this->fail(
                    'Withholding cannot be changed on this contract.',
                    409
                );
            }

            $existing = $this->db->table('credit_contract_withholding_information')
                ->where('contract_id', $id)
                ->get()
                ->getRowArray();

            $now = date('Y-m-d H:i:s');

            $data = [
                'enabled' => $enabled,
                'rate' => $enabled ? self::WITHHOLDING_RATE : 0,
                'evidence_attachment_id' => $evidenceId,
                'updated_at' => $now,
            ];

            if ($existing) {
                $this->db->table('credit_contract_withholding_information')
                    ->where('contract_id', $id)
                    ->update($data);
            } else {
                $data['id'] = $this->uuid();
                $data['contract_id'] = $id;
                $data['recorded_by'] = $this->actorId();
                $data['recorded_at'] = $now;

                $this->db->table('credit_contract_withholding_information')
                    ->insert($data);
            }

            $this->addFinancialHistory(
                (string) $id,
                'WITHHOLDING_UPDATED',
                $enabled ? 'Withholding enabled at 3%.' : 'Withholding disabled.',
                $existing,
                $data
            );

            $this->db->transCommit();

            return $this->getWithholding($id);
        } catch (Throwable $e) {
            $this->db->transRollback();
            $this->logError('Credit withholding save failed', $e);

            return $this->failServerError(
                'Unable to save withholding information.'
            );
        }
    }

    /* ============================================================
     * FINANCIAL REPORT
     * ============================================================ */

    public function financialReport($id = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireSalesOrFinance()) {
            return $response;
        }

        try {
            $contract = $this->findContract((string) $id);

            if (!$contract) {
                return $this->failNotFound('Credit contract not found.');
            }

            $orders = $this->getOrders((string) $id);

            $completed = array_values(array_filter(
                $orders,
                static fn ($order) => $order['status'] === 'COMPLETED'
            ));

            $subtotal = 0.0;

            foreach ($completed as $order) {
                $subtotal += (float) $order['lineTotalExclVat'];
            }

            $subtotal = round($subtotal, 2);
            $vat = round($subtotal * self::VAT_RATE, 2);
            $gross = round($subtotal + $vat, 2);

            $withholding = $this->db->table('credit_contract_withholding_information')
                ->where('contract_id', $id)
                ->get()
                ->getRowArray();

            $withholdingEnabled = $withholding
                ? (bool) $withholding['enabled']
                : false;

            $withholdingRate = $withholdingEnabled
                ? (float) ($withholding['rate'] ?? self::WITHHOLDING_RATE)
                : 0.0;

            if ($withholdingEnabled && ($withholdingRate <= 0 || $withholdingRate > 1)) {
                $withholdingRate = self::WITHHOLDING_RATE;
            }

            // WHT is based on VAT-exclusive subtotal, not VAT-inclusive gross.
            $withholdingAmount = $withholdingEnabled
                ? round($subtotal * $withholdingRate, 2)
                : 0.0;
            $net = round($gross - $withholdingAmount, 2);

            $payment = $this->db->table('credit_contract_payment_information')
                ->where('contract_id', $id)
                ->get()
                ->getRowArray();

            $invoices = $this->invoicesForContract((string) $id);

            $amountPaid = 0.0;
            $paymentStatus = 'NO_PAYMENT_INFORMATION';

            if ($invoices) {
                $statuses = array_column($invoices, 'status');

                if (
                    count(array_filter(
                        $statuses,
                        static fn ($status) => $status === 'PAYMENT_CONFIRMED'
                    )) === count($invoices)
                ) {
                    $amountPaid = $net;
                    $paymentStatus = 'PAID';
                } elseif (in_array('FINANCE_APPROVED', $statuses, true)) {
                    $paymentStatus = 'AWAITING_PAYMENT_CONFIRMATION';
                } elseif (
                    in_array('DRAFT', $statuses, true) ||
                    in_array('REJECTED', $statuses, true)
                ) {
                    $paymentStatus = 'AWAITING_INVOICE_APPROVAL';
                } else {
                    $paymentStatus = 'AWAITING_INVOICE_APPROVAL';
                }
            } elseif ($payment) {
                $paymentStatus = 'RECORDED_NOT_CONFIRMED';
            }

            $fulfilled = $gross;
            $contractValue = (float) $contract['contract_value'];

            $rawPercent = $contractValue > 0
                ? ($fulfilled / $contractValue) * 100
                : 0;

            $report = [
                'contractId' => $contract['id'],
                'contractNumber' => $contract['contract_number'],
                'customerName' => $contract['customer_name'],
                'customerTin' => $contract['customer_tin'],
                'contractDate' => $contract['contract_date'],
                'completionDate' => $contract['finalized_at'],
                'fsNo' => $contract['fs_no'] ?? '',
                'contractValue' => $contractValue,
                'fulfilledValue' => $fulfilled,
                'remainingContractValue' => max(
                    0,
                    round($contractValue - $fulfilled, 2)
                ),
                'fulfillmentPercent' => min(100, $rawPercent),
                'rawFulfillmentPercent' => $rawPercent,
                'overFulfilled' => $fulfilled > $contractValue,
                'grossAmountDue' => $gross,
                'totalVat' => $vat,
                'subtotalExclVat' => $subtotal,
                'withholdingEnabled' => $withholdingEnabled,
                'withholdingRate' => $withholdingRate,
                'withholdingAmount' => $withholdingAmount,
                'netAmount' => $net,
                'amountPaid' => $amountPaid,
                'outstandingBalance' => max(0, $net - $amountPaid),
                'paymentStatus' => $paymentStatus,
                'withholdingStatus' => $withholdingEnabled
                    ? 'APPLIED'
                    : 'NOT_APPLIED',
                'invoice' => $invoices ? array_map(
                    static fn ($invoice) => [
                        'id' => $invoice['id'],
                        'invoiceNumber' => $invoice['invoice_number'],
                        'status' => $invoice['status'],
                        'paymentConfirmed' => $invoice['status'] === 'PAYMENT_CONFIRMED',
                    ],
                    $invoices
                ) : [],
                'payment' => $payment ? [
                    'bank' => $payment['bank'],
                    'paymentSender' => $payment['payment_sender'],
                    'paymentAmount' => (float) $payment['payment_amount'],
                    'paymentDate' => $payment['payment_date'],
                    'paymentReferenceNumber' => $payment['payment_reference_number'],
                    'recordedBy' => $payment['recorded_by'],
                    'recordedAt' => $payment['recorded_at'],
                    'evidence' => $this->attachmentDetails(
                        (string) $id,
                        $payment['evidence_attachment_id'],
                        'PAYMENT'
                    ),
                ] : null,
                'withholding' => [
                    'enabled' => $withholdingEnabled,
                    'rate' => $withholdingRate,
                    'evidence' => $withholding
                        ? $this->attachmentDetails(
                            (string) $id,
                            $withholding['evidence_attachment_id'],
                            'WITHHOLDING'
                        )
                        : null,
                ],
                'orders' => $completed,
            ];

            return $this->respond([
                'success' => true,
                'data' => $report,
            ]);
        } catch (Throwable $e) {
            $this->logError('Credit financial report failed', $e);

            return $this->failServerError(
                'Unable to generate credit contract financial report.'
            );
        }
    }

    /* ============================================================
     * GET /api/credit-contracts/{id}/invoice
     * ============================================================ */

    public function invoice($id = null)
    {
        if ($response = $this->authenticate()) {
            return $response;
        }

        if ($response = $this->requireSalesOrFinance()) {
            return $response;
        }

        if (!$this->findContract((string) $id)) {
            return $this->failNotFound('Credit contract not found.');
        }

        $invoices = $this->invoicesForContract((string) $id);

        return $this->respond([
            'success' => true,
            'data' => array_map(
                static fn ($invoice) => [
                    'id' => $invoice['id'],
                    'invoiceNumber' => $invoice['invoice_number'],
                    'status' => $invoice['status'],
                    'fsNo' => $invoice['fs_no'],
                ],
                $invoices
            ),
        ]);
    }
/**
 * Preview the next dispatch numbers before creating a credit contract order.
 *
 * Does not insert or reserve a dispatch.
 *
 * GET /api/credit-contracts/{contractId}/dispatch-preview
 */
public function previewOrderDispatch($contractId = null)
{
    if ($response = $this->authenticate()) {
        return $response;
    }

    if ($response = $this->requireSalesOrFinance()) {
        return $response;
    }

    if (!$this->validUuid($contractId)) {
        return $this->failValidationErrors(
            'Invalid credit contract ID.'
        );
    }

    $contract = $this->findContract((string) $contractId);

    if (
        !$contract ||
        (!$this->isFinance() && $contract['status'] !== 'ACTIVE')
    ) {
        return $this->failNotFound('Credit contract not found.');
    }

    if ($contract['status'] !== 'ACTIVE') {
        return $this->fail(
            'Dispatch preview is only available for active credit contracts.',
            409
        );
    }

    try {
        // Preview the next delivery number for this credit contract.
        $lastDelivery = $this->db->query(
            "SELECT COALESCE(
                MAX(CAST(delivery_no AS BIGINT)),
                0
             ) AS last_number
             FROM contract_dispatches
             WHERE contract_type = 'CREDIT'
               AND credit_contract_id = ?
               AND delivery_no ~ '^[0-9]+$'",
            [(string) $contractId]
        )->getRowArray();

        $deliveryNo = str_pad(
            (string) (((int) ($lastDelivery['last_number'] ?? 0)) + 1),
            4,
            '0',
            STR_PAD_LEFT
        );

        // Preview the next HATI DO number for this credit contract.
        $doNumber = $this->nextCreditDoNumber($contract);

        return $this->respond([
            'success' => true,
            'data' => [
                'deliveryNo' => $deliveryNo,
                'doNumber' => $doNumber,
                'customerName' => (string) $contract['customer_name'],
            ],
        ]);
    } catch (Throwable $e) {
        $this->logError(
            'Credit dispatch number preview failed',
            $e
        );

        return $this->failServerError(
            'Unable to generate credit dispatch preview.'
        );
    }
}
    /* ============================================================
     * COMPLETE CREDIT CONTRACT
     * ============================================================ */

    


public function complete($id = null)
{
    if ($response = $this->authenticate()) {
        return $response;
    }

    if ($response = $this->requireFinance()) {
        return $response;
    }

    $user = $this->authenticatedUser;

    if (!$user) {
        return $this->failUnauthorized('Authentication required.');
    }

    $input = $this->input();

    $orderIds = $input['orderIds'] ?? [];

    if (!is_array($orderIds) || empty($orderIds)) {
        return $this->failValidationErrors([
            'orderIds' => 'Select at least one credit contract order to confirm payment.',
        ]);
    }

    $orderIds = array_values(array_unique(array_filter(
        array_map(
            static fn ($value) => trim((string) $value),
            $orderIds
        ),
        static fn ($value) => $value !== ''
    )));

    if (empty($orderIds)) {
        return $this->failValidationErrors([
            'orderIds' => 'No valid order IDs were provided.',
        ]);
    }

    $fsNo = trim((string) ($input['fsNo'] ?? ''));
    $sender = trim((string) ($input['paymentSender'] ?? ''));
    $paymentDate = $this->toDate($input['paymentDate'] ?? null);
    $paymentAmount = round((float) ($input['paymentAmount'] ?? 0), 2);
    $remark = trim((string) ($input['remark'] ?? ''));

    $bankPayments = $input['bankPayments'] ?? null;

    if (is_string($bankPayments)) {
        $decodedBankPayments = json_decode($bankPayments, true);
        $bankPayments = is_array($decodedBankPayments)
            ? $decodedBankPayments
            : null;
    }

    // Backward compatibility for older callers that still send one bank.
    if (!is_array($bankPayments) || count($bankPayments) === 0) {
        $legacyBank = trim((string) ($input['bank'] ?? ''));

        if ($legacyBank !== '') {
            $bankPayments = [[
                'bank' => $legacyBank,
                'amount' => $paymentAmount,
                'referenceNumber' => trim(
                    (string) ($input['paymentReferenceNumber'] ?? '')
                ),
                'evidenceField' => 'paymentEvidence',
            ]];
        } else {
            $bankPayments = [];
        }
    }

    if ($paymentAmount <= 0) {
        return $this->failValidationErrors([
            'paymentAmount' => 'Payment amount must be greater than zero.',
        ]);
    }

    $db = $this->db;
    $db->transBegin();

    try {
        /*
         * 1. Lock the credit contract.
         *
         * Payment confirmation must never close the contract.
         */
        $contract = $this->findContract((string) $id, true);

        if (!$contract) {
            throw new \DomainException('Credit contract not found.');
        }

        if (($contract['status'] ?? '') !== 'ACTIVE') {
            throw new \DomainException(
                'Only active credit contracts can receive payments.'
            );
        }

        // Finance may decide whether withholding applies to this payment.
        // The dialog sends this decision with the payment confirmation.
        // Keep the contract's configured rate when available; otherwise use
        // the system's standard withholding rate (3%).
        $withholdingSettings = $this->contractWithholdingSettings((string) $id);

        $withholdingEnabled = array_key_exists('withholdingEnabled', $input)
            ? filter_var(
                $input['withholdingEnabled'],
                FILTER_VALIDATE_BOOLEAN
            )
            : (bool) $withholdingSettings['enabled'];

        $configuredWithholdingRate = (float) (
            $withholdingSettings['rate'] ?? 0
        );

        $withholdingRate = $withholdingEnabled
            ? (
                $configuredWithholdingRate > 0 &&
                $configuredWithholdingRate <= 1
                    ? $configuredWithholdingRate
                    : self::WITHHOLDING_RATE
            )
            : 0.0;

        $contractWithholdingEvidenceId =
            $withholdingSettings['evidenceAttachmentId'] ?? null;

        /*
         * 2. Load completed orders and corrected pending orders.
         *
         * Corrected orders can remain PENDING after a rejected
         * Sales Invoice has been corrected and resubmitted.
         *
         * Their linked invoice must still pass section 5 validation.
         */
        $allOrders = $db->table('credit_contract_orders')
            ->where('contract_id', (string) $id)
            ->whereIn('status', ['COMPLETED', 'PENDING'])
            ->orderBy('order_number', 'ASC')
            ->get()
            ->getResultArray();

        if (empty($allOrders)) {
            throw new \DomainException(
                'This credit contract has no completed or eligible resubmitted orders available for payment.'
            );
        }

        $ordersById = [];

        foreach ($allOrders as $order) {
            $ordersById[(string) $order['id']] = $order;
        }

        /*
         * 3. Validate selected orders.
         */
        $selectedOrders = [];

        foreach ($orderIds as $orderId) {
            if (!isset($ordersById[$orderId])) {
                throw new \DomainException(
                    "Order {$orderId} does not belong to this active credit contract or is not eligible for payment."
                );
            }

            $selectedOrders[] = $ordersById[$orderId];
        }

        $selectedOrderIds = array_map(
            static fn ($order) => (string) $order['id'],
            $selectedOrders
        );

        /*
         * 4. Find the existing Sales Invoices linked to selected orders.
         *
         * No new invoices are created here.
         */
        $placeholders = implode(
            ',',
            array_fill(0, count($selectedOrderIds), '?')
        );

        $invoiceRows = $db->query(
            "SELECT DISTINCT
                si.*,
                sil.credit_contract_order_id
             FROM sales_invoices si
             INNER JOIN sales_invoice_lines sil
                ON sil.invoice_id = si.id
             WHERE sil.credit_contract_order_id IN ({$placeholders})
             ORDER BY si.created_at ASC",
            $selectedOrderIds
        )->getResultArray();

        $invoiceByOrder = [];

        foreach ($invoiceRows as $invoice) {
            $orderId = (string) (
                $invoice['credit_contract_order_id'] ?? ''
            );

            if ($orderId === '') {
                continue;
            }

            if (
                isset($invoiceByOrder[$orderId]) &&
                (string) $invoiceByOrder[$orderId]['id'] !==
                    (string) $invoice['id']
            ) {
                throw new \DomainException(
                    "Order {$orderId} is linked to multiple Sales Invoices. Please resolve this before confirming payment."
                );
            }

            $invoiceByOrder[$orderId] = $invoice;
        }

        foreach ($selectedOrderIds as $orderId) {
            if (!isset($invoiceByOrder[$orderId])) {
                throw new \DomainException(
                    "No existing Sales Invoice was found for selected order {$orderId}."
                );
            }
        }

        /*
         * 5. Lock and validate the selected invoices.
         *
         * This is the final eligibility check for both COMPLETED
         * and corrected PENDING orders.
         */
        $eligibleStatuses = [
            'PENDING_FINANCE_REVIEW',
            'FINANCE_APPROVED',
        ];

        $selectedInvoices = [];

        foreach ($selectedOrderIds as $orderId) {
            $invoice = $invoiceByOrder[$orderId];

            $invoice = $db->query(
                'SELECT *
                 FROM sales_invoices
                 WHERE id = ?
                 FOR UPDATE',
                [(string) $invoice['id']]
            )->getRowArray();

            if (!$invoice) {
                throw new \DomainException(
                    "The Sales Invoice for order {$orderId} could not be found."
                );
            }

            $invoiceStatus = strtoupper(
                trim((string) ($invoice['status'] ?? ''))
            );

            if ($invoiceStatus === 'PAYMENT_CONFIRMED') {
                throw new \DomainException(
                    "Order {$orderId} has already been payment confirmed."
                );
            }

            if (!in_array($invoiceStatus, $eligibleStatuses, true)) {
                throw new \DomainException(
                    "The invoice for order {$orderId} cannot be payment confirmed because its status is {$invoiceStatus}."
                );
            }

            $invoice['credit_contract_order_id'] = $orderId;
            $selectedInvoices[] = $invoice;
        }

        /*
         * 6. Validate payment information.
         */
        if ($paymentDate === null) {
            throw new \DomainException('A valid payment date is required.');
        }

        if ($sender === '') {
            throw new \DomainException('Payment sender is required.');
        }

        if (empty($bankPayments)) {
            throw new \DomainException('Add at least one bank payment.');
        }

        /*
         * 7. Calculate the exact outstanding amount for selected invoices.
         */
        $totalDueCents = 0;
        $invoiceDueCents = [];

        foreach ($selectedInvoices as $invoice) {
            $subtotalDue = round(
                (float) ($invoice['subtotal_excl_vat'] ?? 0),
                2
            );

            $grossDue = round(
                (float) ($invoice['total_price_incl_vat'] ?? 0),
                2
            );

            $withholdingDue = $withholdingEnabled
                ? round($subtotalDue * $withholdingRate, 2)
                : 0.0;

            $due = round($grossDue - $withholdingDue, 2);

            $cents = (int) round($due * 100);

            if ($cents <= 0) {
                throw new \DomainException(
                    'A selected invoice has no outstanding amount.'
                );
            }

            $invoiceDueCents[(string) $invoice['id']] = $cents;
            $totalDueCents += $cents;
        }

        /*
         * 8. Validate bank payments and normalize their amounts.
         */
        $bankPaymentCents = 0;
        $normalizedBankPayments = [];

        foreach (array_values($bankPayments) as $index => $bankPayment) {
            if (!is_array($bankPayment)) {
                throw new \DomainException(
                    'Invalid bank payment entry.'
                );
            }

            $bankName = trim(
                (string) ($bankPayment['bank'] ?? '')
            );

            $bankAmount = $this->amount(
                $bankPayment['amount'] ?? null
            );

            $referenceNumber = trim(
                (string) (
                    $bankPayment['referenceNumber']
                    ?? $bankPayment['paymentReferenceNumber']
                    ?? ''
                )
            );

            if (
                $bankName === '' ||
                $bankAmount === null ||
                $bankAmount <= 0
            ) {
                throw new \DomainException(
                    'Every bank payment requires a bank and an amount greater than zero.'
                );
            }

            $cents = (int) round($bankAmount * 100);

            $bankPaymentCents += $cents;

            $normalizedBankPayments[] = [
                'bank' => $bankName,
                'amountCents' => $cents,
                'referenceNumber' => $referenceNumber,
                'evidenceField' => 'paymentEvidence_' . $index,
            ];
        }

        if (
            $bankPaymentCents !== $totalDueCents ||
            (int) round($paymentAmount * 100) !== $totalDueCents
        ) {
            throw new \DomainException(
                'Bank allocations must equal the exact outstanding total of the selected invoices (' .
                number_format($totalDueCents / 100, 2, '.', '') .
                ').'
            );
        }

        /*
         * 9. Allocate bank transfers FIFO across selected invoices.
         */
        $paymentAllocations = [];
        $remainingByInvoice = $invoiceDueCents;

        foreach ($normalizedBankPayments as $bankIndex => $bankPayment) {
            $remainingBankCents = $bankPayment['amountCents'];

            foreach ($selectedInvoices as $invoice) {
                $invoiceId = (string) $invoice['id'];

                $invoiceRemaining =
                    $remainingByInvoice[$invoiceId] ?? 0;

                if ($remainingBankCents <= 0) {
                    break;
                }

                if ($invoiceRemaining <= 0) {
                    continue;
                }

                $allocated = min(
                    $remainingBankCents,
                    $invoiceRemaining
                );

                $paymentAllocations[] = [
                    'invoiceId' => $invoiceId,
                    'bankIndex' => $bankIndex,
                    'amountCents' => $allocated,
                ];

                $remainingBankCents -= $allocated;
                $remainingByInvoice[$invoiceId] -= $allocated;
            }

            if ($remainingBankCents !== 0) {
                throw new \DomainException(
                    'A bank payment could not be allocated to the selected invoices.'
                );
            }
        }

        /*
         * 10. Upload optional payment evidence.
         */
        $paymentEvidenceIds = [];

        foreach ($normalizedBankPayments as $index => $bankPayment) {
            $field = $bankPayment['evidenceField'];

            $hasEvidence =
                isset($_FILES[$field]) &&
                !empty($_FILES[$field]['name']);

            if (
                $index === 0 &&
                !$hasEvidence &&
                isset($_FILES['paymentEvidence']) &&
                !empty($_FILES['paymentEvidence']['name'])
            ) {
                $field = 'paymentEvidence';
                $hasEvidence = true;
            }

            $paymentEvidenceIds[$index] = $hasEvidence
                ? (
                    $this->uploadContractEvidence(
                        (string) $id,
                        $field,
                        'PAYMENT'
                    )['id'] ?? null
                )
                : null;
        }

        /*
         * 11. Upload optional withholding evidence.
         */
        $withholdingEvidenceId = null;

        if ($withholdingEnabled) {
            $hasWithholdingEvidence =
                isset($_FILES['withholdingEvidence']) &&
                !empty($_FILES['withholdingEvidence']['name']);

            if ($hasWithholdingEvidence) {
                $withholdingEvidenceId =
                    $this->uploadContractEvidence(
                        (string) $id,
                        'withholdingEvidence',
                        'WITHHOLDING'
                    );
            } elseif ($contractWithholdingEvidenceId === null) {
                throw new \DomainException(
                    'Withholding evidence is required when withholding is enabled.'
                );
            }
        }

        /*
         * 12. Confirm payment on selected invoices only.
         */
        $now = date('Y-m-d H:i:s');
        $confirmedBy = $this->actorId();

        $confirmedInvoiceIds = [];
        $confirmedInvoiceNumbers = [];
        $confirmedOrderNumbers = [];

        foreach ($selectedInvoices as $invoice) {
            $invoiceId = (string) $invoice['id'];

            $updateData = [
                'status' => 'PAYMENT_CONFIRMED',
                'payment_confirmed_at' => $now,
                'payment_confirmed_by' => $confirmedBy,
                'updated_at' => $now,
            ];

            if ($fsNo !== '') {
                $updateData['fs_no'] = $fsNo;
            }

            $subtotalAmount = round(
                (float) ($invoice['subtotal_excl_vat'] ?? 0),
                2
            );

            $grossAmount = round(
                (float) ($invoice['total_price_incl_vat'] ?? 0),
                2
            );

            $withholdingAmount = $withholdingEnabled
                ? round($subtotalAmount * $withholdingRate, 2)
                : 0.0;

            $updateData['withholding_enabled'] = $withholdingEnabled;
            $updateData['withholding_rate'] = $withholdingEnabled
                ? $withholdingRate
                : 0;

            $updateData['withholding_amount'] = $withholdingAmount;
            $updateData['net_amount_after_withholding'] = round(
                $grossAmount - $withholdingAmount,
                2
            );

            $evidenceId = $withholdingEvidenceId['id']
                ?? $contractWithholdingEvidenceId;

            if ($evidenceId !== null) {
                $updateData['withholding_evidence_attachment_id'] = $evidenceId;
            } else {
                $updateData['withholding_evidence_attachment_id'] = null;
            }

            $db->table('sales_invoices')
                ->where('id', $invoiceId)
                ->whereIn('status', $eligibleStatuses)
                ->update($updateData);

            if ($db->affectedRows() < 1) {
                throw new \RuntimeException(
                    "Failed to confirm payment for invoice {$invoiceId}. Its status may have changed."
                );
            }

            foreach ($paymentAllocations as $allocation) {
                if ($allocation['invoiceId'] !== $invoiceId) {
                    continue;
                }

                $bankPayment =
                    $normalizedBankPayments[$allocation['bankIndex']];

                $db->table('sales_invoice_payments')->insert([
                    'id' => $this->uuid(),
                    'sales_invoice_id' => $invoiceId,
                    'bank' => $bankPayment['bank'],
                    'amount' => $allocation['amountCents'] / 100,
                    'payment_reference_number' =>
                        $bankPayment['referenceNumber'] !== ''
                            ? $bankPayment['referenceNumber']
                            : null,
                    'payment_evidence_attachment_id' =>
                        $paymentEvidenceIds[$allocation['bankIndex']] ?? null,
                    'payment_date' => $paymentDate,
                    'payment_sender' => $sender,
                    'created_by' => $confirmedBy,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $confirmedInvoiceIds[] = $invoiceId;

            $confirmedInvoiceNumbers[] =
                $invoice['invoice_number']
                ?? $invoice['invoice_no']
                ?? '';

            $orderId = (string) (
                $invoice['credit_contract_order_id'] ?? ''
            );

            if (isset($ordersById[$orderId])) {
                $confirmedOrderNumbers[] =
                    $ordersById[$orderId]['order_number'] ?? $orderId;
            }
        }

        /*
         * 13. Determine whether all eligible contract orders have been paid.
         *
         * Informational only. It does not close the contract.
         *
         * Include both COMPLETED orders and corrected PENDING orders
         * whose invoices have been created and linked.
         */
        $allContractInvoices = $this->invoicesForContract(
            (string) $id
        );

        $allPaid = !empty($allContractInvoices);

        foreach ($allContractInvoices as $invoice) {
            if (
                strtoupper(
                    trim((string) ($invoice['status'] ?? ''))
                ) !== 'PAYMENT_CONFIRMED'
            ) {
                $allPaid = false;
                break;
            }
        }

        $eligibleOrderRows = $db->table('credit_contract_orders')
            ->select('id')
            ->where('contract_id', (string) $id)
            ->whereIn('status', ['COMPLETED', 'PENDING'])
            ->get()
            ->getResultArray();

        $eligibleOrderIds = array_map(
            static fn ($order) => (string) $order['id'],
            $eligibleOrderRows
        );

        $allInvoiceOrderIds = [];

        foreach ($allContractInvoices as $invoice) {
            $linkedOrderIds = $db->table('sales_invoice_lines')
                ->select('credit_contract_order_id')
                ->where('invoice_id', $invoice['id'])
                ->where(
                    'credit_contract_order_id IS NOT NULL',
                    null,
                    false
                )
                ->get()
                ->getResultArray();

            foreach ($linkedOrderIds as $linked) {
                $allInvoiceOrderIds[] =
                    (string) $linked['credit_contract_order_id'];
            }
        }

        foreach ($eligibleOrderIds as $eligibleOrderId) {
            if (
                !in_array(
                    $eligibleOrderId,
                    $allInvoiceOrderIds,
                    true
                )
            ) {
                $allPaid = false;
                break;
            }
        }

        /*
         * 14. Record financial history.
         *
         * No credit_contracts UPDATE is performed here.
         * The contract remains ACTIVE.
         */
        $this->addFinancialHistory(
            (string) $id,
            'CREDIT_CONTRACT_PAYMENT_CONFIRMED',
            'Payment confirmed for selected credit contract orders.',
            null,
            [
                'orderIds' => $selectedOrderIds,
                'invoiceIds' => $confirmedInvoiceIds,
                'invoiceNumbers' => $confirmedInvoiceNumbers,
                'orderNumbers' => $confirmedOrderNumbers,
                'paymentAmount' => $paymentAmount,
                'bankPayments' => array_map(
                    static fn ($payment) => [
                        'bank' => $payment['bank'],
                        'amount' => $payment['amountCents'] / 100,
                        'referenceNumber' =>
                            $payment['referenceNumber'],
                    ],
                    $normalizedBankPayments
                ),
                'fsNo' => $fsNo,
                'remark' => $remark,
                'paymentDate' => $paymentDate,
                'confirmedBy' => $confirmedBy,
                'allCompletedOrdersPaid' => $allPaid,
            ]
        );

        /*
         * 15. Verify and commit.
         */
        if ($db->transStatus() === false) {
            throw new \RuntimeException(
                'The payment confirmation transaction failed.'
            );
        }

        $db->transCommit();

        return $this->respond([
            'success' => true,
            'message' => 'Payment confirmed for the selected credit contract orders. The credit contract remains active until manually closed.',
            'data' => [
                'contractId' => (string) $id,
                'contractStatus' => 'ACTIVE',
                'selectedOrderIds' => $selectedOrderIds,
                'confirmedOrderNumbers' => $confirmedOrderNumbers,
                'invoiceIds' => $confirmedInvoiceIds,
                'invoiceNumbers' => $confirmedInvoiceNumbers,
                'paymentAmount' => $paymentAmount,
                'fsNo' => $fsNo,
                'allCompletedOrdersPaid' => $allPaid,
            ],
        ]);

    } catch (\Throwable $e) {
        $db->transRollback();

        if ($e instanceof \DomainException) {
            return $this->failValidationErrors([
                'payment' => $e->getMessage(),
            ]);
        }

        log_message(
            'error',
            'Credit contract payment confirmation failed: ' .
            $e->getMessage()
        );

        return $this->failServerError(
            'Unable to confirm payment for the selected credit contract orders.'
        );
    }
}



    /**
     * Backward-compatible endpoint for the existing /finalize route.
     */
    public function finalize($id = null)
    {
        return $this->complete($id);
    }
}
