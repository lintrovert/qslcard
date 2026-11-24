# 完整功能清单与实现方式

## QSL 申请与回卡

2026-11-13：新增统一申请/回卡队列。原生 OQRS 申请先在本站审核，同意后与收卡回卡共用待回卡标记；实际寄出后同步 Wavelog 原生完成状态，不扩展原库状态。收卡页面增加可选回卡资料和妥收邮件，独立模板及统一自动邮件结语。日志行操作按钮等宽对齐，测试邮件移至邮件模板页。实现与限制详见[申请与回卡](reply-plans.md)。

## 信封打印

2026-11-10：`envelope.js` 提供独立毫米布局编辑器；`shipments.html` 用分段开关区分标签/信封，原标签类型选项不变。信封默认地址+二维码，另有仅地址/仅二维码；二维码本地生成，附编号/生成时间/扫码说明，可拖拽缩放并校验静区、最小模块尺寸和重叠。收件/寄件/邮编块的字号、字距、偏移、份数均在前端测量，异常批次不输出。临时文本和凭据不持久缓存；仅地址不调用通知，含二维码实际点击打印复用首次打印通知流程。36 组地址信封 PDF、26 组含二维码 PDF（逐页独立解码）及桌面/移动端、缓存隐私检查；实机进纸验收待完成。详见[打印说明](label-printing.md)。

## 地址标签打印

2026-11-10：`shipments.html` 打印窗口新增二维码/地址类型选择。`address-label.js` 复用 `QslLabel.settings` 的毫米尺寸、dpi 和偏移校验，以 8–12pt 测量完整文本；`shipments.js` 支持单张、跨页批量、份数和独立回邮标签，默认地址仅在需要时通过当前账号的 `settings.php` 读取。关闭窗口取消未完成读取，错误时清空待打印 DOM，禁止部分成功后漏打；回邮标签同样计入 200 张限制。原文使用 data-i18n-skip 防止翻译改写，地址不落浏览器持久缓存。地址分支不会安排寄卡通知，无新增写接口或数据库字段。58 个地址 PDF 和原二维码浅/深色各 29 组、通知和寄送工作流回归通过；实机地址标签待验收。详见[打印说明](label-printing.md)。

## 多账号加密备份

`backend/cli/backup.php` 提供 keygen/create/verify/restore。`backup.php` 枚举平台及成员业务库、验证 InnoDB 与表结构，通过一致性快照导出；`backup-archive.php` 使用 Sodium Secretstream 和独立备份密码加密每条记录。原图、凭据密文、邀请码及私有恢复配置均纳入归档，备份不访问远端 Wavelog。恢复只允许不存在的同名目标库，配置输出到站外新目录；先完整校验，再参数化写入，保持外键检查、恢复自增序列并清空旧会话。API/安装器共享维护锁，维护工具独占，锁释放后自动恢复服务。范围、命令及限制见[备份与恢复](backup-and-restore.md)。

## 平台操作审计

账号平台新增管理员专用“平台操作记录”，涵盖注册/开通、封禁/解封/软删除、功能/邀请权限、邀请码生命周期及全局策略。后台按操作和账号筛选，使用 ID 游标每页 50 条倒序展示。新增 qsl_platform_audit 表自动初始化；关键状态更新与审计写入共用事务，不记录凭据或原始请求体。详细实现、验证与非覆盖范围见 [平台操作记录](platform-audit.md)。

更新日期：2026-11-05。本文描述当前仓库已经实现的行为，不把规划中的能力计为已完成。部署入口见 [README](../README.md)，地图细节见 [收卡展示说明](received-gallery.md)。

## 一、系统边界与架构

系统支持平台管理员及多个独立账号，成员使用独立业务数据库。一个寄送记录对应一次寄卡，可关联一个 Wavelog QSO；同一账号、同一 Wavelog 来源中的同一 QSO 只允许关联一条寄送记录。每个账号的 Wavelog 配置和授权台站白名单独立生效。

```text
管理员浏览器                       访客浏览器
  HTML / CSS / JavaScript           签收页面 / 来卡申请表单
           |                                  |
           +----------- PHP API --------------+
                          |
              +-----------+-------------------+
              |           |                   |
         本站 MySQL   Wavelog API v2      Wavelog 原库
         记录/图片    QSO/确认只读         OQRS 受限写入

浏览器直接请求地图瓦片；二维码在浏览器本地生成
PHP 通过 PHPMailer 调用 SMTP 或 mail()
```

前端没有框架或强制构建步骤，使用 Fetch 与后端交互。PHP 通过 PDO 预处理语句访问数据库，不依赖 ORM。浏览器地图与图像压缩使用本地随附库、Leaflet 和 Canvas；图片最终保存和权限校验在后端完成。

静态页面本身可被下载，受保护的是管理数据/API。生产服务器还需要限制配置、库文件、测试和 SQL 的 HTTP 访问，项目源码不替代 Web 服务器访问控制。

## 二、功能清单

| 编号 | 功能 | 实现及入口 | 边界 |
| --- | --- | --- | --- |
| F01 | 首次网页安装 | `install.php`、`public/install.js`、`backend/lib/installer.php` | 数据库需事先存在 |
| F02 | 配置权限检测 | 检查 backend/frontend 及已有配置文件读写条件 | 仅有异常时红字提示 |
| F03 | 安装锁与重装 | `backend/install.lock` 阻止再次 GET/POST 安装；文件锁阻止并行安装 | 手动删锁才重新开放，不是日常更新方式 |
| F04 | 管理员账号 | 安装保存密码哈希；`auth.php` 登录/退出 | 单管理员，非注册系统 |
| F05 | 会话与限流 | 登录 token 哈希、8 小时过期、5 次错误后限制来源 15 分钟；已验证邮箱可独立找回密码 | 无多因素认证；找回邮件需运行队列任务 |
| F06 | 寄送记录 CRUD | `index.html` / `app.js` / `cards.php` | 列表当前无服务端分页 |
| F07 | 唯一编号 | `QSL-YYYYMMDD-8位随机十六进制`，数据库唯一索引 | 呼号可重复，编号不可重复 |
| F08 | 列表检索与统计 | 呼号/编号/寄送地址 LIKE 搜索、签收状态筛选、前端统计 | 统计随加载结果更新 |
| F09 | QR 与确认链接 | 32 位十六进制公开 token；`qr.js` 本地 SVG 编码 | 不向第三方发送签收链接 |
| F10 | 访客签收 | `confirm.html` / `public.php`，只确认与可选留言 | 无需登录，持有链接即拥有确认能力 |
| F11 | 默认回邮地址 | `settings.php` 与单例 `qsl_owner_settings` | 所有无覆盖记录共享最新地址 |
| F12 | 单条回邮地址 | `qsl_cards.return_address` | 留空继承，无“单条空地址且拒绝继承”模式 |
| F13 | 已收到对方来卡 | `incoming_card_received` 开关 | 与对方签收状态独立，不写回 Wavelog |
| F14 | 收卡日期与网格 | 年月日 4/2/2 位分段、默认当天、连续输入自动跳转；严格日期/4、6、8 位网格校验 | 来卡表单日期必填；兼容历史空日期，不猜测缺失位置 |
| F15 | 多图上传 | `media.js`、`card-images.php`、`received.php` 库 | 每条最多 6 张，须先保存且勾选来卡 |
| F16 | 图片查看与删除 | 缩略图、受保护 Blob URL、大图弹窗/翻页、单图删除 | 非公开图片 URL |
| F17 | 收卡列表 | `received.html` / `received.js` | 按收到时间倒序，无日期排末；前端每次展示 24 条 |
| F18 | 地图标点 | Maidenhead 网格中心、MarkerCluster 聚合、列表定位 | 并非精确街道坐标 |
| F19 | 放大卡片预览 | 缩放级别 >=5 显示有图片的标记缩略图，弹窗可开大图 | 无图记录仍为普通标点 |
| F20 | 台站标记 | 26×26 标记、16×16 Lucide 图标、中心锚点 | 悬停/聚焦/点击提示，不常驻原点文字 |
| F21 | 台站位置设置 | `account.html` / `account.php` | 用户名只读，网格可修改；邮箱/密码使用独立接口 |
| F22 | 概览动态连线 | 缩放级别 <5 的 Leaflet polyline + CSS 虚线动画 | 当前筛选结果，同坐标去重；非大圆航线 |
| F23 | 地图源配置 | `map-settings.php`；天地图 _c/_w 与 XYZ | 不自动支持任意 WMTS 投影 |
| F24 | Wavelog 只读查询 | `wavelog.html` / `wavelog.php` | QSO、纸质 QSL 确认、连接状态 |
| F25 | QSO 关键词搜索 | Wavelog 数据库 LIKE 子串过滤，参数绑定、转义通配符、COUNT + LIMIT 分页 | 每页 25 条，授权台站范围，30 秒加密缓存及强制刷新 |
| F26 | QSO 关联寄送 | 浏览缓存、来源+QSO 唯一关联、呼号/网格预填 | 邮寄地址需手填，QTH 不当作邮寄地址 |
| F27 | 公开来卡申请 | `request.html`，与管理页面共享样式 | 不嵌入异风格 iframe，不公开完整日志 |
| F28 | OQRS 写入桥接 | 白名单校验、命名锁查重、事务写原库 `oqrs` | 待 Wavelog 人工审核，不自动匹配 QSO |
| F29 | OQRS 滥用限制 | 本站库按来源 IP/方法记录请求窗口 | 无 CAPTCHA，不能抵御所有分布式滥用 |
| F30 | 可选邮件 | PHPMailer SMTP / PHP mail() | 手动测试及首次打印/手动寄卡通知，详见 [寄卡通知](shipping-notifications.md) |
| F31 | 分域部署 | `public/config.js` API 地址 + PHP CORS | API 凭据仍必须鉴权，CORS 不是授权机制 |
| F32 | 全部 SQL 自动初始化 | 安装与 `db()` 首次连接共用 `backend/lib/schema.php` | 自动补齐缺表/已知旧字段，业务事务前执行，只操作本站库 |
| F33 | Maidenhead 网格覆盖层 | `map-grid.js`，Canvas 边界/编号，默认开启，可切换 | 2/4/6/8 位按缩放和空间自适应，不改变卡片网格精度 |
| F34 | 卡片寄送子页 | `shipments.html/js`，全部编号卡片、旅途中/送达、关键词、折叠筛选、25/50/100 条分页、跨页选择及清空、手机纵向记录 | 管理员；一次读取全部记录，前端分页；刷新期间禁用打印/选择/导出 |
| F35 | 二维码标签打印 | `label.js`，四种预设和自定义毫米尺寸、203/300 dpi、单张/批量/份数 | 每次最多选 100 张卡片、输出 200 张标签；不修改寄送状态 |
| F36 | 打印偏移 | 水平/垂直 -20 至 20 mm，0.1 mm 步进，本地保存，预览同步 | 偏移造成内容或二维码静区越界时禁止打印；实际可用范围取决于布局 |
| F37 | 寄送组合筛选 | 寄出日期范围（4/2/2 位）、来卡状态、呼号/编号、签收状态、四种排序 | 日期无效/起止倒置时禁用导出；与对方签收独立 |
| F38 | 寄送清单 CSV | `shipment-export.js`，当前筛选全部结果或跨页勾选记录 | UTF-8 BOM、标准引号转义、公式前缀防护；无 token/图片，不是可恢复备份 |
| F39 | 网页打印校准 | 无真实记录也能生成测试标签，复用尺寸/偏移验证；偏移归零按钮 | 虚拟 example.com 链接，明确非签收凭据，不写库，不自动出纸 |
| F40 | 管理员邮箱修改 | `account-security.php` action=email，当前密码验证，允许清空 | 不验证邮箱归属、不自动发信；手动测试邮件使用生效邮箱 |
| F41 | 管理员密码修改 | action=password，至少 8 个字符、大小写字母/数字/符号中任意两类，最多 72 字节；确认新密码、账号级限流、事务锁和会话版本更新；独立邮箱找回流程 | 撤销当前账号旧会话；不支持修改用户名；找回说明见 password-recovery.md |

## 三、关键业务规则

### 寄送与来卡

| 字段 | 业务含义 | 类型/规则 |
| --- | --- | --- |
| `call_sign` | 对方呼号 | 记录显示名称，不作为主键 |
| `record_no` | 本站唯一编号 | 自动生成、唯一索引 |
| `sent_date` | 本站寄出日期 | DATE |
| `address` | 对方的收件地址 | 管理端必填，不对签收访客返回 |
| `received_date` | 对方收到本站寄卡的日期 | DATE，由访客首次确认时自动填写；主表单已删除重复的“回收日期”输入，旧管理 API 仍兼容显式维护 |
| `status` | 寄卡签收状态 | sent / received，不代表本站收到来卡 |
| `return_address` | 本站户主的单条回邮地址 | 留空继承默认地址 |
| `incoming_card_received` | 本站是否收到对方卡片 | 布尔开关 |
| `incoming_received_at` | 本站收到来卡的日期 | 保留 DATETIME 存储兼容旧版；新前端发送 YYYY-MM-DD，保存为当天 00:00:00 |
| `incoming_grid` | 对方 Maidenhead 网格 | 大写化，长度 4/6/8，可空 |
| `visitor_message` | 访客留言 | 签收可填写，空白重复提交保留旧值 |
| `public_token` | 公开确认凭据 | random_bytes(16) 后转十六进制，不由编号推导 |

服务器自动签收日期使用 `app.timezone`（默认 Asia/Hong_Kong）。收卡日期控件在无旧值时默认浏览器当地当天；年/月/日限制 4/2/2 位数字，输入满一段自动选择下一段，支持粘贴 20261031 或 2026-10-31、单独修改、月日单数字离开后补零及“今天”按钮。前后端均验证真实日期与闰年，年份范围为 1000 至 9999。未勾选来卡时保留旧日期，不把界面默认值写成收卡事实。

图库与弹窗仅显示日期，旧 DATETIME 继续兼容，不批量修改历史记录。新表单仅提交日期，由后端补 00:00:00 保存，因此无需改表；旧客户端仍可提交原有日期时间格式。OQRS 通联日期/时间明确按 UTC 填写，登录有效期按 UTC 判断，不能与收卡日期混为一个字段。

关闭来卡开关保留网格、时间及图片，但图库只查询开关开启的记录。删除记录通过外键级联移除收卡资料、图片和 QSO 关联；不删除远端 QSO，也不清空本地其他缓存。

主表单只保留寄出日期，“收卡日期”集中在来卡子项；两者共用 4/2/2 位分段控件。前端不再提交 received_date/status，后端在锁定主记录后保留最新签收日期和状态，避免页面打开后发生扫码签收、随后保存旧表单将其覆盖。列表原“回收”标签改为“签收”，不混淆本站来卡日期。

### 回邮地址显示条件

后端同时满足以下条件才返回 `return_address`：状态为 received、有签收日期、尚未收到对方来卡。返回值按“单条覆盖 > 户主默认值”决定；若最终为空，前端不显示地址内容。

签收访客只能读取编号、呼号、寄出日期、签收日期、签收状态、来卡开关及符合条件的回邮地址。不会得到对方寄送地址、图库图片或管理员配置。公开 token 相当于链接凭据，没有独立过期/撤销接口，泄露后需受控处理记录。

### 扫码流程

1. 管理员保存记录，PHP 生成编号与 token，前端构造 `confirm.html?token=...`。
2. 浏览器使用本地 qrcode-generator 编码，生成带四模块静区的 SVG，不请求第三方二维码服务。
3. 访客打开链接，GET 读取公开字段；POST 仅接收可选 `visitor_message`。
4. SQL 使用 COALESCE 保留首次签收日期，置状态为 received，忽略客户端地址/日期字段。
5. 按回邮地址规则返回结果，访客已签收后再次访问仍按当前规则展示。

没有“必须真实扫码才能确认”的验证；直接打开链接同样可确认，也未实现公开签收接口的独立限流或验证码。

## 四、收卡图片实现

前端选择文件后，`media.js` 使用 Canvas 将图片转为最长边 2400 的 JPEG，并控制提交大小。服务器再次检查实际图像格式，不信任文件扩展名；GD 解码、缩放并重新编码，原始上传文件不直接对外提供。

- 支持 JPEG / PNG / WebP；单张上传上限 8MB，服务端图像像素上限 1600 万。
- 服务端大图最长边 2400，缩略图最长边 400；重编码移除 EXIF 等原始元数据。
- 每条最多 6 张，事务中锁定父记录再检查数量，避免并发超额。
- 大图和缩略图都存 MEDIUMBLOB；读取需要管理员权限，返回 image/jpeg、nosniff、no-store。
- 前端用带鉴权请求取 Blob 并缓存 URL，离开页面释放；大图弹窗支持上一张、下一张和关闭。
- 记录先保存、图片再逐张上传，不是单个全局事务。部分上传失败不会回滚已保存记录或成功图片，需按错误提示重试。

主要文件：`public/app.js`、`public/media.js`、`public/api/card-images.php`、`backend/lib/received.php`。

## 五、地图实现

### 网格和投影

`grid-source.cjs` 对 qth-locator 的六位计算做四位/八位精度适配；`tests/build-grid.cjs` 生成浏览器版 `grid.js`。网格合法性表达式为 `^[A-R]{2}[0-9]{2}(?:[A-X]{2}(?:[0-9]{2})?)?$`，输入统一大写，定位到格子中心。

四位 OM89 与六位 OM89XP 不是同一坐标，不能补齐默认字符冒充精确位置。空网格仅保留列表；多个相同/邻近位置通过 MarkerCluster 聚合。

`map-source.js` 将配置转换为 Leaflet 瓦片地址：天地图 `_c` 使用 EPSG:4490 地理坐标网格，基于 Leaflet EPSG4326 适配，矩阵编号偏移 +1；`_w` 和 XYZ 使用 EPSG:3857。天地图标签按 img/vec/ter 分别选择对应注记层。

服务端验证 HTTPS 地址、XYZ 占位符、天地图域名与图层/投影匹配，不接受 URL 用户名密码。配置未保存时回退默认 OpenStreetMap；已选服务加载失败只提示错误，不暗中换源。

### 标记和视图

`map-grid.js` 定义独立 Leaflet Layer，使用 z-index 300 的非交互 pane，低于连线与标记。Canvas 按设备像素比缩放（最高 2 倍），在移动、缩放、尺寸变化后重绘，覆盖当前视口。共享边界只画一次，编号通过 `QslGrid.locator()` 调用既有转换库并补充八位扩展位，经度环绕到 [-180,180)。

候选格尺寸为 20×10、2×1、1/12×1/24、1/120×1/240 度；选择满足屏幕宽高与单次绘制预算的精度，避免密集网格。标签放在可见格范围内，空间不足时不画；极大视口对标签采样限制数量。页面底部“网格”开关只控制图层存在与否，不保存服务端设置，不影响地图拖动、台站提示或图片点击。

台站默认 OM89XP，可在账号设置修改。标记使用 26×26 容器、16×16 电台图案、[13,13] 中心锚点，中心就是网格坐标。样式选择器 `.leaflet-marker-icon.station-marker` 保证居中布局不被后加载的 Leaflet 样式覆盖；tooltip 在悬停、键盘聚焦或点击时显示“台站位置”。

全局概览取台站和当前有效收卡点的包围盒，最大缩放级别 4。缩放低于 5 显示从台站到各个唯一位置的动态虚线；同台站重合点不重复绘线。放大至 5 或以上隐藏连线，显示有图片的标记缩略图。线段是地图投影上的直连，不是球面最短航线，不提供距离测量。

连线在单独的非交互 pane，低于标记；动画通过 stroke-dashoffset 实现。`prefers-reduced-motion: reduce` 下保留静态线。筛选呼号时标点与连线同步重建；定位按钮居中到台站，全局概览则按所有点共同取景，不强求台站始终在屏幕正中。

账号 API 只更新 `origin_grid`，地图设置 API 只更新地图源字段，避免两个页面保存时相互覆盖。台站位置仍复用 `qsl_map_settings`，没有增加独立账号位置表。

## 六、Wavelog 与 OQRS

### 日志读取

`backend/lib/wavelog.php` 保留 API 适配器用于连接测试及维护工具，由配置拼接地址，通过 cURL 携带 Bearer 密钥；TLS 验证开启，不跟随重定向转发密钥。前端只能调用本站 API，不能提供任意上游 URL。日常日志列表使用 `wavelog-database.php` 直读已配置数据库。

空关键词与有关键词均在数据库内过滤并分页（每页 25 条）；呼号使用 LIKE 任意位置匹配，% 和 _ 作为普通字符。日期使用 UTC 起始日含、结束日次日不含的边界。查询限制在当前账号授权台站，按时间及 QSO ID 倒序稳定排列；不再拉取 API 全部分页后遍历。页面缓存加密保存 30 秒，手动刷新可绕过；收妥/图片状态实时读取。

QSO 浏览页批量读取当前账号业务库的 `wavelog_qsos`，仅新增或内容变化时批量更新列表字段 JSON；来源标识仍是 API base URL 的 SHA-256。建立寄送记录时验证缓存 QSO 的呼号，外键及唯一键约束关联。不同成员使用独立业务库，页面文件缓存也按账号、两端数据库及台站隔离。此缓存不包含后台全量同步；同一账号改接其他原库但保留原 API 地址时，仍须核对历史关联来源，不能把缓存当作完整 Wavelog 备份。

### 来卡申请写入

GET `oqrs.php` 仅列出白名单内且 Wavelog `station_profile.oqrs=1` 的电台。POST 校验呼号、UTC 日期时间、波段、模式、寄送方式、邮箱、地址及留言，直邮 D 地址必填，卡片局 B 可不填。

桥接通过独立 PDO 连接，使用配置的可信 CA 时验证数据库服务器证书。先再次验证电台开放情况，再按“日期、波段、模式、呼号、电台 ID”取得命名锁并查重，在事务中写入 `oqrs`。时间不属于此查重键。已有申请不会被本站重复覆盖。

写入映射：日期/时间分别进入 date/time，呼号进入 requestcallsign，收件地址加 `Postal address:` 前缀与留言合并后 HTML 转义进入 note；email、qslroute 直接写对应字段；status 固定 0，qsoid 为 NULL。

本地 `qsl_oqrs_rate_limits` 按方法和 REMOTE_ADDR 的哈希限流，每来源每 15 分钟 POST 最多 5 次、GET 最多 60 次，无效提交也计数。不信任客户端自行传入的转发 IP；反代需由可信服务器处理真实来源，另配网关限流。

本系统内部命名锁不能防止 Wavelog 原生入口同时插入重复项，原表没有对应唯一索引。桥接不会运行上游控制器的匹配、打印或通知流程。没有对生产库提交测试申请，也未把生产 INSERT 权限视为已验证。

## 七、安装、登录和邮件实现

安装器检查目录/配置文件条件，持有 `.install.guard.php` 文件锁，连接已存在数据库，检查是否误接 Wavelog 原库，暂存配置到 PHP 文件，调用统一自动迁移器，再替换配置并写入 install.lock。失败清理临时文件并尝试恢复旧配置；数据库 DDL 不具有整体回滚保证。

自动迁移器 `schema.php` 管理所有本站 SQL 文件的明确清单。安装时建齐全部表；旧部署首次连接时检测并补齐结构，无需单独导入 SQL。HTTP 成功检测结果按数据库与迁移版本缓存 5 分钟，CLI 始终检查；失败不缓存，已完整的数据库不执行 DDL。请求内复用同一 PDO；后续版本升级需要 CREATE / ALTER 权限。人工改表后应清除结构缓存或等待有效期结束。

检查通过 information_schema 获取当前库的表/列，检测到 TABLE_HRD_CONTACTS_V01 或 station_profile 时拒绝迁移。缺表按依赖顺序建表，唯一已知的旧字段迁移为 incoming_card_received；其他必需列缺失时停止，不猜测或删除已有结构。该检查不是完整的字段类型/索引一致性修复工具。

需要迁移时使用按数据库名派生的 MySQL GET_LOCK（最多等待 10 秒），拿锁后再次检测，再读取内置清单中的 SQL 文件执行，最后重新验证并释放锁。业务事务中拒绝执行 DDL，避免隐式提交。失败可能留下已完成的表，但再次请求只补缺失部分。缺文件、权限不足、锁竞争和不兼容结构返回可理解的 503 错误，不要求用户手工执行 SQL。未配置好或不可达的数据库仍须先修复连接。

Wavelog OQRS/检查器使用独立连接，不调用本站迁移器；OQRS 的限流表只在本站库生成。数据库本身不由迁移器创建，schema.sql 已移除固定 CREATE DATABASE / USE，使用用户配置的库名。

管理员密码用 password_hash 保存。登录成功生成 32 字节随机会话 token，数据库仅保存 SHA-256 哈希、auth_version、到期时间；前端 sessionStorage 保存 token，后续使用 X-Admin-Token，也接受 Authorization: Bearer。退出删除对应会话，重装更换 auth_version 使旧会话失效。

在线修改后的邮箱、密码哈希和会话版本存于 `qsl_admin_accounts`。其主键是配置 `app.auth_version`（安装版本）；首次访问该安装的账号时从配置初始化，之后以数据库为准。改密只更新该行的会话版本，不修改安装版本。登录和改密在事务内锁定同一账号行，改密事务内复核会话、验证当前密码、写入新哈希/版本并删除旧版本会话；避免使用过期验证结果更新凭据。密码验证连续失败 5 次限制账号资料修改 15 分钟，与登录来源限流分开。

旧配置可使用固定 admin_token；未配置密码账号且未配置 Token 时一律拒绝后台请求，回环来源也不免认证。安装后的账号模式优先于旧 token 模式。普通 JSON 请求限 1MB/32 层且根必须为对象；部署入口与目录白名单见 security-release.md。

邮件由 `backend/lib/mailer.php` 调用随附 PHPMailer。配置只在后端，测试邮件收件人固定为管理员邮箱，不接受客户端任意收件人。邮件测试复用 `admin_login_attempts` 的专用哈希键记录一分钟限制，实际发送前提交限流事务。未启用、无邮箱、发送失败均明确报错。

## 八、数据库清单

| 本站表 | 数据职责 | 主要约束 / SQL 文件 |
| --- | --- | --- |
| `qsl_cards` | 寄送主记录、公开 token、签收与来卡开关 | id 主键；编号/token 唯一；schema.sql |
| `qsl_owner_settings` | 默认户主回邮地址 | 单例 id=1；settings.sql |
| `qsl_incoming_details` | 来卡时间、对方网格 | card_id 主键/FK，删除级联；received.sql |
| `qsl_card_images` | 大图/缩略图 BLOB、尺寸、创建时间 | card_id FK，删除级联；received.sql |
| `qsl_map_settings` | 地图源、台站网格、版权、标签开关 | 单例 id=1；received.sql |
| `wavelog_qsos` | 浏览过的 QSO payload 缓存 | (source,qso_id) 主键；wavelog.sql |
| `qsl_wavelog_links` | QSO 与寄送记录关联 | card_id 主键，来源/QSO 唯一，双向外键；wavelog.sql |
| `admin_sessions` | 登录 token 哈希、版本、过期时间 | token_hash 主键；auth.sql |
| `qsl_admin_accounts` | 生效邮箱、密码哈希、当前会话版本 | install_version 主键，对应配置安装版本；auth.sql 自动创建 |
| `admin_email_verifications` | 当前邮箱验证状态、待用验证码摘要及发送限流 | email-verification.sql 自动创建；改邮箱失效，改密/恢复清理待用验证码 |
| `qsl_password_resets` / `qsl_recovery_mail` / `qsl_recovery_limits` | 找回码摘要、加密邮件队列、匿名来源限流 | password-recovery.sql 自动创建；使用平台根库统一队列，恢复时清空重置码和邮件 |
| `admin_login_attempts` | 登录失败次数/封禁、邮件测试限流 | client_hash 主键；auth.sql |
| `qsl_oqrs_rate_limits` | OQRS 来源与方法限流 | client_hash 主键；oqrs.sql |

`incoming-card.sql` 为旧表补开关字段的 ALTER，由迁移器检查列不存在后执行，不让用户重复导入。新建表已含该字段。其他 SQL 由迁移器按缺表情况调用 CREATE TABLE IF NOT EXISTS；已有数据不会被覆盖，未知的不兼容结构不会被强行修复。

远端 Wavelog 表：`station_profile` 只读电台资格，`oqrs` 读取查重/新增请求；运行时桥接不写 QSO 主表。结构检查 CLI 与业务接口分离，检查器不提供网页入口。

配置中管理员用户名、安装初始密码哈希/邮箱、站名、时区、邮件连接和数据库密码不是业务表字段；在线修改后的密码哈希和邮箱在账号表。完整备份需要同时保护数据库与对应服务端配置，不能删除账号表来“重置密码”。图片 BLOB 必须包含在数据库备份内。

## 九、API 清单

路径相对于 `public/api/`。除图片二进制响应外，成功返回 `{data: ...}`，错误返回 `{error: ...}`；请求体通常为 JSON，图片上传为 multipart/form-data。

| 接口 | 方法与关键参数 | 权限 / 作用 |
| --- | --- | --- |
| `site.php` | GET | 公开：站名、是否账号登录、是否启用邮件 |
| `auth.php` | POST username/password | 公开登录，受限流 |
| `auth.php?action=logout` | POST | 删除传入 token 对应会话 |
| `email-verification.php` | GET 状态；POST action=send/confirm、code | 当前登录密码账号；仅向已保存邮箱发送、10 分钟一次性、60 秒间隔/小时五次、五次错误失效 |
| `password-reset.php` | POST action=request/confirm；identifier 为账号或已验证邮箱，确认另需 code/new_password/new_password_confirm | 单字段二选一、统一响应、15 分钟一次性码；自动后台发信和重试，CLI 不可用时 FPM 响应后处理 |
| `cards.php` | GET id 或 keyword/status；POST；PUT/DELETE id | 管理员：寄送记录 CRUD |
| `settings.php` | GET / PUT return_address | 管理员：户主默认回邮地址 |
| `account.php` | GET / PUT station_grid | 管理员：账号摘要、台站位置 |
| `account-security.php` | POST action=email/password、current_password；email 或 new_password/new_password_confirm | 已安装管理员：资料修改，错误验证限流；改密撤销会话 |
| `map-settings.php` | GET / PUT map_type,tile_url,attribution,show_labels | 管理员：地图源，不覆盖台站位置 |
| `received.php` | GET | 管理员：开启来卡的记录、图片元数据、地图与时区 |
| `card-images.php?card_id=...` | GET / POST multipart 的 image | 管理员：图片元数据/上传 |
| `card-images.php?id=...&size=thumb` | GET；不指定 thumb 时大图 | 管理员：JPEG 二进制 |
| `card-images.php?id=...` | DELETE | 管理员：删除一张图片 |
| `public.php?token=...` | GET / POST visitor_message | 专属链接：读取、签收 |
| `wavelog.php` | GET resource=qso/confirmation/token，keyword/page/日期等，refresh=1 绕过页面缓存 | 管理员：数据库分页读取、增量缓存；token 仍调用 API |
| `oqrs.php` | GET / POST | 公开：电台名单、来卡申请；需启用且受限流 |
| `mail-test.php` | POST | 管理员：向已配置邮箱发送测试邮件 |
| `widgets.php` | GET | 公开兼容接口，仅返回 HTTPS OQRS 外部入口，不返回密钥 |

常见 HTTP 码：401 未登录/无权限，404 不存在，409 QSO 已关联，422 输入无效或业务条件不满足，429 限流，500/502/503 服务端或上游异常。各接口细节以实现为准，不保证所有错误统一一个状态码。

## 十、目录与维护入口

| 路径 | 职责 |
| --- | --- |
| `index.php`、`install.php` | 根入口跳转、安装页面 |
| `public/app.js` | 主记录表单/筛选、默认地址、地图设置、上传调度 |
| `public/confirm.js`、`request.js` | 两种不同的访客流程 |
| `public/received.js`、`media.js` | 地图/图库与图片读取/压缩/弹窗 |
| `public/date-input.js` | 寄出/收卡年月日共用分段输入、自动跳段、粘贴、当天默认与校验 |
| `public/account.js`、`login.js`、`site.js` | 账号、登录、站名与共用导航 |
| `public/wavelog.js` | 日志检索、分页、关联跳转 |
| `public/grid-source.cjs`、`grid.js`、`map-source.js` | 网格精度适配、浏览器产物、地图源适配 |
| `public/map-grid.js` | Maidenhead 边界与编号 Canvas 图层、自适应精度和重绘 |
| `public/styles.css` | 共用界面样式及地图/图库样式 |
| `backend/lib/bootstrap.php` | 配置、PDO、CORS、鉴权、编号、公开数据裁剪 |
| `backend/lib/installer.php` | 配置验证、安装、锁、迁移 |
| `backend/lib/schema.php` | SQL 清单、结构检测、原库保护、迁移互斥锁、自动补表与补字段 |
| `backend/lib/received.php`、`map-settings.php` | 来卡校验、图片处理、地图配置校验 |
| `backend/lib/wavelog.php`、`oqrs.php`、`mailer.php` | 外部日志、数据库桥接、邮件传输 |
| `backend/cli/inspect-wavelog.php` | 只读结构检查，非网页接口 |
| `database/` | 本站建表与增量脚本 |
| `tests/` | 隔离测试、API 测试、浏览器回归、网格构建 |

随附依赖：Leaflet 1.9.4（BSD-2-Clause）、MarkerCluster 1.5.3（MIT）、qth-locator 2.1.0（MIT）、Lucide static 0.468.0（ISC）、PHPMailer 7.1.1（LGPL-2.1）。版本来自仓库内文件，不表示最新版本。保留随附许可证。

## 测试清单

| 脚本 | 覆盖 | 依赖与副作用 |
| --- | --- | --- |
| `tests/install-smoke.php` | 安装锁、权限、登录、重装保留数据、地址、账号网格、地图源分离 | 创建/清理本机独立临时库与临时站点 |
| `tests/schema-smoke.php` | 空库建表、部分失败重试、并发、重复调用、旧字段、保留数据、事务与原库保护、不兼容结构、模拟 DDL 拒绝/恢复 | 本机临时库；不创建用户或修改 MySQL 权限表 |
| `tests/smoke.ps1` | 主记录、搜索、中文、访客签收、重复确认、来卡开关 | 指定 API 创建/清理临时记录 |
| `tests/received-smoke.php` | 日期、网格、排序、上传校验、缩略图、隐私、级联 | 本地 API 临时记录/图片，需要 GD |
| `tests/received-ui.cjs` | 桌面/手机地图、真实瓦片、图片、上传、连线、台站尺寸与中心锚点 | 本地 API 临时记录；默认访问天地图 |
| `tests/account-ui.cjs` | 账号页 4/6/8 位、保存、登录跳转、窄屏 | Mock API，不改用户位置 |
| `tests/date-input-ui.cjs` | 默认日期、连续输入、粘贴、数字限制、闰年、补零、日期保存、关闭开关保留、桌面/手机 | Mock API，不改用户记录 |
| `tests/return-address-ui.cjs` | 默认/单条地址、确认后显示等界面 | Mock API 浏览器测试 |
| `tests/grid.cjs` | 4/6/8 位网格中心、大小写、边界、无效输入 | 离线计算 |
| `tests/map-source.cjs` | WMTS 矩阵、标签、地理/墨卡托配置 | 离线计算 |
| `tests/map-grid-ui.cjs` | 2/4/6/8 位编号、画布非空像素、两种投影、日界线、高清屏、开关和台站悬停 | Mock API 与空测试瓦片；真实瓦片由 received-ui.cjs 验证 |
| `tests/wavelog-search.php` | 旧 API 适配器全分页子串搜索与预算边界；日常列表不使用此路径 | 模拟上游 |
| `tests/performance-smoke.php` / `performance-ui.cjs` | 加密缓存、容量/过期/篡改、账号/台站/数据库隔离，数据库过滤分页与增量写入，外观缓存、刷新及布局 | 独立本机测试库 / 模拟接口 |
| `tests/wavelog-search-ui.cjs` | 日志关键词交互 | 浏览器模拟接口 |
| `tests/wavelog-config.php` | 可配置地址与来源规则 | 检查配置/构造行为 |
| `tests/wavelog-smoke.ps1` | 实际 QSO 读取与本地寄送关联 | 读取真实 Wavelog，创建/清理本地记录；不提交 OQRS |
| `tests/oqrs-smoke.php` | 白名单、字段映射、重复申请、校验、限流 | 本机临时库，不写生产申请 |
| `tests/oqrs-ui.cjs` | 申请页、频率、直邮/卡片局条件、提交状态 | 全部模拟 API；不写生产队列 |
| `tests/receipt-smoke.php` | 频率、UTC+8 跨年、前后 50 分钟、四栏独立状态、缺表/缺字段诊断、凭证与收妥隔离 | 本机随机临时库，自动清理；无真实 QSO 写入 |
| `tests/receipt-ui.cjs` | 四栏浮窗、错误原因、Debug 提示、键盘及手机、拒收提示、凭证与 UTC+8 确认 | 全部模拟 API |
| `tests/mail-smoke.php`、`smtp-fixture.php` | 邮件构建与 SMTP 传输 | 本地模拟 SMTP，不向外部邮箱发信 |
| `tests/build-grid.cjs` | 生成浏览器网格模块 | 构建工具，会更新 grid.js，不是测试 |

测试需按脚本配置准备 PHP、数据库、Chrome / Playwright；不能直接对生产执行。隔离库测试账号需建库/删库权限，可通过脚本支持的 QSL_TEST_DB_USER / QSL_TEST_DB_PASSWORD 设置。图库浏览器测试有 QSL_TEST_ADMIN_TOKEN 选项；其他脚本凭据形式查看脚本头部。

图库测试可设置 `QSL_MAP_TILE_FIXTURE=1` 使用明确标记的测试底图，只验证交互，不代表真实地图服务通过。本次台站图标调整已在 1280 与 390 像素视口验证 26×26 尺寸、16×16 图案、图案中心与坐标锚点偏差小于 1 像素，并检查真实天地图及缩放交互。

## 十一、尚未实现与运维注意

尚未实现：用户名修改、自动签收邮件、公开图库、全量日志同步、自动处理原生 OQRS 队列和打印、批量导入、备份恢复网页界面、物流查询、业务操作/登录安全扩展审计。已有多账号隔离、权限设置、平台账号/邀请码操作审计、CLI 加密备份恢复、登录后改密/邮箱修改与验证、账号或已验证邮箱二选一找回密码、寄送清单 CSV 导出和首次打印/手动触发的寄卡通知。密码找回已默认自动启动后台发信及重试，定时任务仅作为进程中断或服务器重启后的可选兜底；本站二维码标签打印不等于 Wavelog 原生 OQRS 打印。

## 2026-11-05 寄送与打印补充

`shipments.html` 复用受保护的 `cards.php`，按原有 `status` 区分旅途中与送达，与 `incoming_card_received` 无关。筛选和打印不会写数据库，无新增 SQL。编辑链接返回主表单，原记录二维码区也提供单张打印入口。登录失效后保留待打印卡片编号，登录返回后继续。

`label.js` 根据毫米尺寸尝试横向/纵向布局，测量文字实际边界并选择字号（不低于 6pt）。二维码使用 M 纠错，四模块静区，每模块至少 3 个目标打印点；不满足尺寸时阻止打印。偏移只移动内容，不改变纸张尺寸。打印前保留已验证布局，避免打印媒体隐藏测量容器造成错误重新排版。

打印页使用动态 `@page size` 和每标签分页，隐藏非标签内容。设置保存在 localStorage `qsl_label_settings`，不保存卡片凭据。二维码本身是签收凭据，打印文件也应按私密资料处理。

新增测试：`tests/shipments-ui.cjs`（模拟接口、PDF 物理尺寸、独立 jsQR 解码、偏移、文本边界、移动端、批量与登录异常）、`tests/label-pdf.py`（pypdf / pypdfium2）、`tests/shipments-live.cjs`（仅本地真实建卡、扫码签收、状态与编辑回归，finally 清理测试记录）。实机测试和运行要求见[标签打印说明](label-printing.md)。

同日完善：`tests/shipment-workflow-ui.cjs` 使用 Python 标准 csv 解析器独立检查中文、逗号、引号、换行和 BOM，确认导出不含 token、公式开头转换为文本；覆盖跨页选择、筛选范围、排序、日期连续输入/错误边界、移动端和空库校准。测试拦截 `window.print()`，不产生额外实物打印。

### 后续优先项

1. 有效会话列表、单条/批量撤销、登录识别、安全记录、邮箱验证及忘记密码流程已完成，详见 [账号安全](account-security.md) 和 [密码找回](password-recovery.md)。找回已自动后台执行，仍需云端运行环境及真实收件验收，定时任务仅为可选兜底；会话并不等同于物理设备。
2. SMTP/站点/Wavelog 参数的后台设置页：目前在安装器及配置文件维护；需密钥脱敏、保留旧密钥语义和连接验证。
3. 生产备份排期、异地留存与云端恢复演练：CLI 完整加密备份恢复已实现，CSV 清单仍不能替代备份。
4. 寄卡通知已实现首次打印/手动触发、模板及失败重试；签收自动邮件和后台定时重试尚未实现。见 [完整寄卡通知实现](shipping-notifications.md)。
5. 规模化管理：服务端分页、后台同步、审计。多账号隔离及平台权限已实现；当前部分列表前端分页适合个人站点，不是无限数据量方案。

账号补充测试：`tests/install-smoke.php` 在临时站点/数据库验证邮箱修改清空、当前密码错误、限流/恢复、密码边界、旧会话撤销、新旧密码登录、配置不改写、重装保留业务及重置账号、Token 模式拒绝修改。测试邮件用本地函数桩检查有效收件人，无真实 SMTP。`tests/account-security-ui.cjs` 覆盖桌面/390/320 px、邮箱格式、密码 UTF-8 字节数、确认错误、敏感字段清空、改密跳转和开发模式禁用；见[账号管理说明](account-security.md)。

本站主记录列表和收卡接口一次读取全部符合条件的数据，前端“加载更多”只是分段渲染，数据量增长后需要增加服务端分页。地图仍受瓦片最小级别及屏幕尺寸约束，极窄屏幕上无法保证整个地球所有点同时无裁切。

部署重点：保护配置/源码下载、使用正式管理员登录、HTTPS、限制 CORS、设置数据库最小权限、备份图片 BLOB、保护确认 token、配置远端连接加密。本站 PDO 连接没有独立 TLS 参数，不能把普通远程数据库连接视为自动加密；原库桥接的 ssl_ca 参数是另一条连接的配置。

这里记录的是功能实现与已做验证，不等同于生产部署已验收。真实 SMTP 收件箱送达、手机摄像头扫码、生产数据库 INSERT 权限、云端域名天地图授权仍需在最终部署环境逐项验收。

## 2026-11-06 电子卡与四栏状态

- `request-options.php` 保存当前账号 eQSL 接收开关和拒收提示，默认关闭。`qsl_request_options`、`qsl_eqsl_proofs`、`qsl_eqsl_targets` 在首次使用自动建立，不改 Wavelog 原库结构。
- `request-options.php` 库函数按 ADIF 3.1.6 将 MHz 换算为波段，并匹配 UTC / UTC+8 输入。自动匹配按呼号、台站白名单、波段、模式或子模式和前后 50 分钟查找唯一 QSO。UTC+8 换算跨日后仍存 UTC；需二次确认，多条候选拒绝自动选择。容差与已检查的 [Wavelog Oqrs_model.check_oqrs](https://github.com/wavelog/wavelog/blob/master/application/models/Oqrs_model.php) 一致；频率范围参考 [ADIF Band Enumeration](https://www.adif.org/316/ADIF_316.htm#Band_Enumeration)，不代表当地合法发射范围。
- 纸卡仍进入原生 OQRS 待处理；eQSL 永不进入 OQRS。电子卡须提供邮箱及最大 8MB JPEG/PNG/WebP 图片，服务端 GD 解码、规范化为 JPEG，存本站 BLOB。重复申请不覆盖原凭证。查看列表和图片均需账号鉴权。
- `eqsl.html` 人工核验后通过 `eqsl-proofs.php` 更新对应 QSO 的 `COL_EQSL_QSL_RCVD` / `COL_EQSL_QSLRDATE`，事务内锁定并重新核对呼号、来源库、台站、波段、模式和时间。`qso-receipt.php` 允许分别维护 QSL 卡 `COL_QSL_RCVD` / `COL_QSLRDATE` 和 eQSL 卡字段；不改 sent 字段，不改变另一个卡种。
- 2026-11-13：QSO 收卡页增加本站 QSL 图片上传和地图关联。独立收卡存入 `qsl_qso_receipts` / `qsl_qso_images`，已有寄送记录则复用其收卡字段；后续关联时事务内迁移图片，避免重复。原生网格默认读取 `COL_GRIDSQUARE`，手动修正仅保存本站。图片接口统一复用 GD 校验、重编码和鉴权，`qso:` 图片 ID 区分两个来源；新表自动迁移并纳入加密备份。见 [收卡图片与地图](received-gallery.md)。
- 需要 QSO 主表上述四字段 UPDATE 权限；只读展示不需要 UPDATE。图片读取 `qsl_images.qsoid` 和 `eQSL_images.qso_id` 关联记录，不需要图片表 INSERT/UPDATE，不处理远端图片文件。与 Wavelog 文件目录是否共享无关。
- `wavelog-receipt.php` 优先一次批量查询，异常时分栏诊断，返回 `receipt_indicators`。四个值均为布尔值或 null，`errors` 按栏包含 code/message/debug。页面缓存与数据库的呼号或日期不一致时不显示已知状态。错误诊断包含未配置连接、连接失败、访问拒绝、库不存在、台站白名单为空、授权范围内找不到 QSO、表/字段缺失、来源不一致和其他查询错误。PHP 日志记录 SQLSTATE 和数据库驱动码，不向访客暴露原始 SQL 或凭据。
- `wavelog.js` 每个状态标记有独立浮窗，支持鼠标、键盘焦点、触摸、Escape 关闭；浮窗放在表格滚动容器之外并约束在视口内。图片红叉引导手动上传 Wavelog，收妥红叉引导人工核验；未知显示具体 Debug 原因。图片存在不等同于文件可访问，也不等同于卡片已收妥。
- 新增文案暂为中文，按要求留待统一翻译。eQSL 审核页目前读取最近 200 条；尚无分页、删除凭证或批量审核。QSO 四栏用于 QSO 日志视图，纸卡确认视图不额外查询状态。

## 2026-11-08 统一外观与页脚

- `public/modern.css` 统一导航、表单、表格、记录列表、访客及登录页的深浅主题。桌面左侧分组导航使用本地 Lucide 图标；1100px 及以下使用页头菜单按钮展开，支持 Escape 收起和断点变更后的焦点处理。保留页面操作按钮、登录态和账号权限控制。
- `public/appearance.js` 在页面渲染前读取 `qsl_theme`，无缓存时自动跟随系统，无深色偏好时采用浅色。菜单仅提供浅色/深色，显示当前实际主题；手动选择写入 localStorage 并优先于系统偏好，通过 storage 事件同步同源标签页。切换不提交表单，也不改变邮件语言。
- 所有 14 个业务页面及安装页加入主题和页脚资源。页脚固定显示 `Powered By NPCTeam`；不提供设置入口，后端拒绝未知字段。固定文案不等于抵抗拥有源代码权限的服务器管理员。
- `public/api/appearance.php` 使用现有登录校验与账号业务库上下文，GET/PUT 只处理版权声明、ICP备案号、公安备案号和公安备案链接。`database/appearance.sql` 纳入自动迁移清单，首次使用建立 `qsl_appearance_settings`，不修改 Wavelog 原库。公开 `site.php` 只返回该台站的公开页脚字段。
- 所有自定义内容使用 textContent 渲染，版权留空时使用当前年份和站点名称。ICP备案使用固定查询链接，公安备案 URL 仅接受受支持官方域名的 HTTPS 链接，拒绝账号、密码、端口及非预期协议。图片不随主题反色；标签保留白底黑字，打印隐藏侧栏及页脚。
- 验证：`appearance-ui.cjs` 覆盖 14 页双主题、1440/390/320px、系统切换、手动偏好、持久化、跨标签同步、安装页、页脚编辑、固定署名、文本注入防护及布局不溢出。多数业务脚本在此测试隔离；另运行原导航、申请页登录导航、登录、诊断、QSO 搜索、收卡浮窗、日期和五语申请回归。`platform-smoke.php` 验证页脚鉴权、账号隔离及字段/URL 校验，`schema-smoke.php` 验证自动建表及异常恢复。
- `map-grid-ui.cjs` 的网格像素/定位回归通过；`shipments-ui.cjs` 分别在浅色和深色完成 29 组标签 PDF 检查，覆盖 203/300 DPI、预设和自定义尺寸、正负偏移及批量分页。未重新执行实体打印或写入远端真实 QSO，未发送真实邮件。
