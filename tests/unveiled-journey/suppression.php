<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);

function suppression_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function suppression_remove_tree(string $path): void
{
    if ($path === '' || !str_contains(basename($path), 'project-unveiled-suppression-')) {
        throw new RuntimeException('Refusing to remove an unexpected suppression path.');
    }
    if (!is_dir($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir() && !$item->isLink()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($path);
}

function suppression_run(array $command): array
{
    $descriptors = [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open([PHP_BINARY, '-q', ...$command], $descriptors, $pipes);
    suppression_assert(is_resource($process), 'Could not start the synthetic Journey check.');
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    return ['status' => $status, 'stdout' => (string)$stdout, 'stderr' => (string)$stderr];
}

function suppression_endpoint(string $path, string $method, array $fields): array
{
    $setup = <<<'PHP'
    $_SERVER['HTTP_HOST'] = 'bobsome1.com';
    $_SERVER['REQUEST_METHOD'] = $argv[2];
    $_POST = $_GET = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);
    require $argv[1];
    PHP;
    return suppression_run(['-r', $setup, $path, $method, json_encode($fields, JSON_THROW_ON_ERROR)]);
}

$temporaryRoot = sys_get_temp_dir() . '/project-unveiled-suppression-' . bin2hex(random_bytes(8));
$bookRoot = $temporaryRoot . '/public_html/book';
$privateRoot = $temporaryRoot . '/site-private/project-unveiled';

try {
    suppression_assert(mkdir($bookRoot, 0700, true), 'Could not create the isolated public fixture.');
    suppression_assert(mkdir($privateRoot, 0700, true), 'Could not create the isolated private fixture.');
    foreach (['unveiled-journey-lib.php', 'unveiled-journey-content.php', 'unveiled-journey-cron.php',
        'subscribe.php', 'confirm.php', 'unsubscribe.php'] as $name) {
        suppression_assert(copy($root . '/book/' . $name, $bookRoot . '/' . $name), "Could not copy {$name} into the isolated fixture.");
    }

    $email = 'owner-suppression-test@example.invalid';
    $token = str_repeat('b', 48);
    $subscribers = [[
        'email' => $email,
        'status' => 'unsubscribed',
        'unsubscribe_token' => $token,
        'unsubscribed_at' => gmdate('c', time() - 120),
    ]];
    $queueKey = hash('sha256', $email);
    $queue = [
        $queueKey => [
            'first_name' => 'Owner Test',
            'email' => $email,
            'status' => 'active',
            'unsubscribe_token' => $token,
            'next_step' => 2,
            'next_at' => time() - 60,
            'attempts' => 0,
            'last_error' => null,
        ],
    ];
    suppression_assert(file_put_contents($privateRoot . '/mailing-address.txt', "Synthetic test fixture\n", LOCK_EX) !== false, 'Could not create the synthetic mailing-address gate.');
    suppression_assert(file_put_contents($privateRoot . '/subscribers.json', json_encode($subscribers, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false, 'Could not create the synthetic subscriber state.');
    suppression_assert(file_put_contents($privateRoot . '/journey-queue.json', json_encode($queue, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false, 'Could not create the synthetic Journey queue.');

    $first = suppression_run([$bookRoot . '/unveiled-journey-cron.php']);
    suppression_assert($first['status'] === 0, 'Synthetic Journey cron failed: ' . trim($first['stderr']));
    suppression_assert(str_contains($first['stdout'], '0 sent, 0 failed, 1 stopped'), 'Cron did not stop the unsubscribed entry before mail was attempted.');
    $after = json_decode((string)file_get_contents($privateRoot . '/journey-queue.json'), true);
    suppression_assert(is_array($after) && is_array($after[$queueKey] ?? null), 'Cron did not preserve the synthetic queue entry.');
    $entry = $after[$queueKey];
    suppression_assert(($entry['status'] ?? '') === 'stopped', 'Unsubscribed queue entry remains active.');
    suppression_assert(($entry['last_error'] ?? '') === 'Subscriber is not active.', 'Stopped queue entry lacks the suppression reason.');
    suppression_assert(!array_key_exists('last_sent_at', $entry), 'Suppressed queue entry was marked as sent.');
    suppression_assert(!is_file($privateRoot . '/smtp.json'), 'Synthetic test unexpectedly created SMTP configuration.');

    $second = suppression_run([$bookRoot . '/unveiled-journey-cron.php']);
    suppression_assert($second['status'] === 0, 'Second synthetic Journey cron failed: ' . trim($second['stderr']));
    suppression_assert(str_contains($second['stdout'], '0 sent, 0 failed, 0 stopped'), 'Stopped entry was not idempotent on the next cron opportunity.');

    $subscribersPath = $privateRoot . '/subscribers.json';
    $queuePath = $privateRoot . '/journey-queue.json';
    $subscribers[0]['status'] = 'subscribed';
    $queueToken = str_repeat('a', 48);
    $confirmationToken = str_repeat('f', 64);
    $queue[$queueKey]['unsubscribe_token'] = $queueToken;
    $queue[$queueKey]['status'] = 'pending_confirmation';
    $queue[$queueKey]['confirmation_hash'] = hash('sha256', $confirmationToken);
    $queue[$queueKey]['confirmation_expires_at'] = time() + 86400;
    $queue[$queueKey]['confirmation_delivery'] = 'sending';
    file_put_contents($subscribersPath, json_encode($subscribers, JSON_THROW_ON_ERROR));
    file_put_contents($queuePath, json_encode($queue, JSON_THROW_ON_ERROR));

    $signupFields = ['first_name' => 'Owner Test', 'email' => $email, 'consent' => 'yes', 'journey' => '7-day-unveiled'];
    $originalQueue = file_get_contents($queuePath);
    $repeat = suppression_endpoint($bookRoot . '/subscribe.php', 'POST', $signupFields);
    suppression_assert(json_decode($repeat['stdout'], true)['ok'] === true, 'The second signup did not acknowledge the existing confirmation.');
    suppression_assert(file_get_contents($queuePath) === $originalQueue, 'The second signup replaced an in-flight confirmation.');

    $confirmed = suppression_endpoint($bookRoot . '/confirm.php', 'GET', ['token' => $confirmationToken]);
    suppression_assert($confirmed['status'] === 0 && $confirmed['stdout'] === '', 'The saved confirmation could not be used.');
    $beforeRepeat = file_get_contents($queuePath);
    $active = json_decode($beforeRepeat, true, 512, JSON_THROW_ON_ERROR);
    suppression_assert($active[$queueKey]['next_step'] === 2, 'Confirmation restarted a previously delivered step.');
    suppression_assert($active[$queueKey]['status'] === 'active', 'Confirmation did not restore the Journey.');
    $repeatActive = suppression_endpoint($bookRoot . '/subscribe.php', 'POST', $signupFields);
    suppression_assert(json_decode($repeatActive['stdout'], true)['ok'] === true, 'The repeat request did not acknowledge the existing Journey.');
    suppression_assert(file_get_contents($queuePath) === $beforeRepeat, 'The repeat signup restarted the existing Journey.');

    // Simulate a crash between contacting SMTP and saving the final outcome.
    $active[$queueKey]['delivery_step'] = 2;
    file_put_contents($queuePath, json_encode($active, JSON_THROW_ON_ERROR));
    $review = suppression_run([$bookRoot . '/unveiled-journey-cron.php']);
    suppression_assert($review['status'] === 0 && str_contains($review['stdout'], '0 sent, 0 failed, 0 stopped. 1 awaiting delivery review'), 'The worker retried a delivery with an uncertain outcome.');
    $afterReview = json_decode((string) file_get_contents($queuePath), true, 512, JSON_THROW_ON_ERROR);
    suppression_assert($afterReview[$queueKey]['status'] === 'delivery_review', 'The uncertain delivery needs a durable review state.');
    $reviewAgain = suppression_run([$bookRoot . '/unveiled-journey-cron.php']);
    suppression_assert($reviewAgain['status'] === 0 && str_contains($reviewAgain['stdout'], '0 awaiting delivery review'), 'The worker processed a paused delivery again.');

    $unsubscribe = suppression_endpoint($bookRoot . '/unsubscribe.php', 'GET', ['token' => $queueToken]);
    suppression_assert(str_contains($unsubscribe['stdout'], 'You are unsubscribed'), 'The original Journey unsubscribe link no longer works.');
    $stoppedSubscriber = json_decode((string) file_get_contents($subscribersPath), true, 512, JSON_THROW_ON_ERROR);
    $stoppedQueue = json_decode((string) file_get_contents($queuePath), true, 512, JSON_THROW_ON_ERROR);
    suppression_assert($stoppedSubscriber[0]['status'] === 'unsubscribed' && $stoppedQueue[$queueKey]['status'] === 'stopped', 'The unsubscribe did not suppress both state records.');
    suppression_assert($stoppedSubscriber[0]['unsubscribe_token'] === $token && $stoppedQueue[$queueKey]['unsubscribe_token'] === $queueToken, 'An existing unsubscribe link was rotated.');

    echo "Journey checks passed for consent suppression, duplicate enrollment, retained links, and uncertain SMTP delivery.\n";
} finally {
    suppression_remove_tree($temporaryRoot);
}
