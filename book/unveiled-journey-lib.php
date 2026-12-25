<?php
declare(strict_types=1);

function pu_journey_private_dir(): string
{
    return dirname(__DIR__, 2) . '/site-private/project-unveiled';
}

function pu_journey_ensure_private_dir(): string
{
    $directory = pu_journey_private_dir();
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('Private storage is unavailable.');
    }
    return $directory;
}

function pu_journey_read_json(string $file): array
{
    if (is_link($file)) throw new RuntimeException('Private storage is unavailable.');
    if (!file_exists($file)) return [];
    $bytes = is_file($file) ? @file_get_contents($file) : false;
    $decoded = $bytes === false ? null : json_decode($bytes, true);
    if (!is_array($decoded)) throw new RuntimeException('Private storage could not be read.');
    return $decoded;
}

function pu_journey_save_json(string $file, array $data): void
{
    $temporary = $file . '.tmp-' . bin2hex(random_bytes(4));
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (is_link($file)
        || @file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)
        || !@chmod($temporary, 0640)
        || !@rename($temporary, $file)) {
        @unlink($temporary);
        throw new RuntimeException('Private storage could not be saved.');
    }
}

function pu_journey_with_state(callable $callback)
{
    $directory = pu_journey_ensure_private_dir();
    $locks = [];
    try {
        // Signup, confirmation, unsubscribe, and each cron send use the same lock order.
        foreach (['subscribers.lock', 'journey-queue.lock'] as $name) {
            $path = $directory . '/' . $name;
            $lock = is_link($path) ? false : @fopen($path, 'c');
            if ($lock === false) throw new RuntimeException('Journey storage is unavailable.');
            $locks[] = $lock;
            if (!flock($lock, LOCK_EX)) throw new RuntimeException('Journey storage is busy.');
        }
        $subscribers = pu_journey_read_json($directory . '/subscribers.json');
        $queue = pu_journey_read_json($directory . '/journey-queue.json');
        return $callback($subscribers, $queue, $directory);
    } finally {
        foreach (array_reverse($locks) as $lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

function pu_journey_subscriber_index(array $subscribers, string $email): int|string|null
{
    foreach ($subscribers as $index => $row) {
        if (is_array($row) && strtolower((string) ($row['email'] ?? '')) === $email) return $index;
    }
    return null;
}

function pu_journey_email_key(string $email): string
{
    return hash('sha256', strtolower(trim($email)));
}

function pu_journey_mailing_address(): string
{
    $file = pu_journey_private_dir() . '/mailing-address.txt';
    return is_file($file) ? trim((string) file_get_contents($file)) : '';
}

function pu_smtp_response($socket): int
{
    while (($line = fgets($socket, 4096)) !== false) {
        if (!str_ends_with($line, "\n") || !preg_match('/^(\d{3})(?:([ -])|\r?\n)/', $line, $match)) return 0;
        if (($match[2] ?? '') !== '-') return (int) $match[1];
    }
    return 0;
}

function pu_smtp_command($socket, string $command, array $expected): bool
{
    $command .= "\r\n";
    if (@fwrite($socket, $command) !== strlen($command)) return false;
    return in_array(pu_smtp_response($socket), $expected, true);
}

/** A lost acknowledgement after DATA leaves delivery unknown and unsafe to retry. */
function pu_smtp_mail(string $email, string $subject, string $body): string
{
    $configFile = pu_journey_private_dir() . '/smtp.json';
    $config = is_file($configFile) ? json_decode((string) file_get_contents($configFile), true) : null;
    if (!is_array($config)) return 'failed';

    $host = (string) ($config['host'] ?? '');
    $port = (int) ($config['port'] ?? 465);
    $username = (string) ($config['username'] ?? '');
    $password = (string) ($config['password'] ?? '');
    $from = (string) ($config['from'] ?? $username);
    if ($host === '' || $username === '' || $password === ''
        || !filter_var($from, FILTER_VALIDATE_EMAIL) || !filter_var($email, FILTER_VALIDATE_EMAIL)) return 'failed';

    $socket = @stream_socket_client('ssl://' . $host . ':' . $port, $errorNumber, $errorMessage, 20);
    if (!is_resource($socket)) return 'failed';
    stream_set_timeout($socket, 20);

    try {
        if (pu_smtp_response($socket) !== 220
            || !pu_smtp_command($socket, 'EHLO bobsome1.com', [250])
            || !pu_smtp_command($socket, 'AUTH LOGIN', [334])
            || !pu_smtp_command($socket, base64_encode($username), [334])
            || !pu_smtp_command($socket, base64_encode($password), [235])
            || !pu_smtp_command($socket, 'MAIL FROM:<' . $from . '>', [250])
            || !pu_smtp_command($socket, 'RCPT TO:<' . $email . '>', [250, 251])
            || !pu_smtp_command($socket, 'DATA', [354])) return 'failed';

        $safeSubject = str_replace(["\r", "\n"], '', $subject);
        $normalizedBody = str_replace(["\r\n", "\r"], "\n", wordwrap($body, 78));
        $normalizedBody = preg_replace('/^\./m', '..', $normalizedBody) ?? $normalizedBody;
        $message = implode("\r\n", [
            'Date: ' . date(DATE_RFC2822),
            'From: Robert Hayes - Project Unveiled <' . $from . '>',
            'Reply-To: ' . $from,
            'To: <' . $email . '>',
            'Subject: ' . $safeSubject,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            '',
            str_replace("\n", "\r\n", $normalizedBody)
        ]);
        $message .= "\r\n.\r\n";
        if (@fwrite($socket, $message) !== strlen($message)) return 'unknown';
        $response = pu_smtp_response($socket);
        if ($response === 250) return 'accepted';
        return $response >= 400 && $response < 600 ? 'failed' : 'unknown';
    } finally {
        fclose($socket);
    }
}

function pu_journey_mail(string $email, string $subject, string $body, bool $requireAddress = true): string
{
    $address = pu_journey_mailing_address();
    if ($requireAddress && $address === '') return 'failed';
    if (function_exists('mb_encode_mimeheader')) {
        $subject = mb_encode_mimeheader($subject, 'UTF-8');
    }
    return pu_smtp_mail($email, $subject, $body);
}

function pu_journey_footer(string $unsubscribeToken): string
{
    $address = pu_journey_mailing_address();
    $unsubscribe = 'https://bobsome1.com/book/unsubscribe.php?token=' . rawurlencode($unsubscribeToken);
    return "\n\n---\nProject Unveiled\n{$address}\nhttps://bobsome1.com\n\nYou requested this email at bobsome1.com.\nUnsubscribe: {$unsubscribe}\n";
}
