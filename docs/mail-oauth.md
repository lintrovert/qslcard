# 发信邮箱：服务商预设与账号授权（OAuth）

全站发信服务器（系统设置 → 发信服务器）和成员自己的发信邮箱（用户设置 → 邮件 → 使用自己的邮箱）用同一套邮箱选择：先选服务商，服务器、端口和加密方式自动填好；只有“自定义”才手填。Gmail、Outlook 和 Microsoft 365 可以用账号授权（OAuth 2.0）发信，不必填写密码。

## 服务商

| 服务商 | 服务器 | 登录方式 |
| --- | --- | --- |
| QQ 邮箱 / 163 / 126 | 各自的 SMTP，465 SSL/TLS | 授权码 |
| Gmail | smtp.gmail.com，465 SSL/TLS | Google 账号授权，或应用专用密码 |
| Outlook.com（含 Hotmail、Live） | smtp-mail.outlook.com，587 STARTTLS | 只能用 Microsoft 账号授权（微软已不接受个人邮箱用密码发信） |
| Microsoft 365（工作或学校账号） | smtp.office365.com，587 STARTTLS | Microsoft 账号授权，或账号密码（微软从 2026 年 12 月起默认关闭密码发信） |
| 阿里企业邮 / 腾讯企业邮 | 各自的 SMTP，465 SSL/TLS | 密码 |
| 自定义 | 手填 | 密码（全站发信服务器还可选无认证中继、端口任意；成员只能用 465/587/25/2525 且必须加密、只能连公网服务器） |

- 选了预设服务商时，发件人邮箱固定为登录的账号（服务商只允许用登录的账号发信），页面上显示为只读。
- 旧配置没有记录服务商时，按服务器、端口和加密方式猜：完全一致的算对应服务商，否则算“自定义”，不会改动已保存的设置。
- 预设和规则：`backend/lib/mail-providers.php`（`MAIL_PROVIDERS`、`mail_provider_auth()`）；页面上的说明和官方教程链接：`web/src/lib/mail-providers.ts`。

## OAuth 应用（只需系统管理员设置一次）

账号授权需要系统管理员先在 Google 和 / 或 Microsoft 注册一个应用，把客户端 ID 和客户端密钥填到「系统设置 → 账户管理 → OAuth 应用」（「发信服务器」页有一句提示和链接；尚未设置应用时，选了授权的邮箱也会提示去那里填写）。两边都填页面上显示的同一个重定向 URI：`https://<本站域名>/api/mail-oauth.php`。只填一边时，另一边的服务商只能用密码（Outlook.com 则无法使用）。

同一套应用也用于[用 Google / Microsoft 账号登录](login-oauth.md)：只用来登录时，下面与发信有关的步骤（Gmail API、`https://mail.google.com/`、`SMTP.Send`、`offline_access`）可以省略。

**Google（Gmail 发信、账号登录）**

1. 在 Google Cloud 控制台新建或选择一个项目。用 Gmail 发信时启用 Gmail API；只用来登录时不必启用。
2. 在“凭据”中创建“OAuth 客户端 ID”，类型选“Web 应用”，“已获授权的重定向 URI”填上面的地址。
3. 把客户端 ID 和客户端密钥填到本站。
4. OAuth 同意屏幕的范围：`openid`、`email`（登录和读出邮箱），用 Gmail 发信时再加 `https://mail.google.com/`（Google 规定 SMTP 发信只能用这个范围）。只用来登录时不需要 Google 审核；带发信范围的应用未经审核时，授权页会提示“Google 尚未验证此应用”，最多供 100 个账号使用；应用的发布状态仍是“测试”时，授权 7 天后失效，要改为“正式版”。

**Microsoft（Outlook.com、Microsoft 365 发信、账号登录）**

1. 在 Microsoft Entra 管理中心“应用注册”新注册应用，帐户类型选“任何组织目录中的帐户和个人 Microsoft 帐户”。
2. 重定向 URI 平台选 Web，填上面的地址。
3. API 权限添加 Microsoft Graph 的委托权限 `openid`、`email`、`profile`（登录），用 Outlook 或 Microsoft 365 发信时再加 `SMTP.Send`、`offline_access`。
4. 在“证书和密码”中新建客户端密码，把“应用程序(客户端) ID”和密码的“值”填到本站。客户端密码最长 24 个月有效，到期前要换新的。
5. Microsoft 365 邮箱还需要组织管理员为该邮箱开启“经过身份验证的 SMTP”，部分组织还要管理员同意这个应用。

- 客户端密钥只写不回显；清空客户端 ID 并保存即移除该应用。ID 不变时密钥留空表示不修改，改了 ID 必须重新填密钥。
- 应用保存在 `backend/config.php` 的 `mail.oauth_apps`，和 SMTP 密码一样加密保存（`site_config_write()`）。
- 移除应用后，已经用它授权的邮箱发信时会报“系统管理员已移除这个邮箱使用的 OAuth 应用，请改用其他发信方式。”。

## 授权流程

1. 在发信邮箱里选好服务商和“账号授权”，点「使用 Google / Microsoft 账号授权」。页面 POST `api/mail-oauth.php {action:'start', mailbox, target}`（`target` 为 `site` 全站邮箱，仅系统管理员；或 `own` 自己的邮箱），每个账号每分钟最多 10 次。
2. 后端生成一次性 `state`（只存哈希）和 PKCE（S256）校验码，记入 `qsl_mail_oauth_pending`（10 分钟有效，同一账号只保留最新一条），返回服务商的授权地址，页面整页跳转过去。尚未保存的修改不会保留。
3. 服务商带着 `code` 和 `state` 回到 `GET /api/mail-oauth.php`。这一步没有登录令牌（本站令牌存在 sessionStorage，不用 Cookie），靠 `state` 找到发起的账号；`state` 用一次即删除，过期或重复使用都只会得到“授权超时或已使用过”。
4. 后端用 `code`、校验码和客户端密钥换取令牌，要求拿到 refresh token，并从 id_token 中读出邮箱（核对 `aud` 是本站的客户端 ID，拒绝未验证的邮箱）。refresh token 用 `vault_seal('mail-oauth:<账号>')` 加密，存入 `qsl_mail_oauth`。
5. 跳回 `/system#tab-mail`（全站邮箱）或 `/account#tab-mail`（自己的邮箱），地址带 `?mail_oauth=connected|denied|expired|failed`；页面显示结果后从地址中去掉这些参数。授权成功后还要点“保存”才改用这个邮箱发信。

返回页不显示任何服务商的错误原文；`failed` 只提示“授权没有完成，请稍后再试；一直失败时请检查 OAuth 应用的设置”，详细原因写在 PHP 错误日志（不含令牌）。

## 发信

- 保存时：登录方式为账号授权时，必须已有同一服务商、状态正常的授权，用户名和发件人邮箱都取授权的邮箱。
- 发信时（`backend/lib/mailer.php`）：PHPMailer 用 `XOAUTH2` 登录，令牌由 `QslMailOAuth`（`backend/lib/mail-oauth-token.php`）提供。每次请求按需用 refresh token 换新的 access token，同一请求内复用。Microsoft 每次会给新的 refresh token，本站保存最新的那个。
- 授权被撤销、过期或改了密码（服务商返回 `invalid_grant`）时，状态记为“已失效”，发信报“发信邮箱的授权已失效，请在设置中重新授权。”，设置页显示“重新授权”。
- 测试连接失败时提示检查该邮箱是否允许 SMTP 发信（Microsoft 365 需开启“经过身份验证的 SMTP”）或重新授权。

## 解除授权

- 点「解除授权」：删除本站保存的授权；Google 的授权同时通知 Google 撤销（失败不影响解除）。Microsoft 不提供撤销接口，可在 Microsoft 账号的“应用和服务”中自行移除。
- 全站邮箱正用账号授权发信时解除：全站发信随即关闭，登录方式改回密码，直到重新设置。成员的邮箱正用账号授权时解除：改回使用全站邮箱。
- 改用密码登录并保存、或成员改回“使用全站邮箱”时，原来的授权也一并删除。
- 系统管理员删除成员账号时，该成员的授权一并删除（Google 同时撤销）。
- 这些操作都写入业务操作记录（`settings_mail`，字段“账号授权”）；OAuth 应用的修改记为“Google OAuth 应用”/“Microsoft OAuth 应用”，不记录 ID 和密钥本身。

## 数据

| 表（系统管理员数据库） | 内容 |
| --- | --- |
| `qsl_mail_oauth` | 每个发信邮箱一行：`owner`（`site` 或成员账号 ID）、服务商、邮箱、加密的 refresh token、状态 |
| `qsl_mail_oauth_pending` | 进行中的授权：`state` 的 SHA-256、账号、所选服务商、PKCE 校验码、重定向地址、过期时间 |

两张表由 `database/mail-oauth.sql` 创建，`backend/lib/schema.php` 自动补建，并随系统管理员数据库一起备份。不需要改 nginx：`/api/mail-oauth.php` 走已有的 `api/*.php` 规则。

## 接口

`api/mail-oauth.php`

- `GET ?code=&state=`（或 `?error=&state=`）：服务商的回跳地址，无需登录，303 跳回设置页。
- `POST {action:'start', mailbox, target}` → `{url}`。
- `POST {action:'disconnect', target}` → 当前状态。
- `POST {action:'apps', google:{client_id, client_secret}, microsoft:{…}}`：仅系统管理员。
- 成员用 `target:'site'` 或 `apps` 返回 403；格式错误 422；服务商暂时无法连接 503。

`api/mail-settings.php` 和 `api/account-mail.php` 的返回多了 `provider`、`auth_type` 和 `oauth`（`{available, account}`，全站邮箱另有 `{apps, redirect_uri}`）。

## 测试

- `tests/mail-oauth-smoke.php`：假的令牌服务器和 SMTP 服务器，覆盖授权地址与 PKCE、回跳的各种结果、`state` 只能用一次、加密保存、刷新与 refresh token 轮换、`invalid_grant`、XOAUTH2 登录、OAuth 应用的保存与移除、权限和操作记录。
- `tests/mail-oauth-ui.cjs`：两张设置卡在 1280 / 390 / 320 宽度、浅色和深色下的显示与操作（接口为模拟）；发信服务器页没有 OAuth 应用卡，从提示链接到「账户管理」设置后，回到发信服务器页未保存的选择可以直接授权。
