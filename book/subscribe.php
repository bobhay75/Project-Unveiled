<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/unveiled-journey-lib.php';

function pu_out(bool $ok, string $message, int $code = 200): never
{
    http_response_code($code);
    echo json_encode(['ok' => $ok, 'message' => $message], JSON_UNESCAPED_SLASHES);
    exit;
}

function pu_len(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') pu_out(false, 'POST required.', 405);

$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
$host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
$host = preg_replace('/:\d+$/', '', $host) ?? '';
$allowedHosts = ['bobsome1.com', 'www.bobsome1.com'];
if (!in_array($host, $allowedHosts, true)) pu_out(false, 'Host rejected.', 403);
if ($origin !== '' && !in_array(strtolower((string) parse_url($origin, PHP_URL_HOST)), $allowedHosts, true)) {
    pu_out(false, 'Origin rejected.', 403);
}

if (trim((string) ($_POST['website'] ?? '')) !== '') pu_out(true, 'Thank you.');
$started = (int) ($_POST['started_ms'] ?? 0);
if ($started > 0 && (int) (microtime(true) * 1000) - $started < 1800) {
    pu_out(false, 'Please wait a moment and try again.', 429);
}

$name = trim((string) preg_replace('/\s+/u', ' ', (string) ($_POST['first_name'] ?? '')));
$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$consent = (string) ($_POST['consent'] ?? '');
$version = substr(trim((string) ($_POST['consent_version'] ?? '2026-07-v2')), 0, 80);
$journey = (string) ($_POST['journey'] ?? '') === '7-day-unveiled';

if ($name === '' || pu_len($name) > 80) pu_out(false, 'Enter your first name.', 422);
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) pu_out(false, 'Enter a valid email address.', 422);
if ($consent !== 'yes') pu_out(false, 'Consent is required to join the email list.', 422);

if ($journey && pu_journey_mailing_address() === '') {
    pu_out(false, 'The 7-Day Journey is awaiting final email activation. Please check back soon.', 503);
}

$source = substr((string) ($_POST['source_url'] ?? ''), 0, 1200);
$parts = parse_url($source);
$query = [];
if (is_array($parts) && isset($parts['query'])) parse_str((string) $parts['query'], $query);
$campaign = [];
foreach (['utm_source' => 120, 'utm_medium' => 120, 'utm_campaign' => 180, 'utm_content' => 180] as $key => $limit) {
    $campaign[$key] = is_string($query[$key] ?? null) ? substr($query[$key], 0, $limit) : '';
}

try {
    [$ok, $message, $code] = pu_journey_with_state(
        static function (array $subscribers, array $queue, string $private) use ($name, $email, $version, $journey, $source, $campaign): array {
            $index = pu_journey_subscriber_index($subscribers, $email);
            $subscriber = $index === null ? [] : $subscribers[$index];
            $existingStatus = (string) ($subscriber['status'] ?? '');
            $emailKey = pu_journey_email_key($email);
            $entry = $queue[$emailKey] ?? [];
            $journeyStatus = (string) ($entry['status'] ?? '');
            $now = time();
            $stamp = gmdate('c', $now);
            $checkEmail = 'Check your email and click the private confirmation link to begin.';
            $readerWelcome = 'You are signed up. Welcome to Project Unveiled.';
            if (!$journey && $existingStatus === 'subscribed') {
                return [true, $readerWelcome, 200];
            }
            $reconsentPending = !empty($entry['reconsent']) && ($subscriber['journey_status'] ?? '') === 'pending_confirmation';
            if ($journey && $journeyStatus === 'pending_confirmation'
                && ($entry['confirmation_delivery'] ?? 'accepted') !== 'failed'
                && ($existingStatus !== 'unsubscribed' || $reconsentPending)
                && (int) ($entry['confirmation_expires_at'] ?? 0) >= $now) {
                return [true, $checkEmail, 200];
            }
            if ($journey && $existingStatus !== 'unsubscribed'
                && in_array($journeyStatus, ['active', 'complete', 'delivery_review'], true)) {
                return [true, $checkEmail, 200];
            }

            $secretFile = $private . '/subscriber-secret.txt';
            if (!file_exists($secretFile) && !is_link($secretFile)) {
                $bytes = bin2hex(random_bytes(32));
                if (@file_put_contents($secretFile, $bytes, LOCK_EX) !== strlen($bytes)
                    || !@chmod($secretFile, 0640)) {
                    throw new RuntimeException('Signup storage is unavailable.');
                }
            }
            $secret = is_link($secretFile) ? '' : trim((string) @file_get_contents($secretFile));
            if ($secret === '') throw new RuntimeException('Signup storage is unavailable.');
            $ipHash = hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $secret);
            $uaHash = hash_hmac('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), $secret);
            $rateFile = $private . '/subscriber-rate.json';
            $rates = pu_journey_read_json($rateFile);
            foreach ($rates as $key => $timestamp) {
                if (!is_int($timestamp) || $timestamp < $now - 3600) unset($rates[$key]);
            }
            if (($rates[$ipHash] ?? 0) > $now - 30) {
                return [false, 'Please wait before trying again.', 429];
            }
            $rates[$ipHash] = $now;
            pu_journey_save_json($rateFile, $rates);

            $unsubscribeToken = (string) ($subscriber['unsubscribe_token'] ?? $entry['unsubscribe_token'] ?? '');
            if ($unsubscribeToken === '') $unsubscribeToken = bin2hex(random_bytes(24));
            $status = $journey && $existingStatus !== 'subscribed'
                ? ($existingStatus === 'unsubscribed' ? 'unsubscribed' : 'pending_confirmation')
                : 'subscribed';
            $subscriber = array_replace([
                'id' => bin2hex(random_bytes(8)),
                'created_at' => $stamp,
            ], $subscriber, $campaign, [
                'first_name' => $name,
                'email' => $email,
                'status' => $status,
                'updated_at' => $stamp,
                'source_url' => $source,
                'consent_text' => $journey
                    ? 'I agree to receive the 7-Day Unveiled Journey and occasional Project Unveiled emails. I can unsubscribe at any time.'
                    : 'I agree to receive Project Unveiled email updates. I can unsubscribe at any time.',
                'consent_version' => $version,
                'consent_at' => $stamp,
                'unsubscribe_token' => $unsubscribeToken,
                'ip_hash' => $ipHash,
                'ua_hash' => $uaHash,
            ]);
            if ($journey) {
                $subscriber['journey_status'] = 'pending_confirmation';
                $subscriber['journey_requested_at'] = $stamp;
            }
            if ($index === null) $subscribers[] = $subscriber;
            else $subscribers[$index] = $subscriber;

            $queueFile = $private . '/journey-queue.json';
            if (!$journey && $existingStatus === 'unsubscribed' && $entry !== []) {
                // A new general-list opt-in must not resume a previously stopped Journey.
                $entry['status'] = 'stopped';
                $entry['confirmation_hash'] = '';
                $entry['confirmation_expires_at'] = null;
                $queue[$emailKey] = $entry;
                pu_journey_save_json($queueFile, $queue);
            }
            pu_journey_save_json($private . '/subscribers.json', $subscribers);

            if (!$journey) {
                $unsubscribe = 'https://bobsome1.com/book/unsubscribe.php?token=' . rawurlencode($unsubscribeToken);
                $body = "Hello {$name},\n\nYou are on the Project Unveiled reader list. We do not sell, rent, or trade your personal information. Ever.\n\nUnsubscribe: {$unsubscribe}\n";
                pu_journey_mail($email, 'Welcome to Project Unveiled', $body, false);
                return [true, $readerWelcome, 200];
            }

            $confirmationToken = bin2hex(random_bytes(32));
            $queue[$emailKey] = array_replace($entry, [
                'first_name' => $name,
                'email' => $email,
                'status' => 'pending_confirmation',
                'confirmation_hash' => hash('sha256', $confirmationToken),
                'confirmation_expires_at' => $now + 172800,
                'confirmation_delivery' => 'sending',
                'reconsent' => $existingStatus === 'unsubscribed',
                'requested_at' => $stamp,
                'unsubscribe_token' => $entry['unsubscribe_token'] ?? $unsubscribeToken,
                'next_step' => $entry['next_step'] ?? 1,
                'next_at' => null,
                'attempts' => 0,
                'last_error' => null,
            ]);
            // Persist before SMTP so a process interruption cannot cause another send.
            pu_journey_save_json($queueFile, $queue);

            $confirmUrl = 'https://bobsome1.com/book/confirm.php?token=' . rawurlencode($confirmationToken);
            $body = "Hello {$name},\n\nYou asked to begin the 7-Day Unveiled Journey.\n\nConfirm this email address and open Day One:\n{$confirmUrl}\n\nThis private link expires in 48 hours. If you did not request the journey, you can ignore this message.\n\nTruth is not afraid of questions.\n\nRobert J. Hayes\nProject Unveiled\nhttps://bobsome1.com\n";
            $outcome = pu_journey_mail($email, 'Confirm your place in the 7-Day Unveiled Journey', $body, false);
            $queue[$emailKey]['confirmation_delivery'] = $outcome;
            pu_journey_save_json($queueFile, $queue);
            if ($outcome === 'failed') {
                return [false, 'Your request was saved, but the confirmation email could not be sent. Please try again shortly.', 503];
            }
            return [true, $checkEmail, 200];
        }
    );
    pu_out($ok, $message, $code);
} catch (Throwable $error) {
    pu_out(false, 'Signup storage is temporarily unavailable.', 503);
}
