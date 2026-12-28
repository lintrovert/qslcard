<?php
declare(strict_types=1);

// Business data change audit (per business schema: root site and each member).
// Records who changed what and which fields; never stores addresses, e-mail bodies, messages or images.

function business_audit_actions(): array {
    return [
        'card_create'=>'新建寄送记录', 'card_bulk_create'=>'批量新建寄送记录', 'tracking_update'=>'更新物流信息', 'settings_tracking'=>'修改物流自动查询设置', 'receipt_bulk'=>'CSV 批量登记收卡', 'card_update'=>'编辑寄送记录', 'card_delete'=>'删除寄送记录', 'card_ship'=>'确认寄出（直接新增的记录）', 'shipment_kind'=>'修改寄送记录类型', 'message_delete'=>'删除访客留言', 'tracking_delete'=>'清除物流信息', 'card_receipt'=>'访客扫码签收',
        'shipment_prepare'=>'生成待寄卡片（打印预览）', 'shipment_print'=>'正式打印', 'shipment_edit'=>'编辑申请收件资料',
        'plan_approve'=>'同意申请', 'plan_decline'=>'不同意申请', 'plan_ship'=>'确认实际寄出', 'plan_update'=>'修改回卡安排',
        'plan_sync'=>'重试日志标记', 'plan_restore'=>'恢复待审核', 'plan_delete'=>'删除申请', 'plan_bundle'=>'修改一并发卡', 'plan_notice'=>'发送或重试妥收邮件',
        'receipt_update'=>'登记收卡状态', 'receipt_delete'=>'删除收卡记录', 'eqsl_proof_delete'=>'删除 eQSL 凭证', 'image_upload'=>'上传收卡图片', 'image_update'=>'编辑收卡图片', 'image_delete'=>'删除收卡图片',
        'notice_print'=>'打印触发寄卡通知', 'notice_send'=>'手动发送寄卡通知', 'notice_retry'=>'重试寄卡通知', 'notice_skip'=>'寄卡通知设为不发送', 'visitor_mail_send'=>'手动发送访客邮件', 'visitor_mail_cancel'=>'取消已排定的访客邮件', 'visitor_mail_delay'=>'修改访客邮件发送时间', 'notice_unskip'=>'寄卡通知恢复发送',
        'template_shipping'=>'保存寄卡通知模板', 'template_receipt'=>'保存妥收邮件模板',
        'settings_return_address'=>'修改回邮地址', 'settings_map'=>'修改地图设置', 'settings_public_log'=>'修改公开日志设置', 'settings_widgets'=>'修改控件设置', 'settings_card_scan'=>'修改拍照录卡设置', 'card_scan'=>'拍照识别卡片', 'settings_appearance'=>'修改页脚设置',
        'settings_requests'=>'修改来卡申请设置', 'settings_mail'=>'修改发信服务器设置', 'settings_receipt_alert'=>'修改签收提醒设置', 'receipt_alert'=>'签收提醒邮件', 'visitor_limit'=>'访客操作达到本站上限', 'settings_gallery'=>'修改公开图库开关', 'gallery_hide'=>'从公开图库隐藏图片', 'gallery_show'=>'在公开图库恢复显示图片', 'backup_key_created'=>'生成备份密钥', 'backup_created'=>'创建加密备份', 'backup_verified'=>'校验加密备份', 'backup_deleted'=>'删除加密备份', 'qso_import'=>'导入 ADIF', 'qso_export'=>'导出 ADIF', 'qso_push'=>'推送 QSO（旧版本）', 'qso_create'=>'新增 QSO', 'qso_edit'=>'修改 QSO', 'qso_delete'=>'删除 QSO', 'station_create'=>'新增台站', 'station_update'=>'修改台站', 'station_delete'=>'删除台站', 'qso_edit_queued'=>'离线修改 QSO（排队）', 'qso_edit_applied'=>'离线 QSO 修改已写回（旧版本）', 'qso_edit_discarded'=>'离线 QSO 修改未能写回（旧版本）', 'receipt_offline_queued'=>'离线修改收卡状态（排队）', 'receipt_offline_applied'=>'离线收卡修改已写回（旧版本）', 'receipt_offline_discarded'=>'离线收卡修改未能写回（旧版本）', 'eqsl_approve'=>'审核 eQSL 凭证','eqsl_to_shipment'=>'eQSL 转寄送',
        'agreement_accept'=>'同意最终用户协议', 'third_party_agree'=>'授权使用第三方服务', 'third_party_withdraw'=>'不授权第三方服务',
        'settings_audit'=>'修改操作记录保留期', 'audit_archive'=>'操作记录移入归档',
    ];
}

function business_audit_actor(): string {
    if (isset($GLOBALS['qsl_business_audit_actor'])) return (string) $GLOBALS['qsl_business_audit_actor'];
    $app = app_config()['app'] ?? [];
    if (!empty($app['admin_password_hash'])) return mb_substr(trim((string) ($app['admin_username'] ?? '')) ?: 'admin', 0, 64);
    return 'token';
}

/**
 * Inside a transaction the record commits or rolls back with the business change (errors propagate).
 * Outside a transaction the change is already saved, so a failed audit write is logged, not surfaced.
 */
function business_audit(PDO $pdo, string $action, string $entity, string $entityId = '', array $details = []): void {
    if (!isset(business_audit_actions()[$action]) || !preg_match('/^[a-z_]{1,24}$/D', $entity)
        || !preg_match('/^[A-Za-z0-9:_-]{0,64}$/D', $entityId)) {
        throw new LogicException('Invalid business audit record');
    }
    $allowed = ['fields','call_sign','record_no','status','count','kind','received','sent_date','language','ids'];
    if (array_diff(array_keys($details), $allowed)) throw new LogicException('Unsupported business audit detail');
    try {
        $pdo->prepare('INSERT INTO qsl_business_audit (actor,entity,entity_id,action,details,created_at) VALUES (?,?,?,?,?,UTC_TIMESTAMP())')
            ->execute([business_audit_actor(), $entity, $entityId, $action, json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) throw $error;
        error_log('Business audit write failed: ' . get_class($error));
    }
}

/** Names of the listed fields whose value differs between the stored row and the new values. */
function business_audit_changed(array $old, array $new): array {
    $changed = [];
    foreach ($new as $field => $value) {
        if (!array_key_exists($field, $old)) continue;
        if ((string) ($old[$field] ?? '') !== (string) ($value ?? '')) $changed[] = $field;
    }
    return $changed;
}

function business_audit_page(PDO $pdo, array $query): array {
    $entity = $query['entity'] ?? ''; $before = $query['before'] ?? '';
    if (!is_string($entity) || ($entity !== '' && !preg_match('/^[a-z_]{1,24}$/D', $entity))
        || !is_string($before) || ($before !== '' && !preg_match('/^[1-9][0-9]{0,18}$/D', $before))) {
        throw new InvalidArgumentException('操作记录筛选条件无效。');
    }
    $where = []; $params = [];
    if ($entity !== '') { $where[] = 'entity=?'; $params[] = $entity; }
    if ($before !== '') { $where[] = 'id<?'; $params[] = $before; }
    $s = $pdo->prepare('SELECT id,actor,entity,entity_id,action,details,created_at FROM qsl_business_audit' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 51');
    $s->execute($params); $rows = $s->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > 50; if ($more) array_pop($rows);
    foreach ($rows as &$row) {
        $row['id'] = (string) $row['id'];
        $row['details'] = json_decode($row['details'], true) ?: [];
        $row['created_at'] = str_replace(' ', 'T', $row['created_at']) . 'Z';
    }
    unset($row);
    return ['items' => $rows, 'next_before' => $more ? end($rows)['id'] : null, 'actions' => business_audit_actions()];
}
