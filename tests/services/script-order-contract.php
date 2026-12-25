<?php
declare(strict_types=1);

require_once __DIR__ . '/../../services/script-order-lib.php';

function expect(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException($label);
}

function rejected(callable $callback, string $label): void
{
    try {
        $callback();
    } catch (ScriptOrderException $error) {
        return;
    }
    throw new RuntimeException($label);
}

$private = $argv[1] ?? sys_get_temp_dir() . '/script-orders-' . bin2hex(random_bytes(5));
if (!mkdir($private, 0700) && !is_dir($private)) throw new RuntimeException('Fixture storage is unavailable.');
$config = [
    'enabled' => true, 'private_dir' => $private, 'seller_email' => 'seller@example.invalid',
    'admin_email' => 'admin@example.invalid', 'sandbox_email' => 'sink@example.invalid',
    'link_key' => bin2hex(random_bytes(32)), 'mode' => 'sandbox', 'origin' => 'https://fixture.example.invalid',
    'sandbox_origin' => 'https://fixture.example.invalid', 'client_id' => 'synthetic-client-id',
    'client_secret' => 'synthetic-client-secret',
];
$lead = ['id' => str_repeat('a', 32), 'offer' => 'content-script', 'email' => 'buyer@example.invalid'];
$invoiceId = 'INV2-ABCD-EFGH-IJKL-MNOP';
$amount = ['currency_code' => 'USD', 'value' => '125.00'];
$zero = ['currency_code' => 'USD', 'value' => '0.00'];
$invoice = [
    'id' => $invoiceId, 'status' => 'SENT',
    'detail' => ['reference' => 'PU-SCRIPT-' . $lead['id'], 'currency_code' => 'USD'],
    'invoicer' => ['email_address' => $config['seller_email']],
    'primary_recipients' => [['billing_info' => ['email_address' => $lead['email']]]],
    'items' => [['name' => 'Message-to-Script Starter', 'quantity' => '1', 'unit_amount' => $amount]],
    'amount' => $amount, 'due_amount' => $amount,
];
$paid = array_replace($invoice, ['status' => 'PAID', 'due_amount' => $zero,
    'payments' => ['paid_amount' => $amount, 'transactions' => [
        ['type' => 'PAYPAL', 'payment_id' => 'TESTPAYMENT000001', 'amount' => $amount],
    ]],
]);

try {
    rejected(fn () => pso_guard_host($config, ['HTTPS' => 'on', 'HTTP_HOST' => 'bobsome1.com', 'REMOTE_USER' => 'fixture']), 'Sandbox served production');
    rejected(fn () => pso_guard_host($config, ['HTTPS' => 'on', 'HTTP_HOST' => 'fixture.example.invalid']), 'Sandbox served anonymously');
    pso_guard_host($config, ['HTTPS' => 'on', 'HTTP_HOST' => 'fixture.example.invalid', 'REMOTE_USER' => 'fixture']);

    pso_register($config, $lead, $invoiceId, $invoice);
    pso_register($config, $lead, $invoiceId, $invoice);
    $order = pso_order($config, $lead['id']);
    $token = pso_token($config, $order);
    expect(pso_authorize($config, $token, time())['id'] === $lead['id'], 'Valid project link was rejected');
    rejected(fn () => pso_authorize($config, $token, $order['link_expires_at']), 'Expired project link was accepted');
    rejected(fn () => pso_authorize($config, $token . 'x', time()), 'Invalid project link was accepted');
    rejected(fn () => pso_publish($config, $lead['id'], 'unpaid fixture'), 'Unpaid script was published');
    foreach (['SENT', 'UNPAID', 'CANCELLED', 'PARTIALLY_PAID', 'MARKED_AS_PAID', 'PAYMENT_PENDING', 'REFUNDED', 'PARTIALLY_REFUNDED'] as $status) {
        expect(pso_check_invoice($config, $order, array_replace($paid, ['status' => $status])) === null, 'Non-paid invoice was accepted: ' . $status);
    }
    foreach ([
        ['id' => 'INV2-ZZZZ-EFGH-IJKL-MNOP'],
        ['detail' => ['reference' => 'different', 'currency_code' => 'USD']],
        ['amount' => ['currency_code' => 'CAD', 'value' => '125.00']],
        ['amount' => ['currency_code' => 'USD', 'value' => '124.99']],
        ['invoicer' => ['email_address' => 'different@example.invalid']],
        ['primary_recipients' => [['billing_info' => ['email_address' => 'different@example.invalid']]]],
    ] as $mismatch) {
        rejected(fn () => pso_check_invoice($config, $order, array_replace($paid, $mismatch)), 'Mismatched PayPal invoice was accepted');
    }

    $external = $paid;
    $external['payments']['transactions'][0]['type'] = 'EXTERNAL';
    rejected(fn () => pso_check_invoice($config, $order, $external), 'External payment was accepted');
    $payment = pso_check_invoice($config, $order, $paid);
    $start = microtime(true);
    pso_record_payment($config, $order, $payment, $start, 'PAID');
    rejected(fn () => pso_record_payment($config, $order, null, $start - 1, 'CANCELLED'), 'Stale provider response changed the order');
    pso_publish($config, $lead['id'], "SYNTHETIC PRIVATE SCRIPT\n");
    expect(pso_script_content(pso_authorize($config, $token, time())) === "SYNTHETIC PRIVATE SCRIPT\n", 'Verified script could not be retrieved');

    $secondLead = array_replace($lead, ['id' => str_repeat('b', 32)]);
    $secondInvoiceId = 'INV2-ABCD-EFGH-IJKL-QRST';
    $secondInvoice = array_replace($invoice, ['id' => $secondInvoiceId, 'detail' => [
        'reference' => 'PU-SCRIPT-' . $secondLead['id'], 'currency_code' => 'USD',
    ]]);
    pso_register($config, $secondLead, $secondInvoiceId, $secondInvoice);
    $secondOrder = pso_order($config, $secondLead['id']);
    $replay = array_replace($paid, ['id' => $secondInvoiceId, 'detail' => $secondInvoice['detail']]);
    rejected(fn () => pso_reconcile_invoice($config, $secondOrder, $replay, microtime(true)), 'Duplicate PayPal payment was allocated');
    $refunded = array_replace($paid, ['status' => 'REFUNDED']);
    pso_reconcile_invoice($config, $order, $refunded, $start + 0.01);
    rejected(fn () => pso_script_content(pso_authorize($config, $token, time())), 'Refunded script was still available');
    rejected(fn () => pso_reconcile_invoice($config, $order, $external, $start + 0.02), 'Unverifiable PayPal payload left the order active');
    expect(pso_order($config, $lead['id'])['provider_status'] === 'REVIEW', 'Invalid payload did not place the order under review');
    pso_reconcile_invoice($config, $order, $paid, $start + 0.03);

    $sent = [];
    $send = static function (string $email, string $subject, string $body) use (&$sent): string {
        $sent[] = [$email, $subject, $body];
        return 'accepted';
    };
    expect(pso_send_notice($config, $lead['id'], 'invite', $send), 'Invite was not sent');
    expect(!pso_send_notice($config, $lead['id'], 'invite', $send), 'Invite was sent twice');
    expect(pso_send_notice($config, $lead['id'], 'paid_customer', $send), 'Payment notice was not sent');
    rejected(fn () => pso_send_notice($config, $lead['id'], 'delivery', static fn (): string => 'unknown'), 'Ambiguous SMTP delivery was marked sent');
    expect(!pso_send_notice($config, $lead['id'], 'delivery', $send), 'Ambiguous SMTP delivery was retried');
    expect(count($sent) === 2 && $sent[0][0] === $config['sandbox_email'] && $sent[1][0] === $config['sandbox_email'], 'Sandbox mail escaped isolation');
    expect(str_contains($sent[0][2], '/services/script-order.php#' . $token), 'Email did not contain the private project link');
    rejected(fn () => pso_renew($config, $lead['id']), 'Renewal revoked a link during a claimed email send');
    pso_store($config, static function (array &$orders) use ($lead): void {
        $orders[$lead['id']]['mail']['delivery'] = 'sent';
    });
    pso_renew($config, $lead['id']);
    rejected(fn () => pso_authorize($config, $token, time()), 'Replacement project link did not revoke the original');
    expect((fileperms($private . '/script-orders.json') & 0777) === 0600, 'Order ledger is not private');
    if (isset($argv[1])) {
        file_put_contents($private . '/config.php', '<?php return ' . var_export($config, true) . ';');
        chmod($private . '/config.php', 0600);
        echo pso_token($config, pso_order($config, $lead['id'])), PHP_EOL;
    } else {
        echo "Message-to-Script contract passed: provider identity, exact price, payment states, duplicate capture, expiry, refund, private delivery, and isolated idempotent mail.\n";
    }
} finally {
    if (!isset($argv[1])) {
        foreach (glob($private . '/*') ?: [] as $file) unlink($file);
        rmdir($private);
    }
}
