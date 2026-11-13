<?php
declare(strict_types=1);
// Mail templates for every e-mail the site sends besides the shipping notice and the receipt / reply notice (those
// two keep their own tables): five languages each, edited on the mail template page, with an on/off switch where
// switching off does not break the site (codes for sign-up, e-mail verification and password reset are always sent).
// Stored per type in qsl_mail_template_options: mail_texts (JSON {subject_zh, body_zh, …}), mail_enabled (NULL =
// default), bilingual. Every mail ends the same way: the automatic-mail line (kept at the end of each body, as the
// other templates do) and, added when sent, "<station> QSL卡片管理系统 · Powered By NPCTeam (…)" (mail-content.php).
require_once __DIR__ . '/mail-content.php';
require_once __DIR__ . '/notification-language.php';

const MAIL_TEMPLATE_LANGUAGES = ['zh', 'en', 'ja', 'fr', 'ru'];

/**
 * type => [switchable, default on, bilingual by default, variables (name => label), required variables, texts]
 * texts: language => [subject, body] (bodies without the automatic-mail line; it is added on load).
 */
function mail_template_kinds(): array
{
    return [
        'request_new' => ['switchable' => true, 'enabled' => true, 'bilingual' => false,
            'variables' => ['callsign' => '申请人呼号', 'station' => '本站呼号', 'site_name' => '站点名称', 'details' => '申请内容（类型、QSO、寄送方式、邮箱、留言）', 'reply_hint' => '回复提示（申请人留了邮箱时：直接回复即可联系申请人）', 'url' => '审核地址'], 'required' => [],
            'texts' => [
                'zh' => ['[{station}] 新的换卡申请：{callsign}', "你好！\n\n{callsign} 提交了新的换卡申请：\n\n{details}\n\n{reply_hint}请登录本站审核：{url}"],
                'en' => ['[{station}] New card request: {callsign}', "Hello,\n\n{callsign} has sent a new card request:\n\n{details}\n\n{reply_hint}Please sign in to review it: {url}"],
                'ja' => ['[{station}] 新しいカード申請：{callsign}', "こんにちは。\n\n{callsign} から新しいカード申請が届きました：\n\n{details}\n\n{reply_hint}ログインして確認してください：{url}"],
                'fr' => ['[{station}] Nouvelle demande de carte : {callsign}', "Bonjour,\n\n{callsign} a envoyé une nouvelle demande de carte :\n\n{details}\n\n{reply_hint}Connectez-vous pour l’examiner : {url}"],
                'ru' => ['[{station}] Новый запрос карточки: {callsign}', "Здравствуйте!\n\n{callsign} отправил новый запрос карточки:\n\n{details}\n\n{reply_hint}Войдите, чтобы рассмотреть его: {url}"],
            ]],
        // mails to the other station are all off by default (owner's choice: no unasked mail); each has a trigger point
        // and an optional delay, and is sent at most once (visitor-mails.php)
        'request_received' => ['switchable' => true, 'enabled' => false, 'bilingual' => false, 'visitor' => true,
            'variables' => ['callsign' => '申请人呼号', 'station' => '本站呼号', 'site_name' => '站点名称', 'details' => '申请内容（类型、QSO、寄送方式）', 'owner_email' => '台站主人邮箱（访客的回复会送达这里）'], 'required' => [],
            'texts' => [
                'zh' => ['{station} 已收到您的 QSL 换卡申请', "{callsign}，友台您好！\n\n感谢您的 QSL 换卡申请，我们已经收到，会尽快安排处理。\n\n{details}\n\n感谢与您的通联，期待再次在空中相遇！\n73！\n{station}\n{site_name}"],
                'en' => ['{station} has received your QSL card request', "Hello {callsign},\n\nThank you for your QSL card request. We have received it and will handle it as soon as possible.\n\n{details}\n\nThank you for the QSO. We look forward to meeting you on the air again!\n73,\n{station}\n{site_name}"],
                'ja' => ['{station} は QSL カード申請を受け付けました', "{callsign} 様\n\nQSL カードのご申請ありがとうございます。申請を受け付けました。できるだけ早く対応いたします。\n\n{details}\n\n交信ありがとうございました。またオンエアでお会いしましょう！\n73\n{station}\n{site_name}"],
                'fr' => ['{station} a bien reçu votre demande de carte QSL', "Bonjour {callsign},\n\nMerci pour votre demande de carte QSL. Nous l’avons bien reçue et la traiterons dès que possible.\n\n{details}\n\nMerci pour le QSO. Au plaisir de vous retrouver sur l’air !\n73,\n{station}\n{site_name}"],
                'ru' => ['{station} получила ваш запрос QSL-карточки', "Здравствуйте, {callsign}!\n\nСпасибо за запрос QSL-карточки. Мы его получили и обработаем как можно скорее.\n\n{details}\n\nСпасибо за QSO. Надеемся снова встретиться в эфире!\n73!\n{station}\n{site_name}"],
            ]],
        'eyeball_received' => ['switchable' => true, 'enabled' => false, 'bilingual' => false, 'visitor' => true,
            'variables' => ['callsign' => '申请人呼号', 'station' => '本站呼号', 'site_name' => '站点名称', 'details' => '申请内容（类型、对方寄卡方式）', 'eyeball_note' => '“收到卡片后寄出”提示（关闭该设置时为空）', 'owner_email' => '台站主人邮箱（访客的回复会送达这里）'], 'required' => [],
            'texts' => [
                'zh' => ['{station} 已收到您的 Eyeball 卡申请', "{callsign}，友台您好！\n\n感谢您的 Eyeball 卡申请，我们已经收到，会尽快安排处理。\n\n{details}\n{eyeball_note}\n感谢您的 Eyeball 卡交换，期待您的来卡！\n73！\n{station}\n{site_name}"],
                'en' => ['{station} has received your Eyeball card request', "Hello {callsign},\n\nThank you for your Eyeball card request. We have received it and will handle it as soon as possible.\n\n{details}\n{eyeball_note}\nThank you for exchanging Eyeball cards. We look forward to your card!\n73,\n{station}\n{site_name}"],
                'ja' => ['{station} は Eyeball カード申請を受け付けました', "{callsign} 様\n\nEyeball カードのご申請ありがとうございます。申請を受け付けました。できるだけ早く対応いたします。\n\n{details}\n{eyeball_note}\nEyeball カードの交換ありがとうございます。カードの到着を楽しみにしています！\n73\n{station}\n{site_name}"],
                'fr' => ['{station} a bien reçu votre demande de carte Eyeball', "Bonjour {callsign},\n\nMerci pour votre demande de carte Eyeball. Nous l’avons bien reçue et la traiterons dès que possible.\n\n{details}\n{eyeball_note}\nMerci pour cet échange de cartes Eyeball. Au plaisir de recevoir votre carte !\n73,\n{station}\n{site_name}"],
                'ru' => ['{station} получила ваш запрос карточки Eyeball', "Здравствуйте, {callsign}!\n\nСпасибо за запрос карточки Eyeball. Мы его получили и обработаем как можно скорее.\n\n{details}\n{eyeball_note}\nСпасибо за обмен карточками Eyeball. Ждём вашу карточку!\n73!\n{station}\n{site_name}"],
            ]],
        'card_mailed' => ['switchable' => true, 'enabled' => false, 'bilingual' => false, 'visitor' => true,
            'variables' => ['callsign' => '对方呼号', 'card_id' => '卡片 ID', 'sent_date' => '寄出日期', 'confirm_url' => '签收确认链接', 'station' => '本站呼号', 'site_name' => '站点名称', 'owner_email' => '台站主人邮箱（访客的回复会送达这里）', 'tracking' => '物流信息整句（无单号时为空）'], 'required' => [],
            'texts' => [
                'zh' => ['{station} 的 QSL 卡已寄出 - {card_id}', "{callsign}，友台您好！\n\n我们的 QSL 卡（编号 {card_id}）已于 {sent_date} 寄出，请留意查收。\n{tracking}\n收到卡片后，请扫描卡片上的二维码确认签收，也可以打开以下链接确认：\n{confirm_url}\n\n感谢与您的通联，期待再次在空中相遇！\n73！\n{station}\n{site_name}"],
                'en' => ['{station} QSL card mailed - {card_id}', "Hello {callsign},\n\nOur QSL card (ID {card_id}) was mailed on {sent_date}.\n{tracking}\nWhen it arrives, please scan the QR code on the card to confirm receipt, or open this link:\n{confirm_url}\n\nThank you for the QSO. We look forward to meeting you on the air again!\n73,\n{station}\n{site_name}"],
                'ja' => ['{station} の QSL カードを発送しました - {card_id}', "{callsign} 様\n\n当局の QSL カード（番号 {card_id}）を {sent_date} に発送しました。\n{tracking}\nお受け取りの際は、カードの QR コードを読み取るか、次のリンクから受取確認をお願いいたします。\n{confirm_url}\n\n交信ありがとうございました。またオンエアでお会いしましょう！\n73\n{station}\n{site_name}"],
                'fr' => ['{station} : carte QSL envoyée - {card_id}', "Bonjour {callsign},\n\nNotre carte QSL (n° {card_id}) a été envoyée le {sent_date}.\n{tracking}\nÀ sa réception, scannez le QR code de la carte pour confirmer, ou ouvrez ce lien :\n{confirm_url}\n\nMerci pour le QSO. Au plaisir de vous retrouver sur l’air !\n73,\n{station}\n{site_name}"],
                'ru' => ['{station}: QSL-карточка отправлена - {card_id}', "Здравствуйте, {callsign}!\n\nНаша QSL-карточка (номер {card_id}) отправлена {sent_date}.\n{tracking}\nКогда она придёт, отсканируйте QR-код на карточке или откройте ссылку, чтобы подтвердить получение:\n{confirm_url}\n\nСпасибо за QSO. Надеемся снова встретиться в эфире!\n73!\n{station}\n{site_name}"],
            ]],
        'receipt_reminder' => ['switchable' => true, 'enabled' => false, 'bilingual' => false, 'visitor' => true,
            'variables' => ['callsign' => '对方呼号', 'card_id' => '卡片 ID', 'sent_date' => '寄出日期', 'confirm_url' => '签收确认链接', 'station' => '本站呼号', 'site_name' => '站点名称', 'owner_email' => '台站主人邮箱（访客的回复会送达这里）', 'days' => '已寄出天数'], 'required' => [],
            'texts' => [
                'zh' => ['{station} 的 QSL 卡是否已收到？- {card_id}', "{callsign}，友台您好！\n\n我们于 {sent_date} 寄出的 QSL 卡（编号 {card_id}）已寄出 {days} 天，目前还没有收到您的签收确认。\n\n如果您已收到卡片，请扫描卡片上的二维码，或打开以下链接确认签收：\n{confirm_url}\n\n如果尚未收到，可能仍在邮寄途中，请耐心等待；如有疑问，欢迎回复本邮件联系我们。本提醒只发送一次。\n\n73！\n{station}\n{site_name}"],
                'en' => ['Has the {station} QSL card arrived? - {card_id}', "Hello {callsign},\n\nOur QSL card (ID {card_id}) was mailed on {sent_date}, {days} days ago, and we have not yet seen a receipt confirmation.\n\nIf it has arrived, please scan the QR code on the card or open this link to confirm:\n{confirm_url}\n\nIf it has not arrived yet, it may still be in the post. If you have any questions, just reply to this e-mail. This reminder is sent only once.\n\n73,\n{station}\n{site_name}"],
                'ja' => ['{station} の QSL カードは届きましたか？ - {card_id}', "{callsign} 様\n\n{sent_date} に発送した当局の QSL カード（番号 {card_id}）は発送から {days} 日が経ちましたが、まだ受取確認をいただいておりません。\n\nお受け取り済みでしたら、カードの QR コードを読み取るか、次のリンクから受取確認をお願いいたします。\n{confirm_url}\n\nまだ届いていない場合は、郵送中の可能性があります。ご不明な点はこのメールにご返信ください。このお知らせは一度だけお送りします。\n\n73\n{station}\n{site_name}"],
                'fr' => ['La carte QSL de {station} est-elle arrivée ? - {card_id}', "Bonjour {callsign},\n\nNotre carte QSL (n° {card_id}) a été envoyée le {sent_date}, il y a {days} jours, et nous n’avons pas encore reçu de confirmation.\n\nSi elle est arrivée, scannez le QR code de la carte ou ouvrez ce lien pour confirmer :\n{confirm_url}\n\nSi elle n’est pas encore arrivée, elle est peut-être toujours en route. Pour toute question, répondez simplement à cet e-mail. Ce rappel n’est envoyé qu’une fois.\n\n73,\n{station}\n{site_name}"],
                'ru' => ['Пришла ли QSL-карточка {station}? - {card_id}', "Здравствуйте, {callsign}!\n\nНаша QSL-карточка (номер {card_id}) отправлена {sent_date}, {days} дн. назад, но подтверждения получения пока нет.\n\nЕсли она уже пришла, отсканируйте QR-код на карточке или откройте ссылку, чтобы подтвердить:\n{confirm_url}\n\nЕсли ещё не пришла, возможно, она в пути. С вопросами просто ответьте на это письмо. Это напоминание отправляется только один раз.\n\n73!\n{station}\n{site_name}"],
            ]],
        'receipt_alert' => ['switchable' => true, 'enabled' => false, 'bilingual' => false,
            'variables' => ['callsign' => '对方呼号', 'card_id' => '卡片 ID', 'sent_date' => '寄出日期', 'received_date' => '签收日期', 'message' => '对方留言（按设置显示全文或提示，无留言时为空）', 'station' => '本站呼号', 'site_name' => '站点名称'], 'required' => [],
            'texts' => [
                'zh' => ['[{site_name}] 已签收：{callsign} {card_id}', "{callsign} 已扫码确认收到你寄出的 QSL 卡。\n\n编号：{card_id}\n呼号：{callsign}\n寄出日期：{sent_date}\n签收日期：{received_date}\n{message}\n—— {site_name}"],
                'en' => ['[{site_name}] Received: {callsign} {card_id}', "{callsign} has scanned the QR code and confirmed receiving your QSL card.\n\nCard ID: {card_id}\nCall sign: {callsign}\nSent: {sent_date}\nReceived: {received_date}\n{message}\n— {site_name}"],
                'ja' => ['[{site_name}] 受領：{callsign} {card_id}', "{callsign} が QR コードを読み取り、あなたの QSL カードの受領を確認しました。\n\nカード ID：{card_id}\nコールサイン：{callsign}\n発送日：{sent_date}\n受領日：{received_date}\n{message}\n—— {site_name}"],
                'fr' => ['[{site_name}] Reçue : {callsign} {card_id}', "{callsign} a scanné le QR code et confirmé avoir reçu votre carte QSL.\n\nID de carte : {card_id}\nIndicatif : {callsign}\nEnvoyée le : {sent_date}\nReçue le : {received_date}\n{message}\n— {site_name}"],
                'ru' => ['[{site_name}] Получено: {callsign} {card_id}', "{callsign} отсканировал QR-код и подтвердил получение вашей QSL-карточки.\n\nID карточки: {card_id}\nПозывной: {callsign}\nОтправлена: {sent_date}\nПолучена: {received_date}\n{message}\n— {site_name}"],
            ]],
        'mail_test' => ['switchable' => false, 'enabled' => true, 'bilingual' => false,
            'variables' => ['station' => '本站呼号', 'site_name' => '站点名称'], 'required' => [],
            'texts' => [
                'zh' => ['{site_name} - 发信测试', '这是一封由管理员手动发送的测试邮件。收到此邮件表示本站发信配置可以正常工作。'],
                'en' => ['{site_name} - Mail test', 'This test e-mail was sent by the administrator. Receiving it means the site can send e-mail.'],
                'ja' => ['{site_name} - 送信テスト', 'これは管理者が手動で送信したテストメールです。このメールが届けば、当サイトのメール送信設定は正常に動作しています。'],
                'fr' => ['{site_name} - Test d’envoi', 'Cet e-mail de test a été envoyé par l’administrateur. Sa réception confirme que le site peut envoyer des e-mails.'],
                'ru' => ['{site_name} - Проверка отправки', 'Это тестовое письмо отправлено администратором вручную. Если оно пришло, отправка почты с сайта работает.'],
            ]],
        'email_verification' => ['switchable' => false, 'enabled' => true, 'bilingual' => false,
            'variables' => ['code' => '验证码', 'station' => '本站呼号', 'site_name' => '站点名称'], 'required' => ['code'],
            'texts' => [
                'zh' => ['{site_name} - 邮箱验证', "邮箱验证码：\n{code}\n\n请在账号设置的邮箱验证栏提交此验证码。验证码 10 分钟内有效，仅限使用一次。\n如果并非你本人操作，请忽略此邮件。不要向他人提供此验证码。"],
                'en' => ['{site_name} - E-mail verification', "E-mail verification code:\n{code}\n\nEnter this code in the e-mail verification section of the account settings. It is valid for 10 minutes and can be used once.\nIf you did not request it, please ignore this e-mail. Do not share this code with anyone."],
                'ja' => ['{site_name} - メールアドレスの確認', "メール確認コード：\n{code}\n\nアカウント設定のメール確認欄にこのコードを入力してください。コードの有効期限は 10 分で、1 回のみ使用できます。\n心当たりがない場合は、このメールを無視してください。このコードを他人に教えないでください。"],
                'fr' => ['{site_name} - Vérification de l’adresse e-mail', "Code de vérification de l’adresse e-mail :\n{code}\n\nSaisissez ce code dans la section de vérification de l’e-mail des paramètres du compte. Il est valable 10 minutes et ne peut être utilisé qu’une fois.\nSi vous n’êtes pas à l’origine de cette demande, ignorez cet e-mail. Ne communiquez ce code à personne."],
                'ru' => ['{site_name} - Подтверждение адреса эл. почты', "Код подтверждения адреса эл. почты:\n{code}\n\nВведите этот код в разделе подтверждения почты в настройках аккаунта. Код действует 10 минут и используется один раз.\nЕсли вы этого не запрашивали, проигнорируйте письмо. Никому не сообщайте этот код."],
            ]],
        'registration_code' => ['switchable' => false, 'enabled' => true, 'bilingual' => true,
            'variables' => ['code' => '验证码', 'site_name' => '站点名称'], 'required' => ['code'],
            'texts' => [
                'zh' => ['{site_name} - 注册验证 / Sign-up verification', "注册验证码：\n{code}\n\n请在注册页面填写此验证码，10 分钟内有效，仅限使用一次。如果并非你本人操作，请忽略此邮件。"],
                'en' => ['{site_name} - Sign-up verification', "Sign-up code:\n{code}\n\nEnter this code on the sign-up page. It is valid for 10 minutes and can be used once. If you did not request it, please ignore this e-mail."],
                'ja' => ['{site_name} - 登録確認', "登録確認コード：\n{code}\n\n登録ページにこのコードを入力してください。有効期限は 10 分で、1 回のみ使用できます。心当たりがない場合は、このメールを無視してください。"],
                'fr' => ['{site_name} - Vérification d’inscription', "Code d’inscription :\n{code}\n\nSaisissez ce code sur la page d’inscription. Il est valable 10 minutes et ne peut être utilisé qu’une fois. Si vous n’êtes pas à l’origine de cette demande, ignorez cet e-mail."],
                'ru' => ['{site_name} - Подтверждение регистрации', "Код регистрации:\n{code}\n\nВведите этот код на странице регистрации. Он действует 10 минут и используется один раз. Если вы этого не запрашивали, проигнорируйте письмо."],
            ]],
        'password_reset' => ['switchable' => false, 'enabled' => true, 'bilingual' => false,
            'variables' => ['username' => '账号', 'link' => '重置密码链接', 'site_name' => '站点名称'], 'required' => ['link'],
            'texts' => [
                'zh' => ['{site_name} - 密码找回', "账号：{username}\n\n请点击下面的链接设置新密码：\n{link}\n\n链接 30 分钟内有效，仅限使用一次。\n如非本人申请，请忽略此邮件，现有密码和登录不会因此改变。请勿把链接转发给他人。"],
                'en' => ['{site_name} - Password recovery', "Account: {username}\n\nOpen this link to set a new password:\n{link}\n\nThe link works for 30 minutes and only once.\nIf you did not request it, ignore this e-mail; your password and sign-ins stay as they are. Do not forward the link to anyone."],
                'ja' => ['{site_name} - パスワードの再設定', "アカウント：{username}\n\n次のリンクを開いて新しいパスワードを設定してください：\n{link}\n\nリンクの有効期限は 30 分で、1 回のみ使用できます。\n心当たりがない場合は、このメールを無視してください。現在のパスワードとログインは変わりません。リンクを他人に転送しないでください。"],
                'fr' => ['{site_name} - Récupération du mot de passe', "Compte : {username}\n\nOuvrez ce lien pour définir un nouveau mot de passe :\n{link}\n\nLe lien est valable 30 minutes et ne fonctionne qu’une fois.\nSi vous n’êtes pas à l’origine de cette demande, ignorez cet e-mail ; votre mot de passe et vos connexions restent inchangés. Ne transférez ce lien à personne."],
                'ru' => ['{site_name} - Восстановление пароля', "Аккаунт: {username}\n\nОткройте ссылку, чтобы задать новый пароль:\n{link}\n\nСсылка действует 30 минут и только один раз.\nЕсли вы этого не запрашивали, проигнорируйте письмо: пароль и входы останутся прежними. Никому не пересылайте ссылку."],
            ]],
        'password_changed' => ['switchable' => false, 'enabled' => true, 'bilingual' => false,
            'variables' => ['username' => '账号', 'site_name' => '站点名称'], 'required' => [],
            'texts' => [
                'zh' => ['{site_name} - 登录密码已重置', "账号：{username}\n\n你的登录密码已通过邮箱重置，所有旧会话均已退出。请使用新密码重新登录。\n如非本人操作，请立即联系系统管理员，并检查邮箱安全。"],
                'en' => ['{site_name} - Your password has been reset', "Account: {username}\n\nYour password was reset by e-mail and all earlier sessions were signed out. Please sign in with the new password.\nIf this was not you, contact the system administrator at once and check the security of your mailbox."],
                'ja' => ['{site_name} - パスワードが再設定されました', "アカウント：{username}\n\nメールによりログインパスワードが再設定され、以前のセッションはすべてログアウトしました。新しいパスワードでログインしてください。\n心当たりがない場合は、すぐにシステム管理者に連絡し、メールボックスの安全を確認してください。"],
                'fr' => ['{site_name} - Votre mot de passe a été réinitialisé', "Compte : {username}\n\nVotre mot de passe a été réinitialisé par e-mail et toutes les anciennes sessions ont été fermées. Connectez-vous avec le nouveau mot de passe.\nSi ce n’était pas vous, contactez immédiatement l’administrateur du système et vérifiez la sécurité de votre messagerie."],
                'ru' => ['{site_name} - Пароль сброшен', "Аккаунт: {username}\n\nВаш пароль был сброшен по эл. почте, все прежние сеансы завершены. Войдите с новым паролем.\nЕсли это были не вы, немедленно свяжитесь с администратором системы и проверьте безопасность почтового ящика."],
            ]],
    ];
}

function mail_template_known(string $kind): bool { return isset(mail_template_kinds()[$kind]); }

/** Built-in texts of a type (with the automatic-mail line), switch and bilingual default. */
function mail_template_defaults(string $kind): array
{
    $spec = mail_template_kinds()[$kind] ?? null;
    if (!$spec) throw new InvalidArgumentException('邮件模板类型无效。');
    $out = ['enabled' => $spec['enabled'], 'bilingual' => $spec['bilingual'], 'switchable' => $spec['switchable']];
    foreach ($spec['texts'] as $language => [$subject, $body]) { $out['subject_' . $language] = $subject; $out['body_' . $language] = $body; }
    return site_mail_templates($out, !empty($spec['visitor']));   // mails to visitors end with "reply to {owner_email}"
}

/** The type as saved (falling back to the built-in texts for anything not saved). Never throws for a missing column. */
function mail_template_settings(PDO $pdo, string $kind): array
{
    $out = mail_template_defaults($kind);
    try { $s = $pdo->prepare('SELECT * FROM qsl_mail_template_options WHERE kind=?'); $s->execute([$kind]); $row = $s->fetch(PDO::FETCH_ASSOC) ?: []; }
    catch (Throwable $error) { $row = []; }
    if (isset($row['bilingual'])) $out['bilingual'] = (bool) $row['bilingual'];
    if (array_key_exists('mail_enabled', $row) && $row['mail_enabled'] !== null && $out['switchable']) $out['enabled'] = (bool) $row['mail_enabled'];
    // receipt alerts keep their one switch with the "include the message" option (Settings → Mail shows it too)
    if ($kind === 'receipt_alert') { require_once __DIR__ . '/receipt-alerts.php'; try { $out['enabled'] = receipt_alert_settings($pdo)['enabled']; } catch (Throwable $error) { $out['enabled'] = false; } }
    $texts = json_decode((string) ($row['mail_texts'] ?? ''), true);
    if (is_array($texts)) foreach (MAIL_TEMPLATE_LANGUAGES as $language) foreach (['subject_', 'body_'] as $part) {
        if (is_string($texts[$part . $language] ?? null) && trim($texts[$part . $language]) !== '') $out[$part . $language] = $texts[$part . $language];
    }
    return site_mail_templates($out, !empty(mail_template_kinds()[$kind]['visitor']));
}

/** Checks the editor's input: subjects and bodies in five languages, known variables only, required ones present. */
function mail_template_validate(string $kind, array $input): array
{
    $spec = mail_template_kinds()[$kind] ?? null;
    if (!$spec) throw new InvalidArgumentException('邮件模板类型无效。');
    if (!is_bool($input['bilingual'] ?? false) || ($spec['switchable'] && !is_bool($input['enabled'] ?? true))) throw new InvalidArgumentException('邮件开关格式不正确。');
    $out = ['enabled' => $spec['switchable'] ? ($input['enabled'] ?? $spec['enabled']) : true, 'bilingual' => $input['bilingual'] ?? $spec['bilingual']];
    foreach (MAIL_TEMPLATE_LANGUAGES as $language) foreach (['subject_', 'body_'] as $part) {
        $key = $part . $language; $value = $input[$key] ?? null; $subject = $part === 'subject_';
        if (!$subject && is_string($value)) $value = site_mail_strip_footer($value);
        if (!is_string($value) || trim($value) === '' || strlen($value) > ($subject ? 600 : 16000) || str_contains($value, "\0") || ($subject && preg_match('/[\r\n]/', $value))) throw new InvalidArgumentException('邮件主题或正文为空、过长或格式不正确。');
        preg_match_all('/\{([^{}]+)\}/', $value, $m);
        foreach ($m[1] as $name) if (!isset($spec['variables'][$name])) throw new InvalidArgumentException('不支持的模板变量：' . $name);
        if (!$subject) foreach ($spec['required'] as $name) if (!str_contains($value, '{' . $name . '}')) throw new InvalidArgumentException('正文必须包含变量 {' . $name . '}（' . $language . '）。');
        $out[$key] = trim($value);
    }
    return $out;
}

function mail_template_save(PDO $pdo, string $kind, array $input): array
{
    $data = mail_template_validate($kind, $input);
    $texts = []; foreach (MAIL_TEMPLATE_LANGUAGES as $language) { $texts['subject_' . $language] = $data['subject_' . $language]; $texts['body_' . $language] = $data['body_' . $language]; }
    $pdo->prepare('INSERT INTO qsl_mail_template_options (kind,bilingual,mail_enabled,mail_texts) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE bilingual=VALUES(bilingual),mail_enabled=VALUES(mail_enabled),mail_texts=VALUES(mail_texts)')
        ->execute([$kind, (int) $data['bilingual'], (int) $data['enabled'], json_encode($texts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    if ($kind === 'receipt_alert') { require_once __DIR__ . '/receipt-alerts.php'; receipt_alert_save($pdo, ['enabled' => (bool) $data['enabled'], 'include_message' => receipt_alert_settings($pdo)['include_message']]); }
    return mail_template_settings($pdo, $kind);
}

/** Only the switch of a type (receipt alerts keep their switch in Settings → Mail too). */
function mail_template_switch_save(PDO $pdo, string $kind, bool $enabled): void
{
    $pdo->prepare('INSERT INTO qsl_mail_template_options (kind,bilingual,mail_enabled) VALUES (?,?,?) ON DUPLICATE KEY UPDATE mail_enabled=VALUES(mail_enabled)')
        ->execute([$kind, (int) mail_template_defaults($kind)['bilingual'], (int) $enabled]);
}

function mail_template_enabled(PDO $pdo, string $kind): bool { return (bool) mail_template_settings($pdo, $kind)['enabled']; }

/**
 * The mail of a type in a language with its values filled in: ['language','subject','body'], or null when the type
 * is switched off. $values: name => value (without braces). Optional blocks ({eyeball_note}, {message}) carry their
 * own blank lines, so an empty one leaves the layout as it was.
 */
function mail_template_message(PDO $pdo, string $kind, string $language, array $values, array $secondaryValues = [], bool $force = false): ?array
{
    $settings = mail_template_settings($pdo, $kind);
    if (!$settings['enabled'] && !$force) return null;   // $force: sent by hand although the automatic mail is off
    if (!in_array($language, MAIL_TEMPLATE_LANGUAGES, true)) $language = 'zh';
    $map = static function (array $values): array { $out = []; foreach ($values as $name => $value) $out['{' . $name . '}'] = (string) $value; return $out; };
    $primary = $map($values); $secondary = $map(array_replace($values, $secondaryValues));
    $subject = preg_replace('/[\r\n]+/', ' ', strtr($settings['subject_' . $language], $primary));
    return ['language' => $language, 'subject' => mb_substr($subject, 0, 300), 'body' => site_mail_template_body($settings, $language, $primary, $secondary)];
}
