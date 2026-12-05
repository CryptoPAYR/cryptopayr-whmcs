<?php
/**
 * CryptoPayr — WHMCS payment gateway (third-party / redirect).
 * Place in /modules/gateways/cryptopayr.php (callback in callback/cryptopayr.php).
 *
 * 1.2.1 (29 Nov 2026): the pay button always opens a payment that can still be
 * paid. Before, an invoice opened more than an hour after its first view led
 * to an expired checkout for the rest of the day.
 */
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

function cryptopayr_MetaData()
{
    return array(
        'DisplayName' => 'CryptoPayr (Crypto)',
        'APIVersion'  => '1.1',
        'type'        => 'third-party',
    );
}

function cryptopayr_config()
{
    return array(
        'FriendlyName' => array('Type' => 'System', 'Value' => 'CryptoPayr — Crypto payments'),
        'apikey'       => array('FriendlyName' => 'API Key', 'Type' => 'password', 'Size' => '60',
                                'Description' => 'Your CryptoPayr secret API key (sk_live_…), from Dashboard → Developers.'),
        'apibase'      => array('FriendlyName' => 'API Base URL', 'Type' => 'text', 'Size' => '40',
                                'Default' => 'https://cryptopayr.com', 'Description' => 'Leave as default unless instructed.'),
    );
}

/**
 * Renders the "Pay" button. Creates a CryptoPayr payment for the invoice and
 * links to the hosted checkout. The invoice is settled by the callback.
 */
function cryptopayr_link($params)
{
    $apiBase     = rtrim($params['apibase'] ?: 'https://cryptopayr.com', '/');
    $gatewayName = isset($params['paymentmethod']) && $params['paymentmethod'] !== ''
        ? $params['paymentmethod']
        : 'cryptopayr';
    $endpoint    = $apiBase . '/api/v1/payment/create';

    $payload = json_encode(array(
        'amount'      => (float) $params['amount'],
        'currency'    => $params['currency'],
        // "whmcs:<id>" so no other payment on the account can look like an invoice.
        'metadata'    => 'whmcs:' . (int) $params['invoiceid'],
        'success_url' => $params['returnurl'],
        'webhook_url' => rtrim($params['systemurl'], '/') . '/modules/gateways/callback/cryptopayr.php',
    ));

    $ch = curl_init($endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Authorization: Bearer ' . $params['apikey'],
        'Content-Type: application/json',
        // The same invoice, amount and currency inside one ~50 minute window
        // reuse the same payment, so reloading the invoice doesn't open a
        // second one. A CryptoPayr payment lasts an hour, so a client who
        // comes back later (days later, too) gets a fresh one.
        'Idempotency-Key: whmcs-' . $params['invoiceid'] . '-' . $params['amount'] . '-' . $params['currency'] . '-' . intdiv(time(), 3000),
    ));
    $raw      = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    $res = json_decode(is_string($raw) ? $raw : '', true);

    if (!empty($res['data']['checkout_url'])) {
        $url = htmlspecialchars($res['data']['checkout_url']);
        return '<a href="' . $url . '" class="btn btn-primary">Pay with cryptocurrency</a>';
    }

    // Checkout couldn't be created — record the real cause in the WHMCS Gateway
    // Log (Billing → Gateway Log) so support can see it, then show the generic
    // customer-facing message. The API key is never logged; on failure the API
    // returns {"status":"failed","error":"…"} with no secrets in the body.
    if (function_exists('logTransaction')) {
        logTransaction($gatewayName, array(
            'action'     => 'payment/create',
            'invoiceid'  => $params['invoiceid'],
            'amount'     => $params['amount'],
            'currency'   => $params['currency'],
            'endpoint'   => $endpoint,
            'http_code'  => $httpCode,
            'curl_error' => $curlErr,
            'api_status' => isset($res['status']) ? $res['status'] : null,
            'api_error'  => isset($res['error']) ? $res['error'] : null,
            'response'   => is_string($raw) ? substr($raw, 0, 500) : null,
        ), 'Unsuccessful');
    }

    return '<p>Unable to start the crypto checkout. Please try again or contact support.</p>';
}
