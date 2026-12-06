<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

require_once __DIR__ . '/unveiled-journey-lib.php';

$token = is_string($_GET['token'] ?? null) ? trim($_GET['token']) : '';
$done = false;
$unavailable = false;
if (preg_match('/^[a-f0-9]{48}$/D', $token)) {
    try {
        $done = pu_journey_with_state(
            static function (array $subscribers, array $queue, string $private) use ($token): bool {
                foreach ($subscribers as $index => $row) {
                    if (!is_array($row)) continue;
                    $email = strtolower((string) ($row['email'] ?? ''));
                    $key = pu_journey_email_key($email);
                    $entry = $queue[$key] ?? null;
                    // An older signup could have assigned different tokens to these records.
                    $subscriberToken = (string) ($row['unsubscribe_token'] ?? '');
                    $queueToken = (string) ($entry['unsubscribe_token'] ?? '');
                    if (!hash_equals($subscriberToken, $token) && !hash_equals($queueToken, $token)) continue;

                    $stamp = gmdate('c');
                    $subscribers[$index]['status'] = 'unsubscribed';
                    $subscribers[$index]['journey_status'] = 'stopped';
                    $subscribers[$index]['unsubscribed_at'] = $row['unsubscribed_at'] ?? $stamp;
                    $subscribers[$index]['updated_at'] = $stamp;
                    // Persist suppression first. The cron also checks this record before any send.
                    pu_journey_save_json($private . '/subscribers.json', $subscribers);

                    if (is_array($entry)) {
                        $queue[$key] = array_replace($entry, [
                            'status' => 'stopped',
                            'stopped_at' => $stamp,
                            'confirmation_hash' => '',
                            'confirmation_expires_at' => null,
                            'reconsent' => false,
                            'next_at' => null,
                        ]);
                        pu_journey_save_json($private . '/journey-queue.json', $queue);
                    }
                    return true;
                }
                return false;
            }
        );
    } catch (Throwable $error) {
        $unavailable = true;
        http_response_code(503);
    }
}
?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Project Unveiled Email Preferences</title><style>body{background:#080705;color:#f4ead2;font:18px/1.6 Arial;margin:0}main{max-width:760px;margin:12vh auto;padding:34px;border:1px solid #8a6a2c;background:#11100c}h1{font-family:Georgia;color:#e4b951}a{color:#e4b951}</style></head><body><main><h1><?= $done ? 'You are unsubscribed' : ($unavailable ? 'Please try again' : 'Link not found') ?></h1><p><?= $done ? 'You will not receive further Project Unveiled marketing emails. Your record is retained only as needed to honor this request.' : ($unavailable ? 'Email preferences are temporarily unavailable. Please try this link again shortly.' : 'This unsubscribe link is invalid or expired.') ?></p><p><strong>We do not sell, rent, or trade your personal information. Ever.</strong></p><p><a href="/">Return to Project Unveiled</a></p></main></body></html>
