# MC Smokeping

Smokeping 风格的 **Minecraft Java 版服务器延迟 / 丢包监控**，纯 PHP，零前端依赖，自带管理后台。

- 每分钟对每个服务器做多次 Server List Ping，记录最小 / P25 / 中位数 / P75 / 最大延迟和丢包率
- RRD 存储，自动降采样，可保存一年数据且文件大小固定
- 前台交互式图表：烟雾带、按丢包着色的中位线、拖选放大、悬停查看数值、暗色模式、适配手机
- 管理后台：增删改目标、测试连接、启停 / 隐藏、系统自检、采集日志、站点设置
- 离线 / 恢复通知：Webhook（通用 JSON、企业微信、钉钉、飞书、Discord、Telegram）和 SMTP 邮件
- 支持 SRV 记录，多个目标并发采集
- **延迟对比（v2.3，`compare.php`）**：任选两个节点叠加在同一张图上，下方是逐点差值，并给出平均/中位/P95/抖动/丢包/可用率的对比表和「谁更快、多少个百分点的时间更快」的结论；两个都是游戏内 ping 目标时 24 小时内用逐 ping 的精细数据
- **游戏内 ping（F3+3 同款，v2.2）**：常驻采集器登录进游戏，每 50ms 一个 ping（20 次/秒，与原版客户端一致）；最近 24 小时保留逐个 ping 的精细数据和实时图，更早的按分钟汇总

![前台](docs/screenshot-front.png)

<details>
<summary>后台截图</summary>

![目标管理](docs/screenshot-admin.png)
![编辑目标](docs/screenshot-edit.png)

</details>

> 截图中的曲线为演示数据。

## 环境要求

- PHP ≥ 7.4（已在 8.3 / 8.4 测试），需要 **php-rrd** 扩展（Debian/Ubuntu：`apt install php-rrd`）
- Apache 或 nginx + PHP-FPM
- `proc_open` 可用时会并发探测（推荐）；`mbstring` 可选
- PNG 导出中如有中文，需要中文字体（如 `apt install fonts-wqy-microhei`）

## 安装

以 Debian + Apache、网站根目录 `/var/www/html` 为例：

```bash
# 1. 放代码
git clone https://github.com/linbeize/mc-smokeping.git /var/www/html   # 目录需为空

# 2. 数据目录放到网站根目录之外，交给 web 用户
install -d -o www-data -g www-data -m 750 /var/lib/mc3
sed -i "s#__DIR__ . '/data'#'/var/lib/mc3'#" /var/www/html/config.php

# 3. 禁止外部访问内部文件
#    Apache：
cp /var/www/html/deploy/apache-mc3.conf /etc/apache2/conf-available/mc3.conf
a2enconf mc3 && systemctl reload apache2
#    nginx：把 deploy/nginx-mc3.conf 的内容加进 server { } 块

# 4. 每分钟采集（二选一）
#    systemd 定时器：
cp /var/www/html/deploy/mc3-probe.{service,timer} /etc/systemd/system/
systemctl daemon-reload && systemctl enable --now mc3-probe.timer
#    或 cron（必须用 web 用户运行）：crontab -u www-data -e
#    * * * * * php /var/www/html/rrd_probe.php >/dev/null 2>&1

# 5. 设置后台密码
sudo -u www-data php /var/www/html/cli.php passwd
```

然后打开 `http://你的域名/admin/` 登录，添加要监控的服务器。也可以不在命令行设密码：直接访问后台，输入 `php cli.php setup-token` 显示的初始化令牌来设置。

> ⚠️ **采集任务和 PHP 必须用同一个用户运行**（一般是 `www-data`），否则后台保存的设置采集读不到，或者采集写的文件网页读不了。
>
> ⚠️ Apache 默认 `AllowOverride None`，项目自带的 `.htaccess` 不会生效，所以请务必按第 3 步配置，或者把数据目录放在网站根目录之外（第 2 步）。

### 宝塔面板

宝塔环境和上面有几处不同：PHP 是宝塔自己编译的，不带 php-rrd；站点默认开启了 `open_basedir`；FPM 禁用了 `proc_open`（命令行 PHP 不受影响）。下面以 PHP 8.2、站点目录 `/www/wwwroot/example.com` 为例：

```bash
# 1. 为宝塔的 PHP 编译 rrd 扩展
apt install -y librrd-dev rrdtool pkg-config fonts-wqy-microhei
cd /tmp && curl -sSLO https://pecl.php.net/get/rrd-2.0.3.tgz && tar xzf rrd-2.0.3.tgz && cd rrd-2.0.3
/www/server/php/82/bin/phpize && ./configure --with-php-config=/www/server/php/82/bin/php-config && make && make install
#    FPM 和命令行用的是两个不同的 ini，两个都要加
for f in /www/server/php/82/etc/php.ini /www/server/php/82/etc/php-cli.ini; do printf '\n[rrd]\nextension = rrd.so\n' >> $f; done
/etc/init.d/php-fpm-82 reload

# 2. 数据目录保持默认的「站点目录/data」（open_basedir 只允许访问站点目录），交给 www 用户
install -d -o www -g www -m 750 /www/wwwroot/example.com/data

# 3. 拦截内部文件（宝塔默认规则已经拦截了 .git、README.md 等）
mkdir -p /www/server/panel/vhost/nginx/extension/example.com
cp deploy/bt-nginx-mc3.conf /www/server/panel/vhost/nginx/extension/example.com/mc3.conf
nginx -t && nginx -s reload

# 4. 每分钟采集（必须用 www 用户运行）
echo '* * * * * www /www/server/php/82/bin/php /www/wwwroot/example.com/rrd_probe.php >/dev/null 2>&1' > /etc/cron.d/mc3

# 5. 设置后台密码
runuser -u www -- /www/server/php/82/bin/php /www/wwwroot/example.com/cli.php passwd
```

如果想在面板里管理采集任务，也可以在「计划任务 → Shell 脚本」里添加一个每分钟执行的任务，内容填 `runuser -u www -- /www/server/php/82/bin/php /www/wwwroot/example.com/rrd_probe.php`，这样就不用写第 4 步的 `/etc/cron.d/mc3`。宝塔的计划任务每次执行都会写一条日志，每分钟一次会比较多。

## 使用

| 命令 | 作用 |
|---|---|
| `php rrd_probe.php -v` | 手动采集一轮，同时把结果打印到终端 |
| `php rrd_probe.php --target=ID -v` | 只采集一个目标 |
| `php cli.php passwd [用户名]` | 设置或重置后台密码 |
| `php cli.php status` | 查看各目标最新状态 |
| `php rrd_init.php` | 为所有目标创建 RRD（一般不需要，采集时会自动创建） |

**接口**（只读，站点设为私有时需要登录）：

- `api.php?action=status`：所有目标的最新状态（延迟、丢包、在线人数、版本、MOTD）
- `api.php?action=series&target=ID&range=1d`：图表数据；也可以用 `&start=&end=`（Unix 时间戳）指定时间段
- `graph.php?target=ID&range=7d&w=1200&h=300`：rrdtool 生成的 PNG，方便嵌入或分享

`range` 可选：`5m 30m 1h 6h 12h 1d 7d 1m 1y`（`5m`、`30m` 只对游戏内 ping 目标有意义）。游戏内 ping 目标另有 `action=fine`（24 小时内精细数据）和 `action=live`（最近 240 个 ping）。

## 目录结构

```
index.php        前台
compare.php      两个节点的延迟对比页
play.php         游戏内延迟页
graph.php        PNG 图（带 60 秒缓存）
api.php          只读 JSON 接口
rrd_probe.php    采集脚本（只能在命令行运行；服务器列表 ping）
rrd_collector.php 常驻采集器（游戏内 ping，systemd 服务）
tests/           单元测试
rrd_init.php     手动创建 RRD
cli.php          命令行管理工具
config.php       部署配置（数据目录、并发数、首次运行时导入的目标）
admin/           管理后台
lib/             公共库（禁止从网页访问）
assets/          CSS / JS
deploy/          Apache / nginx / systemd 配置模板
```

监控目标、站点设置、管理员密码都保存在 `数据目录/settings.json`，由后台维护。

## 游戏内 ping（F3+3 同款）

服务器列表 ping 只是状态查询。原版客户端按 F3+3 看到的延迟图，是进入游戏后每个游戏刻（50ms）发一次 ping 包，服务器原样回包，所以每秒 20 个样本。

给目标选择「游戏内 ping」测量方式，并启动常驻采集器：

```bash
cp deploy/mc3-collector.service /etc/systemd/system/   # 按实际路径和用户修改
systemctl enable --now mc3-collector
```

- 采集器用离线模式登录（不需要正版账号），协议固定 1.21.4（1.20.2 起游戏阶段才有 ping 包）。**目标必须不要求正版验证**，例如自己搭的测试服；Hypixel 之类的正版服务器无法使用，请继续用服务器列表 ping。
- 前台这个目标会出现实时面板（最近 240 个 ping，颜色同原版：≤150ms 绿、≤300ms 黄、更高红）。
- 存储分层（文件大小固定，不会增长）：

| 时间范围 | 数据 | 来源 |
|---|---|---|
| ≤ 10 分钟 | 逐个 ping（50ms） | `data/raw/<id>.raw`（24 小时，约 3.5MB） |
| ≤ 1 天 | 每秒摘要：最小 / P25 / 中位 / P75 / 最大 / 丢失 | `data/raw/<id>.sec`（约 1MB） |
| 更久 | 每分钟一条，分位数用这一分钟的全部 1200 个样本计算 | RRD（1 分钟 → 5 分钟 → 15 分钟 → 1 小时逐级汇总） |

- 连接断开期间每个槽记为丢失；采集器没运行的时间是空白，不会被算成丢包。
- 离线 / 恢复通知照常工作（一分钟内没有收到任何 pong 算这一轮失败）。
- 后台「系统自检」会显示采集器心跳。命令行也可以直接测：`php -r` 调用 `play_probe_once()`，或在后台编辑页点「测试连接」。
- 单元测试：`php tests/ring_test.php`（不需要 php-rrd 和网络）。

## 离线通知

在后台「通知设置」中开启。每个目标可以在编辑页单独关闭通知。

**判定规则**

- 一轮采集（每分钟一次）里所有探测都失败，算这一轮失败。
- 连续失败达到设定次数（默认 3）就判定离线，发送「离线」通知。设成 2~5 可以避免网络抖动误报。
- 离线期间可以设置每隔 N 分钟提醒一次「仍离线」，默认只提醒一次。
- 重新连通后发送「恢复」通知，附带离线时长。只有发过离线通知的才会发恢复通知。
- 离线期间才打开通知，会在下一轮补发一次「离线」通知。

**Webhook**

| 类型 | 填写 |
|---|---|
| 通用 JSON | 任意地址，收到 POST：`{event, title, text, lines, target, status, time, ts}`，`event` 为 `down` / `still_down` / `up` / `test` |
| 企业微信 | 群机器人地址 `https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=…` |
| 钉钉 | 机器人地址；安全设置用「加签」时填密钥，用「关键词」时添加「离线」「恢复」「测试」 |
| 飞书 | 自定义机器人地址；开启签名校验时填密钥 |
| Discord | 频道 Webhook 地址 |
| Telegram | Bot Token 加 Chat ID |

**邮件**：内置 SMTP 客户端，支持 SSL（465）、STARTTLS（587）和明文（25），不依赖 `mail()` 或本机邮件服务。QQ 邮箱、163 邮箱要在邮箱设置里开启 SMTP，并使用「授权码」而不是登录密码。

两种渠道都有「发送测试」按钮，用的是表单当前填写的值，不需要先保存。通知记录和每个目标的当前状态都显示在同一页。SMTP 密码和加签密钥保存在 `settings.json` 里，页面上不会回显。

## 实现说明

- **探测**：完整实现 Server List Ping（握手 → 状态请求 → Ping/Pong），延迟只取 Ping/Pong 的往返时间，不含 TCP 建连和 DNS 解析。每次探测的超时是整个流程的总时限。
- **RRD**：步长 60 秒，字段为 `p0 p25 p50 p75 p100 loss`，保存精度依次为：1 分钟粒度 25 小时、5 分钟粒度 7 天、15 分钟粒度 35 天、1 小时粒度 1 年。
- **并发**：每个目标单独开一个子进程，并用文件锁防止两轮采集重叠。后台保存目标时会检查一轮采集的最坏耗时，不超过 50 秒。
- **安全**：密码用 bcrypt 哈希保存；所有表单都校验 CSRF；同一 IP 15 分钟内登录失败 5 次即锁定；改密码后其他会话自动失效；登录后的跳转只允许站内地址；首次设置密码需要服务器上生成的令牌。

## 许可证

[MIT](LICENSE)
