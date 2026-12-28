# dingtalk
钉钉告警

## 去重与限频

- `configs.<分组>.frequency`：同一消息在多少秒内只发送一次（`notice` 按正文，`exception` 按下面的去重方式）。
- `frequency`（顶层）：单个机器人每分钟最多发送条数（钉钉限制 20 条/分钟，超过限流 10 分钟），默认 20。
- `exception_dedup`（顶层，或分组内同名键覆盖）：异常消息的去重方式。
  - `message`（默认）：按异常消息原文，与旧版本一致。
  - `fingerprint`：按异常类、code、出错文件与行号、去除变量后的消息（数字、引号内容、16 位以上十六进制串替换为占位符）。同一处抛出、仅变量不同的异常（如带绑定值的 SQL、带耗时的网络错误）在去重窗口内只发送一次；不同位置或不同消息结构仍分别发送。

```php
return [
    'exception_dedup' => 'fingerprint',
    'configs' => [
        'trace' => [
            // 'exception_dedup' => 'message', // 分组单独覆盖
        ],
    ],
];
```

## 发送超时与失败

v3.2.1 起：

- `http`（顶层，或分组内同名键覆盖）：发送请求的超时秒数，默认 `['timeout' => 5, 'connect_timeout' => 3]`（之前没有超时，钉钉挂起时发送协程会一直等）。
- 发送时的网络错误、HTTP 错误在发送协程内捕获，错误日志只记异常类名和 HTTP 状态码，不记消息正文（正文可能带业务请求参数；Guzzle 的异常消息带有含 access_token 的地址，也不写日志），不再抛出到协程外。
- 消息里附带的请求头取应用配置 `app.log_headers` 列出的头，再排除 `app.filter_headers`（与 common-core 接口输出日志同一配置；之前读 `app.ac_allow_headers`，已不再读取）。
- `busy_retries`（顶层，或分组内同名键覆盖）：所有机器人都在限流时每 60 秒重发一次的最多次数，默认 3，超过后丢弃并记日志（只记重试次数，不记正文；之前无限重发）。

## 发布

推送 `v*` tag 后，GitHub Actions 会自动创建 GitHub Release，并自动生成发布说明；同名 Release 已存在时跳过。Composer 包版本仍由 Git tag 决定，Packagist 自动收录。

```bash
git tag v3.2.3
git push origin v3.2.3
```

仅推送 `main` 不会自动生成版本号或触发 Release。本工作流不额外上传构建产物，源码 ZIP 由 GitHub 提供。

## 排版、附加内容与同步发送

v3.2.2 起（原有调用方式与返回值不变）：

- 排版：`notice`、`exception` 的消息标题（钉钉会话列表与通知预览显示的一行）改为“通知：内容开头”“异常：描述开头”（之前固定为 Notice、Exception）；正文：消息内容（异常为描述）加粗单独成段，异常类名与位置为其下一行灰字；数据、请求头、请求参数逐项列出；主机、请求地址、IP 合成“请求”一节；各组之间以分隔线隔开，每项一行“灰色名称　值”；堆栈每帧一行，前 5 帧完整保留，之后连续的 vendor 调用折叠为一行，最多 15 行；时间与请求追踪合并为末尾一行灰色小字。`markdown` 的标题改为正文第一行（去掉 Markdown 标记，取不到时仍为 Markdown），请求追踪改为末尾灰色一行；`text` 改为空一行后附“请求追踪：…”（之前的 `> ** 请求追踪：**` 在钉钉中不能正确显示）。
- 新增 `markdownWithTitle(string $title, string $markdown, $at = [], bool $wait = false, array $hide = [])`：`$title` 为会话列表与通知预览显示的标题，`$markdown` 为调用方排好版的正文；同一标题与正文按 `frequency` 去重。
- `text`、`markdown`、`notice`、`exception` 末尾新增两个可选参数，不传与之前一致：
  - `bool $wait = false`：为 `true` 时在当前协程同步发送，返回钉钉的实际结果——钉钉返回 `errcode` 为 0 才是 `true`；网络错误、钉钉报错、所有机器人都在限流时为 `false`（限流时不排队延迟重发，由调用方稍后重发）。不传时仍异步发送，交出即返回 `true`，不代表钉钉已收到。
  - `array $hide = []`：要屏蔽的自动附加内容，传 `Robot::EXTRA_*` 常量组成的数组，不传或空数组即全部附加（与之前一致）。可屏蔽项：`EXTRA_APP` 应用与环境、`EXTRA_HOST` 主机地址、`EXTRA_URL` 请求地址、`EXTRA_IP` 请求 IP、`EXTRA_HEADERS` 请求头、`EXTRA_PARAMS` 请求参数、`EXTRA_TRACE` 请求追踪、`EXTRA_TIME` 消息或异常时间。`text`、`markdown`、`markdownWithTitle` 只自动附加请求追踪。异常的描述、类名、位置、堆栈不属于附加内容，始终保留。
    ```php
    Robot::get('core')->notice('退款失败，请人工核对', $data, [], true, [Robot::EXTRA_HEADERS, Robot::EXTRA_PARAMS]);
    ```
- 钉钉请求体上限为 20000 字节（超出返回 460101）。请求体中的中文不转义，正文过长时截断并注明“已截断”，尽量保留末段的请求追踪等信息。
- 同步发送失败时尝试释放该消息的去重占位，发送成功的消息仍按 `frequency` 去重。
- 钉钉返回 130101（发送太快：单个机器人每分钟超过 20 条，随后限流 10 分钟）时，该机器人标记 10 分钟不用（Redis 可用时同步给其他进程），立即换同组其他机器人重发；同组都被限流时按“所有机器人都在限流”处理。多个进程或应用共用同一机器人、或未配置 Redis 只能按进程计数时，本地计数会低于钉钉的实际计数，靠这一步兜底。
- 升级注意：继承 `Robot` 并重写 `text`、`markdown`、`notice`、`exception` 的子类，须同步加上 `bool $wait = false, array $hide = []` 两个参数（PHP 要求子类方法兼容父类签名）。受保护的 `ding`、`sendMessage`、`formatNotice`、`formatException`、`formatMessage` 签名不变；`__sendMessage` 改为 `__sendMessage(array $msg, int $attempt = 0, bool $wait = false): bool`，重写它的子类须同步修改；`BaseBot` 可调用方法新增 `markdownWithTitle`；新增受保护的 `formatNoticeBody`、`formatExceptionBody`、`requestContext`（参数 `array $hide = []`）、`appLabel`、`withFooter`、`summary`、`titleOf`、`field`、`quote`、`stackList`、`buildMessage`、`sendMessageAndWait`、`releaseFrequencyMsg`、`blockRobot`、`isRobotBlocked`。

## v3.2.3 发送修复

- 计算请求体长度时计入 `@` 列表。完整 JSON 超过 19000 字节时，组件会缩短正文，为钉钉的 20000 字节上限留出余量。标题和 `@` 列表不会被截断，请控制它们的长度。
- 同步发送失败时只释放本次发送的去重占位，旧请求失败不会清除新请求的占位。Redis 成功释放占位后，其他进程也能立即重试。Redis 不可用时，本进程仍会清除本次记录，其他进程已缓存的重复记录及 Redis 中未释放的键可能要等到过期。
- 钉钉返回业务错误时，错误日志只记录错误码，省略响应详情和消息正文。

在已安装依赖的源码仓库中，可使用隔离网络内的临时 Redis（`redis:6379`）运行集成测试。测试模拟发送结果，不向钉钉发送消息。

```bash
ISOLATED_TEST=1 php tests/integration/frequency.php
```
