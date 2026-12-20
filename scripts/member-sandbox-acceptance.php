<?php
declare(strict_types=1);
// Owner-operated, read-only acceptance checks. Never deploy this CLI under public_html.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('PU_MEMBERS_ENTRY', true);
require __DIR__.'/../members/core.php';

function sandbox_acceptance_usage(): never {
    fwrite(STDERR, "Usage: PU_MEMBERS_CONFIG=/absolute/private/config.php php scripts/member-sandbox-acceptance.php [--account=TEST_USERNAME --expect=paid|unpaid]\n");
    exit(2);
}
try {
    $name = null; $expect = null;
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--account=') && $name === null) $name = pu_name(substr($arg, 10));
        elseif (str_starts_with($arg, '--expect=') && $expect === null) $expect = substr($arg, 9);
        else sandbox_acceptance_usage();
    }
    if (($name === null) !== ($expect === null) || ($expect !== null && !in_array($expect, ['paid','unpaid'], true))) sandbox_acceptance_usage();
    // Private configuration validation is local. No provider request until sandbox mode is confirmed.
    $c = pu_config();
    if ($c['mode'] !== 'sandbox') { fwrite(STDERR, "BLOCKED: sandbox mode is required; no PayPal request sent.\n"); exit(2); }
    if (!extension_loaded('curl')) { fwrite(STDERR, "BLOCKED: PHP cURL is required.\n"); exit(2); }
    foreach (PU_TIERS as $tier => $price) {
        $id = $c['plans'][$tier];
        $plan = pu_paypal($c, 'GET', '/v1/billing/plans/'.$id);
        if (!pu_plan_valid($plan, $id, $price)) {
            fwrite(STDERR, "FAIL: sandbox plan terms did not match ".$tier." USD ".$price."/month.\n");
            exit(1);
        }
        echo "PASS: sandbox plan ".$tier." USD ".$price."/month\n";
    }
    if ($name !== null) {
        // Avoid creating a new member database during acceptance. Query only the approved test member.
        $dbFile = $c['private_dir'].'/members.sqlite3';
        if (!is_file($dbFile) || is_link($dbFile) || (fileperms($dbFile)&0777)!==0600) {
            fwrite(STDERR, "BLOCKED: existing private test membership database required.\n"); exit(2);
        }
        $d = new PDO('sqlite:'.$dbFile, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $d->exec('PRAGMA query_only=ON');
        $m = pu_row($d, 'SELECT * FROM members WHERE name=?', [$name]);
        if (!$m) { fwrite(STDERR, "BLOCKED: named sandbox test account not found.\n"); exit(2); }
        $paid = pu_paid($m, $c);
        if ($paid !== ($expect === 'paid')) { fwrite(STDERR, "FAIL: sandbox member entitlement did not match expectation.\n"); exit(1); }
        echo "PASS: test member entitlement is ".($paid?'paid':'unpaid')."\n";
    }
    echo "Read-only PayPal sandbox checks passed. No subscription created, charged, cancelled or refunded by this command.\n";
    echo "Browser approval, cancellation, refund/reversal and renewal still require separate sandbox acceptance evidence.\n";
} catch (Throwable $e) {
    // Provider responses, credentials, IDs, private paths and account details are never emitted.
    fwrite(STDERR, "BLOCKED: sandbox configuration or provider verification unavailable. Check private configuration and connectivity.\n");
    exit(2);
}
