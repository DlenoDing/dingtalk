<?php

declare(strict_types=1);

namespace Dleno\DingTalk\Test;

use Dleno\DingTalk\Robot;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * 钉钉返回“发送太快”（130101）时该机器人停用 10 分钟并换其他机器人重发；同步发送失败时释放去重占位。
 */
class RobotRateLimitTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (['robotBlockedUntil', 'frequencyMsgTime'] as $k) {
            (new \ReflectionProperty(Robot::class, $k))->setValue(null, []);
        }
    }

    private function robot(array $responses, array $tokens): Robot
    {
        $robot = new class extends Robot {
            public array $posted = [];
            public function __construct()
            {
            }
            protected function checkFrequencyRobot($robot)
            {
                return true;
            }
            protected function frequencyRedis()
            {
                throw new \RuntimeException('no redis in unit test');
            }
        };
        $stack   = HandlerStack::create(new MockHandler($responses));
        $stack->push(\GuzzleHttp\Middleware::history($robot->posted));
        $set = fn (string $k, $v) => (new \ReflectionProperty(Robot::class, $k))->setValue($robot, $v);
        $set('logger', new NullLogger());
        $set('client', new Client(['handler' => $stack]));
        $set('configs', array_map(static fn ($t) => ['token' => $t, 'secret' => 's'], $tokens));
        $set('enable', true);
        $set('configName', 'unit');
        $set('frequencyMsg', 60);
        return $robot;
    }

    public function testTooFastSwitchesToAnotherRobotAndBlocksTheFirst(): void
    {
        $robot = $this->robot([
            new Response(200, [], '{"errcode":130101,"errmsg":"send too fast"}'),
            new Response(200, [], '{"errcode":0,"errmsg":"ok"}'),
            new Response(200, [], '{"errcode":0,"errmsg":"ok"}'),
        ], ['tok-a', 'tok-b']);
        $send = new \ReflectionMethod(Robot::class, '__sendMessage');
        $msg  = ['msgtype' => 'text', 'text' => ['content' => 'x']];
        $this->assertTrue($send->invoke($robot, $msg, 0, true));
        $first  = (string)$robot->posted[0]['request']->getUri();
        $second = (string)$robot->posted[1]['request']->getUri();
        $this->assertNotSame(str_contains($first, 'tok-a'), str_contains($second, 'tok-a'), 'Retried on the other robot');
        $blocked = str_contains($first, 'tok-a') ? 'tok-a' : 'tok-b';
        // 被限流的机器人 10 分钟内不再使用。
        $this->assertTrue($send->invoke($robot, $msg, 0, true));
        $this->assertStringNotContainsString($blocked, (string)$robot->posted[2]['request']->getUri());
    }

    public function testTooFastOnEveryRobotFailsWithoutLooping(): void
    {
        $robot = $this->robot([
            new Response(200, [], '{"errcode":130101,"errmsg":"send too fast"}'),
            new Response(200, [], '{"errcode":130101,"errmsg":"send too fast"}'),
        ], ['tok-a', 'tok-b']);
        $send = new \ReflectionMethod(Robot::class, '__sendMessage');
        $this->assertFalse($send->invoke($robot, ['msgtype' => 'text', 'text' => ['content' => 'x']], 0, true));
        $this->assertCount(2, $robot->posted);
    }

    public function testFailedWaitReleasesTheDedupSoTheCallerCanRetry(): void
    {
        $robot = $this->robot([
            new Response(200, [], '{"errcode":310000,"errmsg":"sign not match"}'),
            new Response(200, [], '{"errcode":0,"errmsg":"ok"}'),
        ], ['tok-a']);
        $this->assertFalse($robot->notice('退款失败', [], [], true));
        $this->assertTrue($robot->notice('退款失败', [], [], true), 'Not blocked by the dedup of the failed send');
        $this->assertFalse($robot->notice('退款失败', [], [], true), 'A delivered message is still deduped');
        $this->assertCount(2, $robot->posted);
    }
}
