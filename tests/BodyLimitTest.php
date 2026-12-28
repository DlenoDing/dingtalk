<?php

declare(strict_types=1);

namespace Dleno\DingTalk\Test;

use Dleno\DingTalk\Robot;
use PHPUnit\Framework\TestCase;

/** 钉钉请求体上限 20000 字节（实测超出返回 460101）：超长正文截断，保留末段并注明；未超出的原样发送。 */
class BodyLimitTest extends TestCase
{
    public function testLongContentIsCutKeepingTheTail(): void
    {
        $robot = new class extends Robot {
            public function __construct()
            {
            }
        };
        $build = new \ReflectionMethod(Robot::class, 'buildMessage');
        $long = '## 标题' . "\n\n> " . str_repeat("中文内容\"引号\"\n> ", 3000) . "\n\n<font color=#888888>追踪 trace-1</font>";
        $msg = $build->invoke($robot, '标题', 'markdown', $long);
        $json = json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $this->assertLessThanOrEqual(Robot::MAX_BODY_BYTES, strlen($json));
        $this->assertStringStartsWith('## 标题', $msg['markdown']['text']);
        $this->assertStringEndsWith(Robot::TRUNCATED_NOTE . "\n\n<font color=#888888>追踪 trace-1</font>", $msg['markdown']['text']);
        $this->assertTrue(mb_check_encoding($msg['markdown']['text'], 'UTF-8'));
        // 大量需转义的字符（换行、引号）：不多截，正文仍接近上限。
        $quoted = $build->invoke($robot, 't', 'text', str_repeat("\"x\"\n", 20000));
        $size = strlen(json_encode($quoted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->assertLessThanOrEqual(Robot::MAX_BODY_BYTES, $size);
        $this->assertGreaterThan(Robot::MAX_BODY_BYTES - 1000, $size);
        $at = ['atUserIds' => array_fill(0, 80, 'example-user-12345678')];
        $mentioned = $build->invoke($robot, 't', 'text', str_repeat('x', 18800), $at);
        $this->assertSame($at, $mentioned['at']);
        $this->assertLessThanOrEqual(Robot::MAX_BODY_BYTES, strlen(json_encode($mentioned, JSON_UNESCAPED_UNICODE)));
        // 非法 UTF-8 不使整条消息编码失败。
        $bad = $build->invoke($robot, 't', 'text', "ok \xff end");
        $this->assertNotSame('', (new \ReflectionMethod(Robot::class, 'toJson'))->invoke($robot, $bad));
        $short = $build->invoke($robot, 't', 'text', '正文');
        $this->assertSame('正文', $short['text']['content']);
    }
}
