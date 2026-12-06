<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/unveiled-journey-lib.php';
$messages = require __DIR__ . '/unveiled-journey-content.php';

if (pu_journey_mailing_address() === '') {
    fwrite(STDERR, "Journey paused: create site-private/project-unveiled/mailing-address.txt with a valid postal address.\n");
    exit(2);
}

$sent = 0;
$failed = 0;
$stopped = 0;
$review = 0;
$now = time();

try {
    $due = pu_journey_with_state(static function (array $subscribers, array $queue) use ($now): array {
        return array_keys(array_filter($queue, static function ($entry) use ($now): bool {
            return is_array($entry)
                && ($entry['status'] ?? '') === 'active'
                && (int) ($entry['next_at'] ?? PHP_INT_MAX) <= $now;
        }));
    });

    foreach ($due as $key) {
        if ($sent + $failed + $review >= 25) break;
        $outcome = pu_journey_with_state(
            static function (array $subscribers, array $queue, string $private) use ($key, $messages, $now): string {
                $entry = &$queue[$key];
                if (($entry['status'] ?? '') !== 'active' || (int) ($entry['next_at'] ?? PHP_INT_MAX) > $now) {
                    return 'skipped';
                }

                $email = strtolower((string) ($entry['email'] ?? ''));
                $index = pu_journey_subscriber_index($subscribers, $email);
                $subscriberStatus = $index === null ? '' : (string) ($subscribers[$index]['status'] ?? '');
                $queueFile = $private . '/journey-queue.json';
                $legacyConfirmed = $subscriberStatus === 'pending_confirmation' && !empty($entry['confirmed_at']);
                if ($subscriberStatus !== 'subscribed' && !$legacyConfirmed) {
                    $entry['status'] = 'stopped';
                    $entry['stopped_at'] = gmdate('c');
                    $entry['last_error'] = 'Subscriber is not active.';
                    pu_journey_save_json($queueFile, $queue);
                    return 'stopped';
                }

                $step = (int) ($entry['next_step'] ?? 1);
                if (!isset($messages[$step])) {
                    $entry['status'] = 'complete';
                    $entry['completed_at'] = gmdate('c');
                    $entry['next_at'] = null;
                    pu_journey_save_json($queueFile, $queue);
                    return 'skipped';
                }

                if (isset($entry['delivery_step'])) {
                    // A prior process may have sent this step before losing its acknowledgement.
                    $entry['status'] = 'delivery_review';
                    $entry['last_error'] = 'SMTP delivery was not confirmed. Review before retrying.';
                    $entry['next_at'] = null;
                    pu_journey_save_json($queueFile, $queue);
                    return 'review';
                }

                $firstName = trim((string) ($entry['first_name'] ?? '')) ?: 'Friend';
                $body = str_replace('[FIRST_NAME]', $firstName, (string) $messages[$step]['body']);
                $body .= pu_journey_footer((string) ($entry['unsubscribe_token'] ?? ''));
                $entry['delivery_step'] = $step;
                pu_journey_save_json($queueFile, $queue);

                $outcome = pu_journey_mail($email, (string) $messages[$step]['subject'], $body);
                if ($outcome === 'accepted') {
                    unset($entry['delivery_step']);
                    $entry['last_sent_step'] = $step;
                    $entry['last_sent_at'] = gmdate('c');
                    $entry['attempts'] = 0;
                    $entry['last_error'] = null;
                    $entry['next_step'] = $step + 1;
                    if ($step === count($messages)) {
                        $entry['status'] = 'complete';
                        $entry['completed_at'] = gmdate('c');
                        $entry['next_at'] = null;
                    } else {
                        $entry['next_at'] = $now + 86400;
                    }
                } elseif ($outcome === 'failed') {
                    unset($entry['delivery_step']);
                    $entry['attempts'] = (int) ($entry['attempts'] ?? 0) + 1;
                    $entry['last_error'] = 'SMTP did not accept the message at ' . gmdate('c');
                    $entry['next_at'] = $now + 3600;
                } else {
                    $entry['status'] = 'delivery_review';
                    $entry['last_error'] = 'SMTP delivery was not confirmed. Review before retrying.';
                    $entry['next_at'] = null;
                    $outcome = 'review';
                }
                pu_journey_save_json($queueFile, $queue);
                return $outcome;
            }
        );

        if ($outcome === 'accepted') $sent++;
        if ($outcome === 'failed') $failed++;
        if ($outcome === 'stopped') $stopped++;
        if ($outcome === 'review') $review++;
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Journey error: ' . $error->getMessage() . "\n");
    exit(1);
}

echo "Journey run complete: {$sent} sent, {$failed} failed, {$stopped} stopped. {$review} awaiting delivery review.\n";
