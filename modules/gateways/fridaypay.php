<?php
/**
 * WHMCS Payment Gateway Module for Friday Pay
 *
 * Facilitates automatic bKash, Nagad, Rocket, and card payments
 * integrated with Friday Pay / Friday Dizital SMS & payment automation.
 *
 * @version 2.1.0
 * @developer Friday Dizital Team
 * @website   https://fridaydizital.com
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

/**
 * Define gateway metadata
 */
function fridaypay_MetaData()
{
    return [
        'DisplayName' => 'Friday Pay (bKash / Nagad / Rocket)',
        'APIVersion'  => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    ];
}

/**
 * Define gateway configuration options
 */
function fridaypay_key_control()
{
    static $reading = false;
    if ($reading || !defined('ADMINAREA') || !ADMINAREA ||
        basename($_SERVER['SCRIPT_FILENAME'] ?? '') !== 'configgateways.php') {
        return '';
    }
    $admin = (new \WHMCS\Authentication\CurrentUser())->admin();
    if (!$admin || !$admin->hasPermission(68)) return '';

    $token = generate_token('plain');
    if (isset($_SERVER['HTTP_X_FRIDAYPAY_REVEAL'])) {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !$token ||
            !hash_equals($token, $_SERVER['HTTP_X_FRIDAYPAY_REVEAL'])) return '';
        if (headers_sent()) return '';
        header('Cache-Control: private, no-store');
        $reading = true;
        try {
            $gateway = getGatewayVariables('fridaypay');
            $value = htmlspecialchars((string)($gateway['apiKey'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            return '<span hidden id="fridaypay-saved-key" data-value="'.$value.'"></span>';
        } finally {
            $reading = false;
        }
    }
    $button = <<<'HTML'
<button type="button" class="btn btn-default btn-sm" data-token="TOKEN" title="Show API key" aria-label="Show API key"
onclick="(async button => {
    const cell = button.closest('td'), field = cell.querySelector('input[type=password],input[data-fridaypay-visible]');
    if (!field) return;

    const show = button.getAttribute('aria-pressed') !== 'true';
    button.disabled = true;
    try {
        if (show &amp;&amp; /^\*+$/.test(field.value) &amp;&amp; field.value === field.defaultValue) {
            const url = new window.URL(window.location.href);
            url.searchParams.set('manage','fridaypay');
            const response = await fetch(url, {cache:'no-store', credentials:'same-origin', redirect:'error',
                headers:{'X-FridayPay-Reveal':button.dataset.token}});
            if (!response.ok) throw Error();
            const doc = new DOMParser().parseFromString(await response.text(),'text/html');
            const saved = doc.querySelector('#fridaypay-saved-key');
            if (!saved) throw Error();
            if (field.value !== field.defaultValue) return;
            field.value = saved.dataset.value;
            const restore = () => {
                field.value = field.defaultValue;
                field.type = 'password';
                field.removeAttribute('data-fridaypay-visible');
                button.setAttribute('aria-pressed','false');
                button.setAttribute('aria-label','Show API key');
                button.title = 'Show API key';
                button.firstElementChild.className = 'fas fa-eye';
                clear();
            };
            const clear = () => {
                field.form?.removeEventListener('submit',restore,true);
                field.removeEventListener('input',clear);
                window.removeEventListener('pagehide',restore);
                delete button.restoreSaved;
            };
            field.form?.addEventListener('submit',restore,true);
            field.addEventListener('input',clear);
            window.addEventListener('pagehide',restore);
            button.restoreSaved = restore;
        } else if (!show && button.restoreSaved) {
            button.restoreSaved();
        }
        field.type = show ? 'text' : 'password';
        field.toggleAttribute('data-fridaypay-visible',show);
        button.title = show ? 'Hide API key' : 'Show API key';
        button.setAttribute('aria-label',button.title);
        button.setAttribute('aria-pressed',String(show));
        button.firstElementChild.className = show ? 'fas fa-eye-slash' : 'fas fa-eye';
    } catch {
        window.alert('Could not read the saved API key. Refresh the gateway settings and try again.');
    } finally { button.disabled = false; }
})(this)">
<span class="fas fa-eye" aria-hidden="true"></span></button>
HTML;
    return str_replace('data-token="TOKEN"', 'data-token="'.htmlspecialchars($token, ENT_QUOTES).'"', $button);
}

function fridaypay_config()
{
    return [
        'FriendlyName' => [
            'Type'  => 'System',
            'Value' => 'Friday Pay (bKash / Nagad / Rocket)',
        ],
        'apiUrl' => [
            'FriendlyName' => 'Friday Pay Base URL',
            'Type'         => 'text',
            'Size'         => '50',
            'Default'      => 'https://fridaydizital.com',
            'Description'  => 'Your Friday Pay base URL (e.g., https://fridaydizital.com)',
        ],
        'newHeader' => [
            'FriendlyName' => 'Send X-FRIDAYPAY-API-KEY',
            'Type' => 'yesno',
        ],
        'apiKey' => [
            'FriendlyName' => 'API Key',
            'Type'         => 'password',
            'Size'         => '60',
            'Description'  => fridaypay_key_control(),
        ],
        'instructions' => [
            'FriendlyName' => 'Checkout Instructions',
            'Type'         => 'textarea',
            'Rows'         => '3',
            'Cols'         => '50',
            'Default'      => 'Pay securely via bKash, Nagad, or Rocket using Friday Pay instant verification.',
            'Description'  => 'Instructions displayed to client during checkout',
        ],
    ];
}

/**
 * Payment link generation
 *
 * Sends a server-to-server request to the Friday Pay API to initialize
 * an automated checkout session and redirects the customer to the secure payment screen.
 */
function fridaypay_link($params)
{
    // Gateway Configuration
    $apiUrl = rtrim($params['apiUrl'] ?? 'https://fridaydizital.com', '/');
    $apiKey = trim($params['apiKey'] ?? '');
    if (parse_url($apiUrl, PHP_URL_SCHEME) !== 'https') {
        return '<div class="alert alert-danger">Friday Pay requires an HTTPS API URL.</div>';
    }

    if (empty($apiKey)) {
        return '<div class="alert alert-danger" style="padding:10px; border-radius:6px; background:#fee2e2; color:#b91c1c;">Friday Pay Error: API Key is not configured in WHMCS admin.</div>';
    }

    $invoiceId = (int) ($params['invoiceid'] ?? 0);
    $systemUrl = rtrim($params['systemurl'] ?? '', '/') . '/';
    if ($invoiceId <= 0 || parse_url($systemUrl, PHP_URL_SCHEME) !== 'https' || PHP_SAPI === 'cli') {
        return '';
    }

    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $intents = array_filter($_SESSION['fridaypay_intents'] ?? [], static function ($intent) {
        return ($intent['expires'] ?? 0) >= time();
    });
    $token = bin2hex(random_bytes(24));
    $intents[$token] = ['expires' => time() + 1800, 'invoice' => (int) $invoiceId];
    $_SESSION['fridaypay_intents'] = array_slice($intents, -30, null, true);

    return '<form method="post" action="' . htmlspecialchars($systemUrl . 'modules/gateways/fridaypay/start.php', ENT_QUOTES, 'UTF-8') . '">'
        . '<input type="hidden" name="fridaypay_intent" value="' . $token . '">'
        . '<button type="submit" class="btn btn-primary">Pay Now</button></form>';
}
