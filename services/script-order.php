<?php
declare(strict_types=1);

require_once __DIR__ . '/script-order-lib.php';

header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

function script_order_page(string $title, string $html, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . bc_h($title) . ' | Bobsome1</title><link rel="stylesheet" href="/services/services.css?v=4">'
        . '<script src="/services/script-order.js" defer></script></head><body><main class="contact-received">'
        . '<section class="contact-received-card"><h1>' . bc_h($title) . '</h1>' . $html
        . '<p><a href="mailto:thebobsomest1@gmail.com">Contact Robert for order support</a> · <a href="/services/">Media + IT</a></p>'
        . '</section></main></body></html>';
    exit;
}

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
        header('Allow: GET, HEAD, POST');
        throw new ScriptOrderException('This order page accepts GET, HEAD, and POST.', 405);
    }
    $config = pso_config((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    pso_guard_host($config, $_SERVER);

    if ($method !== 'POST') {
        script_order_page('Message-to-Script project', '<p>Use the private project link Robert sent after reviewing your brief.</p>'
            . '<form action="/services/script-order.php" method="post" class="contact-form" data-script-access>'
            . '<label for="script-code">Private access code</label><input id="script-code" name="token" maxlength="110" required autocomplete="off" spellcheck="false">'
            . '<button class="button button-primary" type="submit">View project status</button></form>');
    }

    if ((isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN'] !== $config['origin'])
        || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
        throw new ScriptOrderException('Open the project page from your order email.', 403);
    }
    if (strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/x-www-form-urlencoded') {
        throw new ScriptOrderException('Unsupported script order request.', 415);
    }
    tw_intake_enforce_raw_body_limit(4096);

    $token = $_POST['token'] ?? '';
    if (!is_string($token)) throw new ScriptOrderException('Invalid script order request.', 400);
    $order = pso_authorize($config, trim($token), time());
    if (($_POST['action'] ?? 'status') === 'download') {
        pso_refresh($config, $order);
        $script = pso_script_content(pso_authorize($config, trim($token), time()));
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Disposition: attachment; filename="Message-to-Script.txt"');
        header('Content-Length: ' . strlen($script));
        echo $script;
        exit;
    }
    if (($_POST['action'] ?? 'status') !== 'status') {
        throw new ScriptOrderException('Invalid script order request.', 400);
    }
    if (($order['paid'] ?? null) !== true) {
        if (in_array($order['provider_status'] ?? '', PSO_CLOSED_INVOICES, true)) {
            script_order_page('PayPal invoice closed', '<p>Contact Robert to check the invoice and next steps for your script.</p>');
        }
        if (($order['provider_status'] ?? '') === 'REVIEW') {
            script_order_page('PayPal invoice under review', '<p>Contact Robert with your PayPal receipt before making another payment.</p>');
        }
        script_order_page('Payment awaiting verification', '<p>Check the PayPal invoice sent after scope approval. If you already paid, keep your receipt and allow time for verification.</p>');
    }
    if (!isset($order['script'])) {
        script_order_page('Payment confirmed', '<p>PayPal verified your $125 USD payment. Robert is preparing the script on your agreed schedule.</p>');
    }
    script_order_page('Your script is ready', '<p>Download your custom draft as a text file. Reply to your delivery email if you want the included revision.</p>'
        . '<form action="/services/script-order.php" method="post"><input type="hidden" name="action" value="download">'
        . '<input type="hidden" name="token" value="' . bc_h(trim($token)) . '">'
        . '<button class="button button-primary" type="submit">Download my script</button></form>');
} catch (ScriptOrderException $error) {
    script_order_page('Message-to-Script order', '<p>' . bc_h($error->getMessage()) . '</p>', $error->httpStatus);
} catch (TwIntakeException $error) {
    $status = $error->httpStatus < 500 ? $error->httpStatus : 503;
    script_order_page('Message-to-Script order', '<p>Your order could not be checked safely. Try again or contact Robert.</p>', $status);
} catch (Throwable $error) {
    error_log('Message-to-Script order request failed safely: ' . get_class($error));
    script_order_page('Message-to-Script order', '<p>Your order could not be checked safely. Try again or contact Robert.</p>', 503);
}
