<?php

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';

use WHMCS\Authentication\CurrentUser;
use WHMCS\Database\Capsule;

header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$token = $_POST['fridaypay_intent'] ?? null;
$intent = is_string($token) ? ($_SESSION['fridaypay_intents'][$token] ?? null) : null;
$client = (new CurrentUser())->client();
if (!$client || !$intent || $intent['expires'] < time()) {
    http_response_code(403);
    exit('Please reopen the invoice and click Pay Now again.');
}

$invoiceId = $intent['invoice'];
$invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->where('userid', $client->id)->first();
$gateway = getGatewayVariables('fridaypay');
if (!$invoice || $invoice->status !== 'Unpaid' || $invoice->paymentmethod !== 'fridaypay' || empty($gateway['type'])) {
    http_response_code(409);
    exit('This invoice is not available for Friday Pay checkout.');
}

$details = localAPI('GetInvoice', ['invoiceid' => $invoiceId]);
$balance = $details['balance'] ?? null;
$currency = Capsule::table('tblcurrencies')->where('id', $client->currency)->value('code');
$baseUrl = rtrim($gateway['apiUrl'] ?? 'https://fridaydizital.com', '/');
$systemUrl = rtrim($gateway['systemurl'] ?? '', '/') . '/';
$apiKey = trim($gateway['apiKey'] ?? '');
if (($details['result'] ?? '') !== 'success' || !is_numeric($balance) || (float) $balance <= 0
    || !$currency || !$apiKey || parse_url($baseUrl, PHP_URL_SCHEME) !== 'https'
    || parse_url($systemUrl, PHP_URL_SCHEME) !== 'https') {
    http_response_code(503);
    exit('Friday Pay could not start checkout. Please return to the invoice and try again.');
}

require_once dirname(__DIR__).'/fpmerchant/Account.php';
require_once dirname(__DIR__).'/fpmerchant/api.php';
try {
    $type = FridayPayAccount::type($apiKey);
    if ($type === 'merchant') {
        if ($currency !== 'BDT') throw new RuntimeException('BDT required');
        $payment = FridayMerchantApi::call($apiKey, 'checkout', [
            'order_ref' => FridayMerchantApi::ref('whmcs',$systemUrl,$invoiceId),
            'amount' => $balance,
            'webhook_url' => $systemUrl.'modules/gateways/callback/fridaypay-merchant.php',
        ]);
        unset($_SESSION['fridaypay_intents'][$token]);
        header('Location: '.$payment['payment_url'], true, 303);
        exit;
    }
} catch (Throwable $error) {
    http_response_code(502);
    exit('FridayPay checkout is unavailable. Please retry.');
}

$invoiceUrl = $systemUrl . 'viewinvoice.php?id=' . $invoiceId;
$hasOrder = Capsule::table('tblorders')->where('invoiceid', $invoiceId)->where('userid', $client->id)->exists();
$payload = [
    'amount' => (float) $balance,
    'full_name' => trim($client->firstName . ' ' . $client->lastName),
    'email' => (string) $client->email,
    'redirect_url' => $hasOrder ? $systemUrl . 'cart.php?a=complete' : $invoiceUrl,
    'cancel_url' => $invoiceUrl . '&paymentfailed=true',
    'webhook_url' => $systemUrl . 'modules/gateways/callback/fridaypay.php',
    'metadata' => [
        'type' => 'fridaypay_whmcs_gateway',
        'whmcs_invoice_id' => $invoiceId,
        'whmcs_system_url' => $systemUrl,
        'currency' => $currency,
    ],
];

$curl = curl_init($baseUrl . '/api/payment/create');
curl_setopt_array($curl, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode($payload),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 6,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-FRIDAYPAY-API-KEY: ' . $apiKey],
]);
$result = json_decode((string) curl_exec($curl), true);
$code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
curl_close($curl);
$paymentUrl = $result['payment_url'] ?? null;
if ($code !== 200 || !is_string($paymentUrl) || !str_starts_with($paymentUrl, $baseUrl . '/pay/')) {
    http_response_code(502);
    exit('Friday Pay could not start checkout. Please return to the invoice and try again.');
}

unset($_SESSION['fridaypay_intents'][$token]);
header('Location: ' . $paymentUrl, true, 303);
