<?php

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';

use WHMCS\Database\Capsule;

function fridaypayReply($code, $status, $orderConfirmation = false)
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['ok' => $code === 200, 'status' => $status, 'order_confirmation' => $orderConfirmation]);
    exit;
}

$params = getGatewayVariables('fridaypay');
if (empty($params['type']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    fridaypayReply(405, 'unavailable');
}

$key = trim($params['apiKey'] ?? '');
$incomingKey = $_SERVER['HTTP_X_FRIDAYPAY_API_KEY'] ?? '';
if ($key === '' || !hash_equals($key, $incomingKey)) {
    fridaypayReply(401, 'unauthorized');
}

$event = json_decode(file_get_contents('php://input'), true);
$paymentId = $event['invoice_id'] ?? '';
if (!is_string($paymentId) || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $paymentId)) {
    fridaypayReply(422, 'invalid_payment');
}
$eventStatus = $event['status'] ?? '';
if (!in_array($eventStatus, ['PENDING', 'COMPLETED'], true)) {
    fridaypayReply(200, 'received');
}

$baseUrl = rtrim($params['apiUrl'] ?? 'https://fridaydizital.com', '/');
if (parse_url($baseUrl, PHP_URL_SCHEME) !== 'https') {
    fridaypayReply(503, 'invalid_api_url');
}
$curl = curl_init($baseUrl . '/api/payment/verify/' . rawurlencode($paymentId));
curl_setopt_array($curl, [
    CURLOPT_HTTPHEADER => ['Accept: application/json', 'X-FRIDAYPAY-API-KEY: ' . $key],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 4,
    CURLOPT_TIMEOUT => 10,
]);
$result = json_decode((string) curl_exec($curl), true);
$httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
curl_close($curl);
if ($httpCode !== 200 || empty($result['ok'])) {
    fridaypayReply(503, 'verification_unavailable');
}

$payment = $result['data'] ?? [];
$meta = $payment['metadata'] ?? [];
$invoiceId = filter_var($meta['whmcs_invoice_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$portal = strtolower((string)parse_url($params['systemurl'] ?? '', PHP_URL_HOST)) === 'client.fridaydizital.com'
    && in_array($meta['type'] ?? '', ['domain_hosting_purchase','hosting_renewal','domain_renewal','whmcs_invoice'], true);
// Portal payments use a stable reference; native gateway checkouts retain the bank TrxID.
$transactionId = $portal ? 'FD-'.$paymentId : ($payment['transaction_id'] ?? '');
$amount = (string) ($payment['amount'] ?? '');
$systemUrl = rtrim($params['systemurl'] ?? '', '/');
$verifiedStatus = $payment['status'] ?? '';
if (($verifiedStatus !== $eventStatus && !($eventStatus === 'PENDING' && $verifiedStatus === 'COMPLETED'))
    || ($payment['invoice_id'] ?? '') !== $paymentId
    || !$invoiceId || !is_string($transactionId) || trim($transactionId) === ''
    || $transactionId !== ($event['transaction_id'] ?? null)
    || (string) $invoiceId !== (string) ($event['metadata']['whmcs_invoice_id'] ?? '')
    || rtrim($meta['whmcs_system_url'] ?? '', '/') !== $systemUrl
    || !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $amount) || (float) $amount <= 0
    || !is_numeric($event['amount'] ?? null) || (float) $amount !== (float) $event['amount']
    || ($meta['currency'] ?? '') !== ($event['metadata']['currency'] ?? null)
    || ($portal && (empty($meta['whmcs_client_id']) || (int)$meta['whmcs_client_id'] !== (int)($event['metadata']['whmcs_client_id'] ?? 0)))) {
    fridaypayReply(422, 'verification_mismatch');
}
if ($eventStatus === 'PENDING' && $verifiedStatus === 'COMPLETED') {
    fridaypayReply(200, 'superseded');
}

$connection = Capsule::connection();
$lockName = hash('sha256', 'fridaypay:invoice:' . $invoiceId);
if ((int) $connection->selectOne('SELECT GET_LOCK(?, 5) AS acquired', [$lockName])->acquired !== 1) {
    fridaypayReply(503, 'invoice_busy');
}

$code = 422;
$status = 'invoice_mismatch';
$orderConfirmation = false;
try {
    $invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
    if ($portal && $invoice && (int)$invoice->userid !== (int)$meta['whmcs_client_id']) {
        throw new RuntimeException('Portal invoice owner mismatch.');
    }
    $existing = Capsule::table('tblaccounts')->where('transid', $transactionId)->first();
    if ($eventStatus === 'PENDING' && $invoice && $invoice->status === 'Paid') {
        $code = 200;
        $status = 'superseded';
    } elseif ($existing) {
        if ((int) $existing->invoiceid === $invoiceId && $existing->gateway === 'fridaypay'
            && (float) $existing->amountin === (float) $amount) {
            $code = 200;
            $status = 'recorded';
        }
    } elseif ($invoice && in_array($invoice->status, ['Unpaid', 'Payment Pending'], true)) {
        $currency = Capsule::table('tblclients')
            ->join('tblcurrencies', 'tblcurrencies.id', '=', 'tblclients.currency')
            ->where('tblclients.id', $invoice->userid)->value('tblcurrencies.code');
        $details = localAPI('GetInvoice', ['invoiceid' => $invoiceId]);
        if (($details['result'] ?? '') === 'success' && is_numeric($details['balance'] ?? null)
            && $currency && $currency === ($meta['currency'] ?? '')
            && round((float) $details['balance'], 2) === (float) $amount) {
            if ($eventStatus === 'PENDING' && ($portal || $invoice->paymentmethod === 'fridaypay')) {
                $orderConfirmation = Capsule::table('tblorders')->where('invoiceid', $invoiceId)
                    ->where('userid', $invoice->userid)->exists();
                $pendingInvoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->where('status', 'Unpaid');
                if (!$portal) $pendingInvoice->where('paymentmethod', 'fridaypay');
                $pendingInvoice->update(['status' => 'Payment Pending']);
                $code = 200;
                $status = 'pending';
            } elseif ($eventStatus === 'COMPLETED') {
                addInvoicePayment($invoiceId, $transactionId, $amount, 0, 'fridaypay');
            $recorded = Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)
                ->where('gateway', 'fridaypay')->where('transid', $transactionId)->exists();
            $code = $recorded ? 200 : 503;
                $status = $recorded ? 'recorded' : 'recording_failed';
            }
        }
    }
} catch (Throwable $exception) {
    $code = 503;
    $status = 'recording_failed';
} finally {
    $connection->selectOne('SELECT RELEASE_LOCK(?)', [$lockName]);
}

logTransaction($params['name'], ['payment_id' => $paymentId, 'invoice_id' => $invoiceId], $status);
fridaypayReply($code, $status, $orderConfirmation);
