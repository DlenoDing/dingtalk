<?php

declare(strict_types=1);

namespace Dleno\DingTalk\Test;

use Dleno\DingTalk\Robot;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * 发送失败不能把异常抛出发送协程，日志不能带出含 access_token 的地址；全部限流时重发有上限。
 */
class SendFailureTest extends TestCase
{
    private function robot(array $responses, array $config = ['token' => 'tok-SECRET-123', 'secret' => 'sec']): array
    {
        $logger = new class extends AbstractLogger {
            public array $lines = [];
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = (string) $message;
            }
        };
        $robot = new class($config) extends Robot {
            public function __construct(private array $cfg)
            {
            }
            protected function getConfig()
            {
                return $this->cfg;
            }
        };
        $set = fn (string $k, $v) => (new \ReflectionProperty(Robot::class, $k))->setValue($robot, $v);
        $set('logger', $logger);
        $set('client', new Client(['handler' => HandlerStack::create(new MockHandler($responses))]));
        return [$robot, $logger];
    }

    private function send(Robot $robot, int $attempt = 0): void
    {
        $msg = ['msgtype' => 'text', 'text' => ['content' => 'mobile=13800000000 card=6222000000000000']];
        (new \ReflectionMethod(Robot::class, '__sendMessage'))->invoke($robot, $msg, $attempt);
    }

    public function testTransportErrorsAreLoggedWithoutUrl(): void
    {
        $req = new Request('POST', 'https://oapi.dingtalk.com/robot/send?access_token=tok-SECRET-123');
        [$robot, $logger] = $this->robot([
            new ConnectException('cURL error 28 for https://oapi.dingtalk.com/robot/send?access_token=tok-SECRET-123', $req),
            RequestException::create($req, new Response(502)),
        ]);
        $this->send($robot);
        $this->send($robot);
        $all = implode("\n", $logger->lines);
        $this->assertStringContainsString('DingTalk Send Error: GuzzleHttp\Exception\ConnectException status=0', $all);
        $this->assertStringContainsString('status=502', $all);
        $this->assertStringNotContainsString('tok-SECRET-123', $all);
        $this->assertStringNotContainsString('13800000000', $all, '发送失败不记消息正文');
    }

    public function testBusinessErrorIsStillLogged(): void
    {
        [$robot, $logger] = $this->robot([new Response(200, [], '{"errcode":310000,"errmsg":"sign not match"}')]);
        $this->send($robot);
        $this->assertStringContainsString('DingTalk Send Fail:', $logger->lines[0]);
    }

    /** 同步发送（$wait）返回钉钉的实际结果：errcode 0 才为 true；网络错误、业务错误、全部限流为 false，全部限流时不排队重发。 */
    public function testWaitReturnsTheActualResult(): void
    {
        $req = new Request('POST', 'https://oapi.dingtalk.com/robot/send');
        [$robot] = $this->robot([new Response(200, [], '{"errcode":0,"errmsg":"ok"}'), new Response(200, [], '{"errcode":310000,"errmsg":"sign not match"}'),
            new ConnectException('timeout', $req)]);
        $send = new \ReflectionMethod(Robot::class, '__sendMessage');
        $msg = ['msgtype' => 'text', 'text' => ['content' => 'x']];
        $this->assertTrue($send->invoke($robot, $msg, 0, true));
        $this->assertFalse($send->invoke($robot, $msg, 0, true));
        $this->assertFalse($send->invoke($robot, $msg, 0, true));
        [$busy, $logger] = $this->robot([], []);
        $this->assertFalse($send->invoke($busy, $msg, 0, true));
        $this->assertSame(['DingTalk Send Skipped: all robots are rate limited'], $logger->lines);
    }

    public function testBusyRetriesAreCapped(): void
    {
        [$robot, $logger] = $this->robot([], []);
        (new \ReflectionProperty(Robot::class, 'busyRetries'))->setValue($robot, 3);
        $this->send($robot, 3); //已重发 3 次仍无可用机器人：直接丢弃，不再排队
        $this->assertStringContainsString('DingTalk Send Dropped', $logger->lines[0]);
        $this->assertStringNotContainsString('13800000000', implode("\n", $logger->lines), '丢弃时不记消息正文');
    }
}
