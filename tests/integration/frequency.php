<?php

declare(strict_types=1);

use Dleno\DingTalk\Robot;

require dirname(__DIR__) . '/bootstrap.php';

// 仅在隔离网络内运行，使用名为 redis 的临时服务，不向钉钉发请求。
if (getenv('ISOLATED_TEST') !== '1') {
    throw new RuntimeException('Set ISOLATED_TEST=1 in the isolated test container');
}

$options = ['default' => [], 'php' => [Redis::OPT_SERIALIZER => Redis::SERIALIZER_PHP]];
if (defined('Redis::COMPRESSION_LZ4')) {
    $options['lz4'] = [Redis::OPT_COMPRESSION => Redis::COMPRESSION_LZ4];
    $options['php-lz4'] = $options['php'] + $options['lz4'];
}
foreach ($options as $name => $settings) {
    $redis = new Redis();
    $redis->connect('redis', 6379, 2);
    $redis->setOption(Redis::OPT_PREFIX, 'test:' . bin2hex(random_bytes(8)) . ':');
    foreach ($settings as $option => $value) {
        if (!$redis->setOption($option, $value)) {
            throw new RuntimeException("Cannot enable $name");
        }
    }
    $robot = new class($redis, $name) extends Robot {
        public int $attempts = 0;

        public function __construct(private Redis $redis, string $name)
        {
            $this->enable = true;
            $this->configName = $name;
            $this->frequencyMsg = 60;
        }

        protected function frequencyRedis(): Redis
        {
            return $this->redis;
        }

        protected function sendMessageAndWait(array $msg): bool
        {
            if (++$this->attempts === 3) {
                // 旧请求失败返回前，另一个发送者已占用新窗口。
                $this->redis->set($this->getFrequencyMsgCacheKey('late'), 'new-owner', ['ex' => 60]);
            }
            return $this->attempts === 2;
        }
    };
    $send = static fn (string $text) => $robot->text($text, [], true, [Robot::EXTRA_TRACE]);
    $key = static fn (string $text) => Robot::FREQUENCY_MSG_CACHE_KEY . $name . ':' . md5($text);
    if ($send('retry') || $redis->ttl($key('retry')) !== -2 || !$send('retry')
        || $redis->ttl($key('retry')) <= 0 || $send('retry') || $robot->attempts !== 2) {
        throw new RuntimeException("$name failed release or deduplication");
    }
    if ($send('late') || $redis->get($key('late')) !== 'new-owner' || $robot->attempts !== 3
        || (new ReflectionProperty(Robot::class, 'cacheRetryAt'))->getValue() !== 0) {
        throw new RuntimeException("$name replaced owner or opened circuit breaker");
    }
    echo "$name retry, deduplication and new owner OK\n";
}
