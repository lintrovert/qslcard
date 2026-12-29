# 添加到主屏幕

将本站添加到 iPhone、iPad 或 Android 手机的主屏幕，从图标打开时全屏显示，不出现浏览器地址栏。不需要安装应用，也不经过应用商店。

## 入口

- 登录页：在手机或平板上显示“添加到主屏幕”；电脑上不显示，已从主屏幕打开时也不显示。
- 用户设置 → 个性化：“添加到主屏幕”卡片始终显示，可在电脑上查看步骤。

步骤按当前设备排列：iPhone 和 iPad 在前，Android 手机的步骤折叠在下方；在 Android 手机上顺序相反。在微信、QQ 等应用内打开时，提示复制链接后用 Safari 或 Chrome 打开。

## iPhone 和 iPad

1. 使用 Safari 打开本站。
2. 轻点“共享”。未显示时，先轻点地址栏旁的“页面菜单”。
3. 轻点“添加到主屏幕”。列表中没有此项时，滑到底部轻点“编辑操作”后添加。
4. 保持“作为网页 App 打开”开启，轻点“添加”。

## 使用说明

- 登录状态与浏览器分开保存。首次从主屏幕打开时需要登录；登录后选择“保存，30 天内保持登录”，再次打开无需重复登录。
- 图标名称使用站点名称，仍为默认名称时显示“QSL”；添加时可以修改。
- 图标固定打开网站首页。网址变更后需重新添加。
- 访客页面（来卡申请、公开图库、公开日志等）只提供图标，添加后仍打开该页面本身。
- 从主屏幕打开时，顶栏增加“刷新”按钮。
- 导出文件时，iPhone 和 iPad 显示系统的共享菜单，可存储到“文件”或发送给其他应用。
- 部分 iOS 版本从主屏幕打开时不显示打印窗口。如未显示，请在 Safari 中打开本站打印。
- 需要 HTTPS。没有离线功能，断网时无法打开。

## 实现

| 部分 | 位置 |
| --- | --- |
| 图标、应用声明和页面标记 | `web/admin.html`、`web/public.html`；`web/scripts/publish.mjs` 只为登录页保留应用声明，其他访客页去掉 |
| 应用声明 | `public/api/manifest.php`，只含站点名称、图标和首页地址，不读取数据库 |
| 图标图片 | `public/assets/app-icon-180.png`、`-192.png`、`-512.png`；图标改动后运行 `node web/scripts/app-icons.mjs` 重新生成 |
| 识别打开方式、状态栏颜色 | `public/theme-boot.js`：从主屏幕打开时设置 `<html data-app>`；`theme-color` 随浅色、深色切换 |
| 设备判断、图标名称、启动画面 | `web/src/lib/home-screen.ts` |
| 步骤窗口、设置卡片 | `web/src/components/HomeScreenDialog.vue`、`web/src/components/settings/HomeScreenCard.vue` |
| 保存登录 | `web/src/lib/session.ts`：iOS 对网页写入的 Cookie 最多保留 7 天，从主屏幕打开时另存于应用自己的本地存储，退出登录时一并清除 |
| 保存文件 | `web/src/lib/save-file.ts`，页面生成或下载的文件统一从这里保存 |
| 状态栏、底部横条和刘海的留白 | `web/src/styles.css` 中的 `--safe-*`、`--header`、`--below-header` |

不要添加 `apple-mobile-web-app-status-bar-style`：设为 `black-translucent` 时，较新的 iOS 会在屏幕底部留出空白，且添加后无法更改，只能删除图标重新添加。

不需要修改 Nginx 或 Apache 规则。

测试：`tests/home-screen-ui.cjs`（页面标记、步骤、五种语言、从图标打开后的布局与文件保存）；`tests/http-security-smoke.php`（应用声明和图标的访问）。
