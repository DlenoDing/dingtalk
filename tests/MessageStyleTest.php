<?php

declare(strict_types=1);

namespace Dleno\DingTalk\Test;

use Dleno\DingTalk\Robot;
use PHPUnit\Framework\TestCase;

/**
 * 排版与屏蔽自动附加内容：通知、异常的标题为内容摘要；内容在前、请求信息在后，追踪与时间为末尾灰色一行；$hide 中的项不附加。
 */
class MessageStyleTest extends TestCase
{
    private function robot(): Robot
    {
        return new class extends Robot {
            public array $sent = [];
            public function __construct()
            {
                (new \ReflectionProperty(Robot::class, 'name'))->setValue($this, '核心告警');
            }
            protected function checkFrequencyMsg($msg)
            {
                return true;
            }
            protected function getTraceId(): string
            {
                return 'trace-1';
            }
            protected function appLabel(): string
            {
                return 'app(核心告警) · prod';
            }
            protected function requestContext(array $hide = []): array
            {
                return in_array(Robot::EXTRA_HOST, $hide, true) ? [] : ['主机地址' => '10.0.0.1(LOCAL)'];
            }
            protected function sendMessage(array $msg)
            {
                $this->sent[] = $msg;
                return true;
            }
        };
    }

    public function testNoticeStyleAndContext(): void
    {
        $robot = $this->robot();
        $robot->notice('退款失败，请人工核对', ['order' => 'A1', 'amount' => 199, 'meta' => ['a' => 1]]);
        $msg = $robot->sent[0]['markdown'];
        $this->assertSame('通知：退款失败，请人工核对', $msg['title']);
        $g = static fn ($t) => '<font color=#888888>' . $t . '</font>';
        $this->assertStringStartsWith("## <font color=#1A73E8>通知消息</font>\n\n" . $g('app(核心告警) · prod')
            . "\n\n---\n\n**退款失败，请人工核对**\n\n---\n\n**数据**  \n" . $g('order') . "　A1  \n" . $g('amount') . "　199  \n" . $g('meta') . "　{\"a\":1}"
            . "\n\n---\n\n**请求**  \n" . $g('主机') . "　10.0.0.1(LOCAL)\n\n<font color=#888888>", $msg['text']);
        $this->assertMatchesRegularExpression('/\n\n<font color=#888888>\d{4}-\d\d-\d\d \d\d:\d\d:\d\d · 追踪 trace-1<\/font>$/', $msg['text']);

        // 只屏蔽指定的项：主机与请求追踪不附加，时间仍附加。
        $robot->notice('退款失败，请人工核对', [], [], false, [Robot::EXTRA_HOST, Robot::EXTRA_TRACE]);
        $partial = $robot->sent[1]['markdown']['text'];
        $this->assertStringNotContainsString('主机', $partial);
        $this->assertStringNotContainsString('追踪', $partial);
        $this->assertMatchesRegularExpression('/\*\*\n\n<font color=#888888>\d{4}-\d\d-\d\d \d\d:\d\d:\d\d<\/font>$/', $partial);
        // 全部屏蔽：只剩标题与消息内容。
        $robot->notice('退款失败，请人工核对', [], [], false, [Robot::EXTRA_APP, Robot::EXTRA_HOST, Robot::EXTRA_TRACE, Robot::EXTRA_TIME]);
        $this->assertSame("## <font color=#1A73E8>通知消息</font>\n\n---\n\n**退款失败，请人工核对**", $robot->sent[2]['markdown']['text']);
    }

    public function testExceptionStyleAndContext(): void
    {
        $robot = $this->robot();
        $robot->exception(new \RuntimeException('Order 1 failed'));
        $msg = $robot->sent[0]['markdown'];
        $this->assertSame('异常：Order 1 failed', $msg['title']);
        $this->assertMatchesRegularExpression('/^## <font color=#D93025>异常消息<\/font>\n\n<font color=#888888>app\(核心告警\) · prod<\/font>\n\n---\n\n\*\*Order 1 failed\*\*\n\n<font color=#888888>RuntimeException · \S+MessageStyleTest\.php:\d+<\/font>\n\n---\n\n\*\*请求\*\*  \n<font color=#888888>主机<\/font>　10\.0\.0\.1\(LOCAL\)\n\n---\n\n\*\*堆栈\*\*  \n#0 /', $msg['text']);
        // 前 5 帧完整保留，之后连续的 vendor 调用折叠为一行。
        $this->assertSame(5, preg_match_all('/^#\d+ \S*vendor\//m', $msg['text']));
        $this->assertMatchesRegularExpression('/  \n<font color=#888888>… \d+ 层 vendor 调用<\/font>  \n#\d+ \{main\}\n\n<font color=#888888>[^<]+ · 追踪 trace-1<\/font>$/', $msg['text']);

        $robot->exception(new \RuntimeException('Order 2 failed'), [], [], false, [Robot::EXTRA_HOST, Robot::EXTRA_TRACE]);
        $text = $robot->sent[1]['markdown']['text'];
        $this->assertStringNotContainsString('主机', $text);
        $this->assertStringNotContainsString('追踪', $text);
        $this->assertStringContainsString('**堆栈**', $text, 'Stack is not an extra');
    }

    public function testStackIsCapped(): void
    {
        $robot = $this->robot();
        $format = new \ReflectionMethod(Robot::class, 'stackList');
        $trace = implode("\n", array_map(static fn ($i) => "#{$i} /app/Foo.php({$i}): Foo->bar()", range(0, 19)));
        $list = $format->invoke($robot, $trace);
        $this->assertSame(Robot::STACK_LINES + 1, substr_count($list, "  \n") + 1);
        $this->assertStringEndsWith('<font color=#888888>… 另有 5 行</font>', $list);
        $this->assertStringStartsWith("#0 app/Foo.php(0): Foo->bar()  \n#1 app/Foo.php(1)", $list);
    }

    public function testMarkdownAndTextFooters(): void
    {
        $robot = $this->robot();
        $robot->markdown("### <font color=#D93025>🚨 余额不足</font>\n\n**正文**");
        $robot->markdown('**正文**', [], false, [Robot::EXTRA_TRACE]);
        $robot->text('正文');
        $robot->text('正文', [], false, [Robot::EXTRA_TRACE]);
        $this->assertSame(['🚨 余额不足', "### <font color=#D93025>🚨 余额不足</font>\n\n**正文**\n\n<font color=#888888>追踪 trace-1</font>"], array_values($robot->sent[0]['markdown']));
        $this->assertSame(['正文', '**正文**'], array_values($robot->sent[1]['markdown']));
        $this->assertSame("正文\n\n请求追踪：trace-1", $robot->sent[2]['text']['content']);
        $this->assertSame('正文', $robot->sent[3]['text']['content']);
    }
}
