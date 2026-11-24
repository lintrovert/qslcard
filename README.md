# QSL 卡片管理系统

面向业余无线电台的 QSL 卡片管理系统：管理寄出的卡片（打印标签、对方扫码签收、物流跟踪、邮件通知），登记收到的卡片（图片、地图、公开图库），接收访客的换卡申请，并可与 [Wavelog](https://www.wavelog.org/) 日志对接。

- 后端：PHP 8.2+ 原生实现的 JSON API，数据和图片存入 MySQL / MariaDB；不需要 Composer，也不需要系统级的定时任务或守护进程。
- 前端：Vue 3 + Tailwind CSS，源码在 `web/`，构建结果已包含在 `public/` 中，生产环境不需要 Node.js。
- 界面和邮件支持中文、英文、日文、法文、俄文。
- 支持多账号：每个成员有独立的业务数据库，由系统管理员审核、授权和管理。

## 主要功能

| 模块 | 内容 |
| --- | --- |
| 卡片寄送 | 本站卡片、Wavelog 纸卡申请和回卡安排在同一个列表中：审核、待寄出、旅途中、已送达；筛选、排序、跨页批量选择、CSV 导出；确认实际寄出后同步 Wavelog |
| 标签与信封打印 | 二维码标签、收件地址标签、回邮地址标签，多种预设尺寸和自定义尺寸、偏移校准；信封模式支持拖拽排版、邮编格、批量打印；标签文字随收件人语言切换 |
| 扫码签收 | 每张卡有专属链接和二维码，对方扫码即可确认收到并留言，无需登录 |
| 物流跟踪 | 承运商、运单号、物流时间线；可选接入 17TRACK、快递100、51Tracking 自动或手动查询；可选择是否向访客公开 |
| 收卡管理 | 登记收到的卡片、网格和多张图片；收卡地图（Maidenhead 网格、聚合标点）；可选的公开收卡图库 |
| 来卡申请 | 访客按呼号查询通联记录后申请纸卡、eQSL 或 Eyeball 卡；支持频率或波段、UTC/UTC+8 时间匹配；可嵌入其他网站（iframe 小控件） |
| Wavelog 对接 | 分页直读 QSO、收卡状态写回、本地完整日志镜像（Wavelog 不可用时离线使用）、ADIF 导入导出、DXCC 地图 |
| 邮件 | SMTP 或 PHP `mail()`；寄卡通知、卡片已寄出、确认收卡提醒、申请受理、妥收回卡等模板，五种语言，可附双语；每类邮件可单独开关并设置延迟；所有发给对方的邮件默认关闭，可在寄送页手动补发 |
| 账号与安全 | 网页安装、登录限流、会话管理、邮箱验证、找回密码、登录安全记录、业务操作审计、平台操作审计 |
| 多账号平台 | 注册审核、邀请码、按功能授权、临时或长期封禁、图片存储配额 |
| 备份 | 命令行和网页加密备份（平台库、各账号业务库、图片和恢复所需的配置），独立校验，命令行恢复 |

更完整的说明见[功能清单与实现方式](docs/features-and-implementation.md)。

## 运行环境

- PHP 8.2 或更高版本，扩展：PDO MySQL、cURL、OpenSSL、mbstring、Session；图片上传需要 GD（EXIF 用于 JPEG 方向）；备份需要 Sodium。
- MySQL 8 或 MariaDB 10.4+（InnoDB、utf8mb4）。安装时程序会自动建表，数据库账号需要 CREATE / ALTER 权限；多账号平台还需要建库权限。
- Nginx 或 Apache，必须使用 HTTPS。
- 推荐 PHP 配置：`upload_max_filesize=8M`、`post_max_size=10M`、`memory_limit=128M`；MySQL `max_allowed_packet` 至少 16MB。

## 目录结构

```text
public/      网站根目录（唯一对外开放的目录）：页面、前端构建结果、api/*.php、install.php
backend/     服务端程序（lib/、cli/、vendor/）和本地配置，不能放在网站根目录内
database/    建表 SQL，程序自动使用，必须随程序一起上传
web/         前端源码（Vue 3），修改后用 npm run build 重新生成 public/ 中的页面
tests/       后端和浏览器测试，不要上传到服务器
docs/        说明文档
```

## 安装

1. 准备一个空的数据库和数据库账号。
2. 把 `public/`、`backend/`、`database/` 上传到服务器，并把网站根目录（Document Root）指向 `public/`。
   - Apache：启用 `public/.htaccess`（需要 `mod_rewrite`、`mod_headers`）。
   - Nginx：参照 [docs/nginx.example.conf](docs/nginx.example.conf)，修改域名、证书和 PHP-FPM socket。
3. 安装前先按[上线安全检查](docs/security-release.md)确认配置、测试、日志等路径无法从网络访问，并限制只有自己能打开安装页。
4. 打开 `https://你的域名/install.php`，填写站点名称、数据库连接、管理员账号和密码。密码至少 8 个字符、最多 72 字节，至少包含大写字母、小写字母、数字、符号中的两类。邮件和 Wavelog 可以以后再配置。
5. 安装完成后打开 `https://你的域名/login` 登录，在“设置”中填写默认回邮地址、台站网格和地图源。

安装器会生成 `backend/config.php`、`public/config.js`、`backend/install.lock` 和 `backend/tenant-config/.vault-runtime.php`（加密密钥）。这些文件保存本站的配置和加密密钥，请和数据库一起备份；运行密钥丢失后，已保存的加密凭据将无法解开。

### 更新

更新代码前先备份数据库和上述本地文件。更新时保留 `backend/config.php`、`backend/tenant-config/`、`backend/install.lock`、`public/config.js` 和 `backend/cache/`，其余文件可直接覆盖。新版本需要的数据表和字段会在下次访问时自动补齐，不需要手动导入 SQL。

### 重装

在服务器上限制外部访问后，删除 `backend/install.lock` 再打开安装页。使用同一个数据库时会保留业务数据，重置管理员和服务端配置；普通代码更新不需要删除安装锁。

## 配置

| 内容 | 位置 |
| --- | --- |
| 站点名称、数据库、管理员、时区、CORS | `backend/config.php`（由安装器生成，参考 `backend/config.example.php`） |
| 发信服务器（SMTP） | 安装器，或登录后在“邮件模板”页修改（仅系统管理员） |
| 前端 API 地址、公开确认页地址 | `public/config.js`（参考 `public/config.example.js`） |
| Wavelog 连接 | 登录后在“设置 → 站点”或 Wavelog 配置页填写，加密保存在数据库 |
| Wavelog 原库连接（来卡申请写入 OQRS） | `backend/wavelog-db.config.php`（参考同名 `.example.php`） |
| 来卡申请开关和电台白名单 | `backend/oqrs.config.php`（参考同名 `.example.php`） |
| 回邮地址、台站网格、地图源、页脚、物流查询 | 登录后在“设置”中修改，保存在数据库 |

### 前后端分域部署

页面会先后加载 `config.example.js` 和 `config.js`，后者覆盖默认值：

```javascript
window.QSL_CONFIG = {
  apiBase: 'https://api.example.com/api',
  publicPage: 'https://qsl.example.com/confirm',
  adminToken: ''
};
```

同时在 `backend/config.php` 的 `app.cors_allowed_origins` 中填写准确的前端来源，例如 `['https://qsl.example.com']`。未配置时只允许同域访问。

### Wavelog 来卡申请（可选）

1. 根据 `backend/wavelog-db.config.example.php` 创建 Wavelog 原库连接配置。
2. 根据 `backend/oqrs.config.example.php` 创建配置，设置 `enabled=true` 和 `station_ids` 白名单。
3. 在 Wavelog 中为对应电台开启 OQRS。
4. 数据库账号需要 `station_profile`、`oqrs` 的 SELECT，`oqrs` 的 INSERT；频率和时间匹配还需要 QSO 主表、`qsl_images`、`eQSL_images` 的 SELECT；手动确认收卡需要 QSO 主表收卡字段的 UPDATE。
5. 数据库跨公网连接时请配置可信的 `ssl_ca` 并确认 TLS，或使用私网连接。

申请写入 Wavelog 的 `oqrs` 表，本站审核、同意、待寄出等状态只保存在本站；确认实际寄出后才把 Wavelog 的申请标记为完成，并写入 QSO 的 `QSL_SENT`。Wavelog 升级后请重新验证兼容性。

## 页面

| 地址 | 用途 | 访问者 |
| --- | --- | --- |
| `/shipments` | 卡片寄送：申请审核、打印、邮件、物流、确认寄出 | 管理员 |
| `/received` | 收到的 QSL：地图、列表、公开图库开关 | 管理员 |
| `/wavelog`、`/dxcc` | QSO 日志、DXCC 地图 | 管理员（需 Wavelog） |
| `/eqsl` | 核验访客提交的 eQSL 凭证 | 管理员（需 Wavelog） |
| `/notifications` | 邮件模板、发送时机、发信服务器 | 管理员 |
| `/account` | 设置：账号与安全、站点、寄送、邮件、数据备份 | 管理员 |
| `/platform` | 账号平台：成员审核、权限、邀请码、操作记录 | 系统管理员 |
| `/request` | 来卡申请 | 公开 |
| `/confirm?token=…` | 扫码签收 | 持有专属链接的人 |
| `/gallery` | 公开收卡图库（默认关闭） | 公开 |
| `/login`、`/register`、`/password-reset` | 登录、注册、找回密码 | 公开 |

`/` 会跳转到 `/shipments`；旧的 `/<页面>.html` 地址会 301 跳转到新地址，已打印的二维码不受影响。

## 开发

### 前端

```powershell
cd web
npm install
npm run build
```

`npm run build` 会做类型检查、构建，并把结果写入 `public/app/` 和 `public/<页面>.html`。新增页面时，要把页面名加入 `web/scripts/publish.mjs` 和 `web/src/router.ts`。

### 本地运行

```powershell
php -d extension=gd -d upload_max_filesize=8M -d post_max_size=10M -S 127.0.0.1:8090 -t . dev-router.php
```

然后打开 <http://127.0.0.1:8090/>。`dev-router.php` 与生产 Nginx 规则一致，只开放 `public/`；PHP 内置服务器仅用于开发。

### 测试

- 后端：`tests/run-backend.ps1` 依次运行自包含的后端测试，每个测试都会创建并删除临时数据库，需要本机 MySQL/MariaDB 和建库权限。`tests/local-env.ps1` 是一个本地测试环境示例（PHP、MariaDB 和 Playwright 的路径），可按自己的环境修改。
- 浏览器：`tests/*-ui.cjs` 使用 Playwright 和 Chrome，大多模拟接口，需要先在 8090 端口运行本地服务；`QSL_NODE_MODULES` 指向包含 Playwright 的 `node_modules`。
- 翻译：`node tests/i18n-coverage.cjs` 检查五种语言的词典是否完整。

不要对生产站点运行测试。已知的测试问题见[待办](docs/TODO.md)。

## 文档

- [功能清单与实现方式](docs/features-and-implementation.md)
- [统一卡片寄送](docs/unified-shipments.md)、[QSL 申请与回卡](docs/reply-plans.md)
- [寄卡通知](docs/shipping-notifications.md)、[标签与信封打印](docs/label-printing.md)
- [QSO 频率与申请输入](docs/frequency-and-request-inputs.md)
- [收卡图片与地图](docs/received-gallery.md)
- [多账号平台](docs/multi-account.md)、[平台操作记录](docs/platform-audit.md)
- [账号管理与恢复](docs/account-security.md)、[忘记密码与自动发信](docs/password-recovery.md)
- [备份与恢复](docs/backup-and-restore.md)
- [语言](docs/languages.md)
- [上线安全检查](docs/security-release.md)
- [待办与路线图](docs/TODO.md)

## 安全提示

- 网站根目录必须是 `public/`；`backend/`、`database/`、`tests/`、`docs/` 不能从网络访问。
- 扫码签收链接包含签收凭据，不要公开发布。
- 会话 Token 存在浏览器 sessionStorage；CORS 不能代替鉴权。
- 普通账号的 Wavelog 自定义连接只允许公网地址，但服务器仍应设置出口防火墙。
- 标签打印使用浏览器打印，打印机驱动的纸张必须与标签尺寸一致，缩放设为 100%。

## 许可证

本项目以 [MIT 许可证](LICENSE) 发布。

## 第三方组件

前端依赖见 `web/package.json`，随附的浏览器库及其许可证见 `public/vendor/README.md`，后端邮件库见 `backend/vendor/phpmailer/`。这些组件各自沿用其原有许可证。
