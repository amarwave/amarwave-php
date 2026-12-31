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

    public function testSignsUser(): void
    {
        $this->assertSame(
            ['auth' => 'test-key:ed3fae321a2d967c2a12a36e18839ca46ef2126617d0ccd8e2637f9803fcd72c', 'user_data' => '{"id":"7"}'],
            $this->client->authenticateUser('123.456', ['id' => 7]),
        );
    }

    public function testAllowsACall(): void
    {
        $signed = $this->client->authorizeCall(['to' => [8, 'সারা'], 'video' => true, 'call_id' => 'c1', 'user_id' => 'admin'], '7');

        $this->assertSame('test-key:' . hash_hmac('sha256', 'call|' . $signed['call'], 'test-secret'), $signed['auth']);
        $this->assertSame(0, preg_match('/[^A-Za-z0-9_-]/', $signed['call']));
        $order = json_decode((string) base64_decode(strtr($signed['call'], '-_', '+/')), true);
        $this->assertTrue(abs(time() - $order['time']) <= 2);
        unset($order['time']);
        $this->assertSame(['user_id' => '7', 'to' => ['8', 'সারা'], 'video' => true, 'call_id' => 'c1'], $order);
    }

    public function testRefusesWrongCalls(): void
    {
        foreach ([[[], '7'], [['to' => []], '7'], [['to' => 'x'], '7'], [['to' => [['x']]], '7'], [['to' => ['']], '7'],
            [['to' => array_fill(0, 50, 'x')], '7'], [['to' => ['8']], ''], [['to' => [str_repeat('x', 165)]], '7']] as $i => $wrong) {
            try {
                $this->client->authorizeCall($wrong[0], $wrong[1]);
            } catch (AmarWaveException $e) {
                continue;
            }
            $this->fail("signed wrong call {$i}");
        }
        $this->assertTrue(true);
    }

    /** @dataProvider unsafe */
    public function testRefusesToSignUnsafeValues(callable $sign): void
    {
        $this->expectException(AmarWaveException::class);
        $sign($this->client);
    }

    /** @return array<string, array{callable}> */
    public static function unsafe(): array
    {
        return [
            'user without id'     => [fn (AmarWave $c) => $c->authenticateUser('1.2', ['name' => 'Ali'])],
            'socket ID, user'     => [fn (AmarWave $c) => $c->authenticateUser('1.2:presence-x', ['id' => '7'])],
            'socket ID, private'  => [fn (AmarWave $c) => $c->authenticate('1.2::user::{"id":"1","x":"', 'private-x"}')],
            'channel, private'    => [fn (AmarWave $c) => $c->authenticate('1.2', ':user::{"id":"1"}')],
            'socket ID, presence' => [fn (AmarWave $c) => $c->authenticatePresence('1.2:x', 'presence-x', ['user_id' => '7'])],
        ];
    }

    public function testExceptionKeepsServerReply(): void
    {
        $e = new AmarWaveException('failed', 401, '{"error":"bad key"}');

        $this->assertSame(401, $e->getStatusCode());
        $this->assertSame('{"error":"bad key"}', $e->getResponseBody());
    }
}
