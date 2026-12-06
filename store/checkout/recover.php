<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

try {
    $method = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? 'POST' : 'GET';
    $config = bc_boot($method);
    $title = 'Recover your study-bundle download';
    if (!bc_receipts_enabled($config)) {
        bc_page($title, '<p>Send your PayPal transaction number and order email to purchase support. We can verify and restore access.</p>');
    }
    $csrf = '<input type="hidden" name="csrf" value="' . bc_h((string)$_SESSION['csrf']) . '">';
    if ($method === 'GET') {
        bc_page($title,
            '<form method="post" id="receipt-link" hidden>' . $csrf . '<input type="hidden" name="grant">'
            . '<button type="submit">Open my verified download</button></form>'
            . '<p>Enter the transaction number from your receipt or the PayPal order ID, along with the email address used for that payment. We will send a fresh link to the verified PayPal address if your order can be recovered.</p>'
            . '<form method="post">' . $csrf
            . '<p><label>PayPal transaction number or order ID<br><input name="transaction" required maxlength="40" autocomplete="off"></label></p>'
            . '<p><label>PayPal email address<br><input name="email" type="email" required maxlength="254" autocomplete="email"></label></p>'
            . '<button type="submit">Email my download link</button></form><script src="recovery.js" defer></script>');
    }
    bc_post($config);
    $now = time();
    if ($now - (int)($_SESSION['last_receipt_at'] ?? 0) < 5) bc_fail('Wait a moment and try the recovery request again.', 429);
    $_SESSION['last_receipt_at'] = $now;
    if (isset($_POST['grant'])) {
        $grant = $_POST['grant'];
        if (!is_string($grant)) bc_fail('This recovery link is unavailable.', 403);
        try {
            [$order, $token] = bc_redeem_receipt($config, $grant);
        } catch (BcException $error) {
            bc_page($title, '<p>This link could not be verified. <a href="recover.php">Request a fresh recovery link</a> or contact purchase support with your PayPal receipt.</p>', 403);
        }
        $_SESSION['recovery_order_id'] = $order['id'];
        $_SESSION['recovery_download_token'] = $token;
        bc_success($order, $token);
    }
    $transaction = $_POST['transaction'] ?? null;
    $email = $_POST['email'] ?? null;
    if (is_string($transaction) && is_string($email)) {
        try {
            bc_request_receipt($config, strtoupper(trim($transaction)), trim($email));
        } catch (BcException $error) {
            // A public request never confirms whether an order or email exists.
        } catch (Throwable $error) {
            error_log('Bobsome1 checkout recovery failed: ' . get_class($error));
        }
    }
    bc_page($title, '<p>If we could verify an eligible order, a recovery link will arrive at the PayPal email address. Check your spam folder. Contact purchase support with your PayPal receipt if you need help.</p>');
} catch (Throwable $error) { bc_error($error); }
