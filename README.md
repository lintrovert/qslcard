# QSL 卡片管理系统

为业余无线电台管理 QSL 卡片的收发。QSL 卡用于确认一次无线电通联。系统记录每张寄出的卡片：打印带二维码的标签，对方扫码即可确认收到；同时登记收到的卡片和图片，接收访客的换卡申请，并可与第三方日志系统对接。接入日志系统后，还可以在本站管理通联日志（LogBook），查看 QSO / DXCC 地图，向访客开放公开日志，并把电台状态、来卡申请框等控件嵌入 QRZ.com 个人简介或其他网站。一套安装可以供多个台站账号使用，每个账号的数据相互隔离。

- 后端为 PHP 8.2+ 原生实现的 JSON API，数据和图片存入 MySQL / MariaDB；不需要 Composer，也不需要系统级的定时任务或守护进程。
- 前端为 Vue 3 + Tailwind CSS，源码在 `web/`，构建结果已包含在 `public/` 中，运行时不需要 Node.js。
- 界面和邮件支持中文、英文、日文、法文、俄文。

## 快速启动

需要 PHP 8.2 或更高版本，启用 PDO MySQL、cURL、OpenSSL、mbstring 和 session；图片上传需要 GD，备份需要 Sodium。另需一个 MySQL 8 或 MariaDB 10.4+ 数据库，以及一个能在其中建表的数据库账号。

在项目根目录执行以下命令即可启动本机服务。

```sh
php -d extension=gd -d upload_max_filesize=8M -d post_max_size=10M -S 127.0.0.1:8090 -t . dev-router.php
```

浏览器打开 [本机入口](http://127.0.0.1:8090/)。尚未安装时会自动进入安装页，填写站点名称、数据库连接、管理员账号和密码即可。密码至少 8 个字符、最多 72 字节，至少包含大写字母、小写字母、数字、符号中的两类。邮件和 Wavelog 都可以以后再配置。安装完成后在 `/login` 登录，在「用户设置 → 寄送」填写默认回邮地址，在「用户设置 → 账号与安全」填写台站网格。

`dev-router.php` 与生产环境的 Nginx 规则一致，只开放 `public/`；PHP 内置服务器仅用于本机体验和开发。

## 从一条通联到一张卡片

1. **接收申请。** 访客在「来卡申请」（`/request`）输入呼号，查到与本站的通联后申请纸卡、eQSL 或 Eyeball 卡，并选择直邮或卡片局。没有 Wavelog 时，也可以直接在「卡片寄送」新建寄送记录。
2. **审核与打印。** 在「卡片寄送」审核申请，打印二维码标签、收件地址标签或信封。标签尺寸、偏移和信封排版都可以调整，标签文字随收件人的语言切换。
3. **寄出。** 确认实际寄出后，记录进入“旅途中”。可以填写承运商和运单号，跟踪物流；接入了 Wavelog 时，同时把通联标记为已寄出。
4. **对方签收。** 对方扫描卡片上的二维码，在签收页确认收到，并可留言。签收时间由服务器记录。
5. **登记收到的卡片。** 收到对方的卡片后，登记收卡日期、对方网格和卡片图片。收卡会显示在卡片地图上，也可以开放公开收卡图库。

每一步都可以选择是否给对方发邮件：申请已收到、预计寄出、卡片已寄出、确认收卡提醒、妥收与回卡通知。所有发给对方的邮件默认关闭，在「用户设置 → 邮件模板」中逐项开启并设置延迟；已关闭的邮件也可以在「卡片寄送」手动发送。

## 通联日志与地图

以下功能需要先接入 Wavelog（卡片地图除外）。

- **LogBook**（`/logbook`）：浏览本站保存的通联日志。所有页面以本站数据为准，Wavelog 为辅：打开网站时和页面打开期间约每 1 分钟与 Wavelog 同步一次，先把本站的修改、新增和导入的 QSO 写入 Wavelog，再检查 Wavelog 是否有变化，有变化才拉取，新的来卡申请也在同一次同步中读入。可以按记录类型（全部 QSO 或已收到 QSL 卡的）、呼号和通联时间（UTC）筛选。
  - **新增、修改、删除 QSO**，结果立即写入 Wavelog，需要 Wavelog API v2 密钥带 `qso:write` 和 `qso:delete` 权限。Wavelog 暂时连不上时，修改先保存在本站，恢复连接后自动写回，冲突时以本站为准。尚未写入 Wavelog 的 QSO 列在“待写入 Wavelog”中。已有寄送记录、回卡安排或收卡图片的 QSO 要先处理这些记录才能删除。
  - **统计**：总数、不同呼号、已确认 QSO，按波段、模式、年份、最近 24 个月、UTC 小时、大洲分布，通联最多的 DXCC 实体，以及纸质 QSL、eQSL、LoTW 的确认情况。
  - **导入与导出**：ADIF 导入和导出；当前筛选结果导出为 CSV、Excel（.xlsx），或生成最近若干条 QSO 的 PNG 图片。
- **地图**（侧栏的「地图」分组）：
  - QSO 地图（`/qso-map`）按网格汇总通联，可按呼号、波段、模式和台站筛选，用圆点、到本台的连线或热力图显示，可切换为 3D 地球。
  - DXCC 地图（`/dxcc`）显示通联过和已确认的 DXCC 实体。
  - 卡片地图（`/card-map`）显示收到的卡片。
  - 三张地图默认使用同一底图，也可以在「用户设置 → 地图」为每张地图单独选择。
- **公开日志**（`/log?station=呼号`）：系统管理员在「系统设置 → 站点功能」允许后，各账号可以在「用户设置 → 个性化」开放自己的公开日志，访客看到的页面标题为“通联日志”。访客可以看到通联统计、最近 QSO（可翻页）、通联日历和通联热力图，并查询自己的呼号是否在日志中，再直接申请 QSL 卡片。公开日志不显示对方姓名、QTH、备注和完整网格，通联时间默认只显示日期。
- **控件**（「用户设置 → 控件」）：电台状态、QSL 卡片申请和 QSO 日志三个控件，可以嵌入 QRZ.com 个人简介或任何网站。每个控件可以单独开关，选择深色或浅色、大小，并一键复制链接和嵌入代码。电台状态（`/widgets/on_air/呼号`）参考 Wavelog 的 On-Air 控件，显示本台是否在线以及电台的频率、模式和波段，数据来自 Wavelog 的电台（CAT）记录。控件不需要脚本，日志框的翻页和查询都在框内完成。

## 账号与页面

| 身份 | 可用操作 |
| --- | --- |
| 系统管理员 | 安装后的第一个账号。管理全部功能，审核成员注册、发放邀请码、按功能授权或停用成员，配置发信服务器，创建和校验备份 |
| 成员账号 | 拥有独立的业务数据库，管理自己台站的寄送、收卡、申请、邮件模板和 Wavelog 对接；可用的功能由系统管理员授权 |
| 访客 | 提交来卡申请，扫码签收，浏览公开收卡图库和公开日志；不需要账号 |

主要页面：`/` 首页（各寄送阶段的数量、收到的 QSL、LogBook QSO、待确认的 eQSL 凭证和最近操作，只读本站数据库，打开很快），`/shipments` 卡片寄送，`/received` 收到的 QSL，`/logbook` LogBook，`/qso-map` QSO 地图，`/dxcc` DXCC 地图，`/card-map` 卡片地图，`/eqsl` eQSL 凭证，`/account` 用户设置（含邮件模板，旧地址 `/notifications` 自动跳转），`/system` 系统设置（仅系统管理员，旧地址 `/platform` 自动跳转）；访客页面为 `/request`、`/confirm`、`/gallery`、`/log`、`/login`、`/register`、`/password-reset`。旧的 `/<页面>.html` 地址和原来的日志地址 `/wavelog` 会跳转到新地址，已打印的二维码不受影响。

「用户设置」（`/account`）是每个账号自己的设置，分为九个栏目（成员账号另有「邀请码」）：

| 栏目 | 内容 |
| --- | --- |
| 账号与安全 | 台站网格、管理员邮箱、修改密码、绑定 Google / Microsoft 账号用于登录、登录安全和账号安全记录 |
| Wavelog 配置 | Wavelog 连接、授权台站和连接测试 |
| 个性化 | 来卡申请与 eQSL 卡、公开日志 |
| 控件 | 电台状态、QSL 卡片申请、QSO 日志三个可嵌入控件的开关、外观、大小、链接和嵌入代码 |
| 寄送 | 默认回邮地址、物流自动查询 |
| 地图 | 默认底图和每张地图的底图；成员可以直接使用系统管理员的站点地图（看不到其地址和密钥），也可以改用自己的地图 |
| 邮件 | 发信邮箱（全站邮箱或自己的 SMTP 邮箱，内置常用邮箱的服务器设置和官方教程链接；Gmail、Outlook、Microsoft 365 可用账号授权代替密码）、签收提醒 |
| 邮件模板 | 发给对方和本站的各类邮件模板（五种语言）与发信测试 |
| 数据 | 业务操作记录，可设置保留期，过期记录移入归档后仍可按日期查看和导出 |

「系统设置」（`/system`）只有系统管理员可以看到：

| 栏目 | 内容 |
| --- | --- |
| 账户管理 | 创建账号，成员审核、功能授权、图片存储配额、封禁和删除；账号登录和账号授权发信共用的 Google / Microsoft OAuth 应用 |
| 站点功能 | 访客来卡申请、eQSL 卡申请、公开日志、公开收卡图库、外站控件、寄卡邮件通知、签收提醒、Wavelog 实时同步、开放注册、邀请码的全站开关，每项可恢复默认（见[站点功能](docs/site-features.md)） |
| 注册与邀请 | 邀请码有效期、邀请码和注册入口 |
| 系统功能 | 成员默认图片配额、全站页脚信息 |
| 发信服务器 | SMTP 设置与连接测试：选择邮箱服务商自动填好服务器，Gmail、Outlook、Microsoft 365 可用账号授权（OAuth）发信，所用 OAuth 应用在“账户管理”中设置 |
| 数据备份 | 整站加密备份的创建、校验和删除 |
| 操作记录 | 平台操作记录，可设置保留期，过期记录移入归档后仍可按日期查看和导出 |

更完整的功能说明见[功能清单与实现方式](docs/features-and-implementation.md)。

## 部署、数据和备份

部署为正式站点时，把 `public/`、`backend/`、`database/` 上传到服务器，将 Web 服务器的文档根目录设为 **`public/`**，并启用 HTTPS。

- Apache：启用 `public/.htaccess`（需要 `mod_rewrite`、`mod_headers`）。
- Nginx：参照 [nginx.example.conf](docs/nginx.example.conf)，修改域名、证书和 PHP-FPM socket。示例中单独配置了可以被其他网站嵌入的控件地址：来卡申请框（`/widget`、`/widgets/qcr/呼号`）、公开日志框（`/widgets/log/呼号`）和电台状态（`/widgets/on_air/呼号`）。

开放安装页之前，先按[上线安全检查](docs/security-release.md)确认配置、测试、日志等路径无法从网络访问，并限制只有自己能打开安装页。推荐 PHP 配置 `upload_max_filesize=8M`、`post_max_size=10M`、`memory_limit=128M`，MySQL `max_allowed_packet` 至少 16MB。

| 路径或数据 | 用途 |
| --- | --- |
| MySQL 本站数据库 | 寄送记录、申请、收卡图片、设置、模板和审计记录；图片也保存在数据库中 |
| MySQL 成员数据库 | 开通多账号后，每个成员一个独立的业务数据库 |
| `backend/config.php` | 站点名称、数据库连接、管理员和邮件设置，由安装器生成 |
| `backend/install.lock` | 安装锁，存在时安装页不可用 |
| `backend/tenant-config/.vault-runtime.php` | 运行密钥，用于加密保存 Wavelog 连接、物流接口密钥等凭据 |
| `backend/tenant-config/.invite-key.php` | 邀请码密钥，开通邀请码后生成 |
| `public/config.js` | 前端使用的接口地址和公开签收页地址 |
| `backend/wavelog-db.config.php`、`backend/oqrs.config.php` | 可选：Wavelog 原库连接和来卡申请设置 |
| `backend/cache/` | 运行缓存和后台任务标记，丢失后自动重建 |

运行密钥丢失后，已保存的加密凭据将无法解开，因此它必须和数据库一起备份。整站备份使用命令行工具，会把平台库、各成员业务库、图片和恢复所需的配置一起加密：

```sh
php backend/cli/backup.php keygen --password-file=/srv/qsl-private/backup-password.txt
php -d memory_limit=256M backend/cli/backup.php create --file=/srv/qsl-backups/site.qslbackup --password-file=/srv/qsl-private/backup-password.txt
php -d memory_limit=256M backend/cli/backup.php verify --file=/srv/qsl-backups/site.qslbackup --password-file=/srv/qsl-private/backup-password.txt
```

密码文件和备份文件都放在网站目录之外，并分开保存。恢复只写入新的空数据库，拒绝覆盖已有数据，步骤见[备份与恢复](docs/backup-and-restore.md)。系统管理员也可以在「系统设置 → 数据备份」创建和校验备份。

**更新：** 先备份，再上传新代码。保留上表中的配置、密钥、安装锁和 `backend/cache/`，其余文件可以直接覆盖。新版本需要的数据表和字段会在下次访问时自动补齐，不需要手动导入 SQL。

**重装：** 限制外部访问后删除 `backend/install.lock`，再打开安装页。使用同一个数据库时会保留业务数据，重置管理员和服务端配置。

## 配置

| 内容 | 位置 |
| --- | --- |
| 站点名称、数据库、管理员、时区、CORS | `backend/config.php`（参考 `backend/config.example.php`） |
| 发信服务器（SMTP） | 安装器，或登录后在「系统设置 → 发信服务器」修改 |
| 前端接口地址、公开签收页地址 | `public/config.js`（参考 `public/config.example.js`） |
| Wavelog 连接 | 登录后在「用户设置 → Wavelog 配置」填写，加密保存在数据库 |
| 回邮地址、台站网格、地图底图（默认和每张地图）、公开日志、控件、发信邮箱、物流查询 | 登录后在「用户设置」中修改，保存在数据库 |
| 页脚信息、各功能的全站开关（如是否允许开放公开日志，默认关闭） | 系统管理员在「系统设置 → 系统功能」和「系统设置 → 站点功能」设置 |

**前后端分域部署：** 在 `public/config.js` 中覆盖默认值，并在 `backend/config.php` 的 `app.cors_allowed_origins` 中填写准确的前端来源。未配置时只允许同域访问。

```javascript
window.QSL_CONFIG = {
  apiBase: 'https://api.example.com/api',
  publicPage: 'https://qsl.example.com/confirm',
  adminToken: ''
};
```

**Wavelog 来卡申请（可选）：** 根据 `backend/wavelog-db.config.example.php` 和 `backend/oqrs.config.example.php` 创建配置，设置 `enabled=true` 和 `station_ids` 白名单，并在 Wavelog 中为对应电台开启 OQRS。数据库账号需要 `station_profile`、`oqrs` 的 SELECT 和 `oqrs` 的 INSERT；频率和时间匹配还需要 QSO 主表、`qsl_images`、`eQSL_images` 的 SELECT，手动确认收卡需要 QSO 主表收卡字段的 UPDATE。在卡片寄送的申请详情中删除未同意的申请需要 `oqrs` 的 DELETE（没有时只提示，不删除）。数据库跨公网连接时请配置 `ssl_ca` 并确认 TLS，或使用私网连接。申请的审核状态只保存在本站，确认实际寄出后才把 Wavelog 的申请标记为完成。

## 开发与验证

HTTP 入口在 `public/`（页面、`api/*.php`、`install.php`），业务逻辑在 `backend/lib/`，命令行工具在 `backend/cli/`，数据库结构在 `database/`，前端源码在 `web/`。

修改前端后重新构建，结果写入 `public/app/` 和 `public/<页面>.html`；新增管理页面时加入 `web/src/router.ts` 和侧栏 `web/src/lib/nav.ts`，访客页面加入 `web/src/public/router.ts`，页面名都要加入 `web/scripts/publish.mjs`。

```sh
cd web
npm install
npm run build
```

测试分三类，都不会使用已部署站点的数据：

```sh
php tests/run-backend.php
php tests/schema-smoke.php
node tests/i18n-coverage.cjs
node tests/shipments-ui.cjs
```

- **后端测试**（`tests/*-smoke.php`）：每个测试创建并删除自己的临时数据库，需要本机 MySQL/MariaDB（监听 127.0.0.1:3306）和建库权限，数据库账号由 `QSL_TEST_DB_USER`、`QSL_TEST_DB_PASSWORD` 指定。它们覆盖自动建表与迁移、安装与登录、多账号隔离、申请与回卡、邮件、物流、LogBook 的修改与离线写回、公开日志、控件、备份恢复等流程；邮件和第三方接口都使用模拟实现。`php tests/run-backend.php` 依次运行全部后端测试并汇总结果，Windows、Linux 和 macOS 通用；在后面写上测试名可只运行其中几项，例如 `php tests/run-backend.php schema-smoke mail-smoke`。`tests/local-env.ps1` 是一个 Windows 本机测试环境示例，可按自己的环境修改。
- **浏览器测试**（`tests/*-ui.cjs`）：使用 Playwright 和 Chrome，多数模拟接口，先在 8090 端口运行本机服务；`QSL_NODE_MODULES` 指向包含 Playwright 的 `node_modules`。不需要安装，也不需要复制配置文件：测试经 `tests/playwright.cjs` 打开页面，尚未安装的目录也能直接运行。
- **翻译检查**：`tests/i18n-coverage.cjs` 检查页面文字和服务器提示在五种语言词典中是否齐全。

开发待办及验收条件见 [TODO](docs/TODO.md)。

## 文档

- [功能清单与实现方式](docs/features-and-implementation.md)
- [统一卡片寄送](docs/unified-shipments.md)、[QSL 申请与回卡](docs/reply-plans.md)
- [寄卡通知](docs/shipping-notifications.md)、[标签与信封打印](docs/label-printing.md)
- [QSO 频率与申请输入](docs/frequency-and-request-inputs.md)
- [收卡图片与地图](docs/received-gallery.md)、[公开日志](docs/public-log.md)、[控件](docs/widgets.md)
- [多账号平台](docs/multi-account.md)、[平台操作记录](docs/platform-audit.md)、[操作记录保留期与归档](docs/audit-retention.md)
- [账号管理与恢复](docs/account-security.md)、[忘记密码与自动发信](docs/password-recovery.md)
- [发信邮箱与账号授权](docs/mail-oauth.md)、[用 Google / Microsoft 账号登录](docs/login-oauth.md)
- [备份与恢复](docs/backup-and-restore.md)、[上线安全检查](docs/security-release.md)
- [语言](docs/languages.md)

## 安全提示

- 网站根目录必须是 `public/`；`backend/`、`database/`、`tests/`、`docs/` 不能从网络访问。
- 扫码签收链接包含签收凭据，不要公开发布。
- 只有三个控件地址（来卡申请框、公开日志框、电台状态）可以被其他网站嵌入，它们只读、不含脚本；其余页面禁止被嵌入。
- 会话 Token 存在浏览器 sessionStorage；CORS 不能代替鉴权。
- 访客的来卡申请、扫码签收和公开图库有频率上限，凭证图片和提醒邮件有每日配额，数字集中在 `backend/lib/rate-limit.php`（见[上线安全检查](docs/security-release.md)）。
- 普通账号的 Wavelog 自定义连接只允许公网地址，服务器仍应设置出口防火墙。
- 标签打印使用浏览器打印，打印机驱动的纸张必须与标签尺寸一致，缩放设为 100%。

## 许可证

本项目以 [MIT 许可证](LICENSE) 发布。随附的第三方组件沿用各自的许可证：前端依赖见 `web/package.json`，浏览器库见 `public/vendor/README.md`，后端邮件库见 `backend/vendor/phpmailer/`。
