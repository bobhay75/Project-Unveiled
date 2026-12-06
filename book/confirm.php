<?php
declare(strict_types=1);

header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

require_once __DIR__ . '/unveiled-journey-lib.php';

$token = is_string($_GET['token'] ?? null) ? strtolower(trim($_GET['token'])) : '';
$errorMessage = 'This confirmation link is invalid or has already been used.';

if (preg_match('/^[a-f0-9]{64}$/', $token)) {
    $tokenHash = hash('sha256', $token);
    try {
        $matched = pu_journey_with_state(
            static function (array $subscribers, array $queue, string $private) use ($tokenHash, &$errorMessage): bool {
                foreach ($queue as $key => $entry) {
                    if (!is_array($entry) || ($entry['status'] ?? '') !== 'pending_confirmation') continue;
                    $storedHash = (string) ($entry['confirmation_hash'] ?? '');
                    if ($storedHash === '' || !hash_equals($storedHash, $tokenHash)) continue;
                    if ((int) ($entry['confirmation_expires_at'] ?? 0) < time()) {
                        $errorMessage = 'This confirmation link has expired. Please return to the journey page and sign up again.';
                        return false;
                    }

                    $email = strtolower((string) ($entry['email'] ?? ''));
                    $index = pu_journey_subscriber_index($subscribers, $email);
                    if ($index === null) {
                        $errorMessage = 'This signup is unavailable. Please return to the journey page and sign up again.';
                        return false;
                    }
                    $subscriber = $subscribers[$index];
                    if (($subscriber['status'] ?? '') === 'unsubscribed'
                        && (empty($entry['reconsent']) || ($subscriber['journey_status'] ?? '') !== 'pending_confirmation')) {
                        return false;
                    }

                    $stamp = gmdate('c');
                    $complete = (int) ($entry['next_step'] ?? 1) > 8;
                    $status = $complete ? 'complete' : 'active';
                    $subscribers[$index]['status'] = 'subscribed';
                    $subscribers[$index]['journey_status'] = $status;
                    $subscribers[$index]['journey_confirmed_at'] = $stamp;
                    $subscribers[$index]['updated_at'] = $stamp;
                    // A partial write leaves this confirmation available for a safe retry.
                    pu_journey_save_json($private . '/subscribers.json', $subscribers);

                    $queue[$key] = array_replace($entry, [
                        'status' => $status,
                        'confirmed_at' => $stamp,
                        'confirmation_hash' => '',
                        'confirmation_expires_at' => null,
                        'reconsent' => false,
                        'next_at' => $complete ? null : time(),
                        'attempts' => 0,
                        'last_error' => null,
                    ]);
                    pu_journey_save_json($private . '/journey-queue.json', $queue);
                    return true;
                }
                return false;
            }
        );
    } catch (Throwable $error) {
        $matched = false;
        $errorMessage = 'Confirmation is temporarily unavailable. Please try the link again shortly.';
    }

    if ($matched) {
        header('Location: https://bobsome1.com/unveiled/welcome.html', true, 303);
        exit;
    }
}

http_response_code(400);
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Confirmation Link | Project Unveiled</title>
  <style>body{margin:0;background:#080705;color:#f4ead2;font:18px/1.6 Arial,sans-serif}main{max-width:760px;margin:12vh auto;padding:34px;border:1px solid #8a6a2c;background:#11100c}h1{font-family:Georgia,serif;color:#e4b951}a{color:#e4b951}</style>
</head>
<body><main><h1>The link did not open.</h1><p><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></p><p><a href="/unveiled/">Return to the 7-Day Unveiled Journey</a></p></main></body>
</html>
