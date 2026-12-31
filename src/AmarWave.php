<?php

declare(strict_types=1);

namespace AmarWave;

/**
 * AmarWave PHP Client.
 *
 * Works in any PHP environment — raw PHP, Symfony, or any other framework.
 *
 * Usage:
 *   $aw = new AmarWave\AmarWave(appKey: 'key', appSecret: 'secret');
 *   $aw->trigger('channel', 'event', ['key' => 'value']);
 */
class AmarWave
{
    private readonly string $resolvedBaseUrl;

    /** @var array<string, string> */
    private static array $clusterApis = [
        'default' => 'https://amarwave.com',
        'local'   => 'http://localhost:8000',
        'eu'      => 'https://amarwave.com',
        'us'      => 'https://amarwave.com',
        'ap1'     => 'https://amarwave.com',
        'ap2'     => 'https://amarwave.com',
    ];

    public function __construct(
        private readonly string $appKey,
        private readonly string $appSecret,
        private readonly string $cluster = 'default',
        private readonly int $timeout = 10,
    ) {
        $this->resolvedBaseUrl = self::$clusterApis[$cluster] ?? 'https://amarwave.com';
    }

    // -------------------------------------------------------------------------
    // Event Triggering
    // -------------------------------------------------------------------------

    /**
     * Trigger a single event on a channel.
     *
     * @param  mixed $data  Array or scalar payload.
     * @return array        API response.
     *
     * @throws AmarWaveException
     */
    public function trigger(string $channel, string $event, mixed $data = null): array
    {
        $body = json_encode([
            'app_key'    => $this->appKey,
            'app_secret' => $this->appSecret,
            'channel'    => $channel,
            'name'       => $event,
            'data'       => $data,
        ], JSON_THROW_ON_ERROR);

        return $this->post('/api/v1/trigger', $body);
    }

    /**
     * Trigger multiple events in a single request.
     *
     * @param  array<int, array{channel: string, event: string, data: mixed}> $events
     * @return array  API response.
     *
     * @throws AmarWaveException
     */
    public function triggerBatch(array $events): array
    {
        $batch = array_map(static function (array $e): array {
            return [
                'channel' => $e['channel'],
                'name'    => $e['event'],
                'data'    => $e['data'] ?? null,
            ];
        }, $events);

        $body = json_encode([
            'app_key'    => $this->appKey,
            'app_secret' => $this->appSecret,
            'events'     => $batch,
        ], JSON_THROW_ON_ERROR);

        return $this->post('/api/v1/trigger/batch', $body);
    }

    // -------------------------------------------------------------------------
    // Channel Authentication
    // -------------------------------------------------------------------------

    /**
     * Generate an auth token for a private channel.
     *
     * @return string  "{appKey}:{HMAC-SHA256 signature}"
     */
    public function authenticate(string $socketId, string $channel): string
    {
        $this->checkSigned($socketId, $channel);
        $signature = hash_hmac('sha256', "{$socketId}:{$channel}", $this->appSecret);

        return "{$this->appKey}:{$signature}";
    }

    /**
     * Generate an auth token for a presence channel.
     *
     * @param  array<string, mixed> $channelData  Must contain 'user_id'; optionally 'user_info'.
     * @return array{auth: string, channel_data: string}
     *
     * @throws AmarWaveException
     */
    public function authenticatePresence(string $socketId, string $channel, array $channelData): array
    {
        $this->checkSigned($socketId, $channel);
        $channelDataJson = json_encode($channelData, JSON_THROW_ON_ERROR);
        $signature       = hash_hmac('sha256', "{$socketId}:{$channel}:{$channelDataJson}", $this->appSecret);

        return [
            'auth'         => "{$this->appKey}:{$signature}",
            'channel_data' => $channelDataJson,
        ];
    }

    // -------------------------------------------------------------------------
    // Users
    // -------------------------------------------------------------------------

    /**
     * Send an event to every device on which a user is signed in.
     *
     * @param  mixed $data
     * @return array
     *
     * @throws AmarWaveException
     */
    public function sendToUser(string $userId, string $event, mixed $data = null): array
    {
        return $this->trigger('#server-to-user-' . $userId, $event, $data);
    }

    /**
     * Close every connection on which a user is signed in. The user can connect
     * again, unless your server refuses the next sign-in.
     *
     * @return array
     *
     * @throws AmarWaveException
     */
    public function disconnectUser(string $userId): array
    {
        return $this->post('/api/v1/users/disconnect', json_encode([
            'app_key'    => $this->appKey,
            'app_secret' => $this->appSecret,
            'user_id'    => $userId,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The answer to a sign-in from an app or browser. Take the user from your
     * own login, never from the request.
     *
     * @param  array<string, mixed> $user  Must contain 'id'; the rest is up to you.
     * @return array{auth: string, user_data: string}
     *
     * @throws AmarWaveException
     */
    public function authenticateUser(string $socketId, array $user): array
    {
        $this->checkSigned($socketId, '');
        $user['id'] = (string) ($user['id'] ?? '');

        if ($user['id'] === '' || strlen($user['id']) > 164) {
            throw new AmarWaveException('The user needs an id of 1 to 164 characters');
        }

        $userData  = json_encode($user, JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', "{$socketId}::user::{$userData}", $this->appSecret);

        return ['auth' => "{$this->appKey}:{$signature}", 'user_data' => $userData];
    }

    /**
     * Allow a user to call others with `amarwave-js/calls`. Take the user from your
     * own login, never from the request, and check first whether this user may
     * call everybody in 'to'.
     *
     * @param  array<string, mixed> $request  What the browser sent: 'to', 'video' and 'call_id'.
     * @return array{auth: string, call: string}
     *
     * @throws AmarWaveException
     */
    public function authorizeCall(array $request, string $userId): array
    {
        $to = is_array($request['to'] ?? null) ? array_values($request['to']) : [];

        if (count($to) < 1 || count($to) > 49) {
            throw new AmarWaveException('to must have 1 to 49 user IDs');
        }

        foreach (array_merge([$userId], $to) as $id) {
            if ((! is_string($id) && ! is_int($id)) || $id === '' || strlen((string) $id) > 164) {
                throw new AmarWaveException('A user ID must have 1 to 164 characters');
            }
        }

        $callId = $request['call_id'] ?? '';
        $order  = json_encode([
            'user_id' => $userId,
            'to'      => array_map('strval', $to),
            'video'   => ($request['video'] ?? false) === true,
            'call_id' => is_string($callId) ? $callId : '',
            'time'    => time(),
        ], JSON_THROW_ON_ERROR);

        // As base64url it never contains a ":", so it can never pass as the signature of a channel.
        $call      = rtrim(strtr(base64_encode($order), '+/', '-_'), '=');
        $signature = hash_hmac('sha256', 'call|' . $call, $this->appSecret);

        return ['auth' => "{$this->appKey}:{$signature}", 'call' => $call];
    }

    /**
     * The browser sends the socket ID and the channel name. With a ":" in the
     * wrong place they could change what is signed.
     *
     * @throws AmarWaveException
     */
    private function checkSigned(string $socketId, string $channel): void
    {
        if (strpos($socketId, ':') !== false || strpos($channel, ':') === 0) {
            throw new AmarWaveException('Invalid socket ID or channel name');
        }
    }

    // -------------------------------------------------------------------------
    // HTTP
    // -------------------------------------------------------------------------

    /**
     * @throws AmarWaveException
     */
    private function post(string $path, string $body): array
    {
        $url  = $this->resolvedBaseUrl . $path;
        $opts = [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Content-Length: ' . strlen($body),
                'Authorization: ' . $this->buildAuthHeader('POST', $path, $body),
            ],
        ];

        if (str_starts_with($url, 'https')) {
            $opts[CURLOPT_SSL_VERIFYPEER] = true;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, $opts);

        $response   = curl_exec($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError  = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            throw new AmarWaveException("Connection error: {$curlError}");
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            throw new AmarWaveException(
                "AmarWave API returned HTTP {$statusCode}",
                $statusCode,
                (string) $response,
            );
        }

        $decoded = json_decode((string) $response, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Build an HMAC-signed Authorization header value.
     */
    private function buildAuthHeader(string $method, string $path, string $body): string
    {
        $timestamp    = (string) time();
        $bodyMd5      = md5($body);
        $stringToSign = implode("\n", [$method, $path, $timestamp, $bodyMd5]);
        $signature    = hash_hmac('sha256', $stringToSign, $this->appSecret);

        return "AmarWave key={$this->appKey}, ts={$timestamp}, md5={$bodyMd5}, sig={$signature}";
    }
}
