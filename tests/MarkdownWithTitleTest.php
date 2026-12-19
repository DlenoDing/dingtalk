<?php

declare(strict_types=1);

namespace Dleno\DingTalk\Test;

use Dleno\DingTalk\Robot;
use PHPUnit\Framework\TestCase;

/**
 * markdownWithTitle：标题原样作为消息标题，正文原样发送并在末尾附请求追踪号；同一标题与正文去重。
 */
class MarkdownWithTitleTest extends TestCase
{
    public function testTitleBodyAndTraceFooter(): void
    {
        $robot = new class extends Robot {
            public array $sent = [];
            public function __construct()
            {
            }
            protected function checkFrequencyMsg($msg)
            {
                return true;
            }
            protected function getTraceId(): string
            {
                return 'trace-1';
            }
            protected function sendMessage(array $msg)
            {
                $this->sent[] = $msg;
                return true;
            }
        };
        $this->assertTrue($robot->markdownWithTitle('收到争议 paypal 99.99 USD', "### 标题\n- 行"));
        $this->assertSame('markdown', $robot->sent[0]['msgtype']);
        $this->assertSame('收到争议 paypal 99.99 USD', $robot->sent[0]['markdown']['title']);
        $this->assertSame("### 标题\n- 行" . PHP_EOL . PHP_EOL . '<font color=#888888>追踪 trace-1</font>', $robot->sent[0]['markdown']['text']);
    }

    /** $wait 同步发送，返回值为实际发送结果（这里由 sendMessageAndWait 给出）。 */
    public function testWaitReturnsTheSendResult(): void
    {
        $robot = new class extends Robot {
            public array $waited = [];
            public bool $result = false;
            public function __construct()
            {
            }
            protected function checkFrequencyMsg($msg)
            {
                return true;
            }
            protected function getTraceId(): string
            {
                return 'trace-1';
            }
            protected function formatNotice(string $notice, $data = [])
            {
                return 'formatted:' . $notice;
            }
            protected function sendMessage(array $msg)
            {
                throw new \LogicException('async path must not be used');
            }
            protected function sendMessageAndWait(array $msg): bool
            {
                $this->waited[] = $msg;
                return $this->result;
            }
        };
        $this->assertFalse($robot->markdownWithTitle('t', 'b', [], true), 'Failed send is reported');
        $robot->result = true;
        $this->assertTrue($robot->markdownWithTitle('t', 'b', [], true));
        $this->assertTrue($robot->notice('n', [], [], true));
        $this->assertSame(['通知：n', 'formatted:n'], [$robot->waited[2]['markdown']['title'], $robot->waited[2]['markdown']['text']]);
    }

    public function testDuplicateIsSkipped(): void
    {
        $robot = new class extends Robot {
            public array $sent = [];
            public function __construct()
            {
            }
            protected function checkFrequencyMsg($msg)
            {
                return false;
            }
            protected function sendMessage(array $msg)
            {
                $this->sent[] = $msg;
                return true;
            }
        };
        $this->assertFalse($robot->markdownWithTitle('t', 'b'));
        $this->assertSame([], $robot->sent);
    }
}
