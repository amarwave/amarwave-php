<?php

declare(strict_types=1);

namespace AmarWave\Tests;

use AmarWave\AmarWave;
use AmarWave\AmarWaveException;
use PHPUnit\Framework\TestCase;

class AmarWaveTest extends TestCase
{
    private AmarWave $client;

    protected function setUp(): void
    {
        $this->client = new AmarWave('test-key', 'test-secret');
    }

    public function testSignsPrivateChannel(): void
    {
        $this->assertSame(
            'test-key:3bc65d5cd0a0506fdf791b8ac17654fcca6e5d98675585bcd4744a165f51146b',
            $this->client->authenticate('123.456', 'private-chat'),
        );
    }

    public function testSignsPresenceChannel(): void
    {
        $this->assertSame(
            [
                'auth'         => 'test-key:8f2de75fd5ae8de7f31b9cccec25a698f321c23979876e8e396b32dc460ad6d4',
                'channel_data' => '{"user_id":"7"}',
            ],
            $this->client->authenticatePresence('123.456', 'presence-room', ['user_id' => '7']),
        );
    }

    public function testExceptionKeepsServerReply(): void
    {
        $e = new AmarWaveException('failed', 401, '{"error":"bad key"}');

        $this->assertSame(401, $e->getStatusCode());
        $this->assertSame('{"error":"bad key"}', $e->getResponseBody());
    }
}
