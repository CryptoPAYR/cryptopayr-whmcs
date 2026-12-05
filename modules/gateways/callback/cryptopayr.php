<?php
/**
 * CryptoPayr WHMCS callback — verifies the signed webhook, re-confirms the
 * payment with CryptoPayr and applies it to the invoice.
 *
 * 1.2.0 (4 Nov 2026): the body is no longer taken on its word. The payment is
 * looked up (`payment/lookup`) and its status, amount and currency come from
 * that answer; the currency must be the invoice's (or the gateway's "Convert
 * To For Processing" currency, converted back). A webhook signed with a leaked
 * API key can't mark an invoice paid without a real completed payment.
 */
// callback/ → gateways/ → modules/ → WHMCS root (3 levels up).
require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';

use WHMCS\Database\Capsule;

$gatewayModuleName = 'cryptopayr';
$gatewayParams = getGatewayVariables($gatewayModuleName);

if (!$gatewayParams['type']) {
    die('Module Not Activated');
}

if (!function_exists('cryptopayr_cb_lookup')) {
    /** GET /api/v1/payment/lookup?tid=… → the payment array, or null when there is no answer. */
    function cryptopayr_cb_lookup($apiBase, $apiKey, $tid)
    {
        $ch = curl_init($apiBase . '/api/v1/payment/lookup?tid=' . rawurlencode((string) $tid));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Authorization: Bearer ' . $apiKey,
            'Accept: application/json',
            'User-Agent: CryptoPayr-WHMCS/1.2.1',
        ));
        $raw  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 404) return array();
        $json = json_decode(is_string($raw) ? $raw : '', true);
        if ($code < 200 || $code >= 300 || !is_array($json) || !isset($json['data']) || !is_array($json['data'])) return null;
        return $json['data'];
    }
}

$raw = file_get_contents('php://input');
$sig = isset($_SERVER['HTTP_X_CRYPTOPAYR_SIGNATURE']) ? $_SERVER['HTTP_X_CRYPTOPAYR_SIGNATURE'] : '';

if (!$sig || !hash_equals(hash_hmac('sha256', $raw, $gatewayParams['apikey']), $sig)) {
    http_response_code(400);
    die('bad signature');
}

$event = json_decode($raw, true);
if (!is_array($event) || strtoupper(isset($event['status']) ? (string) $event['status'] : '') !== 'COMPLETED') {
    echo 'OK';
    exit;
}

// metadata: "whmcs:<invoice id>" (1.2.0+) or the bare invoice id (older
// installs, payments already open). Anything else is not ours.
$meta = isset($event['metadata']) ? trim((string) $event['metadata']) : '';
if (preg_match('/^whmcs:(\d+)$/', $meta, $m)) {
    $invoiceId = (int) $m[1];
} elseif (ctype_digit($meta)) {
    $invoiceId = (int) $meta;
} else {
    echo 'OK';
    exit;
}
$transId = isset($event['tid']) ? (string) $event['tid'] : '';

$invoiceId = checkCbInvoiceID($invoiceId, $gatewayModuleName);
checkCbTransID($transId);

// The payment as CryptoPayr has it. No answer → 503, the webhook is resent.
$apiBase = rtrim(!empty($gatewayParams['apibase']) ? $gatewayParams['apibase'] : 'https://cryptopayr.com', '/');
$pay = cryptopayr_cb_lookup($apiBase, $gatewayParams['apikey'], $transId);
if ($pay === null) {
    http_response_code(503);
    logTransaction($gatewayParams['name'], $event, 'Payment lookup failed: not recorded yet');
    die('retry');
}
if (!isset($pay['tid'], $pay['status']) || (string) $pay['tid'] !== $transId || strtoupper((string) $pay['status']) !== 'COMPLETED') {
    logTransaction($gatewayParams['name'], $event + array('lookup' => $pay), 'Not completed according to CryptoPayr: not recorded');
    echo 'OK';
    exit;
}

$amount   = round((float) (isset($pay['amount']) ? $pay['amount'] : 0), 2);
$currency = strtoupper((string) (isset($pay['currency']) ? $pay['currency'] : ''));

// A payment CryptoPayr accepted under the merchant's underpayment tolerance
// still arrives as COMPLETED with `amount` = the full order. `amount_paid`
// (order currency) is what the buyer really paid, `underpaid` says it was
// short. The lookup wins over the body; neither = paid in full.
$src        = (array_key_exists('underpaid', $pay) || array_key_exists('amount_paid', $pay)) ? $pay : $event;
$underpaid  = isset($src['underpaid']) && filter_var($src['underpaid'], FILTER_VALIDATE_BOOLEAN);
$amountPaid = isset($src['amount_paid']) && is_numeric($src['amount_paid']) ? round((float) $src['amount_paid'], 2) : null;
// Paid in full → the order amount. Paid short → what arrived, never more
// than the order. The invoice keeps the rest as balance due.
$record = $underpaid ? ($amountPaid === null ? 0.0 : min($amountPaid, $amount)) : $amount;

// The payment must be in the invoice's currency (the client's), or in the
// gateway's "Convert To For Processing" currency, which is converted back.
$invoice = localAPI('GetInvoice', array('invoiceid' => $invoiceId));
$client  = (is_array($invoice) && !empty($invoice['userid']))
    ? localAPI('GetClientsDetails', array('clientid' => (int) $invoice['userid'], 'stats' => false))
    : array();
$clientCode = strtoupper((string) (isset($client['currency_code']) ? $client['currency_code'] : (isset($client['client']['currency_code']) ? $client['client']['currency_code'] : '')));
$clientCurId = (int) (isset($client['currency']) ? $client['currency'] : (isset($client['client']['currency']) ? $client['client']['currency'] : 0));
if ($clientCode === '') {
    http_response_code(503);
    logTransaction($gatewayParams['name'], $event, 'Could not read the invoice currency: not recorded yet');
    die('retry');
}

$convertTo = !empty($gatewayParams['convertto']) ? (int) $gatewayParams['convertto'] : 0;
$convertCode = '';
if ($convertTo > 0) {
    try {
        $convertCode = strtoupper((string) Capsule::table('tblcurrencies')->where('id', $convertTo)->value('code'));
    } catch (\Exception $e) {
        $convertCode = '';
    }
}

if ($currency === $clientCode) {
    // as is
} elseif ($convertCode !== '' && $currency === $convertCode && $clientCurId > 0) {
    $amount = round((float) convertCurrency($amount, $convertTo, $clientCurId), 2);
    $record = round((float) convertCurrency($record, $convertTo, $clientCurId), 2);
} else {
    logTransaction($gatewayParams['name'], $event + array(
        'note' => 'Paid in ' . $currency . ' but the invoice is in ' . $clientCode . '. Not recorded: check the payment in your CryptoPayr dashboard.',
    ), 'Currency mismatch');
    echo 'OK';
    exit;
}

if ($record <= 0) {
    logTransaction($gatewayParams['name'], $event, 'Paid short, amount unknown: not recorded');
    echo 'OK';
    exit;
}

addInvoicePayment($invoiceId, $transId, $record, 0, $gatewayModuleName);
if ($underpaid) {
    logTransaction($gatewayParams['name'], $event + array(
        'note' => 'CryptoPayr: paid short. Received ' . number_format($record, 2, '.', '') . ' of ' . number_format($amount, 2, '.', '')
            . ' ' . $clientCode . ' (' . $transId . '). Recorded as a part payment: the rest is still due on the invoice.',
    ), 'Paid short');
} else {
    logTransaction($gatewayParams['name'], $event, 'Successful');
}

echo 'OK';
