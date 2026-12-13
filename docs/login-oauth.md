# 用 Google / Microsoft 账号登录

系统管理员和成员都可以在「用户设置 → 账号与安全 → 第三方账号登录」绑定一个 Google 账号、一个 Microsoft 账号，之后在登录页点「使用 Google 账号登录」「使用 Microsoft 账号登录」，不用输入密码。

- 只能登录已有账号：没有绑定的 Google / Microsoft 账号不会自动注册，登录页提示先用账号和密码登录再去绑定。
- 使用发信邮箱的同一套 OAuth 应用（「系统设置 → 账户管理 → OAuth 应用」，见[发信邮箱与账号授权](mail-oauth.md)），重定向 URI 也是同一个 `https://<本站域名>/api/mail-oauth.php`，不需要另外注册。只设置了一边时，登录页和绑定卡片只显示那一边。
- 登录后同样会问“保存登录信息？”，与密码登录一样：保存则 30 天内保持登录，否则一小时无操作自动退出。

## OAuth 应用需要的范围

已经为发信注册过的应用，只需确认带有登录所需的范围：

- **Google**：OAuth 同意屏幕的范围加上 `openid` 和 `email`。只用来登录时不需要启用 Gmail API，也不需要 Google 审核。
- **Microsoft**：API 权限加上 Microsoft Graph 的委托权限 `openid`、`email`、`profile`。帐户类型仍为“任何组织目录中的帐户和个人 Microsoft 帐户”。

登录只申请这些范围（Google `openid email`，Microsoft `openid email profile`），不申请发信权限，也不保存服务商的任何令牌。

## 绑定

1. 在「第三方账号登录」点「绑定 Google 账号」或「绑定 Microsoft 账号」，在弹出的窗口中输入当前密码后点「继续」（密码不对时窗口保留并显示原因，可直接重试；「取消」或 Esc 关闭，不发送任何请求）。页面 POST `api/account-security.php {action:'oauth_bind', provider, current_password}`：与改邮箱、改密码共用当前密码验证和限流；密码正确才返回服务商的授权地址，整页跳转。
2. 服务商带着 `code` 和 `state` 回到 `GET /api/mail-oauth.php`（`state` 以 `l.` 开头的交给登录流程）。后端用 PKCE 校验码换取 ID token，核对 `aud`（本站客户端 ID）、`iss`（Google / Microsoft 的签发方）和有效期。ID token 直接从服务商的令牌接口经 TLS 取得，按 OpenID Connect 规范可不再验签。
3. 账号以服务商给的稳定 ID 识别，不用邮箱（邮箱可能换主人）：Google 用 `sub`，且要求邮箱已验证；Microsoft 用 `tid` + `oid`（同一个人在同一租户下不变），缺少时用 `sub`。
4. 跳回 `/account?login_oauth=bound|taken|denied|expired|failed&provider=…#tab-account`，页面显示结果后从地址中去掉这些参数。`taken` 表示这个 Google / Microsoft 账号已经绑定了本站的另一个账号。重新绑定同一服务商会替换原来的绑定。
5. 绑定写入账号安全记录（`login_oauth_bound`）。

解除绑定：点「解除绑定」并确认，POST `api/login-oauth.php {action:'unbind', provider}`，只需当前登录，记入 `login_oauth_unbound`。

## 登录

1. 登录页为这个标签页生成一个随机密钥（存在 sessionStorage），POST `api/login-oauth.php {action:'signin', provider, browser}`，服务器只保存它的 SHA-256，返回授权地址。每个 IP 每 15 分钟最多发起 60 次。
2. 服务商回到 `GET /api/mail-oauth.php`，后端按上面的规则核对身份，找到绑定的账号后生成一次性登录票据（2 分钟有效，只存哈希），跳回 `/login#oauth-ticket=<票据>`。票据放在地址的 `#` 后面，不会发给服务器日志或别的网站，页面读到后立即从地址中删除。
3. 登录页 POST `api/auth.php?action=oauth {ticket, browser}`：票据必须和发起登录的标签页密钥一致，用一次即删除。这样别人即使拿到回跳地址，也不能在自己的浏览器里用它登录，也不能把自己的账号“塞”进别人的浏览器（登录 CSRF）。
4. 换到的会话和密码登录完全相同（`admin_session_issue()`），写入账号安全记录（`login_oauth_success`），并更新绑定的“最近使用”时间。
5. 没有绑定、取消、超时或失败时跳回 `/login?oauth=unbound|denied|expired|failed&provider=…`，页面显示对应提示；不显示服务商的错误原文，详细原因写在 PHP 错误日志（不含令牌）。

被停用或待审核的成员账号用这种方式登录同样会被拒绝；登录前的 `?return=` 页面在跳到服务商期间保存在本标签页，登录后照常回到那里。

## 自动解除

- 通过邮件重置密码时，该账号的所有绑定一并解除（怀疑账号被盗时，重置密码即可切断第三方登录）。
- 系统管理员删除成员账号时，该成员的绑定一并删除。
- 系统管理员移除某个 OAuth 应用后，对应服务商暂时不能登录；绑定保留，卡片上注明“OAuth 应用已移除，暂时不能用它登录”，重新设置应用后恢复。

## 数据

| 表（系统管理员数据库） | 内容 |
| --- | --- |
| `qsl_login_oauth` | 绑定：服务商、稳定 ID、账号（`root` 为系统管理员，否则为成员账号 ID）、邮箱（仅显示用）、绑定和最近使用时间；每个账号每个服务商一行，每个服务商账号只能绑定一个本站账号 |
| `qsl_login_oauth_pending` | 进行中的登录 / 绑定：`state` 的 SHA-256、用途、服务商、账号或标签页密钥的哈希、PKCE 校验码、10 分钟有效 |
| `qsl_login_oauth_tickets` | 登录票据的 SHA-256、账号、标签页密钥的哈希，2 分钟有效 |

三张表由 `database/login-oauth.sql` 创建，`backend/lib/schema.php` 自动补建，并随系统管理员数据库一起备份。不需要改 nginx。

## 接口

- `GET api/login-oauth.php` → `{providers}`；带登录令牌时另有 `{bindings:[{provider, email, created_at, last_used_at}]}`（UTC，带 Z）。
- `POST api/login-oauth.php {action:'signin', provider, browser}` → `{url}`；`{action:'unbind', provider}`（需登录）→ `{unbound}`。
- `POST api/account-security.php {action:'oauth_bind', provider, current_password}` → `{url}`。
- `POST api/auth.php?action=oauth {ticket, browser}` → 与密码登录相同的 `{token, …}`；票据无效、已用或与标签页不符时 401。
- 实现：`backend/lib/login-oauth.php`；页面：`web/src/public/LoginPage.vue`、`web/src/components/settings/LoginOAuthCard.vue`、`web/src/lib/login-oauth.ts`。

## 测试

- `tests/mail-oauth-smoke.php`（“signing in to this site”一节）：假的令牌服务器，覆盖绑定需要密码、只申请登录范围、一个服务商账号只能绑定一个本站账号、未验证邮箱和其他应用的 ID token 被拒绝、Microsoft 按租户 + 对象 ID 识别、票据只能用一次且只能由发起的标签页使用、过期票据、停用账号被拒绝、解除绑定、删除成员、移除应用、安全记录。
- `tests/password-recovery-smoke.php`：邮件重置密码解除该账号的绑定，不影响其他账号；重置失败时绑定保留。
- `tests/login-oauth-ui.cjs`：登录页按钮、标签页密钥与票据交换、“保存登录信息？”与返回页、各种结果提示；账号与安全卡片的绑定、解除、移除应用和无应用时的显示；1280 / 390 / 320 宽度，浅色和深色（接口为模拟）。
