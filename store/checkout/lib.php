<?php
declare(strict_types=1);

/* Checkout never handles card information or accepts a client-selected price. */
const BC_ORIGIN = 'https://bobsome1.com';
const BC_BASE = '/store/checkout/';
const BC_SKU = 'project-unveiled-digital-edition';
const BC_AMOUNT = '7.00';
const BC_CURRENCY = 'USD';
const BC_MAX_RECORDS = 5000;
const BC_MAX_LEDGER_BYTES = 10485760;
const BC_CHECKOUT_TTL = 10800;
const BC_DOWNLOAD_TTL = 86400;
const BC_DOWNLOAD_LIMIT = 10;
const BC_RECEIPT_TTL = 604800;
const BC_RECEIPT_RESEND_INTERVAL = 600;
const BC_PAID_RETENTION = 15552000; // 180 days after verified capture.
const BC_ABANDONED_RETENTION = 604800; // Seven days after checkout creation.
const BC_HOURLY_CREATION_LIMIT = 60;
const BC_BUNDLE_MAX_BYTES = 52428800; // Archive and any one expanded file: 50 MiB.
const BC_BUNDLE_MAX_EXPANDED_BYTES = 104857600; // Entire expanded bundle: 100 MiB.
const BC_BUNDLE_MAX_ENTRIES = 512;
const BC_BUNDLE_MANIFEST = 'bundle-manifest.json';
const BC_BUNDLE_DOWNLOAD_NAME = 'Project-Unveiled-Complete-Study-Bundle.zip';
const BC_BUNDLE_CONTENT_TYPE = 'application/zip';
const BC_BUNDLE_COMPONENTS = ['illustrated-ebook', 'timeline', 'deep-study-guide', 'no-more-milk'];
require_once __DIR__ . '/receipt.php';

final class BcException extends RuntimeException
{
    public function __construct(string $message, public int $httpStatus = 503)
    {
        parent::__construct($message);
    }
}

function bc_fail(string $message = 'Checkout is temporarily unavailable.', int $status = 503): never
{
    throw new BcException($message, $status);
}

function bc_inside(string $path, string $root): bool
{
    return $path === rtrim($root, '/') || str_starts_with($path, rtrim($root, '/') . '/');
}

function bc_private_path(string $path, string $publicRoot, bool $directory = false): string
{
    clearstatcache(true, $path);
    $real = realpath($path);
    $repositoryRoot = realpath(dirname(__DIR__, 2));
    if ($path === '' || $path[0] !== '/' || is_link($path) || $real === false
        || ($directory ? !is_dir($real) : !is_file($real))
        || bc_inside($real, $publicRoot)
        || ($repositoryRoot !== false && bc_inside($real, $repositoryRoot))
        || (fileperms($real) & 0077) !== 0) {
        bc_fail('Checkout needs its private configuration and delivery file verified.');
    }
    return $real;
}

function bc_config(): array
{
    static $config;
    if (is_array($config)) return $config;
    $path = (string)getenv('BOBSOME1_COMMERCE_CONFIG');
    if ($path === '') bc_fail('Automatic checkout is not active yet. Please use the purchase instructions in the store.');
    $root = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($root === false || $root === '') bc_fail();
    $path = bc_private_path($path, $root);
    $candidate = require $path;
    if (!is_array($candidate) || ($candidate['enabled'] ?? false) !== true) {
        bc_fail('Automatic checkout is not active yet. Please use the purchase instructions in the store.');
    }
    bc_check_environment($candidate);
    $config = bc_validate_config($candidate, $root);
    return $config;
}

function bc_validate_config(array $config, string $publicRoot): array
{
    if (!in_array($config['mode'] ?? '', ['sandbox', 'live'], true)
        || !is_string($config['client_id'] ?? null) || strlen($config['client_id']) < 10
        || !is_string($config['client_secret'] ?? null) || strlen($config['client_secret']) < 10
        || !is_string($config['merchant_id'] ?? null)
        || !preg_match('/^[A-Z0-9]{8,20}$/D', $config['merchant_id'])
        || !is_string($config['asset_sha256'] ?? null)
        || !preg_match('/^[a-f0-9]{64}$/D', $config['asset_sha256'])) {
        bc_fail('Checkout needs its payment configuration verified.');
    }
    if (isset($config['email_delivery_enabled']) && !is_bool($config['email_delivery_enabled'])) bc_fail();
    if ($config['mode'] === 'sandbox' && ($config['email_delivery_enabled'] ?? false)
        && bc_email($config['sandbox_email_recipient'] ?? null) === null) {
        bc_fail('Configure an authorized test mailbox for sandbox receipts.');
    }
    $config['private_dir'] = bc_private_path((string)($config['private_dir'] ?? ''), $publicRoot, true);
    $config['asset_path'] = bc_private_path((string)($config['asset_path'] ?? ''), $publicRoot);
    $config['bundle'] = bc_validate_bundle($config);
    if (!function_exists('curl_init')) bc_fail('Automatic checkout is not available on this server yet.');
    return $config;
}

function bc_checkout_origin(array $config): string
{
    if (($config['mode'] ?? '') !== 'sandbox') return BC_ORIGIN;
    $origin = $config['sandbox_origin'] ?? null;
    if (!is_string($origin) || !preg_match('#^https://(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$#D', $origin)
        || in_array($origin, [BC_ORIGIN, 'https://www.bobsome1.com'], true)) {
        bc_fail('Sandbox checkout requires a separate protected HTTPS hostname.', 403);
    }
    return $origin;
}

function bc_request_matches_origin(string $origin): bool
{
    return strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) === parse_url($origin, PHP_URL_HOST)
        && in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')), ['on', '1'], true);
}

function bc_check_environment(array $config): void
{
    $origin = bc_checkout_origin($config);
    if (($config['mode'] ?? '') === 'sandbox'
        && (!bc_request_matches_origin($origin) || !is_string($_SERVER['REMOTE_USER'] ?? null)
            || trim($_SERVER['REMOTE_USER']) === '')) {
        bc_fail('Sign in to the protected sandbox checkout on its test hostname.', 403);
    }
    if (!bc_request_matches_origin($origin)) bc_fail('Please open checkout securely at ' . $origin . BC_BASE . '.', 400);
}

/* The archive is owner-reviewed content, never executable server code. It is
 * checked in place and streamed as an attachment; it is NEVER extracted here.
 */
function bc_exact_keys(array $value, array $keys): bool
{
    $actual = array_keys($value); sort($actual); sort($keys);
    return $actual === $keys;
}

function bc_bundle_path(string $path): bool
{
    if (strlen($path) > 200 || !preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]*$#D', $path)) return false;
    $segments = explode('/', $path);
    if (count($segments) > 8) return false;
    foreach ($segments as $part) {
        if ($part === '' || $part === '.' || $part === '..' || str_ends_with($part, '.')
            || preg_match('/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/i', $part)) return false;
    }
    return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)),
        ['pdf', 'epub', 'html', 'css', 'js', 'json', 'jpg', 'jpeg', 'png', 'svg', 'webp', 'gif', 'woff2', 'txt', 'md'], true);
}

function bc_bundle_unavailable(): never
{
    bc_fail('The complete study bundle needs owner review and delivery verification before automatic checkout.');
}

function bc_validate_bundle(array $config): array
{
    $approved = $config['owner_approved_sha256'] ?? null;
    $approvedAt = $config['owner_approved_at'] ?? null;
    if (!is_string($approved) || !preg_match('/^[a-f0-9]{64}$/D', $approved)
        || !hash_equals($config['asset_sha256'], $approved)
        || !is_string($approvedAt) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $approvedAt)) bc_bundle_unavailable();
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $approvedAt, new DateTimeZone('UTC'));
    if ($date === false || $date->format('Y-m-d\TH:i:s\Z') !== $approvedAt || $date->getTimestamp() > time() + 300) bc_bundle_unavailable();
    if (!class_exists('ZipArchive')) bc_fail('Automatic bundle checkout requires the PHP ZIP extension.');
    $path = $config['asset_path'];
    $size = filesize($path);
    if (!is_int($size) || $size < 100 || $size > BC_BUNDLE_MAX_BYTES
        || !hash_equals($config['asset_sha256'], (string)hash_file('sha256', $path))) bc_bundle_unavailable();
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) bc_bundle_unavailable();
    try {
        if ($zip->numFiles < 5 || $zip->numFiles > BC_BUNDLE_MAX_ENTRIES) bc_bundle_unavailable();
        $entries = []; $folded = []; $expanded = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat) || !is_string($stat['name'] ?? null) || !bc_bundle_path($stat['name'])
                || !is_int($stat['size'] ?? null) || $stat['size'] < 1 || $stat['size'] > BC_BUNDLE_MAX_BYTES
                || !in_array($stat['comp_method'] ?? null, [0, 8], true)
                || ($stat['encryption_method'] ?? 0) !== 0
                || isset($folded[strtolower($stat['name'])])) bc_bundle_unavailable();
            $opsys = 0; $attributes = 0;
            if (!$zip->getExternalAttributesIndex($i, $opsys, $attributes)
                || ($attributes & 0x10) !== 0
                || !in_array($opsys, [0, 3], true)
                || !in_array(($attributes >> 16) & 0170000, [0, 0100000], true)) bc_bundle_unavailable();
            $expanded += $stat['size'];
            if ($expanded > BC_BUNDLE_MAX_EXPANDED_BYTES) bc_bundle_unavailable();
            $folded[strtolower($stat['name'])] = true;
            $entries[$stat['name']] = $stat;
        }
        // Every listed path is a file. An ancestor file cannot also become
        // an extraction directory, including on case-insensitive devices.
        foreach (array_keys($folded) as $name) {
            $parent = dirname($name);
            while ($parent !== '.') {
                if (isset($folded[$parent])) bc_bundle_unavailable();
                $parent = dirname($parent);
            }
        }
        if (!isset($entries[BC_BUNDLE_MANIFEST]) || $entries[BC_BUNDLE_MANIFEST]['size'] > 65536) bc_bundle_unavailable();
        $manifestBytes = $zip->getFromName(BC_BUNDLE_MANIFEST, 65537);
        if (!is_string($manifestBytes) || strlen($manifestBytes) !== $entries[BC_BUNDLE_MANIFEST]['size']) bc_bundle_unavailable();
        try { $manifest = json_decode($manifestBytes, true, 16, JSON_THROW_ON_ERROR); }
        catch (JsonException $error) { bc_bundle_unavailable(); }
        if (!is_array($manifest) || !bc_exact_keys($manifest, ['schema', 'product', 'release_id', 'components'])
            || ($manifest['schema'] ?? null) !== 1 || ($manifest['product'] ?? null) !== BC_SKU
            || !is_string($manifest['release_id'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9._-]{0,79}$/D', $manifest['release_id'])
            || !is_array($manifest['components'] ?? null) || !array_is_list($manifest['components'])
            || count($manifest['components']) !== count(BC_BUNDLE_COMPONENTS)) bc_bundle_unavailable();
        $seenComponents = []; $expected = [BC_BUNDLE_MANIFEST => true];
        foreach ($manifest['components'] as $component) {
            if (!is_array($component) || !bc_exact_keys($component, ['id', 'entrypoint', 'files'])
                || !in_array($component['id'], BC_BUNDLE_COMPONENTS, true) || isset($seenComponents[$component['id']])
                || !is_string($component['entrypoint']) || !is_array($component['files'])
                || !array_is_list($component['files']) || count($component['files']) < 1) bc_bundle_unavailable();
            $id = $component['id']; $seenComponents[$id] = true;
            $entrypoint = $component['entrypoint'];
            if (($id === 'timeline' && $entrypoint !== 'timeline/index.html')
                || ($id !== 'timeline' && !str_ends_with($entrypoint, '.pdf'))) bc_bundle_unavailable();
            $hasEntrypoint = false;
            foreach ($component['files'] as $file) {
                if (!is_array($file) || !bc_exact_keys($file, ['path', 'bytes', 'sha256'])
                    || !is_string($file['path']) || !bc_bundle_path($file['path']) || !str_starts_with($file['path'], $id . '/')
                    || isset($expected[$file['path']]) || !isset($entries[$file['path']])
                    || !is_int($file['bytes']) || $file['bytes'] !== $entries[$file['path']]['size']
                    || !is_string($file['sha256']) || !preg_match('/^[a-f0-9]{64}$/D', $file['sha256'])) bc_bundle_unavailable();
                $stream = $zip->getStream($file['path']);
                if ($stream === false) bc_bundle_unavailable();
                try {
                    $context = hash_init('sha256'); $read = 0; $magic = '';
                    while (!feof($stream)) {
                        $chunk = fread($stream, 65536);
                        if ($chunk === false || ($chunk === '' && !feof($stream))) bc_bundle_unavailable();
                        $read += strlen($chunk);
                        if ($read > $file['bytes']) bc_bundle_unavailable();
                        if (strlen($magic) < 5) $magic .= substr($chunk, 0, 5 - strlen($magic));
                        hash_update($context, $chunk);
                    }
                    if ($read !== $file['bytes'] || !hash_equals($file['sha256'], hash_final($context))) bc_bundle_unavailable();
                    if ($file['path'] === $entrypoint) {
                        $hasEntrypoint = true;
                        if ($read < 100 || ($id !== 'timeline' && $magic !== '%PDF-')) bc_bundle_unavailable();
                    }
                } finally { fclose($stream); }
                $expected[$file['path']] = true;
            }
            if (!$hasEntrypoint) bc_bundle_unavailable();
        }
        if (count($expected) !== count($entries)
            || !hash_equals($config['asset_sha256'], (string)hash_file('sha256', $path))) bc_bundle_unavailable();
        return ['release_id' => $manifest['release_id'], 'manifest_sha256' => hash('sha256', $manifestBytes),
            'bytes' => $size, 'content_type' => BC_BUNDLE_CONTENT_TYPE, 'download_name' => BC_BUNDLE_DOWNLOAD_NAME];
    } finally { $zip->close(); }
}

function bc_require_order_asset(array $config, array $order): void
{
    if (($order['sku'] ?? null) !== BC_SKU || !is_string($order['asset_sha256'] ?? null)
        || !hash_equals($config['asset_sha256'], $order['asset_sha256'])
        || ($order['bundle_release_id'] ?? null) !== $config['bundle']['release_id']
        || ($order['bundle_manifest_sha256'] ?? null) !== $config['bundle']['manifest_sha256']) {
        bc_fail('This order needs its original approved bundle. Do not pay again; contact purchase support.', 409);
    }
}

/* Snapshot verified bytes privately before any provider check. An open source
 * handle alone would still permit an in-place upload to alter later delivery.
 * The snapshot is unlinked immediately and removed automatically on close.
 */
function bc_open_delivery_file(array $config): mixed
{
    $source = fopen($config['asset_path'], 'rb');
    if ($source === false) bc_bundle_unavailable();
    $snapshot = null; $snapshotPath = null;
    try {
        $stat = fstat($source);
        if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0100000 || ($stat['mode'] & 0077) !== 0
            || $stat['size'] !== $config['bundle']['bytes']) bc_bundle_unavailable();
        $snapshotPath = $config['private_dir'] . '/.delivery-' . bin2hex(random_bytes(16)) . '.tmp';
        $mask = umask(0077);
        try { $snapshot = fopen($snapshotPath, 'x+b'); } finally { umask($mask); }
        if ($snapshot === false) bc_bundle_unavailable();
        $snapshotStat = fstat($snapshot);
        if (!is_array($snapshotStat) || ($snapshotStat['mode'] & 0077) !== 0 || !unlink($snapshotPath)) bc_bundle_unavailable();
        $snapshotPath = null;
        $context = hash_init('sha256'); $read = 0;
        while (!feof($source)) {
            $chunk = fread($source, 65536);
            if ($chunk === false || ($chunk === '' && !feof($source))) bc_bundle_unavailable();
            $read += strlen($chunk);
            if ($read > $config['bundle']['bytes']) bc_bundle_unavailable();
            hash_update($context, $chunk);
            for ($offset = 0; $offset < strlen($chunk); $offset += $written) {
                $written = fwrite($snapshot, substr($chunk, $offset));
                if ($written === false || $written === 0) bc_bundle_unavailable();
            }
        }
        if ($read !== $config['bundle']['bytes'] || !hash_equals($config['asset_sha256'], hash_final($context))
            || !fflush($snapshot) || !rewind($snapshot)) bc_bundle_unavailable();
        $verified = $snapshot; $snapshot = null;
        return $verified;
    } finally {
        fclose($source);
        if (is_resource($snapshot)) fclose($snapshot);
        if (is_string($snapshotPath) && is_file($snapshotPath)) unlink($snapshotPath);
    }
}

function bc_download_headers(array $config): array
{
    return ['Content-Type: ' . BC_BUNDLE_CONTENT_TYPE,
        'Content-Disposition: attachment; filename="' . BC_BUNDLE_DOWNLOAD_NAME . '"',
        'Content-Length: ' . (string)$config['bundle']['bytes']];
}

function bc_headers(): void
{
    ini_set('display_errors', '0');
    header('Cache-Control: no-store, max-age=0');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow');
    $destinations = in_array(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), ['index.php', 'start.php'], true)
        ? ' https://www.paypal.com https://paypal.com https://www.sandbox.paypal.com https://sandbox.paypal.com' : '';
    $scripts = basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'recover.php' ? " script-src 'self';" : '';
    header("Content-Security-Policy: default-src 'none';" . $scripts . " style-src 'self' 'unsafe-inline'; form-action 'self'" . $destinations . "; base-uri 'none'; frame-ancestors 'none'");
}

function bc_boot(string $method): array
{
    bc_headers();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        header('Allow: ' . $method);
        bc_fail('This checkout action uses ' . $method . '.', 405);
    }
    $config = bc_config();
    $sessionDir = $config['private_dir'] . '/sessions';
    if (is_link($sessionDir)) bc_fail();
    if (!is_dir($sessionDir) && !mkdir($sessionDir, 0700)) bc_fail();
    if ((fileperms($sessionDir) & 0077) !== 0) bc_fail();
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.gc_maxlifetime', (string)BC_DOWNLOAD_TTL);
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    session_name('bobsome1_checkout');
    session_save_path($sessionDir);
    session_cache_limiter('');
    session_set_cookie_params(['lifetime' => 0, 'path' => BC_BASE, 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
    if (!session_start()) bc_fail();
    if (!isset($_SESSION['csrf'])) {
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $config;
}

function bc_post(array $config = []): void
{
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    $fetchSite = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
    if (($origin !== '' && $origin !== bc_checkout_origin($config)) || $fetchSite === 'cross-site') {
        bc_fail('Open the original checkout page and try again.', 403);
    }
    $contentType = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'application/x-www-form-urlencoded' || (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192) {
        bc_fail('Unsupported checkout request.', 400);
    }
    $csrf = $_POST['csrf'] ?? null;
    if (!is_string($csrf) || !isset($_SESSION['csrf']) || !hash_equals((string)$_SESSION['csrf'], $csrf)) {
        bc_fail('Your checkout session expired. Reload checkout and try again.', 403);
    }
}

function bc_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function bc_page(string $title, string $content, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'
        . bc_h($title) . ' | Bobsome1</title><style>body{font:1.05rem/1.6 system-ui,sans-serif;background:#10151b;color:#f6f8fa;margin:0}main{max-width:40rem;margin:4rem auto;padding:1.4rem}h1{line-height:1.2}a{color:#98d8ff}button{font:inherit;font-weight:700;padding:.85rem 1.3rem;background:#f2bd65;border:0;border-radius:.4rem;color:#17130c;cursor:pointer}button:focus-visible,a:focus-visible{outline:3px solid #fff;outline-offset:4px}.notice{border-left:4px solid #f2bd65;padding:.6rem 1rem;background:#1b2632}.small{font-size:.92rem;color:#c7d0da}</style></head><body><main><a href="/store/">Bobsome1 Store</a><h1>'
        . bc_h($title) . '</h1>' . $content . '<p class="small"><a href="/privacy.html">Privacy</a> · <a href="mailto:thebobsomest1@gmail.com">Purchase support</a></p></main></body></html>';
    exit;
}

function bc_error(Throwable $error): never
{
    bc_headers();
    $message = $error instanceof BcException ? $error->getMessage() : 'Checkout could not be confirmed. Please try again later.';
    $status = $error instanceof BcException ? $error->httpStatus : 503;
    if (!$error instanceof BcException) error_log('Bobsome1 checkout failed safely: ' . get_class($error));
    $existing = is_string($_SESSION['order_id'] ?? null) && bc_id($_SESSION['order_id']);
    $return = $existing
        ? '<p><a href="' . BC_BASE . '">Return to your existing checkout</a> to check the same payment without creating another charge.</p>'
        : '<p><a href="/store/">Return to the store</a></p>';
    bc_page('Checkout needs attention', '<p>' . bc_h($message) . '</p><p>If PayPal already shows a charge, keep your PayPal receipt. <a href="' . BC_BASE . 'recover.php">Recover your download</a> or contact purchase support to resolve the existing payment.</p>' . $return, $status);
}

/* A reload must retain the original checkout. The recovery action only reads
 * PayPal; resuming an unfinished approval reuses the existing order and keys.
 */
function bc_existing_checkout_content(array $order, string $csrf, int $now): string
{
    if (!in_array($order['state'] ?? '', ['creating', 'created'], true)) {
        bc_fail('This checkout needs purchase support. Do not pay again.', 409);
    }
    $content = '<p>Your earlier checkout is still saved in this browser. If payment was interrupted, check it here before trying again.</p>';
    if ($order['state'] === 'created' && bc_paypal_id((string)($order['paypal_order_id'] ?? ''))) {
        $content .= '<form action="check.php" method="post"><input type="hidden" name="csrf" value="' . bc_h($csrf)
            . '"><button type="submit">Check my existing payment</button></form><p class="small">This check cannot create or capture a payment. A verified completed payment unlocks the original study bundle.</p>';
    }
    if (($order['checkout_expires_at'] ?? 0) > $now && !is_int($order['capture_attempted_at'] ?? null)) {
        $content .= '<form action="start.php" method="post"><input type="hidden" name="csrf" value="' . bc_h($csrf)
            . '"><button type="submit">Resume my existing PayPal checkout</button></form><p class="small">Resume only if you have not paid. The saved order is reused; a new order is not created.</p>';
    } elseif (($order['checkout_expires_at'] ?? 0) > $now && $order['state'] === 'created') {
        $content .= '<form action="capture.php" method="post"><input type="hidden" name="csrf" value="' . bc_h($csrf)
            . '"><button type="submit">Retry the same $7 payment confirmation</button></form><p class="small">Check the existing payment first. This confirmation reuses the original PayPal payment request; it can complete that purchase if the earlier attempt did not reach PayPal.</p>';
    } else {
        $content .= '<p class="notice">New payment attempts are paused for this checkout. Check the existing payment or contact purchase support with your PayPal receipt.</p>';
    }
    return $content;
}

function bc_id(string $value): bool
{
    return (bool)preg_match('/^[a-f0-9]{32}$/D', $value);
}

function bc_paypal_id(string $value): bool
{
    return (bool)preg_match('/^[A-Z0-9]{10,40}$/D', $value);
}

/* Caller provides a callback that mutates the bounded ledger. A separate
 * owner-only lock survives atomic renames. No payment or token is logged.
 */
function bc_store(string $directory, callable $callback): mixed
{
    $path = $directory . '/orders.json';
    $lockPath = $directory . '/orders.lock';
    if (!is_dir($directory) || is_link($directory) || (fileperms($directory) & 0077) !== 0
        || is_link($path) || is_link($lockPath)) bc_fail();
    $oldMask = umask(0077);
    $lock = fopen($lockPath, 'c+b');
    umask($oldMask);
    if ($lock === false) bc_fail();
    if ((fileperms($lockPath) & 0077) !== 0) { fclose($lock); bc_fail(); }
    $deadline = microtime(true) + 2.0;
    while (!flock($lock, LOCK_EX | LOCK_NB)) {
        if (microtime(true) >= $deadline) { fclose($lock); bc_fail('Checkout is busy. Please try once more in a moment.'); }
        usleep(20000);
    }
    $temp = null;
    try {
        if (is_link($path) || (file_exists($path) && (!is_file($path) || (fileperms($path) & 0077) !== 0))) bc_fail();
        $ledger = ['schema' => 1, 'orders' => []];
        if (is_file($path)) {
            $size = filesize($path);
            if ($size === false || $size > BC_MAX_LEDGER_BYTES) bc_fail();
            $bytes = file_get_contents($path);
            if ($bytes === false) bc_fail();
            $ledger = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        }
        if (!is_array($ledger) || ($ledger['schema'] ?? null) !== 1 || !is_array($ledger['orders'] ?? null)
            || count($ledger['orders']) > BC_MAX_RECORDS) bc_fail();
        $before = $ledger;
        // Minimize retained identifiers. Cleanup happens on checkout traffic;
        // the owner must schedule private cleanup when the site is inactive.
        foreach ($ledger['orders'] as $id => $entry) {
            if (!is_array($entry) || !bc_id((string)$id) || !is_int($entry['created_at'] ?? null)) bc_fail();
            $paidAt = $entry['paid_at'] ?? null;
            $deleteAfter = is_int($paidAt) ? $paidAt + BC_PAID_RETENTION : $entry['created_at'] + BC_ABANDONED_RETENTION;
            if ($deleteAfter <= time()) unset($ledger['orders'][$id]);
        }
        $result = $callback($ledger);
        if ($ledger !== $before) {
            if (count($ledger['orders']) > BC_MAX_RECORDS) bc_fail('Checkout capacity needs an owner review.');
            $bytes = json_encode($ledger, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (strlen($bytes) > BC_MAX_LEDGER_BYTES) bc_fail('Checkout capacity needs an owner review.');
            $temp = $directory . '/.orders-' . bin2hex(random_bytes(12)) . '.tmp';
            $oldMask = umask(0077);
            $handle = fopen($temp, 'xb');
            umask($oldMask);
            if ($handle === false) bc_fail();
            try {
                $offset = 0;
                while ($offset < strlen($bytes)) {
                    $written = fwrite($handle, substr($bytes, $offset));
                    if ($written === false || $written === 0) bc_fail();
                    $offset += $written;
                }
                if (!fflush($handle)) bc_fail();
                if (function_exists('fsync') && !fsync($handle)) bc_fail();
            } finally { fclose($handle); }
            if (!rename($temp, $path)) bc_fail();
            $temp = null;
        }
        return $result;
    } finally {
        if (is_string($temp) && is_file($temp)) unlink($temp);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function bc_order(array $config, string $id): array
{
    if (!bc_id($id)) bc_fail('The checkout session could not be found.', 400);
    return bc_store($config['private_dir'], static function (array &$ledger) use ($id): array {
        $order = $ledger['orders'][$id] ?? null;
        if (!is_array($order)) bc_fail('The checkout session could not be found.', 400);
        return $order;
    });
}

function bc_session_order(array $config): array
{
    $id = $_SESSION['order_id'] ?? null;
    if (!is_string($id)) bc_fail('Your checkout session expired. If you paid, contact purchase support.', 400);
    $order = bc_order($config, $id);
    bc_require_order_asset($config, $order);
    return $order;
}

function bc_new_order(string $id, string $token, int $now, array $config): array
{
    if (!bc_id($id) || !preg_match('/^[a-f0-9]{64}$/D', $token)) bc_fail();
    if (!is_string($config['asset_sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $config['asset_sha256'])
        || !is_string($config['bundle']['release_id'] ?? null) || !is_string($config['bundle']['manifest_sha256'] ?? null)) bc_bundle_unavailable();
    return ['id' => $id, 'sku' => BC_SKU, 'state' => 'creating', 'created_at' => $now,
        'asset_sha256' => $config['asset_sha256'], 'bundle_release_id' => $config['bundle']['release_id'],
        'bundle_manifest_sha256' => $config['bundle']['manifest_sha256'],
        'checkout_expires_at' => $now + BC_CHECKOUT_TTL, 'paypal_order_id' => null,
        'capture_id' => null, 'approval_url' => null, 'paid_at' => null, 'capture_attempted_at' => null,
        'download_expires_at' => null, 'download_count' => 0,
        'token_hash' => hash('sha256', $token),
        'create_request_id' => 'new-' . $id, 'capture_request_id' => 'cap-' . $id];
}

function bc_allow_new_order(array $ledger, ?array $existing, int $now): void
{
    // A lost capture response is not proof of nonpayment. Never silently
    // replace an existing checkout with a fresh payable order, even after TTL.
    if ($existing !== null) bc_fail('An earlier checkout still needs verification. Do not pay again; contact purchase support.', 409);
    $recent = 0;
    foreach ($ledger['orders'] as $entry) if (($entry['created_at'] ?? 0) > $now - 3600) $recent++;
    if ($recent >= BC_HOURLY_CREATION_LIMIT) bc_fail('Checkout is temporarily busy. Please try later.', 429);
}

function bc_manual_allowed(array $cookies, array $session): bool
{
    return !isset($cookies['bobsome1_checkout']) && !isset($session['order_id']);
}

function bc_capture_may_charge(array $order, int $now): bool
{
    if ($order['state'] !== 'created' || !bc_paypal_id((string)$order['paypal_order_id'])) {
        bc_fail('This checkout cannot be captured. If you paid, contact purchase support.', 409);
    }
    // The caller may still make a read-only PayPal GET after this returns false.
    return $order['checkout_expires_at'] > $now;
}

function bc_manual_content(): string
{
    return '<p class="notice"><strong>Complete study bundle: owner approved.</strong> Automatic download is not active yet, so Robert is personally fulfilling verified orders while final payment-delivery testing is completed.</p><p><strong>Complete study bundle · $7 USD · personal delivery</strong></p><p>The bundle includes the illustrated ebook, offline timeline, Deep Study Guide, and No More Milk advanced theology kit. Delivery is currently personal rather than instant.</p><p><a href="https://paypal.me/Bobsome1975/7USD" rel="noopener noreferrer">Pay $7 USD with PayPal</a></p><p>Current fulfillment is personal: after payment, send the PayPal transaction number and delivery email to <a href="mailto:thebobsomest1@gmail.com?subject=Project%20Unveiled%20digital%20edition&amp;body=PayPal%20transaction%20number%3A%0ADelivery%20email%3A%0A">Robert</a>. Delivery is not instant yet.</p><p>If you have already paid, do not pay again. Send your existing PayPal transaction number for verification.</p><p><a href="/book/read/">Read free before buying</a></p>';
}

function bc_create_payload(array $config, array $order): array
{
    bc_require_order_asset($config, $order);
    $origin = bc_checkout_origin($config);
    return ['intent' => 'CAPTURE', 'purchase_units' => [[
        'reference_id' => BC_SKU, 'custom_id' => $order['id'], 'invoice_id' => 'PU-' . $order['id'],
        'description' => 'Project Unveiled complete study bundle (ZIP)',
        'payee' => ['merchant_id' => $config['merchant_id']],
        'amount' => ['currency_code' => BC_CURRENCY, 'value' => BC_AMOUNT],
    ]], 'payment_source' => ['paypal' => ['experience_context' => [
        'brand_name' => 'Bobsome1', 'shipping_preference' => 'NO_SHIPPING',
        'user_action' => 'PAY_NOW', 'return_url' => $origin . BC_BASE . 'return.php',
        'cancel_url' => $origin . BC_BASE . '?cancelled=1',
    ]]]];
}

function bc_approval_url(array $response, string $mode): string
{
    foreach (($response['links'] ?? []) as $link) {
        if (!is_array($link) || !in_array($link['rel'] ?? '', ['approve', 'payer-action'], true)) continue;
        $url = $link['href'] ?? null;
        if (!is_string($url)) continue;
        $parts = parse_url($url);
        $hosts = $mode === 'live' ? ['www.paypal.com', 'paypal.com'] : ['www.sandbox.paypal.com', 'sandbox.paypal.com'];
        if (is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && in_array(strtolower((string)($parts['host'] ?? '')), $hosts, true)
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment'])
            && (!isset($parts['port']) || $parts['port'] === 443)) return $url;
    }
    bc_fail('PayPal did not return a verified checkout destination.');
}

function bc_money(array $amount): bool
{
    // No floats: exact whole-cent representations only.
    return ($amount['currency_code'] ?? '') === BC_CURRENCY
        && is_string($amount['value'] ?? null)
        && in_array($amount['value'], ['7.00', '7.0', '7'], true);
}

function bc_validate_capture(array $capture, ?string $expectedId = null): string
{
    $id = $capture['id'] ?? null;
    if (!is_string($id) || !bc_paypal_id($id) || ($expectedId !== null && !hash_equals($expectedId, $id))
        || ($capture['status'] ?? '') !== 'COMPLETED'
        || !is_array($capture['amount'] ?? null) || !bc_money($capture['amount'])) {
        bc_fail('A completed payment for this edition could not be verified.', 409);
    }
    return $id;
}

function bc_validate_paid_order(array $remote, array $local, string $merchantId): string
{
    $units = $remote['purchase_units'] ?? null;
    if (($remote['id'] ?? null) !== $local['paypal_order_id'] || ($remote['status'] ?? '') !== 'COMPLETED'
        || !is_array($units) || count($units) !== 1 || !isset($units[0]) || !is_array($units[0])) {
        bc_fail('This order has not been verified as paid.', 409);
    }
    $unit = $units[0];
    $captures = $unit['payments']['captures'] ?? null;
    if (($unit['custom_id'] ?? '') !== $local['id'] || ($unit['reference_id'] ?? '') !== BC_SKU
        || ($unit['payee']['merchant_id'] ?? '') !== $merchantId
        || !is_array($unit['amount'] ?? null) || !bc_money($unit['amount'])
        || !is_array($captures) || count($captures) !== 1 || !isset($captures[0]) || !is_array($captures[0])) {
        bc_fail('The payment details do not match this edition.', 409);
    }
    return bc_validate_capture($captures[0]);
}

/* Read-only provider reconciliation. The injectable transport is an internal
 * test seam, never a request/configuration option. No create/capture call is
 * permitted on this path, even for an expired or uncertain checkout.
 */
function bc_verify_saved_payment(array $config, array $order, ?callable $transport = null): array
{
    bc_require_order_asset($config, $order);
    if (!in_array($order['state'] ?? '', ['created', 'paid'], true)
        || !bc_paypal_id((string)($order['paypal_order_id'] ?? ''))) {
        bc_fail('This checkout needs purchase support. Do not pay again.', 409);
    }
    $fetch = $transport ?? 'bc_api';
    $remote = $fetch($config, 'GET', '/v2/checkout/orders/' . $order['paypal_order_id']);
    $captureId = bc_validate_paid_order($remote, $order, $config['merchant_id']);
    // The order representation may predate a refund. Verify the current capture
    // before restoring a grant, as the download endpoint also does each time.
    $capture = $fetch($config, 'GET', '/v2/payments/captures/' . $captureId);
    bc_validate_capture($capture, $captureId);
    $email = bc_email($remote['payment_source']['paypal']['email_address'] ?? null)
        ?? bc_email($remote['payer']['email_address'] ?? null);
    return [$captureId, $email];
}

function bc_record_payment(array $config, array $order, string $captureId, ?string $email): array
{
    return bc_store($config['private_dir'], static function (array &$ledger) use ($order, $captureId, $config, $email): array {
        $current = $ledger['orders'][$order['id']] ?? null;
        if (!is_array($current) || ($current['paypal_order_id'] ?? null) !== $order['paypal_order_id']) {
            bc_fail('The saved checkout changed. Contact purchase support without paying again.', 409);
        }
        bc_require_order_asset($config, $current);
        foreach ($ledger['orders'] as $id => $existing) {
            if ($id !== $order['id'] && ($existing['capture_id'] ?? null) === $captureId) {
                bc_fail('This payment has already been allocated.', 409);
            }
        }
        $paid = bc_paid_transition($current, $captureId, time());
        if ($current['state'] !== 'paid' && bc_receipts_enabled($config) && $email !== null
            && bc_receipt_recipient_allowed($config, $email)) $paid['receipt_expected'] = true;
        $ledger['orders'][$order['id']] = $paid;
        return $paid;
    });
}

function bc_reconcile_order(array $config, array $order, ?callable $transport = null): array
{
    [$captureId, $email] = bc_verify_saved_payment($config, $order, $transport);
    $paid = bc_record_payment($config, $order, $captureId, $email);
    if ($email !== null && bc_initial_receipt_pending($config, $paid)) {
        try {
            bc_send_receipt($config, $paid, $email, false);
        } catch (Throwable $error) {
            error_log('Bobsome1 checkout could not send a verified receipt: ' . get_class($error));
        }
    }
    return $paid;
}

function bc_show_paid_order(array $config, array $order): never
{
    if (bc_initial_receipt_pending($config, $order)) {
        try {
            $order = bc_reconcile_order($config, $order);
        } catch (Throwable $error) {
            error_log('Bobsome1 checkout could not resume a receipt attempt: ' . get_class($error));
        }
    }
    bc_success($order);
}

function bc_paid_transition(array $order, string $captureId, int $now): array
{
    if (!bc_paypal_id($captureId) || !in_array($order['state'], ['created', 'paid'], true)) bc_fail('This order cannot be fulfilled automatically.', 409);
    if ($order['state'] === 'paid') {
        if ($order['capture_id'] !== $captureId) bc_fail('The payment reference changed unexpectedly.', 409);
        return $order; // Duplicate captures never extend grants or redeliver.
    }
    $order['state'] = 'paid';
    $order['capture_id'] = $captureId;
    $order['paid_at'] = $now;
    $order['download_expires_at'] = $now + BC_DOWNLOAD_TTL;
    return $order;
}

function bc_download_eligible(array $order, string $token, int $now): void
{
    $hash = hash('sha256', $token);
    $recovery = is_string($order['recovery_token_hash'] ?? null) && hash_equals($order['recovery_token_hash'], $hash);
    $expires = $recovery ? ($order['recovery_expires_at'] ?? null) : $order['download_expires_at'];
    if ($order['state'] !== 'paid' || !preg_match('/^[a-f0-9]{64}$/D', $token)
        || (!$recovery && !hash_equals($order['token_hash'], $hash))
        || !is_int($expires) || $expires <= $now
        || $order['download_count'] >= BC_DOWNLOAD_LIMIT) {
        bc_fail('This download is unavailable or expired. Contact purchase support with your PayPal receipt.', 403);
    }
}

/* Fixed API host + fixed route patterns; never follow server-supplied links. */
function bc_http(string $url, array $options): array
{
    $handle = curl_init($url);
    if ($handle === false) bc_fail();
    $body = '';
    $options += [CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => static function ($unused, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 524288) return 0;
            $body .= $chunk;
            return strlen($chunk);
        }];
    curl_setopt_array($handle, $options);
    try {
        $ok = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($ok === false || $status < 200 || $status >= 300) bc_fail('PayPal could not confirm this request. Please try again without creating another payment.');
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data)) bc_fail();
        return $data;
    } finally { curl_close($handle); }
}

function bc_api(array $config, string $method, string $route, ?array $payload = null, ?string $requestId = null): array
{
    if (!in_array($method, ['GET', 'POST'], true)
        || !preg_match('#^/v2/(?:checkout/orders(?:/[A-Z0-9]{10,40}(?:/capture)?)?|payments/captures/[A-Z0-9]{10,40})$#D', $route)) bc_fail();
    $base = $config['mode'] === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
    static $accessTokens = [];
    $key = hash('sha256', $config['mode'] . $config['client_id']);
    if (!isset($accessTokens[$key])) {
        $auth = bc_http($base . '/v1/oauth2/token', [CURLOPT_POST => true,
            CURLOPT_USERPWD => $config['client_id'] . ':' . $config['client_secret'],
            CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded']]);
        if (!is_string($auth['access_token'] ?? null) || !preg_match('/^[A-Za-z0-9._~-]+$/D', $auth['access_token'])) bc_fail();
        $accessTokens[$key] = $auth['access_token'];
    }
    $headers = ['Authorization: Bearer ' . $accessTokens[$key], 'Accept: application/json', 'Content-Type: application/json', 'Prefer: return=representation'];
    if ($requestId !== null) {
        if (!preg_match('/^(?:new|cap)-[a-f0-9]{32}$/D', $requestId)) bc_fail();
        $headers[] = 'PayPal-Request-Id: ' . $requestId;
    }
    $options = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers];
    if ($method === 'POST') $options[CURLOPT_POSTFIELDS] = $payload === null ? '{}' : json_encode($payload, JSON_THROW_ON_ERROR);
    return bc_http($base . $route, $options);
}

function bc_success(array $order, ?string $recoveryToken = null): never
{
    $token = $recoveryToken ?? $_SESSION['download_token'] ?? '';
    if (!is_string($token)) bc_fail();
    bc_download_eligible($order, $token, time());
    bc_page('Your complete study bundle is ready', '<p>Your $7 USD payment was verified with PayPal. Download one ZIP containing the illustrated ebook, timeline, Deep Study Guide, and No More Milk advanced theology kit.</p><form action="download.php" method="post"><input type="hidden" name="csrf" value="' . bc_h((string)$_SESSION['csrf']) . '"><input type="hidden" name="token" value="' . bc_h($token) . '"><button type="submit">Download my complete study bundle</button></form><p class="small">Your browser grant lasts up to 24 hours and the order allows up to 10 download attempts. Save and extract the ZIP to read the PDFs and open the offline timeline. No marketing subscription was added.</p><p><a href="recover.php">Recover access using your PayPal receipt</a></p>');
}
