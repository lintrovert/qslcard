# 站点功能（系统设置 → 站点功能）

系统管理员在「系统设置 → 站点功能」中按功能开关整个站点：对系统管理员自己的站点和所有成员同时生效。功能关闭后，各账号自己的设置（成员权限、自己的开关）也打不开它；重新打开后恢复各账号原来的设置，不会改动它们。每项标出默认值，可单独“恢复默认”，顶部“全部恢复默认”一次恢复所有项。改动立即生效（访客页的缓存一并作废），写入平台操作记录（`site_features`，记录改动的功能和新值）。

| 功能 | 默认 | 关闭后 | 保存位置（系统管理员数据库） |
| --- | --- | --- | --- |
| 访客来卡申请 | 开 | 申请页（含 Eyeball 卡）返回“来卡申请暂未开放”，台站列表为空，QSL 申请控件显示“已关闭”；已收到的申请照常处理 | `qsl_platform_settings.site_features` |
| eQSL 卡申请 | 开 | 申请页不提供 eQSL 方式（各账号自己的“接受 eQSL卡申请”保持不变） | 同上 |
| 公开日志 | 关 | 所有公开日志和 QSO 日志控件关闭 | `qsl_platform_settings.public_log_allowed`（原“公开日志总开关”） |
| 公开收卡图库 | 关 | 系统管理员站点的公开图库关闭；与“收到的 QSL”页的“开放公开图库”是同一个开关 | `qsl_gallery_settings.public_enabled` |
| 外站控件 | 开 | 电台状态、QSL 申请、QSO 日志控件都只显示“已关闭” | `qsl_platform_settings.site_features` |
| 寄卡邮件通知 | 开 | 不再发送寄卡通知（自动、延时和手动发送都不发） | 同上 |
| 签收提醒 | 开 | 对方签收时不再提醒卡片主人 | 同上 |
| Wavelog 实时同步 | 开 | 不再每分钟自动同步；点“刷新”时仍会同步，本站的修改在下次同步时写入 Wavelog | 同上 |
| 开放注册 | 关 | 注册页只能凭邀请码注册 | `qsl_platform_settings.registration_open` |
| 邀请码 | 开 | 不能凭邀请码注册，也不能生成新邀请码 | `qsl_platform_settings.invites_enabled` |

- `site_features` 是 JSON，只保存与默认值不同的项；没有保存的项按默认值处理。
- 原来分散的开关已经并到这里：「系统功能」里的公开日志总开关，以及「注册与邀请」里的开放注册、邀请码开关。「注册与邀请」只保留邀请码有效天数，并显示两个开关的当前状态和跳转链接。
- 功能关闭时，相关设置页会显示提示：系统管理员看到“已在站点功能中关闭”和跳转链接，成员看到“系统管理员已关闭”。提示出现在：用户设置的控件、来卡申请与 eQSL卡、签收提醒，邮件模板中的寄卡通知和签收提醒，以及 Wavelog 配置。
- 接口：`api/site-features.php`，仅系统管理员。GET 返回 `{features:[{key, enabled, default}]}`；POST `{action:'set', key, enabled}` 或 `{action:'reset', key}`（`key` 为 `all` 时恢复全部）。`api/site.php` 的 `site_features` 给页面显示提示用。
- 代码：`backend/lib/site-features.php`（功能表、默认值、读写），各功能在入口处检查：`api/oqrs.php`、`lib/widgets.php` 的 `widget_site_open()`、`lib/public-log.php` 的 `public_log_allowed()`、`lib/notifications.php` 的 `notification_active()`、`lib/receipt-alerts.php`、`lib/qso-log-scheduler.php` 与 `api/sync.php`，注册和邀请码沿用原来的检查。
- 测试：`tests/site-features-smoke.php`（后端）、`tests/site-features-ui.cjs`（页面）。
