<?php

namespace Dleno\DingTalk;

use Dleno\CommonCore\Tools\Client;
use Dleno\CommonCore\Tools\Server;
use GuzzleHttp\Client as HttpClient;
use Hyperf\Context\Context;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\HttpServer\Contract\RequestInterface;
use Hyperf\Redis\RedisFactory;
use Hyperf\Context\ApplicationContext;
use Hyperf\Coroutine\Coroutine;
use Hyperf\WebSocketServer\Context as WsContext;
use Psr\Http\Message\ServerRequestInterface;

use function Hyperf\Config\config;
use function Hyperf\Coroutine\go;
use function Hyperf\Coroutine\run;
use function Hyperf\Support\make;

/**
 * Class Robot
 * @package Dleno\DingTalk
 */
class Robot
{
    //相同消息频率限制
    const FREQUENCY_MSG_CACHE_KEY = 'DING_TALK:FREQUENCY:MSG:';
    //同机器人频率限制
    const FREQUENCY_ROBOT_CACHE_KEY = 'DING_TALK:FREQUENCY:ROBOT:';

    const MSG_TYPE_NOTICE    = 1;
    const MSG_TYPE_EXCEPTION = 2;

    /** 可屏蔽的自动附加内容（各发送方法的 $hide 参数）：应用与环境、主机地址、请求地址、请求 IP、请求头、请求参数、请求追踪、消息或异常时间。 */
    const EXTRA_APP     = 'app';
    const EXTRA_HOST    = 'host';
    const EXTRA_URL     = 'url';
    const EXTRA_IP      = 'ip';
    const EXTRA_HEADERS = 'headers';
    const EXTRA_PARAMS  = 'params';
    const EXTRA_TRACE   = 'trace';
    const EXTRA_TIME    = 'time';

    /** 排在页脚、以灰色小字显示的项。 */
    const FOOTER_KEYS = ['请求追踪', '消息时间', '异常时间'];

    /** 合并到“请求”一节的项及其显示名。 */
    const REQUEST_KEYS = ['主机地址' => '主机', '请求地址' => '地址', '请求IP' => 'IP'];

    /** 各项的显示名（未列出的按原名显示）。 */
    const FIELD_LABELS = ['数据内容' => '数据', '请求头部' => '请求头', '请求参数' => '请求参数', '堆栈信息' => '堆栈'];

    /** 堆栈前几帧始终完整显示。 */
    const STACK_KEEP = 5;

    /** 堆栈最多显示的行数（前 STACK_KEEP 帧之后，连续的 vendor 调用折叠为一行）。 */
    const STACK_LINES = 15;

    /** 钉钉 Markdown 的行内换行（行尾两个空格）与分隔线。 */
    const BR = '  ' . PHP_EOL;
    const HR = PHP_EOL . PHP_EOL . '---' . PHP_EOL . PHP_EOL;

    /** 钉钉请求体上限 20000 字节（超出返回 460101），留出余量。 */
    const MAX_BODY_BYTES = 19000;

    /** 正文超出上限被截断时的说明。 */
    const TRUNCATED_NOTE = '…（内容超过钉钉 20000 字节上限，已截断）';

    /** 钉钉返回“发送太快”（单个机器人每分钟超过 20 条）的错误码，此后该机器人被限流 10 分钟。 */
    const ERRCODE_TOO_FAST = 130101;

    /** 机器人被钉钉限流的秒数。 */
    const ROBOT_BLOCK_SECONDS = 600;

    //机器人被钉钉限流的标记
    const ROBOT_BLOCK_CACHE_KEY = 'DING_TALK:BLOCK:ROBOT:';

    //进程内记录的机器人限流截止时间(unix 秒):token => until
    protected static $robotBlockedUntil = [];

    //异常消息去重方式：按异常消息原文（默认，兼容旧行为）
    const EXCEPTION_DEDUP_MESSAGE = 'message';
    //异常消息去重方式：按异常指纹（异常类 + code + 出错位置 + 去除变量后的消息）
    const EXCEPTION_DEDUP_FINGERPRINT = 'fingerprint';

    protected static $robots = [];

    //Redis 异常后暂停使用 Redis 的秒数,到期自动重试(避免一次抖动后整个进程永久退化为进程内限频)
    const CACHE_RETRY_SECONDS = 30;

    //机器人分钟计数:INCRBY ARGV[2] 后若无 TTL(新建或历史遗留的无 TTL 键)则设置窗口 ARGV[1] 秒;返回当前计数
    const ROBOT_FREQUENCY_LUA = <<<'LUA'
local n = redis.call('INCRBY', KEYS[1], ARGV[2])
if redis.call('TTL', KEYS[1]) < 0 then
    redis.call('EXPIRE', KEYS[1], ARGV[1])
end
return n
LUA;

    //Redis 恢复重试时间点(unix 秒);<= time() 表示可用
    protected static $cacheRetryAt = 0;

    //进程内去重记录上次清理时间(unix 秒):写入时按间隔惰性清理,不用常驻定时器
    protected static $lastPruneAt = 0;

    //惰性清理过期记录的最小间隔秒数
    const PRUNE_INTERVAL = 10;

    protected static $frequencyRunNum  = [];
    protected static $frequencyRunTime = [];
    //本进程当前窗口内已知的机器人 Redis 全局计数(影子状态)
    protected static $frequencyRunShadow = [];

    //进程内按 key 的协程互斥锁:key => ['ch' => Channel(1), 'refs' => 等待/持有者数]
    protected static $mutexes = [];

    //等待同一 key 互斥锁的最长秒数(Redis 自身有超时,此值仅防异常长时间阻塞)
    const LOCK_TIMEOUT = 5.0;

    protected static $frequencyMsgTime = [];

    /** 仅本进程放行的消息持有占位标识。 */
    private static array $frequencyMsgOwners = [];

    /**
     * @var string
     */
    protected $gateway = 'https://oapi.dingtalk.com/robot/send?access_token=%s&timestamp=%s&sign=%s';

    /**
     * 每个机器人每分钟最多发送20条消息到群里，如果超过20条，会限流10分钟。
     * @var int
     */
    protected $frequencyRobot = 20;

    /**
     * 配置名称
     * @var string
     */
    protected $configName;

    /**
     * robot配置
     * @var array
     */
    protected $configs;

    /**
     * @var \GuzzleHttp\Client
     */
    protected $client;

    /**
     * @var StdoutLoggerInterface
     */
    protected $logger;

    /**
     * 是否启用
     * @var bool
     */
    protected $enable;

    /**
     * 机器人名称
     * @var string
     */
    protected $name;

    /**
     * 相同消息发生时每多少秒上报一次
     * @var int
     */
    protected $frequencyMsg;

    /**
     * 异常消息去重方式（message|fingerprint）
     * @var string
     */
    protected $exceptionDedup = self::EXCEPTION_DEDUP_MESSAGE;

    /**
     * 所有机器人都在限流时延迟重发的最多次数
     * @var int
     */
    protected $busyRetries = 3;

    /**
     * construct
     * @param string $configName
     */
    public function __construct($configName)
    {
        $this->logger = ApplicationContext::getContainer()
                                          ->get(StdoutLoggerInterface::class);

        $this->configName     = $configName;
        $this->frequencyRobot = config('dingtalk.frequency', $this->frequencyRobot);

        $config = config('dingtalk.configs.' . $configName);
        if (empty($config)) {
            $this->logger->error(sprintf('[%s] dingtalk no config', $configName));
            $config = [
                'enable'    => false,
                'name'      => 'Robot',
                'frequency' => 0,
                'token'     => '',
                'secret'    => '',
            ];
        }
        if (!isset($config['configs'])) {
            $config['configs'][] = [
                'token'  => $config['token'],
                'secret' => $config['secret'],
            ];
            unset($config['token'], $config['secret']);
        }
        if (!($config['enable'] ?? false)) {
            $this->logger->error(sprintf('[%s] dingtalk is not enable', $configName));
        }
        foreach ($config['configs'] as $key => $val) {
            if (empty($val['token']) || empty($val['secret'])) {
                unset($config['configs'][$key]);
            }
        }
        $config['configs'] = array_values($config['configs']);
        if (empty($config['configs'])) {
            $config['enable'] = false;
        }
        $this->enable       = $config['enable'] ? true : false;
        $this->name         = $config['name'] ?? '';
        $this->frequencyMsg = $config['frequency'] ?? 60;
        //分组配置优先，其次全局配置，默认按消息原文
        $this->exceptionDedup = (string)($config['exception_dedup'] ?? config('dingtalk.exception_dedup', self::EXCEPTION_DEDUP_MESSAGE));
        $this->configs      = $config['configs'] ?? [];
        //发送超时（秒）：分组配置优先，其次全局配置；钉钉挂起时不让发送协程一直等下去
        $http               = array_replace(
            ['timeout' => 5, 'connect_timeout' => 3],
            (array) config('dingtalk.http', []),
            (array) ($config['http'] ?? [])
        );
        $this->client       = new HttpClient([
            'timeout'         => (float) $http['timeout'],
            'connect_timeout' => (float) $http['connect_timeout'],
        ]);
        //所有机器人都在限流时，延迟 60 秒重发的最多次数；超过后丢弃并记日志
        $this->busyRetries  = max(0, (int) ($config['busy_retries'] ?? config('dingtalk.busy_retries', 3)));
    }

    /**
     * @param string $configName
     * @return Robot
     */
    public static function get(?string $configName = null)
    {
        $configName = $configName ?: 'default';
        if (!isset(self::$robots[$configName])) {
            self::$robots[$configName] = make(Robot::class, ['configName' => $configName]);
        }
        return self::$robots[$configName];
    }

    /**
     * @param string $text
     * @param bool $wait 为 true 时同步发送，返回钉钉的实际结果（errcode 为 0 才为 true；网络错误、钉钉报错、全部机器人限流为 false）；默认异步发送，交出即返回 true
     * @param array $hide 要屏蔽的自动附加内容（self::EXTRA_* 常量），默认空数组即全部附加，与之前一致
     * @return bool
     */
    public function text(string $text, $at = [], bool $wait = false, array $hide = [])
    {
        $dedup = $text;
        if ($this->checkFrequencyMsg($dedup)) {
            if (!in_array(self::EXTRA_TRACE, $hide, true)) {
                $text .= PHP_EOL . PHP_EOL . '请求追踪：' . $this->getTraceId();
            }
            return $this->send('Text', 'text', $text, $at, $wait, $dedup);
        }
        return false;
    }

    /**
     * @param string $markdown
     * @param bool $wait 为 true 时同步发送，返回钉钉的实际结果（errcode 为 0 才为 true；网络错误、钉钉报错、全部机器人限流为 false）；默认异步发送，交出即返回 true
     * @param array $hide 要屏蔽的自动附加内容（self::EXTRA_* 常量），默认空数组即全部附加，与之前一致
     * @return bool
     */
    public function markdown(string $markdown, $at = [], bool $wait = false, array $hide = [])
    {
        if ($this->checkFrequencyMsg($markdown)) {
            return $this->send($this->titleOf($markdown), 'markdown', $this->withFooter($markdown, $hide), $at, $wait, $markdown);
        }
        return false;
    }

    /**
     * 带标题的 Markdown 消息：$title 为钉钉会话列表与通知预览显示的标题，$markdown 为调用方排好版的正文。同一标题与正文按 frequency 去重。
     * @param string $title
     * @param string $markdown
     * @param bool $wait 为 true 时同步发送，返回钉钉的实际结果（errcode 为 0 才为 true；网络错误、钉钉报错、全部机器人限流为 false）；默认异步发送，交出即返回 true
     * @param array $hide 要屏蔽的自动附加内容（self::EXTRA_* 常量），默认空数组即全部附加，与之前一致
     * @return bool
     */
    public function markdownWithTitle(string $title, string $markdown, $at = [], bool $wait = false, array $hide = [])
    {
        if ($this->checkFrequencyMsg($title . PHP_EOL . $markdown)) {
            return $this->send($title, 'markdown', $this->withFooter($markdown, $hide), $at, $wait, $title . PHP_EOL . $markdown);
        }
        return false;
    }

    /**
     * @param string $notice
     * @param array $data
     * @param bool $wait 为 true 时同步发送，返回钉钉的实际结果（errcode 为 0 才为 true；网络错误、钉钉报错、全部机器人限流为 false）；默认异步发送，交出即返回 true
     * @param array $hide 要屏蔽的自动附加内容（self::EXTRA_* 常量），默认空数组即全部附加，与之前一致
     * @return bool
     */
    public function notice(string $notice, $data = [], $at = [], bool $wait = false, array $hide = [])
    {
        if ($this->checkFrequencyMsg($notice)) {
            $body = $hide ? $this->formatNoticeBody($notice, $data, $hide) : $this->formatNotice($notice, $data);
            return $this->send($this->summary('通知', $notice), 'markdown', $body, $at, $wait, $notice);
        }
        return false;
    }

    /**
     * @param \Throwable $e
     * @param array $data
     * @param bool $wait 为 true 时同步发送，返回钉钉的实际结果（errcode 为 0 才为 true；网络错误、钉钉报错、全部机器人限流为 false）；默认异步发送，交出即返回 true
     * @param array $hide 要屏蔽的自动附加内容（self::EXTRA_* 常量），默认空数组即全部附加，与之前一致
     * @return bool
     */
    public function exception(\Throwable $e, $data = [], $at = [], bool $wait = false, array $hide = [])
    {
        $dedup = $this->getExceptionFrequencyText($e);
        if ($this->checkFrequencyMsg($dedup)) {
            $body = $hide ? $this->formatExceptionBody($e, $data, $hide) : $this->formatException($e, $data);
            return $this->send($this->summary('异常', $e->getMessage()), 'markdown', $body, $at, $wait, $dedup);
        }
        return false;
    }

    /** Markdown 正文末尾附灰色的请求追踪号（$hide 含 EXTRA_TRACE 时不附）。 */
    protected function withFooter(string $markdown, array $hide = []): string
    {
        return in_array(self::EXTRA_TRACE, $hide, true) ? $markdown
            : $markdown . PHP_EOL . PHP_EOL . '<font color=#888888>追踪 ' . $this->getTraceId() . '</font>';
    }

    /** markdown() 的标题：正文第一行去掉 Markdown 标记（最多 40 字），取不到时为 Markdown。 */
    protected function titleOf(string $markdown): string
    {
        foreach (preg_split('/\R/u', $markdown) ?: [] as $line) {
            $line = trim((string)preg_replace(['/<[^>]+>/u', '/^\s*(?:#+|>|[-*+]|\d+\.)\s*/u', '/[*_`]+/u'], '', $line));
            if ($line !== '') {
                return mb_strlen($line) > 40 ? mb_substr($line, 0, 40) . '…' : $line;
            }
        }
        return 'Markdown';
    }

    /** 会话列表与通知预览显示的标题：类型加内容开头（单行，最多 40 字）。 */
    protected function summary(string $type, string $text): string
    {
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));
        return $type . '：' . (mb_strlen($text) > 40 ? mb_substr($text, 0, 40) . '…' : $text);
    }

    /**
     * 消息频率检查
     * @param $msg
     * @return bool
     */
    protected function checkFrequencyMsg($msg)
    {
        if (!$this->enable) {
            return false;
        }
        if ($this->frequencyMsg <= 0) {
            return true;
        }
        $msgKey = $this->configName . ':' . md5($msg);

        //同一消息的判定在进程内按 key 串行(协程互斥):Redis 部分成功/部分失败时也不会各自放行;
        //等锁超时说明同一消息正有协程在判定 → 按重复处理(fail-closed)
        return self::synchronized('msg:' . $msgKey, fn () => $this->decideFrequencyMsg($msg, $msgKey), false);
    }

    /**
     * 消息去重判定(调用方已持有该消息的进程内锁)。
     * 进程内记录 self::$frequencyMsgTime 存绝对过期时间,作为"影子状态":
     * 经 Redis 放行与经本地放行的消息都会记录,故 Redis 局部故障/熔断切换时不会从零判定。
     */
    protected function decideFrequencyMsg(string $msg, string $msgKey): bool
    {
        $now      = time();
        $cacheKey = $this->getFrequencyMsgCacheKey($msg);

        // 自己放行的记录保持原窗口。其他进程的占位可能已因发送失败被释放，Redis 可用时重新判定。
        //Redis 可用时顺带以剩余 TTL 占位,让其他 worker 在剩余窗口内同样去重
        $localExpireAt = self::$frequencyMsgTime[$msgKey] ?? 0;
        $owner = self::$frequencyMsgOwners[$msgKey] ?? null;
        if ($localExpireAt > $now && $owner !== null) {
            if (self::useCache()) {
                try {
                    $this->frequencyRedis()->set($cacheKey, $owner, ['nx', 'ex' => $localExpireAt - $now]);
                } catch (\Throwable $e) {
                    self::cacheFailed();
                }
            }
            return false;
        }
        unset(self::$frequencyMsgOwners[$msgKey]);
        $owner = bin2hex(random_bytes(12));

        if (self::useCache()) {
            try {
                //SET NX EX 原子占位:多 worker 并发上报同一消息时只有一个能写入成功,其余视为重复
                $redis  = $this->frequencyRedis();
                $passed = (bool)$redis->set($cacheKey, $owner, ['nx', 'ex' => (int)$this->frequencyMsg]);
                if ($passed) {
                    $this->rememberFrequencyMsg($msgKey, time());
                    self::$frequencyMsgOwners[$msgKey] = $owner;
                    return true;
                }
                //Redis 判定重复(可能由其他 worker 写入):以键的剩余 TTL 记录"拒绝影子",
                //使随后 Redis 故障降级时仍按重复处理,不会把 Redis 的结论反转(持有本消息锁,两次调用间无同 key 穿插)
                //读 TTL 失败时 Redis 的"重复"结论仍然成立:打开熔断,按完整窗口记录拒绝影子并返回 false(fail-closed)
                try {
                    $ttl = (int)$redis->ttl($cacheKey);
                } catch (\Throwable $e) {
                    self::cacheFailed();
                    $ttl = 0;
                }
                $this->rememberFrequencyMsg($msgKey, time(), $ttl > 0 ? $ttl : (int)$this->frequencyMsg);
                return false;
            } catch (\Throwable $e) {
                self::cacheFailed();
            }
        }

        // Redis 不可用时，其他进程的有效占位仍然参与本地去重。
        if ($localExpireAt > $now) {
            return false;
        }
        $this->rememberFrequencyMsg($msgKey, time());
        self::$frequencyMsgOwners[$msgKey] = $owner;
        return true;
    }

    /**
     * 记录本进程已放行的消息(绝对过期时间);写入时按 PRUNE_INTERVAL 惰性清理过期记录。
     * 不使用常驻 Swoole Timer:自续期的定时器会让 Coroutine\run()/CLI 命令/crontab 进程永远无法退出。
     */
    protected function rememberFrequencyMsg(string $msgKey, int $now, ?int $ttl = null): void
    {
        if ($now - self::$lastPruneAt >= self::PRUNE_INTERVAL) {
            self::pruneMemory();
            self::$lastPruneAt = $now;
        }
        self::$frequencyMsgTime[$msgKey] = $now + ($ttl ?? (int)$this->frequencyMsg);
    }

    /** 同步发送失败时释放该消息的去重占位，调用方稍后重发不会被去重拦下。 */
    protected function releaseFrequencyMsg(string $msg): void
    {
        $key = $this->configName . ':' . md5($msg);
        $owner = self::$frequencyMsgOwners[$key] ?? null;
        if ($owner === null) {
            return;
        }
        unset(self::$frequencyMsgTime[$key], self::$frequencyMsgOwners[$key]);
        if (self::useCache()) {
            try {
                // SET 会按连接配置序列化、压缩，EVAL 的参数需显式使用相同编码。
                $redis = $this->frequencyRedis();
                $redis->eval(
                    'if redis.call("get", KEYS[1]) == ARGV[1] then return redis.call("del", KEYS[1]) end return 0',
                    [$this->getFrequencyMsgCacheKey($msg), $redis->_pack($owner)],
                    1
                );
            } catch (\Throwable $e) {
                self::cacheFailed();
            }
        }
    }

    protected function frequencyRedis()
    {
        return ApplicationContext::getContainer()->get(RedisFactory::class)->get(config('dingtalk.redis', 'default'));
    }

    /**
     * 异常去重文本
     * message：异常消息原文（旧行为）；
     * fingerprint：异常类 + code + 出错位置 + 去除变量（数字、引号内容、长十六进制串）后的消息，
     * 同一处抛出、仅变量不同的异常（如带绑定值的 SQL、带耗时的网络错误）在去重窗口内只上报一次。
     * @param \Throwable $e
     * @return string
     */
    protected function getExceptionFrequencyText(\Throwable $e)
    {
        if ($this->exceptionDedup !== self::EXCEPTION_DEDUP_FINGERPRINT) {
            return $e->getMessage();
        }

        return 'exception:' . get_class($e) . '|' . $e->getCode() . '|' . $e->getFile() . ':' . $e->getLine() . '|'
            . self::normalizeMessage($e->getMessage());
    }

    /**
     * 去除消息中的变量部分，用于生成去重指纹
     * @param string $message
     * @return string
     */
    public static function normalizeMessage(string $message)
    {
        $normalized = preg_replace([
            '/\'(?:[^\'\\\\]|\\\\.)*\'/su',   //单引号内容
            '/"(?:[^"\\\\]|\\\\.)*"/su',        //双引号内容
            '/\b(?:0x)?[0-9a-f]{16,}\b/iu',     //长十六进制串（hash、uuid 片段、token）
            '/\d+(?:\.\d+)?/u',               //数字（id、金额、耗时、时间）
            '/\s+/u',                          //空白
        ], ['?', '?', '#', '#', ' '], $message);

        //非法 UTF-8 等导致正则失败时保留原文，不把不同异常归为同一指纹
        return $normalized === null ? $message : trim($normalized);
    }

    protected function getFrequencyMsgCacheKey($msg)
    {
        return self::FREQUENCY_MSG_CACHE_KEY . $this->configName . ':' . md5($msg);
    }

    /**
     * 在进程内按 key 串行执行 $callback(协程互斥);非协程环境无并发,直接执行。
     * 等锁超过 LOCK_TIMEOUT 秒返回 $timeoutResult。
     */
    protected static function synchronized(string $key, callable $callback, $timeoutResult)
    {
        if (\Swoole\Coroutine::getCid() <= 0) {
            return $callback();
        }
        if (!isset(self::$mutexes[$key])) {
            $channel = new \Swoole\Coroutine\Channel(1);
            $channel->push(true);
            self::$mutexes[$key] = ['ch' => $channel, 'refs' => 0];
        }
        $channel = self::$mutexes[$key]['ch'];
        ++self::$mutexes[$key]['refs'];
        try {
            if ($channel->pop(self::LOCK_TIMEOUT) === false) {
                return $timeoutResult;
            }
            try {
                return $callback();
            } finally {
                $channel->push(true);
            }
        } finally {
            if (--self::$mutexes[$key]['refs'] <= 0) {
                unset(self::$mutexes[$key]);
            }
        }
    }

    /**
     * Redis 当前是否可用于频率控制(熔断期内返回 false)
     */
    protected static function useCache(): bool
    {
        return self::$cacheRetryAt <= time();
    }

    /**
     * Redis 调用失败:熔断 CACHE_RETRY_SECONDS 秒,期间退化为进程内频率控制,到期自动重试 Redis
     */
    protected static function cacheFailed(): void
    {
        self::$cacheRetryAt = time() + self::CACHE_RETRY_SECONDS;
    }

    /**
     * 清理已过期的进程内去重记录(记录值为各自的绝对过期时间,与调用的实例/分组无关)
     */
    protected static function pruneMemory(): void
    {
        $now = time();
        foreach (self::$frequencyMsgTime as $k => $expireAt) {
            if ($expireAt <= $now) {
                unset(self::$frequencyMsgTime[$k], self::$frequencyMsgOwners[$k]);
            }
        }
    }

    /**
     * @param string $notice
     * @param array $data
     * @return string
     */
    protected function formatNotice(string $notice, $data = [])
    {
        return $this->formatNoticeBody($notice, $data);
    }

    /**
     * 通知正文：消息内容、数据内容在前，再附请求信息（主机、请求地址、IP、请求头、参数），请求追踪与时间为末尾灰色一行；$hide 中的项不附加。
     * @param string $notice
     * @param array $data
     * @param array $hide self::EXTRA_* 常量
     * @return string
     */
    protected function formatNoticeBody(string $notice, $data, array $hide = []): string
    {
        $messageBody             = [];
        $messageBody['通知消息'] = in_array(self::EXTRA_APP, $hide, true) ? '' : $this->appLabel();
        $messageBody['消息内容'] = $notice;
        if (!empty($data)) {
            $messageBody['数据内容'] = $this->toJson((array)$data);
        }
        $messageBody += $this->requestContext($hide);
        if (!in_array(self::EXTRA_TRACE, $hide, true)) {
            $messageBody['请求追踪'] = $this->getTraceId();
        }
        if (!in_array(self::EXTRA_TIME, $hide, true)) {
            $messageBody['消息时间'] = date('Y-m-d H:i:s');
        }
        return $this->formatMessage($messageBody, self::MSG_TYPE_NOTICE);
    }

    /**
     * @param \Throwable $exception
     * @param array $data
     * @return string
     */
    protected function formatException(\Throwable $exception, $data = [])
    {
        return $this->formatExceptionBody($exception, $data);
    }

    /**
     * 异常正文：异常描述、类名、位置、数据内容，再附请求信息与堆栈，请求追踪与时间为末尾灰色一行；$hide 中的项不附加（描述、类名、位置、堆栈始终保留）。
     * @param \Throwable $exception
     * @param array $data
     * @param array $hide self::EXTRA_* 常量
     * @return string
     */
    protected function formatExceptionBody(\Throwable $exception, $data, array $hide = []): string
    {
        $messageBody             = [];
        $messageBody['异常消息'] = in_array(self::EXTRA_APP, $hide, true) ? '' : $this->appLabel();
        $messageBody['异常描述'] = $exception->getMessage();
        $messageBody['异常类名'] = get_class($exception);
        $base = defined('BASE_PATH') ? BASE_PATH : '';
        $messageBody['异常位置'] = sprintf('%s:%d', str_replace([$base, '\\'], ['', '/'], $exception->getFile()), $exception->getLine());
        if (!empty($data)) {
            $messageBody['数据内容'] = $this->toJson((array)$data);
        }
        $messageBody += $this->requestContext($hide);
        $messageBody['堆栈信息'] = str_replace([$base, '\\'], ['', '/'], $exception->getTraceAsString());
        if (!in_array(self::EXTRA_TRACE, $hide, true)) {
            $messageBody['请求追踪'] = $this->getTraceId();
        }
        if (!in_array(self::EXTRA_TIME, $hide, true)) {
            $messageBody['异常时间'] = date('Y-m-d H:i:s');
        }
        return $this->formatMessage($messageBody, self::MSG_TYPE_EXCEPTION);
    }

    /** 应用名（机器人名）与环境。 */
    protected function appLabel(): string
    {
        return config('app_name') . "({$this->name}) · " . config('app_env');
    }

    /**
     * 请求信息（兼容 HTTP/WS/本地进程）：主机地址，有请求时再加请求地址、IP、请求头、请求参数；$hide 中的项不附加。
     * @param array $hide self::EXTRA_* 常量
     * @return array
     */
    protected function requestContext(array $hide = []): array
    {
        if (Context::has(ServerRequestInterface::class)) {
            $request = ApplicationContext::getContainer()->get(RequestInterface::class);
        } elseif (class_exists(WsContext::class) && WsContext::has(ServerRequestInterface::class)) {
            $request = WsContext::get(ServerRequestInterface::class);
        } else {
            $request = null;
        }
        $show    = static fn (string $item) => !in_array($item, $hide, true);
        $context = [];
        if ($show(self::EXTRA_HOST)) {
            $context['主机地址'] = $this->getHostIp() . (is_null($request) ? '(LOCAL)' : '(REQUEST)');
        }
        if (!is_null($request)) {
            if ($show(self::EXTRA_URL)) {
                $context['请求地址'] = '[' . $request->getMethod() . ']' . $request->getUri();
            }
            if ($show(self::EXTRA_IP)) {
                $context['请求IP'] = $this->getClientIp();
            }
            if ($show(self::EXTRA_HEADERS)) {
                $context['请求头部'] = $this->toJson($this->getHeader($request));
            }
            if ($show(self::EXTRA_PARAMS)) {
                $context['请求参数'] = $this->toJson($this->getRequestParams($request));
            }
        }
        return $context;
    }

    /**
     * 请求参数:Hyperf RequestInterface 用 all();WS 上下文里是 PSR-7 请求(无 all()),合并 query 与 body
     * @param ServerRequestInterface $request
     * @return array
     */
    protected function getRequestParams(ServerRequestInterface $request): array
    {
        if ($request instanceof RequestInterface) {
            return $request->all();
        }
        $body = $request->getParsedBody();
        return array_merge($request->getQueryParams(), is_array($body) ? $body : []);
    }

    /**
     * 与 common-core array_to_json 相同的编码选项(本包不反向依赖 common-core)
     */
    protected function toJson(array $data): string
    {
        //非法 UTF-8 替换为 U+FFFD，避免整条消息编码失败发不出去
        return (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * 安装了 dleno/common-core 时沿用其 traceId,否则留空
     */
    protected function getTraceId(): string
    {
        return class_exists(Server::class) ? (string)Server::getTraceId() : '';
    }

    protected function getHostIp(): string
    {
        if (class_exists(Server::class)) {
            return (string)Server::getIpAddr();
        }
        $ips = function_exists('swoole_get_local_ip') ? swoole_get_local_ip() : [];
        unset($ips['lo']);
        return (string)($ips['eth1'] ?? $ips['eth0'] ?? (reset($ips) ?: 'UnKnown'));
    }

    protected function getClientIp(): string
    {
        return class_exists(Client::class) ? (string)Client::getIP() : '';
    }

    /**
     * 获取头部信息
     * @param ServerRequestInterface $request
     * @return array
     */
    protected function getHeader(ServerRequestInterface $request)
    {
        $headers      = $request->getHeaders();
        //记录哪些请求头：app.log_headers（与 common-core 接口输出日志同一配置）
        $allowHeaders = config('app.log_headers', []);
        array_walk(
            $allowHeaders,
            function (&$val) {
                $val = strtolower($val);
            }
        );
        $filterHeaders = config(
            'app.filter_headers',
            [
                'content-type',
                'client-key',
                'client-timestamp',
                'client-nonce',
                'client-sign',
                'client-accesskey',
            ]
        );
        array_walk(
            $filterHeaders,
            function (&$val) {
                $val = strtolower($val);
            }
        );
        $allowHeaders = array_diff($allowHeaders, $filterHeaders);
        foreach ($headers as $key => $val) {
            unset($headers[$key]);
            $key = strtolower($key);
            if (in_array($key, $allowHeaders)) {
                $headers[$key] = is_array($val) ? join('; ', $val) : $val;
            }
        }

        return $headers;
    }

    /**
     * 钉钉 Markdown 排版（各组之间用分隔线隔开）：
     * - 标题（通知蓝、异常红，大号），其下一行灰字为应用与环境；
     * - 消息内容、异常描述加粗，异常类名与位置为其下一行灰字；
     * - 数据、请求头、请求参数等 JSON 逐项一行“灰色键　值”；主机、请求地址、IP 合成“请求”一组；
     * - 堆栈前 STACK_KEEP 帧完整显示，之后连续的 vendor 调用折叠为一行；
     * - 时间与请求追踪为末尾一行灰色小字。
     * @param array $messageBody
     * @return string
     */
    protected function formatMessage(array $messageBody, $msgType = self::MSG_TYPE_NOTICE)
    {
        $header  = '';
        $groups  = [];
        $request = [];
        $reqAt   = null;
        $first   = true;
        $where   = array_values(array_filter([(string)($messageBody['异常类名'] ?? ''), (string)($messageBody['异常位置'] ?? '')], 'strlen'));
        foreach ($messageBody as $key => $val) {
            $val = trim((string)$val);
            if ($first) {
                $color  = $msgType == self::MSG_TYPE_EXCEPTION ? '#D93025' : '#1A73E8';
                $header = '## <font color=' . $color . '>' . $key . '</font>' . ($val === '' ? '' : PHP_EOL . PHP_EOL . $this->grey($val));
                $first  = false;
            } elseif (in_array($key, self::FOOTER_KEYS, true) || $val === '') {
                continue;
            } elseif ($key === '消息内容' || $key === '异常描述') {
                $main = str_contains($val, "\n") ? $this->quote($val) : '**' . $val . '**';
                if ($key === '异常描述' && $where) {
                    $main .= PHP_EOL . PHP_EOL . $this->grey(implode(' · ', $where));
                }
                $groups[] = $main;
            } elseif (($key === '异常类名' || $key === '异常位置') && isset($messageBody['异常描述'])) {
                continue;
            } elseif (isset(self::REQUEST_KEYS[$key])) {
                $reqAt ??= count($groups);
                $groups[$reqAt] = '';
                $request[] = $this->grey(self::REQUEST_KEYS[$key]) . '　' . $val;
            } elseif ($key === '堆栈信息') {
                $groups[] = '**' . self::FIELD_LABELS[$key] . '**' . self::BR . $this->stackList($val);
            } else {
                $groups[] = $this->field(self::FIELD_LABELS[$key] ?? (string)$key, $val);
            }
        }
        if ($reqAt !== null) {
            $groups[$reqAt] = '**请求**' . self::BR . implode(self::BR, $request);
        }
        $footer = [];
        foreach (['消息时间', '异常时间'] as $key) {
            if (($messageBody[$key] ?? '') !== '') {
                $footer[] = $messageBody[$key];
            }
        }
        if (($messageBody['请求追踪'] ?? '') !== '') {
            $footer[] = '追踪 ' . $messageBody['请求追踪'];
        }
        $text = implode(self::HR, array_filter(array_merge([$header], $groups), 'strlen'));
        return $footer ? $text . PHP_EOL . PHP_EOL . $this->grey(implode(' · ', $footer)) : $text;
    }

    /** 灰色文字。 */
    protected function grey(string $text): string
    {
        return '<font color=#888888>' . $text . '</font>';
    }

    /** 一组内容：JSON 对象或数组逐项一行（“灰色键　值”），多行或较长的文本放引用块，其余为“**名称**　值”。 */
    protected function field(string $label, string $val): string
    {
        $data = ($val[0] ?? '') === '{' || ($val[0] ?? '') === '[' ? json_decode($val, true) : null;
        if (is_array($data) && $data) {
            $lines = [];
            foreach ($data as $k => $v) {
                $v       = is_array($v) ? $this->toJson($v) : (is_string($v) ? $v : (string)json_encode($v));
                $v       = trim((string)preg_replace('/\s+/u', ' ', $v));
                $lines[] = array_is_list($data) ? $v : $this->grey((string)$k) . '　' . $v;
            }
            return '**' . $label . '**' . self::BR . implode(self::BR, $lines);
        }
        if (str_contains($val, "\n") || mb_strlen($val) > 80) {
            return '**' . $label . '**' . PHP_EOL . PHP_EOL . $this->quote($val);
        }
        return '**' . $label . '**　' . $val;
    }

    /** 引用块：每个非空行一段。 */
    protected function quote(string $val): string
    {
        $lines = array_filter(array_map('trim', explode("\n", $val)), static fn ($line) => $line !== '');
        return '> ' . implode(PHP_EOL . '>' . PHP_EOL . '> ', $lines);
    }

    /** 堆栈：每帧一行，前 STACK_KEEP 帧完整显示，之后连续的 vendor 调用折叠为一行，最多 STACK_LINES 行。 */
    protected function stackList(string $trace): string
    {
        $lines   = [];
        $skipped = 0;
        $flush   = function () use (&$lines, &$skipped) {
            if ($skipped > 0) {
                $lines[] = $this->grey('… ' . $skipped . ' 层 vendor 调用');
                $skipped = 0;
            }
        };
        foreach (array_values(array_filter(array_map('trim', explode("\n", $trace)), 'strlen')) as $i => $line) {
            $line = ltrim((string)preg_replace('/^(#\d+ )\//', '$1', $line));
            if ($i >= self::STACK_KEEP && preg_match('/^#\d+ (?:\S*\/)?vendor\//', $line)) {
                ++$skipped;
                continue;
            }
            $flush();
            $lines[] = $line;
        }
        $flush();
        if (count($lines) > self::STACK_LINES) {
            $more  = count($lines) - self::STACK_LINES;
            $lines = array_slice($lines, 0, self::STACK_LINES);
            $lines[] = $this->grey('… 另有 ' . $more . ' 行');
        }
        return implode(self::BR, $lines);
    }

    /**
     * @param string $title
     * @param string $type
     * @param string $content
     * @param array $at
     * @return bool
     */
    protected function ding(string $title, string $type, string $content, array $at = [])
    {
        return $this->sendMessage($this->buildMessage($title, $type, $content, $at));
    }

    /** 默认走 ding（异步，与之前一致）；$wait 为 true 时同步发送并返回钉钉的实际结果，失败时释放去重占位。 */
    private function send(string $title, string $type, string $content, array $at, bool $wait, string $dedup): bool
    {
        if (!$wait) {
            return (bool)$this->ding($title, $type, $content, $at);
        }
        $key = $this->configName . ':' . md5($dedup);
        $owner = self::$frequencyMsgOwners[$key] ?? null;
        $sent = $this->sendMessageAndWait($this->buildMessage($title, $type, $content, $at));
        if (!$sent && $owner !== null && $owner === (self::$frequencyMsgOwners[$key] ?? null)) {
            $this->releaseFrequencyMsg($dedup);
        }
        return $sent;
    }

    protected function buildMessage(string $title, string $type, string $content, array $at = []): array
    {
        $contentType = 'content';
        if ($type === 'markdown') {
            $contentType = 'text';
        }
        $msg = [
            'msgtype' => $type,
            $type     => [
                'title'      => $title,
                $contentType => $content,
            ],
        ];
        if (!empty($at)) {
            if (isset($at['atMobiles'])) {
                $msg['at']['atMobiles'] = is_array($at['atMobiles']) ? $at['atMobiles'] : [$at['atMobiles']];
            } elseif (isset($at['atUserIds'])) {
                $msg['at']['atUserIds'] = is_array($at['atUserIds']) ? $at['atUserIds'] : [$at['atUserIds']];
            } elseif (isset($at['isAtAll'])) {
                $msg['at']['isAtAll'] = $at['isAtAll'] ? true : false;
            }
        }
        //超出钉钉请求体上限时截断正文，保留末段（请求追踪等）并注明已截断；按编码后的长度逐次收缩（换行、引号编码后变长）
        for ($i = 0; $i < 5 && strlen($this->toJson($msg)) > self::MAX_BODY_BYTES; $i++) {
            $text   = (string)$msg[$type][$contentType];
            $cut    = strrpos($text, PHP_EOL . PHP_EOL);
            $tail   = $cut !== false && strlen($text) - $cut <= 300 ? substr($text, $cut) : '';
            //按编码前后的长度比例估算保留的原文字节数（换行、引号编码后变长），每轮多留一些余量
            $encoded = max(1, strlen($this->toJson([$text])) - 4);
            $budget  = self::MAX_BODY_BYTES - (strlen($this->toJson($msg)) - $encoded) - strlen($this->toJson([self::TRUNCATED_NOTE . $tail])) - 200 * ($i + 1);
            $keep    = max(0, (int)floor($budget * strlen($text) / $encoded));
            $msg[$type][$contentType] = mb_strcut($text, 0, $keep, 'UTF-8') . PHP_EOL . PHP_EOL . self::TRUNCATED_NOTE . $tail;
        }
        return $msg;
    }

    /**
     * 异步发送，交出即返回 true。
     * @param array $msg
     */
    protected function sendMessage(array $msg)
    {
        $this->goRun(
            function () use ($msg) {
                $this->__sendMessage($msg);
            }
        );
        return true;
    }

    /** 在当前协程同步发送，返回钉钉是否确认收到（errcode 为 0）。 */
    protected function sendMessageAndWait(array $msg): bool
    {
        if (Coroutine::inCoroutine()) {
            return $this->__sendMessage($msg, 0, true);
        }
        $sent = false;
        run(function () use ($msg, &$sent) {
            $sent = $this->__sendMessage($msg, 0, true);
        });
        return $sent;
    }

    /**
     * 返回钉钉是否确认收到（errcode 为 0）。同步发送（$wait）时所有机器人都在限流直接返回 false，由调用方稍后重发，不排队延迟重发。
     * @param array $msg
     * @return bool
     */
    protected function __sendMessage(array $msg, int $attempt = 0, bool $wait = false): bool
    {
        $config = $this->getConfig();
        if (empty($config)) {
            if ($wait) {
                $this->logger->error('DingTalk Send Skipped: all robots are rate limited');
                return false;
            }
            //所有机器人都满了则延迟发送，最多重发 busyRetries 次
            if ($attempt >= $this->busyRetries) {
                //不记消息正文：正文可能带业务请求参数（手机号、卡号等）
                $this->logger->error(sprintf('DingTalk Send Dropped: all robots are rate limited, retried %d times', $attempt));
                return false;
            }
            $this->goRun(
                function () use ($msg, $attempt) {
                    sleep(60);
                    $this->__sendMessage($msg, $attempt + 1);
                }
            );
            return false;
        }
        $timestamp = (string)(time() * 1000);
        $secret    = $config['secret'];
        $token     = $config['token'];
        $sign      = urlencode(base64_encode(hash_hmac('sha256', $timestamp . "\n" . $secret, $secret, true)));
        try {
            //中文不转义（转义后每个汉字占 6 字节，更易超出钉钉的请求体上限）
            $response = $this->client->post(sprintf($this->gateway, $token, $timestamp, $sign),
                ['body' => $this->toJson($msg), 'headers' => ['Content-Type' => 'application/json']]);
        } catch (\Throwable $e) {
            //只记异常类名和状态码：Guzzle 的异常消息里带有含 access_token 的完整地址
            $status = method_exists($e, 'getResponse') && $e->getResponse() ? $e->getResponse()->getStatusCode() : 0;
            //不记消息正文：正文可能带业务请求参数（手机号、卡号等）
            $this->logger->error(sprintf('DingTalk Send Error: %s status=%d', get_class($e), $status));
            return false;
        }
        $result    = json_decode((string) $response->getBody(), true);
        if ((int)($result['errcode'] ?? 0) === self::ERRCODE_TOO_FAST) {
            //该机器人已被钉钉限流（多个进程或应用共用同一机器人时会超出本进程的计数）：标记 10 分钟不用，换其他机器人重发
            $this->logger->error('DingTalk Send Fail: robot rate limited by DingTalk, switch to another robot');
            $this->blockRobot($token);
            return $this->__sendMessage($msg, $attempt, $wait);
        }
        if (!isset($result['errcode']) || $result['errcode']) {
            $this->logger->error('DingTalk Send Fail: errcode=' . ($result['errcode'] ?? 'unknown'));
            return false;
        }
        return true;
    }

    /**
     * @param array|callable $callbacks
     */
    private function goRun($callbacks)
    {
        if (!Coroutine::inCoroutine()) {
            run($callbacks);
        } else {
            go($callbacks);
        }
    }

    protected function getConfig()
    {
        $configs = $this->configs;
        shuffle($configs);
        foreach ($configs as $config) {
            if ($this->isRobotBlocked($config['token']) || !$this->checkFrequencyRobot($config['token'])) {
                continue;
            }
            return $config;
        }

        return [];
    }

    /**
     * 当机器人消息频率检查
     * @param $robot
     * @return bool
     */
    protected function checkFrequencyRobot($robot)
    {
        //同一机器人的计数在进程内按 token 串行(协程互斥);等锁超时按已限流处理(fail-closed,发送方会延迟重试)
        return self::synchronized('robot:' . $robot, fn () => $this->decideFrequencyRobot((string)$robot), false);
    }

    /**
     * 机器人分钟限频判定(调用方已持有该 token 的进程内锁)。本进程当前 60 秒窗口内的状态:
     *  - frequencyRunTime  窗口起点
     *  - frequencyRunShadow 本窗口已知的 Redis 全局计数(影子,Redis 故障时用于本地判定,不再从零计数)
     *  - frequencyRunNum   仅本地计数、尚未并入 Redis 的次数(Redis 恢复时连同剩余窗口原子并入)
     */
    protected function decideFrequencyRobot(string $robot): bool
    {
        $now = time();
        if (isset(self::$frequencyRunTime[$robot]) && self::$frequencyRunTime[$robot] + 60 <= $now) {
            unset(self::$frequencyRunNum[$robot], self::$frequencyRunTime[$robot], self::$frequencyRunShadow[$robot]);
        }
        self::$frequencyRunTime[$robot] ??= $now;
        $pending = (int)(self::$frequencyRunNum[$robot] ?? 0);
        $shadow  = (int)(self::$frequencyRunShadow[$robot] ?? 0);

        if (self::useCache()) {
            try {
                //INCRBY(本地未并入次数 + 本次) + 补 TTL 在一段 Lua 内原子执行;
                //有未并入次数时用本地窗口的剩余秒数,恢复后不从零计数,也不会出现无 TTL 计数键
                $ttl     = $pending > 0 ? max(1, self::$frequencyRunTime[$robot] + 60 - $now) : 60;
                $thisNum = (int)$this->frequencyRedis()->eval(
                    self::ROBOT_FREQUENCY_LUA,
                    [$this->getFrequencyRobotCacheKey($robot), $ttl, $pending + 1],
                    1
                );
                unset(self::$frequencyRunNum[$robot]);
                //影子吸收 Redis 返回的全局计数(含其他 worker 的次数),而不只是本进程增量:
                //随后 Redis 故障降级时按已知的全局用量判定,不会把"额度已满"反转为放行
                self::$frequencyRunShadow[$robot] = max($shadow + $pending + 1, $thisNum);
                return $thisNum <= $this->frequencyRobot;
            } catch (\Throwable $e) {
                self::cacheFailed();
            }
        }

        //Redis 不可用:进程内计数,已计入 Redis 的影子次数一并计入额度
        self::$frequencyRunNum[$robot] = $pending + 1;
        return $shadow + self::$frequencyRunNum[$robot] <= $this->frequencyRobot;
    }

    /** 标记机器人被钉钉限流 ROBOT_BLOCK_SECONDS 秒（进程内，Redis 可用时同步给其他进程）。 */
    protected function blockRobot(string $robot): void
    {
        self::$robotBlockedUntil[$robot] = time() + self::ROBOT_BLOCK_SECONDS;
        if (self::useCache()) {
            try {
                $this->frequencyRedis()->set(self::ROBOT_BLOCK_CACHE_KEY . $robot, '1', ['ex' => self::ROBOT_BLOCK_SECONDS]);
            } catch (\Throwable $e) {
                self::cacheFailed();
            }
        }
    }

    /** 机器人是否在钉钉限流期内。 */
    protected function isRobotBlocked(string $robot): bool
    {
        $until = self::$robotBlockedUntil[$robot] ?? 0;
        if ($until > time()) {
            return true;
        }
        unset(self::$robotBlockedUntil[$robot]);
        if (self::useCache()) {
            try {
                $ttl = (int)$this->frequencyRedis()->ttl(self::ROBOT_BLOCK_CACHE_KEY . $robot);
                if ($ttl > 0) {
                    self::$robotBlockedUntil[$robot] = time() + $ttl;
                    return true;
                }
            } catch (\Throwable $e) {
                self::cacheFailed();
            }
        }
        return false;
    }

    protected function getFrequencyRobotCacheKey($robot)
    {
        return self::FREQUENCY_ROBOT_CACHE_KEY . $robot;
    }
}
