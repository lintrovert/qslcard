# 控件（用户设置 → 控件）

两个可以嵌入其他网站的控件，统一在「用户设置 → 控件」管理：

| 控件 | 地址 | 默认 |
| --- | --- | --- |
| QSL 卡片申请 | `/widgets/qcr/<呼号>`（无台站呼号时为 `/widget`） | 开 |
| QSO 日志 | `/widgets/log/<呼号>` | 跟随公开日志页面的开关，直到第一次保存 |

每个控件一张卡片，各自开关、各自保存（只保存这一张卡片，其他卡片未保存的修改保留在表单里）：

- 外观：深色 / 浅色（`?theme=light`）。
- 大小：小 / 中 / 大 / 自定义宽高。QSO 日志的大小同时决定每页 QSO 数（5 / 10 / 20，自定义 5–50）。
- 链接与嵌入代码随外观和大小立即更新，可一键复制，也可在新标签页打开；下方是按所选大小显示的预览。
- 嵌入代码是普通 `<iframe>`，粘贴到 QRZ.com 个人简介（Biography）编辑器的“源代码”模式或任何网页的 HTML 中。

## QSL 卡片申请

访客输入呼号后在新标签页打开本站的来卡申请页，并自动列出与自己的 QSO。关闭控件只影响嵌入的框，来卡申请页本身不受影响。

## QSO 日志

统计、最近 QSO 和呼号查询，翻页和查询都在框内完成；内容规则（是否显示通联时间、是否开放查询）沿用「用户设置 → 个性化 → 公开日志」，见[公开日志](public-log.md)。控件和公开日志页面各有自己的开关，但都需要系统管理员先允许公开日志。建议高度 = 250 + 50（开放查询时）+ 每行 31 像素。成员账号需要系统管理员授予通联日志功能。

## 嵌入与缓存

- 两个控件都由 PHP 直接输出、不含任何脚本，在 QRZ.com 不运行脚本的沙箱中也能正常显示。
- 任何网站都可以嵌入这些地址（`frame-ancestors *`，`backend/lib/http-security.php` 的 `QSL_WIDGET_FRAME_ANCESTORS`）；本站其他页面仍禁止被嵌入。控件只读：申请框只在新标签页打开本站的申请页。
- 关闭的控件返回 404（“控件已关闭”）且不缓存；打开时申请框缓存 60 秒，日志框 5 分钟。

## 实现

| 文件 | 内容 |
| --- | --- |
| `database/widgets.sql` | `qsl_widget_settings`：每个控件一行（`widget`、`enabled`、`options` JSON：嵌入设置） |
| `backend/lib/widgets.php` | 设置读取、校验和保存 |
| `public/api/widget-settings.php` | 设置接口：GET / PUT，仅登录账号，业务审计 `settings_widgets` |
| `public/api/widget.php`、`public/api/widget-log.php` | 申请框和日志框 |
| `web/src/components/settings/WidgetsTab.vue`、`WidgetCard.vue` | 设置页的控件栏目 |

路由：本地 `dev-router.php`，Apache `public/.htaccess`，Nginx 参照 [nginx.example.conf](nginx.example.conf)（控件地址各有一个 `location`，单独设置允许嵌入的 CSP）。

## 测试

- `tests/widgets-smoke.php`：真实接口、临时数据库。默认值、校验、审计、两个控件各自的开关、允许嵌入的响应头。
- `tests/widgets-ui.cjs`：模拟接口测设置栏目（两张卡片、大小和外观更新链接、代码和预览、复制、各自保存、错误提示，深浅色 1280 / 390 / 320 像素）。
- `tests/widget-ui.cjs`、`tests/widget-log-ui.cjs`：申请框和日志框。
