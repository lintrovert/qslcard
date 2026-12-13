# 公开日志（Public Log）

访客可以查看某个账号的通联日志：统计、最近 QSO、呼号查询、通联日历和通联热力图（按 4 位网格汇总，与 QSO 地图的热力图相同）。另有一个可以嵌入 QRZ.com 个人简介或其他网站的控件（见[控件](widgets.md)）。数据只来自该账号本地的日志镜像（`qsl_log_qsos`），不直接查询 Wavelog。

## 开关

两个开关都打开时公开页才开放；任何一个关闭，公开页立即返回 404，访客页的缓存也一并作废。嵌入控件另有自己的开关（「用户设置 → 控件」），同样需要总开关打开。

| 开关 | 位置 | 存储 | 审计 |
| --- | --- | --- | --- |
| 总开关（默认关） | 系统设置 → 站点功能 → 公开日志 `#siteFeatureSwitch_public_log`，仅系统管理员（见 [site-features.md](site-features.md)） | 平台根库 `qsl_platform_settings.public_log_allowed` | 平台审计 `site_features`（旧接口 `public_log`） |
| 账号自己的开关（默认关） | 用户设置 → 个性化 → 公开日志 `#publicLogSettings` | 账号业务库 `qsl_public_log_settings`（`database/public-log.sql`） | 业务审计 `settings_public_log` |

账号设置还包括：显示通联时间（时:分，默认不显示）、允许访客查询呼号（默认开）、显示通联热力图（默认开）、每页 QSO 数（10 / 25 / 50，默认 25）。总开关关闭时卡片显示提示，开放开关不可用。成员还需要平台授予的 `wavelog` 权限。

## 访客页

地址 `/log?station=<呼号>`（成员也可用 `?tenant=<账号 ID>`），前端 `web/src/public/LogPage.vue`，独立公开入口 `log`。

- 统计卡：QSO 数、不同呼号、DXCC 实体（已确认）、已确认 QSO 及比例。
- 呼号查询：完全匹配；结果按模式 × 波段排成表格，W = 已通联，✓ = 已确认（纸质卡、eQSL 或 LoTW），并给出“申请 QSL 卡片”链接到 `/request`。
- 最近通联：按页翻看，日期（UTC），时间仅在主人允许时显示；QSL 标记 P / E / L，▲ 已寄出，▼ 已收到。
- 地图：只用 4 位网格的热力图（小圆点带格号和 QSO 数），底图使用“QSO 地图”的设置。打开时以台站为中心，缩放到地图正好铺满整个框的最小级别（不能再缩小，不出现空白），放大后显示梅登黑德网格。
- 通联日历（按年切换）、按波段 / 模式 / 年份的条形图、最近 24 个月、通联最多的 DXCC 实体。图表都可以展开为表格。

## 接口

| 接口 | 说明 |
| --- | --- |
| `GET api/public-log.php?station=` | 匿名。默认返回台站、设置、统计、第 1 页和当年日历；`page=` 只返回该页（超过末页按末页），`year=` 只返回日历，`map=1` 只返回网格（无呼号），`call=` 为查询（不缓存，按来源 IP 单独限流，额度与 OQRS 的 GET 相同：每 15 分钟 60 次）。不开放时 404，参数无效 422。 |
| `GET/PUT api/public-log-settings.php` | 登录后读写自己的设置；GET 另返回是否被允许、台站呼号、是否已连接 Wavelog。 |
| `GET /widgets/log/<呼号>` | QRZ 嵌入控件，见下节。 |

不带 `call` 的公开答案进入访客页缓存（`public-cache.php` 白名单：station、tenant、page、year、map），`call` 永不缓存。设置或开关改变时缓存立即作废；从 Wavelog 拉取的新 QSO 不作废缓存，最多约 1 分钟后出现（缓存 60 秒后先返回旧副本、随后在后台更新）。

## 隐私

不输出对方姓名、QTH、备注、邮箱、地址或完整网格；网格只截到 4 位并且只在地图接口里按格计数。只读取该账号授权台站的 QSO。

## 嵌入控件

`public/api/widget-log.php`，由 PHP 直接输出、不含任何脚本（QRZ 的个人简介在不运行脚本的沙箱中显示）。翻页是普通链接，呼号查询是 GET 表单，结果都在框内显示，并保留 `theme=light` 与 `qso_count`（5–50）。任何网站都可以嵌入（`qsl_widget_frame_headers()`）。打开时缓存 5 分钟，查询和关闭时不缓存。

开关和 iframe 代码在「用户设置 → 控件」：外观深色 / 浅色、控件每页 QSO 数 5–50；建议高度 = 250 + 50（开放查询时）+ 每行 31 像素，内容更高时框内滚动。

## 路由

- 本地：`dev-router.php`。
- Apache：`public/.htaccess`（同时补上了 `/widget`、`/widgets/qcr/<呼号>`）。
- Nginx：`/widgets/log/` 与 `/widgets/qcr/` 写法相同，各有一个 `location ~ "^/widgets/log/([A-Za-z0-9][A-Za-z0-9/]{1,31})$"`，参照 `docs/nginx.example.conf`。`/log` 页面与 `api/public-log*.php` 走现有规则。

## 测试

- `tests/public-log-smoke.php`：真实接口、临时站点和独立数据库。开关组合、设置校验与审计、统计、分页、时间显示、隐私、只认本账号呼号、查询、限流、地图、日历、控件。
- `tests/public-log-ui.cjs`：模拟接口。访客页（1280 / 390 / 320，深浅色）、设置卡片、系统管理员开关。
- `tests/widget-log-ui.cjs`：关闭 JavaScript 测控件，自带 PHP 服务和替身数据层，不需要数据库。
