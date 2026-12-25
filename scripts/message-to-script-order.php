<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$publicRoot = realpath(getenv('BOBSOME1_SCRIPT_PUBLIC_ROOT') ?: '/home/bobsome1/public_html');
$runtime = $publicRoot === false ? '' : $publicRoot . '/services/script-order-lib.php';
if ($runtime === '' || !is_file($runtime) || realpath($runtime) !== $runtime) {
    fwrite(STDERR, "The script order runtime is missing from the verified document root.\n");
    exit(1);
}
require_once $runtime;

function pso_admin_notices(array $config, string $id): void
{
    $failed = [];
    foreach (['invite', 'paid_customer', 'paid_admin', 'delivery'] as $notice) {
        try {
            pso_send_notice($config, $id, $notice);
        } catch (Throwable $error) {
            $failed[] = $notice;
        }
    }
    if ($failed !== []) {
        throw new ScriptOrderException('Review the notice and SMTP delivery state for ' . implode(', ', $failed) . '.');
    }
}

try {
    $action = $argv[1] ?? '';
    $id = $argv[2] ?? '';
    $argument = $argv[3] ?? '';
    $config = pso_config($publicRoot);
    if ($action === 'list-briefs') {
        foreach (pso_leads($config) as $lead) {
            echo $lead['id'], " ", $lead['submitted_at_utc'], " ", $lead['business'], PHP_EOL;
        }
        exit;
    }

    if ($action === 'sync-all') {
        $orders = pso_store($config, static fn (array $orders): array => $orders, false);
        $scope = pso_merchant_scope($config);
        $activeOrders = array_filter($orders, static function (array $order) use ($scope): bool {
            if (($order['scope'] ?? '') !== $scope || in_array($order['provider_status'] ?? '', PSO_CLOSED_INVOICES, true)) return false;
            return ($order['paid'] ?? false) !== true || ($order['link_expires_at'] ?? 0) > time()
                || ($order['mail']['paid_admin'] ?? null) === 'pending';
        });
        uasort($activeOrders, static fn (array $a, array $b): int => ($a['last_checked_at'] ?? 0) <=> ($b['last_checked_at'] ?? 0));
        $failures = 0;
        foreach (array_slice($activeOrders, 0, 5) as $order) {
            try {
                pso_refresh($config, $order);
                pso_admin_notices($config, $order['id']);
            } catch (Throwable $error) {
                fwrite(STDERR, 'Review order ' . $order['id'] . ' (' . get_class($error) . ").\n");
                $failures++;
            }
        }
        exit($failures > 0 ? 1 : 0);
    }

    if (!pso_id($id)) throw new ScriptOrderException(
        'Usage: list-briefs | sync-all | register LEAD_ID INVOICE_ID | sync ORDER_ID | publish ORDER_ID PRIVATE_TEXT_FILE | renew ORDER_ID | reset-notice ORDER_ID NOTICE'
    );

    if ($action === 'register') {
        $lead = pso_leads($config)[$id] ?? null;
        if ($lead === null) throw new ScriptOrderException('The active Message-to-Script brief was not found.');
        $started = microtime(true);
        $invoice = pso_paypal_invoice($config, $argument);
        pso_register($config, $lead, $argument, $invoice);
        $order = pso_order($config, $id);
        pso_reconcile_invoice($config, $order, $invoice, $started);
    } else {
        $order = pso_order($config, $id);
        switch ($action) {
            case 'sync':
                pso_refresh($config, $order);
                break;
            case 'publish':
                $file = bc_private_path($argument, $config['public_root']);
                $script = file_get_contents($file, false, null, 0, PSO_SCRIPT_MAX + 1);
                if (!is_string($script)) throw new ScriptOrderException('The private script file could not be read.');
                pso_refresh($config, $order);
                pso_publish($config, $id, $script);
                break;
            case 'renew':
                pso_refresh($config, $order);
                pso_renew($config, $id);
                break;
            case 'reset-notice':
                if (($order['mail'][$argument] ?? '') !== 'claimed') {
                    throw new ScriptOrderException('Only a claimed notice may be reset.');
                }
                pso_store($config, static function (array &$orders) use ($id, $argument): void {
                    if (($orders[$id]['mail'][$argument] ?? '') !== 'claimed') {
                        throw new ScriptOrderException('This notice changed and could not be reset.');
                    }
                    $orders[$id]['mail'][$argument] = 'pending';
                });
                echo "Notice requeued. Run sync to verify PayPal and process the notice.\n";
                exit;
            default:
                throw new ScriptOrderException('Unknown Message-to-Script command.');
        }
    }

    pso_admin_notices($config, $id);
    $order = pso_order($config, $id);
    echo ($order['paid'] ? 'PayPal payment verified' : 'Awaiting verified PayPal payment'),
        isset($order['script']) ? '; private script stored.' : '.', PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof ScriptOrderException ? $error->getMessage() . PHP_EOL :
        'Message-to-Script command stopped safely (' . get_class($error) . ").\n");
    exit(1);
}
