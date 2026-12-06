<?php
declare(strict_types=1);

require_once __DIR__ . '/../truth/lib/intake.php';
require_once __DIR__ . '/../store/checkout/lib.php';
require_once __DIR__ . '/../book/unveiled-journey-lib.php';

const PSO_ORIGIN = 'https://bobsome1.com';
const PSO_ROUTE = '/services/script-order.php';
const PSO_TTL = 2592000; // 30 days.
const PSO_LEDGER_MAX = 8388608;
const PSO_SCRIPT_MAX = 32768;
const PSO_CLOSED_INVOICES = ['CANCELLED', 'AUTO_CANCELLED', 'REFUNDED', 'PARTIALLY_REFUNDED', 'MARKED_AS_REFUNDED', 'REFUNDED_EXTERNAL'];

final class ScriptOrderException extends RuntimeException
{
    public function __construct(string $message, public int $httpStatus = 503)
    {
        parent::__construct($message);
    }
}

function pso_config(string $publicRoot): array
{
    $root = realpath($publicRoot);
    if ($root === false || !is_dir($root)) throw new ScriptOrderException('The script order workspace is unavailable.');
    $path = getenv('BOBSOME1_SCRIPT_ORDER_CONFIG') ?: dirname($root) . '/site-private/message-to-script/config.php';
    $config = require bc_private_path($path, $root);
    if (!is_array($config) || ($config['enabled'] ?? false) !== true
        || !in_array($config['mode'] ?? null, ['live', 'sandbox'], true)
        || !is_string($config['client_id'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{10,200}$/D', $config['client_id'])
        || !is_string($config['client_secret'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{10,200}$/D', $config['client_secret'])
        || !is_string($config['link_key'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $config['link_key'])
        || !is_string($config['private_dir'] ?? null)
        || !filter_var($config['seller_email'] ?? '', FILTER_VALIDATE_EMAIL)
        || !filter_var($config['admin_email'] ?? '', FILTER_VALIDATE_EMAIL)
        || !function_exists('curl_init')) {
        throw new ScriptOrderException('The script order workspace needs verified private settings.');
    }
    $config['private_dir'] = bc_private_path($config['private_dir'], $root, true);
    $config['public_root'] = $root;
    $config['origin'] = PSO_ORIGIN;
    if ($config['mode'] === 'sandbox') {
        $origin = $config['sandbox_origin'] ?? null;
        if (!is_string($origin) || !preg_match('#^https://[a-z0-9-]+(?:\.[a-z0-9-]+)+$#D', $origin)
            || in_array($origin, [PSO_ORIGIN, 'https://www.bobsome1.com'], true)
            || !filter_var($config['sandbox_email'] ?? '', FILTER_VALIDATE_EMAIL)) {
            throw new ScriptOrderException('Sandbox requires a separate authenticated HTTPS host and a test inbox.');
        }
        $config['origin'] = $origin;
    }
    return $config;
}

function pso_guard_host(array $config, array $server): void
{
    if (($server['HTTPS'] ?? '') !== 'on'
        || ($server['HTTP_HOST'] ?? '') !== parse_url($config['origin'], PHP_URL_HOST)
        || ($config['mode'] === 'sandbox' && trim((string)($server['REMOTE_USER'] ?? '')) === '')) {
        throw new ScriptOrderException('Script order access is unavailable.', 404);
    }
}

function pso_store(array $config, callable $callback, bool $write = true): mixed
{
    $path = $config['private_dir'] . '/script-orders.json';
    $lockPath = $config['private_dir'] . '/script-orders.lock';
    tw_intake_assert_absent_or_regular($lockPath, 'Script order lock');
    $lock = @fopen($lockPath, 'c+b');
    if (!is_resource($lock)) throw new ScriptOrderException('Script order storage is unavailable.');
    try {
        tw_intake_secure_open_file($lock, $lockPath, 0600, 'Script order lock');
        if (!flock($lock, $write ? LOCK_EX : LOCK_SH)) throw new ScriptOrderException('Script order storage is unavailable.');
        tw_intake_secure_open_file($lock, $lockPath, 0600, 'Script order lock');
        $orders = [];
        if (tw_intake_path_exists($path)) {
            tw_intake_assert_absent_or_regular($path, 'Script orders');
            $file = @fopen($path, 'rb');
            if (!is_resource($file)) throw new ScriptOrderException('Script order storage is unavailable.');
            try {
                tw_intake_secure_open_file($file, $path, 0600, 'Script orders');
                $raw = stream_get_contents($file, PSO_LEDGER_MAX + 1);
                if (!is_string($raw) || strlen($raw) > PSO_LEDGER_MAX) {
                    throw new ScriptOrderException('Script order storage exceeds capacity.');
                }
                $ledger = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($ledger) || ($ledger['schema'] ?? null) !== 1 || !is_array($ledger['orders'] ?? null)) {
                    throw new ScriptOrderException('Script order storage has an invalid schema.');
                }
                $orders = $ledger['orders'];
            } finally {
                fclose($file);
            }
        }

        $result = $callback($orders);
        if ($write) {
            $json = json_encode(['schema' => 1, 'orders' => $orders], JSON_THROW_ON_ERROR);
            if (strlen($json) > PSO_LEDGER_MAX) throw new ScriptOrderException('Script order storage exceeds capacity.');
            tw_intake_atomic_replace($path, $json);
        }
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function pso_id(string $value): bool
{
    return preg_match('/^[a-f0-9]{32}$/D', $value) === 1;
}

function pso_invoice_id(string $value): bool
{
    return preg_match('/^INV2-[A-Z0-9]{4}(?:-[A-Z0-9]{4}){3}$/D', $value) === 1;
}

function pso_leads(array $config): array
{
    $file = ($config['mode'] === 'sandbox' ? $config['private_dir'] : tw_intake_private_dir()) . '/leads.json';
    if (is_link(dirname($file))) throw new ScriptOrderException('The private brief directory is unavailable.');
    $orders = [];
    foreach (tw_intake_read_records($file, tw_intake_config()['max_file_bytes']) as $lead) {
        $expires = tw_intake_parse_utc_timestamp($lead['delete_after_utc'] ?? null);
        if (($lead['offer'] ?? '') === 'content-script'
            && pso_id((string)($lead['id'] ?? ''))
            && is_int($expires) && $expires > time()
            && filter_var($lead['email'] ?? '', FILTER_VALIDATE_EMAIL)
            && ($config['mode'] === 'live' || strcasecmp($lead['email'], $config['sandbox_email']) === 0)) {
            $orders[$lead['id']] = $lead;
        }
    }
    return $orders;
}

function pso_paypal_invoice(array $config, string $id): array
{
    if (!pso_invoice_id($id)) throw new ScriptOrderException('Provide a PayPal invoice ID.');
    $base = $config['mode'] === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
    static $tokens = [];
    $key = hash('sha256', $base . ':' . $config['client_id'] . ':' . $config['client_secret']);
    if (!isset($tokens[$key])) {
        $oauth = bc_http($base . '/v1/oauth2/token', [
            CURLOPT_POST => true,
            CURLOPT_USERPWD => $config['client_id'] . ':' . $config['client_secret'],
            CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
        ]);
        $token = $oauth['access_token'] ?? null;
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9._~-]+$/D', $token)) {
            throw new ScriptOrderException('PayPal authorization could not be verified.');
        }
        $tokens[$key] = $token;
    }
    return bc_http($base . '/v2/invoicing/invoices/' . $id, [
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $tokens[$key]],
    ]);
}

function pso_amount(mixed $money, string $integer): bool
{
    return is_array($money) && ($money['currency_code'] ?? null) === 'USD'
        && in_array($money['value'] ?? null, [$integer, $integer . '.0', $integer . '.00'], true);
}

function pso_merchant_scope(array $config): string
{
    return hash('sha256', $config['mode'] . ':' . strtolower($config['seller_email']));
}

function pso_check_invoice(array $config, array $order, array $invoice): ?string
{
    $recipients = $invoice['primary_recipients'] ?? null;
    $items = $invoice['items'] ?? null;
    if (($invoice['id'] ?? null) !== $order['invoice_id']
        || ($invoice['detail']['reference'] ?? null) !== 'PU-SCRIPT-' . $order['id']
        || ($invoice['detail']['currency_code'] ?? null) !== 'USD'
        || !is_string($invoice['invoicer']['email_address'] ?? null)
        || strcasecmp($invoice['invoicer']['email_address'], $config['seller_email']) !== 0
        || !is_array($recipients) || !array_is_list($recipients) || count($recipients) !== 1
        || !is_string($recipients[0]['billing_info']['email_address'] ?? null)
        || strcasecmp($recipients[0]['billing_info']['email_address'], $order['email']) !== 0
        || !is_array($items) || !array_is_list($items) || count($items) !== 1
        || ($items[0]['name'] ?? null) !== 'Message-to-Script Starter'
        || !is_string($items[0]['quantity'] ?? null) || !preg_match('/^1(?:\.0{1,5})?$/D', $items[0]['quantity'])
        || !pso_amount($items[0]['unit_amount'] ?? null, '125')
        || !empty($invoice['additional_recipients'])
        || !pso_amount($invoice['amount'] ?? null, '125')) {
        throw new ScriptOrderException('PayPal invoice identity, recipient, merchant, or price did not match the approved order.', 409);
    }
    if (($invoice['status'] ?? '') !== 'PAID') return null;
    $payments = $invoice['payments']['transactions'] ?? null;
    $refunds = $invoice['refunds']['transactions'] ?? [];
    if (!pso_amount($invoice['payments']['paid_amount'] ?? null, '125')
        || !pso_amount($invoice['due_amount'] ?? null, '0')
        || (isset($invoice['gratuity']) && !pso_amount($invoice['gratuity'], '0'))
        || (isset($invoice['refunds']['refund_amount']) && !pso_amount($invoice['refunds']['refund_amount'], '0'))
        || $refunds !== []
        || !is_array($payments) || !array_is_list($payments) || count($payments) !== 1
        || ($payments[0]['type'] ?? '') !== 'PAYPAL'
        || !pso_amount($payments[0]['amount'] ?? null, '125')
        || !is_string($payments[0]['payment_id'] ?? null)
        || !preg_match('/^[A-Za-z0-9-]{10,22}$/D', $payments[0]['payment_id'])) {
        throw new ScriptOrderException('PayPal did not verify exactly one completed $125 USD payment.', 409);
    }
    return $payments[0]['payment_id'];
}

function pso_order(array $config, string $id): array
{
    return pso_store($config, static function (array $orders) use ($id, $config): array {
        $order = $orders[$id] ?? null;
        if (!is_array($order) || ($order['id'] ?? null) !== $id
            || ($order['scope'] ?? null) !== pso_merchant_scope($config)) {
            throw new ScriptOrderException('The script order could not be found.', 404);
        }
        return $order;
    }, false);
}

function pso_register(array $config, array $lead, string $invoiceId, array $invoice): void
{
    if (!pso_id((string)($lead['id'] ?? '')) || ($lead['offer'] ?? '') !== 'content-script'
        || !filter_var($lead['email'] ?? '', FILTER_VALIDATE_EMAIL) || !pso_invoice_id($invoiceId)) {
        throw new ScriptOrderException('Use an approved Message-to-Script brief and a valid PayPal invoice.');
    }
    $id = $lead['id'];
    $candidate = ['id' => $id, 'email' => $lead['email'], 'invoice_id' => $invoiceId, 'scope' => pso_merchant_scope($config),
        'link_expires_at' => time() + PSO_TTL, 'mail' => ['invite' => 'pending'], 'paid' => false];
    pso_check_invoice($config, $candidate, $invoice);
    if (!in_array($invoice['status'] ?? null, ['SENT', 'UNPAID', 'SHARED', 'PAYMENT_PENDING', 'PAID'], true)) {
        throw new ScriptOrderException('Send the approved PayPal invoice before registering it.');
    }
    pso_store($config, static function (array &$orders) use ($candidate, $id): void {
        if (isset($orders[$id])) {
            if (($orders[$id]['invoice_id'] ?? null) !== $candidate['invoice_id']
                || ($orders[$id]['scope'] ?? null) !== $candidate['scope']
                || ($orders[$id]['email'] ?? null) !== $candidate['email']) {
                throw new ScriptOrderException('This brief already has a different invoice.');
            }
            return;
        }
        foreach ($orders as $existing) {
            if (($existing['invoice_id'] ?? null) === $candidate['invoice_id']) {
                throw new ScriptOrderException('This invoice is already assigned.');
            }
        }
        $orders[$id] = $candidate;
    });
}

function pso_record_payment(array $config, array $order, ?string $paymentId, float $started, string $providerStatus): array
{
    return pso_store($config, static function (array &$orders) use ($order, $paymentId, $started, $providerStatus): array {
        $id = $order['id'];
        $existing = $orders[$id] ?? null;
        if (!is_array($existing) || ($existing['invoice_id'] ?? null) !== $order['invoice_id']
            || ($existing['scope'] ?? null) !== $order['scope']) {
            throw new ScriptOrderException('The script order changed during payment verification.', 409);
        }
        if (($existing['last_verified_start'] ?? 0) > $started) {
            throw new ScriptOrderException('A newer payment check has already finished. Try again.', 409);
        }
        if ($paymentId !== null) {
            if (isset($existing['payment_id']) && $existing['payment_id'] !== $paymentId) {
                throw new ScriptOrderException('The saved PayPal payment changed. Review the original invoice.', 409);
            }
            foreach ($orders as $key => $other) {
                if ($key !== $id && ($other['payment_id'] ?? null) === $paymentId) {
                    throw new ScriptOrderException('This PayPal payment is already assigned.', 409);
                }
            }
            $existing['payment_id'] = $paymentId;
            $existing['paid_at_utc'] ??= gmdate('Y-m-d\TH:i:s\Z');
            $existing['mail']['paid_customer'] ??= 'pending';
            $existing['mail']['paid_admin'] ??= 'pending';
        }
        $existing['paid'] = $paymentId !== null;
        $existing['last_verified_start'] = $started;
        $existing['provider_status'] = $providerStatus;
        $orders[$id] = $existing;
        return $existing;
    });
}

function pso_reconcile_invoice(array $config, array $order, array $invoice, float $started): array
{
    try {
        $payment = pso_check_invoice($config, $order, $invoice);
    } catch (ScriptOrderException $error) {
        pso_record_payment($config, $order, null, $started, 'REVIEW');
        throw $error;
    }
    return pso_record_payment($config, $order, $payment, $started, (string)($invoice['status'] ?? ''));
}

function pso_refresh(array $config, array $order): array
{
    $started = microtime(true);
    pso_store($config, static function (array &$orders) use ($order, $started): void {
        $id = $order['id'];
        $orders[$id]['last_checked_at'] = max($started, $orders[$id]['last_checked_at'] ?? 0);
    });
    $invoice = pso_paypal_invoice($config, $order['invoice_id']);
    return pso_reconcile_invoice($config, $order, $invoice, $started);
}

function pso_token(array $config, array $order): string
{
    $value = $order['id'] . '.' . $order['link_expires_at'];
    return $value . '.' . hash_hmac('sha256', 'script-order:v1:' . $value, $config['link_key']);
}

function pso_authorize(array $config, string $token, int $now): array
{
    $denied = 'This project link is invalid or expired. Contact Robert for a replacement.';
    if (!preg_match('/^([a-f0-9]{32})\.([0-9]{1,12})\.[a-f0-9]{64}$/D', $token, $matches)
        || (int)$matches[2] <= $now
        || !hash_equals(pso_token($config, ['id' => $matches[1], 'link_expires_at' => (int)$matches[2]]), $token)) {
        throw new ScriptOrderException($denied, 403);
    }
    try {
        $order = pso_order($config, $matches[1]);
    } catch (ScriptOrderException $error) {
        if ($error->httpStatus !== 404) throw $error;
        throw new ScriptOrderException($denied, 403);
    }
    if ($order['link_expires_at'] !== (int)$matches[2]) throw new ScriptOrderException($denied, 403);
    return $order;
}

function pso_publish(array $config, string $id, string $script): void
{
    if ($script === '' || strlen($script) > PSO_SCRIPT_MAX
        || !preg_match('//u', $script) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $script)) {
        throw new ScriptOrderException('Supply a UTF-8 plain-text script up to 32 KiB.');
    }
    pso_store($config, static function (array &$orders) use ($id, $script): void {
        if (($orders[$id]['paid'] ?? false) !== true) throw new ScriptOrderException('PayPal must verify the order before delivery.');
        if (($orders[$id]['script'] ?? null) === $script) return;
        if (($orders[$id]['link_expires_at'] ?? 0) <= time() + 86400) {
            throw new ScriptOrderException('Renew the private link so the client has time to download the script.');
        }
        if (($orders[$id]['mail']['delivery'] ?? null) === 'claimed') {
            throw new ScriptOrderException('Resolve the delivery email before replacing the script.');
        }
        $orders[$id]['script'] = $script;
        $orders[$id]['mail']['delivery'] = 'pending';
    });
}

function pso_script_content(array $order): string
{
    if (($order['paid'] ?? null) !== true || !is_string($order['script'] ?? null)) {
        throw new ScriptOrderException('A finished script is unavailable for this order.', 403);
    }
    return $order['script'];
}

function pso_renew(array $config, string $id): void
{
    pso_store($config, static function (array &$orders) use ($id): void {
        foreach (['invite', 'paid_customer', 'delivery'] as $notice) {
            if (($orders[$id]['mail'][$notice] ?? null) === 'claimed') {
                throw new ScriptOrderException('Resolve the pending customer email before issuing a new link.');
            }
        }
        $orders[$id]['link_expires_at'] = max(time() + PSO_TTL, $orders[$id]['link_expires_at'] + 1);
        $orders[$id]['mail']['invite'] = 'pending';
    });
}

function pso_send_notice(array $config, string $id, string $notice, ?callable $send = null): bool
{
    $send ??= 'pu_smtp_mail';
    $messages = [
        'invite' => ['Your Message-to-Script project', 'Open your private project page to check your invoice and script status. Pay only through the separate PayPal invoice Robert sent.'],
        'paid_customer' => ['Your Message-to-Script payment was confirmed', 'PayPal verified your $125 USD payment. Robert will prepare the script on your agreed schedule.'],
        'paid_admin' => ['A Message-to-Script payment was confirmed', 'PayPal verified $125 USD for the Message-to-Script order: ' . $id],
        'delivery' => ['Your Message-to-Script draft is ready', 'Open your private project page to download the script and contact Robert about your included revision.'],
    ];
    if (!isset($messages[$notice])) throw new ScriptOrderException('Unknown script order notification.');

    $order = pso_store($config, static function (array &$orders) use ($id, $notice): ?array {
        if (($orders[$id]['mail'][$notice] ?? null) !== 'pending'
            || ($notice !== 'invite' && ($orders[$id]['paid'] ?? null) !== true)
            || ($notice !== 'paid_admin' && ($orders[$id]['link_expires_at'] ?? 0) <= time())) return null;
        $orders[$id]['mail'][$notice] = 'claimed';
        return $orders[$id];
    });
    if ($order === null) return false;

    [$subject, $message] = $messages[$notice];
    $email = $notice === 'paid_admin' ? $config['admin_email'] : $order['email'];
    if ($config['mode'] === 'sandbox') {
        $email = $config['sandbox_email'];
        $subject = '[Sandbox] ' . $subject;
    }
    if ($notice !== 'paid_admin') {
        $expires = gmdate('Y-m-d H:i', $order['link_expires_at']);
        $message .= "\n\n" . $config['origin'] . PSO_ROUTE . '#' . pso_token($config, $order)
            . "\n\nThis private link expires {$expires} UTC. Keep the email private and contact Robert if the link stops working.";
    }
    $result = $send($email, $subject, $message);
    if ($result === 'failed') {
        pso_store($config, static function (array &$orders) use ($id, $notice): void {
            $orders[$id]['mail'][$notice] = 'pending';
        });
        throw new ScriptOrderException('SMTP rejected the notice. It remains pending for retry.');
    }
    if ($result !== 'accepted') throw new ScriptOrderException('SMTP acceptance is unknown. Inspect mail delivery before resetting the notice.');

    pso_store($config, static function (array &$orders) use ($id, $notice): void {
        $orders[$id]['mail'][$notice] = 'sent';
    });
    return true;
}
