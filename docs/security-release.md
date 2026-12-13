# 上线安全检查

上线前按本文检查 Web 服务器规则和运行环境。本文不是渗透测试报告；通过这些检查只代表常见的配置错误已经排除。

## 程序内置的防护

1. 未配置管理员认证时不提供免登录回退。即使来源为回环地址或请求带伪造代理头，后台也返回 503。
2. 网站根目录是 `public/`，Apache 使用 `public/.htaccess` 白名单，只开放页面、API 和前端静态资源。日志、配置、SQL、测试、文档、备份、以点开头的文件及任意其他 PHP 不对外开放。
3. PHP 内置服务器只能配合 `dev-router.php` 白名单使用（仅本地开发）。
4. API 统一添加禁止缓存、禁止 MIME 猜测、禁止被 iframe 嵌入、不发送 Referrer 的响应头，CSP 限制 `script-src 'self'`。
5. 普通请求最多 1MB，multipart 上传最多 10MB，单张图片 8MB 并限制像素。JSON 必须为对象且最多 32 层。
6. 公开签收 Token 必须为 32 位小写十六进制，异常参数在查询之前拒绝。
7. 普通账号的 Wavelog 自定义连接只允许公网单播地址；连接时校验所有 DNS 结果并固定 IP。主管理员明确授权的内网连接仍然保留，因此服务器仍需出口防火墙。

## Web 服务器配置

### Apache 2.4

启用 `mod_rewrite`、`mod_headers`、`mod_authz_core`，站点目录需要 `AllowOverride All` 或等效授权，网站根目录指向 `public/`。PHP 必须正确执行，不能作为静态文件提供；保持目录列表关闭。规则采用默认拒绝，不要为了消除 403 删除规则。Apache 忽略 `.htaccess` 时程序无法保护静态文件，必须用下面的 HTTP 验收确认规则实际生效。[Apache 配置作用域说明](https://httpd.apache.org/docs/2.4/sections.html)

### Nginx / PHP-FPM

参照 [nginx.example.conf](nginx.example.conf) 配置站点，修改域名、证书路径和 PHP-FPM socket，根目录指向本项目的 `public/`。示例按根路径部署设计；子目录部署需要同步修改路径并重新验收。它应替代站点原有的宽泛 PHP/静态文件规则，不要追加在会优先匹配的旧规则之后。执行 `nginx -t` 后重载，并按下表验收。[Nginx location 与 try_files](https://nginx.org/en/docs/http/ngx_http_core_module.html)

### 本地开发

```powershell
php -d extension=gd -d upload_max_filesize=8M -d post_max_size=10M -S 127.0.0.1:8090 -t . dev-router.php
```

只绑定回环地址。开发路由不能代替生产 Web 服务器。

## 上线前必须完成

- [ ] 使用受支持的 PHP 8.2+，启用 HTTPS；生产 `display_errors=Off`、`log_errors=On`，错误日志放在网站目录之外。
- [ ] 只上传运行所需文件（`public/`、`backend/`、`database/`），不上传 `tests/`、日志、备份或任何含连接资料的文档。
- [ ] 首次安装前限制安装器只能由部署者访问（IP 白名单或服务器级认证）。安装完成后确认 `backend/install.lock` 存在，生产额外禁用 `install.php`，受控重装时再临时放行。
- [ ] 迁移现有站点时保留运行密钥、配置、安装锁和数据库，不得用示例文件覆盖。
- [ ] 更换曾经泄露过的密码和 API Token。加密存储不能撤销已经泄露的凭据。
- [ ] 前后端分域时设置明确的 CORS 允许来源；确认 `public/config.js` 只有公开配置，`adminToken` 为空。
- [ ] 限制本站数据库账号权限以及 Wavelog 数据库的台站与写权限；数据库跨公网连接时启用 TLS 或使用私网/隧道。
- [ ] 为 PHP 运行账号设置出口防火墙，禁止访问云元数据地址、未授权内网和管理端口。
- [ ] 完成一次加密备份与隔离恢复演练，确认能恢复，而不仅是备份命令执行成功。
- [ ] 验证登录、找回密码邮件、图片上传和打印预览。

## HTTP 验收

不带登录凭据检查。不要在未受保护的站点上运行测试 PHP 文件。

| 路径/请求 | 预期 |
| --- | --- |
| `/login` 与前端 JS/CSS | 200，正确 MIME；不是源代码下载 |
| `/api/cards.php` | 已安装站点 401；不能返回业务数据 |
| `/backend/config.php`、`/backend/lib/bootstrap.php` | 403/404 |
| `/database/schema.sql`、`/README.md` | 403/404 |
| `/tests/shipments-ui.cjs` | 403/404 |
| `/.env`、`/.htaccess`、`/config.js.bak` | 403/404 |
| `/api/cards.php/extra` | 403/404，不能按 PATH_INFO 绕过 |
| `/install.php`（安装完成后） | 403/404 |
| API 响应头 | `Cache-Control: no-store`、`X-Content-Type-Options: nosniff`、`X-Frame-Options: DENY`、`Referrer-Policy: no-referrer` |

任一配置、测试或日志路径返回 200 时，先关闭注册并修复服务器规则；“PHP 返回空白页”不等于目录已经封禁。

## 公开接口限流与配额

访客（未登录）能触发的操作都有上限，超过时返回 429 和 `Retry-After`（秒），提示为整句、有五种语言，不透露用量。计数保存在服务器本地的 `backend/cache/limits/`（每个计数一个加锁的小文件，固定时间窗），不增加数据库往返；“每个网络”指一个 IPv4 地址或一个 IPv6 /64，“每个站点”指系统管理员的站点或某个成员的站点。磁盘不可用时放行并写日志。数字集中在 `backend/lib/rate-limit.php` 的 `QSL_LIMITS`。

| 操作 | 上限 |
| --- | --- |
| 来卡申请提交 | 每个地址 15 分钟 5 次（原有，数据库计数）；每个站点每小时 60 次（只计实际建立申请的提交，格式错误不计） |
| 来卡申请查询（按呼号查 QSO、核对时间和日期） | 每个地址 15 分钟 60 次（原有）；每个站点每小时 600 次 |
| 扫码签收页打开 | 每个网络 15 分钟 60 次（找不到的链接也计数，防止猜测链接） |
| 扫码签收、留言 | 每个网络 15 分钟 10 次；每个站点每小时 200 次；被拒绝时卡片状态和留言都不改变 |
| 公开图库 | 列表每个网络 15 分钟 60 次；图片每个网络 15 分钟 1500 次（一页有很多缩略图） |
| 访客上传 eQSL 凭证图片 | 每个站点最近 24 小时 50 张、合计 100 MB（包括系统管理员的站点）；超过时访客只看到“本站暂时无法接收凭证图片，请稍后再试或直接联系电台。”。成员原有的图片存储配额照常 |
| 新申请提醒邮件（发给台站主人） | 每个站点每天 50 封；超过后申请照常进入卡片寄送，只是不再发提醒 |
| 注册验证码邮件 | 全部邮箱合计每小时 30 封（另有原来的同一邮箱 60 秒冷却、每小时 5 封，同一地址 15 分钟 5 次） |

站点级的上限（每个站点、全部邮箱合计）被触发时，在该站点的业务操作记录中记一条“访客操作达到本站上限”（每天每类一次，只记类别，不记地址、邮箱和次数）。登录、找回密码、邮箱验证码和注册原有的限流不变；找回密码只发往已验证邮箱，不会被用来给陌生地址发信。测试：`tests/visitor-limits-smoke.php`。

## 随附依赖

- 后端邮件库 PHPMailer 7.5.0（`backend/vendor/phpmailer`，只随附 PHPMailer.php、SMTP.php、Exception.php），包含 2026-12-04 公布的安全修复，其中与本项目相关的有 STARTTLS 之前残留数据被当作加密后的服务器回复（GHSA-48ww-9fvv-776g）、国际化域名转换（GHSA-jr68-w5cp-4rp7）、发件人名称引号处理（GHSA-wpxm-6j67-ccr4）和 `html2text()` 正则回溯（GHSA-8pm4-gwh7-hq8h）。
- `web/` 的 npm 依赖以 `npm audit` 检查；`public/vendor` 中的浏览器库版本见 `public/vendor/README.md`。升级随附库后重新运行邮件和页面测试。

## 相关测试

- `tests/http-security-smoke.php`：临时站点验证路由、目录拒绝、认证、请求边界和 Token 参数。
- `tests/integration-network-smoke.php`：不连外网的 IPv4/IPv6 地址策略和可信例外测试。
- `tests/visitor-limits-smoke.php`：访客频率上限、每日配额、IPv6 /64 合并计数和计数目录不可用时放行。
- `tests/platform-smoke.php`、`tests/install-smoke.php`、`tests/password-recovery-smoke.php`：临时数据库验证多账号、安装、登录、签收、邮箱与密码找回，邮件使用模拟实现。

仍需自行评估：更完整的 XSS 策略，以及上面的上限是否适合自己站点的访问量。
