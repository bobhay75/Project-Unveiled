<?php
declare(strict_types=1);

function bc_email(mixed $value): ?string
{
    if (!is_string($value) || strlen($value) > 254 || preg_match('/[\x00-\x20\x7f<>"]/', $value)
        || filter_var($value, FILTER_VALIDATE_EMAIL) === false) return null;
    return $value;
}

function bc_receipts_enabled(array $config): bool
{
    return ($config['email_delivery_enabled'] ?? false) === true;
}

function bc_initial_receipt_pending(array $config, array $order): bool
{
    return bc_receipts_enabled($config) && ($order['receipt_expected'] ?? false) === true
        && !isset($order['receipt_attempted_at']);
}

function bc_receipt_recipient_allowed(array $config, string $email): bool
{
    return bc_email($email) !== null && ($config['mode'] !== 'sandbox'
        || strcasecmp($email, (string)($config['sandbox_email_recipient'] ?? '')) === 0);
}

function bc_receipt_mail(string $email, string $subject, string $body): bool
{
    $library = dirname(__DIR__, 2) . '/book/unveiled-journey-lib.php';
    if (!is_file($library)) return false;
    require_once $library;
    return pu_smtp_mail($email, $subject, $body) === 'accepted';
}

/* Claim the mail attempt before SMTP. Ambiguous failures can be recovered
 * through a new customer request, without sending an automatic duplicate. */
function bc_send_receipt(array $config, array $order, string $email, bool $resend, ?callable $mail = null): bool
{
    if (!bc_receipts_enabled($config) || !bc_receipt_recipient_allowed($config, $email)) return false;
    $secret = bin2hex(random_bytes(32));
    $claimed = bc_store($config['private_dir'], static function (array &$ledger) use ($config, $order, $secret, $resend): bool {
        $current = $ledger['orders'][$order['id']] ?? null;
        if (!is_array($current) || !bc_paid_receipt_matches($current, $order)) return false;
        bc_require_order_asset($config, $current);
        $now = time();
        $attempted = $current['receipt_attempted_at'] ?? null;
        if (is_int($attempted) && (!$resend || $attempted > $now - BC_RECEIPT_RESEND_INTERVAL)) return false;
        if (is_int($current['receipt_expires_at'] ?? null) && $current['receipt_expires_at'] > $now
            && is_string($current['receipt_token_hash'] ?? null)) {
            $current['previous_receipt_token_hash'] = $current['receipt_token_hash'];
            $current['previous_receipt_expires_at'] = $current['receipt_expires_at'];
        }
        $current['receipt_attempted_at'] = $now;
        $current['receipt_token_hash'] = hash('sha256', $secret);
        $current['receipt_expires_at'] = $now + BC_RECEIPT_TTL;
        $ledger['orders'][$order['id']] = $current;
        return true;
    });
    if (!$claimed) return false;
    $url = bc_checkout_origin($config) . BC_BASE . 'recover.php#' . $order['id'] . '.' . $secret;
    $subject = $config['mode'] === 'sandbox' ? 'Sandbox receipt for Project Unveiled' : 'Your Project Unveiled study bundle receipt';
    return ($mail ?? 'bc_receipt_mail')($email, $subject,
        "PayPal verified the $7.00 USD payment for your complete Project Unveiled study bundle.\n\n"
        . "PayPal transaction number: " . $order['capture_id'] . "\n\n"
        . "Get your bundle from this one-use link within seven days:\n" . $url . "\n\n"
        . "You can request a fresh link any time while we retain the order at "
        . bc_checkout_origin($config) . BC_BASE . "recover.php. Use the transaction number above and your PayPal email address.\n\n"
        . "For purchase help, reply to this message or email thebobsomest1@gmail.com.\n");
}

function bc_paid_receipt_matches(array $current, array $expected): bool
{
    return ($current['state'] ?? '') === 'paid' && ($current['capture_id'] ?? null) === $expected['capture_id']
        && ($current['paypal_order_id'] ?? null) === $expected['paypal_order_id']
        && ($current['download_count'] ?? BC_DOWNLOAD_LIMIT) < BC_DOWNLOAD_LIMIT;
}

function bc_request_receipt(array $config, string $reference, string $email): void
{
    if (!bc_paypal_id($reference) || bc_email($email) === null) return;
    $order = bc_store($config['private_dir'], static function (array &$ledger) use ($reference): ?array {
        foreach ($ledger['orders'] as $order) {
            if (!in_array($order['state'] ?? '', ['created', 'paid'], true)) continue;
            if (($order['capture_id'] ?? null) === $reference || ($order['paypal_order_id'] ?? null) === $reference) return $order;
        }
        return null;
    });
    if (!is_array($order) || (($order['receipt_attempted_at'] ?? 0) > time() - BC_RECEIPT_RESEND_INTERVAL)) return;
    [$verifiedCapture, $verifiedEmail] = bc_verify_saved_payment($config, $order);
    if ($verifiedEmail !== null && strcasecmp($verifiedEmail, $email) === 0) {
        $paid = bc_record_payment($config, $order, $verifiedCapture, $verifiedEmail);
        bc_send_receipt($config, $paid, $verifiedEmail, true);
    }
}

function bc_validate_receipt_link(array $order, string $secret, int $now): void
{
    $hash = hash('sha256', $secret);
    $current = is_int($order['receipt_expires_at'] ?? null) && $order['receipt_expires_at'] > $now
        && is_string($order['receipt_token_hash'] ?? null)
        && hash_equals($order['receipt_token_hash'], $hash);
    $previous = is_int($order['previous_receipt_expires_at'] ?? null) && $order['previous_receipt_expires_at'] > $now
        && is_string($order['previous_receipt_token_hash'] ?? null)
        && hash_equals($order['previous_receipt_token_hash'], $hash);
    if (($order['state'] ?? '') !== 'paid' || ($order['download_count'] ?? BC_DOWNLOAD_LIMIT) >= BC_DOWNLOAD_LIMIT
        || (!$current && !$previous)) {
        bc_fail('This recovery link is unavailable. Request a fresh link using your PayPal receipt.', 403);
    }
}

function bc_redeem_receipt(array $config, string $grant): array
{
    if (!preg_match('/^([a-f0-9]{32})\.([a-f0-9]{64})$/D', $grant, $parts)) {
        bc_fail('This recovery link is unavailable. Request a fresh link using your PayPal receipt.', 403);
    }
    [, $id, $secret] = $parts;
    $order = bc_order($config, $id);
    bc_validate_receipt_link($order, $secret, time());
    [$captureId] = bc_verify_saved_payment($config, $order);
    if ($captureId !== $order['capture_id']) bc_fail('This payment needs purchase support.', 409);
    $token = bin2hex(random_bytes(32));
    $recovered = bc_store($config['private_dir'], static function (array &$ledger) use ($config, $order, $secret, $token): array {
        $current = $ledger['orders'][$order['id']] ?? null;
        if (!is_array($current) || !bc_paid_receipt_matches($current, $order)) bc_fail('This payment needs purchase support.', 409);
        bc_require_order_asset($config, $current);
        $now = time();
        bc_validate_receipt_link($current, $secret, $now);
        unset($current['receipt_token_hash'], $current['receipt_expires_at'],
            $current['previous_receipt_token_hash'], $current['previous_receipt_expires_at']);
        $current['recovery_token_hash'] = hash('sha256', $token);
        $current['recovery_expires_at'] = $now + BC_DOWNLOAD_TTL;
        $ledger['orders'][$order['id']] = $current;
        return $current;
    });
    return [$recovered, $token];
}
