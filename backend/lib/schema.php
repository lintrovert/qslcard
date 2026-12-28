<?php
declare(strict_types=1);

class QslSchemaException extends RuntimeException {}

function qsl_schema_manifest(): array
{
    return [
        'schema.sql' => ['qsl_cards' => 'id,record_no,call_sign,sent_date,address,received_date,return_address,incoming_card_received,visitor_message,status,public_token,created_at,updated_at,card_kind'],
        'account-mail.sql'=>['qsl_account_mail'=>'owner,envelope,updated_at'],
        'mail-oauth.sql'=>['qsl_mail_oauth'=>'owner,provider,email,envelope,status,updated_at','qsl_mail_oauth_pending'=>'state_hash,owner,mailbox,verifier,redirect_uri,expires_at'],
        'login-oauth.sql'=>['qsl_login_oauth'=>'provider,subject,owner,email,created_at,last_used_at','qsl_login_oauth_pending'=>'state_hash,purpose,provider,owner,browser_hash,verifier,redirect_uri,expires_at','qsl_login_oauth_tickets'=>'ticket_hash,owner,provider,browser_hash,expires_at'],
        'platform-audit.sql'=>['qsl_platform_audit'=>'id,actor,action,target,details,created_at'],
        'security-events.sql'=>['admin_security_events'=>'id,install_version,event,affected_count,created_at'],
        'recovery-directory.sql'=>['qsl_recovery_directory'=>'owner,email_hash,install_version','qsl_recovery_directory_state'=>'id,install_version'],
        'email-verification.sql'=>['admin_email_verifications'=>'install_version,verified_email_hash,verified_at,challenge_email_hash,challenge_auth_version,challenge_hash,expires_at,failures,sent_at,window_start,sends'],
        'password-recovery.sql'=>['qsl_password_resets'=>'owner,install_version,auth_version,email_hash,token_hash,expires_at,failures,requested_at,window_start,requests','qsl_recovery_mail'=>'owner,kind,install_version,auth_version,email_hash,token_hash,envelope,expires_at,next_attempt,attempts','qsl_recovery_limits'=>'client_hash,window_start,attempts'],
        'request-options.sql' => ['qsl_request_options'=>'id,eqsl_enabled,eqsl_notice,eyeball_requires_card','qsl_eqsl_proofs'=>'id,request_key,callsign,station_id,qso_utc,frequency,email,message,image_data,remote_id,created_at','qsl_eqsl_targets'=>'proof_id,qso_id,source,band,mode,approved_at,image_synced'],
        'platform.sql' => ['qsl_platform_users'=>'id,username,password_hash,email,callsign,status,can_invite,ban_until,permissions,database_name,install_version,created_at,approved_at,email_verified_at,storage_quota_mb','qsl_platform_invites'=>'token_hash,issuer,expires_at,used_by,revoked,created_at,code_cipher,banned,deleted','qsl_platform_settings'=>'id,registration_open,invites_enabled,invite_days,default_quota_mb,public_log_allowed,site_features'],
        'registration-codes.sql'=>['qsl_registration_codes'=>'email_hash,code_hash,expires_at,failures,sent_at,window_start,sends'],
        'auth.sql' => ['admin_sessions' => 'token_hash,auth_version,expires_at', 'admin_login_attempts' => 'client_hash,failures,blocked_until', 'qsl_admin_accounts' => 'install_version,password_hash,email,auth_version,updated_at', 'admin_session_details' => 'token_hash,created_at,last_seen_at,user_agent'],
        'settings.sql' => ['qsl_owner_settings' => 'id,return_address,updated_at'],
        'appearance.sql' => ['qsl_appearance_settings'=>'id,copyright_text,icp_number,police_number,police_url'],
        'notifications.sql' => ['qsl_notification_translations' => 'language,subject,body', 'qsl_notification_settings' => 'id,enabled,subject_zh,body_zh,subject_en,body_en', 'qsl_card_notifications' => 'card_id,request_key,email,language,subject,body,status,attempts,last_error,created_at,attempted_at,sent_at'],
        'mail-template-options.sql' => ['qsl_mail_template_options'=>'kind,bilingual,mail_enabled,mail_texts,mail_delay_days'],
        'mail-jobs.sql' => ['qsl_mail_jobs'=>'id,kind,target,due_at,status,attempts,last_error,created_at,sent_at','qsl_mail_log'=>'id,kind,target,email,status,manual,error,created_at'],
        'card-qsos.sql' => ['qsl_qso_snapshots' => 'source,qso_id,call_sign,payload,fetched_at', 'qsl_card_qsos' => 'card_id,source,qso_id'],
        'oqrs.sql' => ['qsl_oqrs_rate_limits' => 'client_hash,window_start,attempts'],
        'received.sql' => ['qsl_incoming_details' => 'card_id,incoming_received_at,incoming_grid', 'qsl_card_images' => 'id,card_id,image_data,thumbnail,width,height,created_at', 'qsl_map_settings' => 'id,map_type,tile_url,origin_grid,attribution,show_labels,use_site_map'],
        'qso-gallery.sql' => ['qsl_qso_receipts'=>'id,source,remote_source,qso_id,call_sign,qso_time,station_id,received,incoming_received_at,incoming_grid,created_at','qsl_qso_images'=>'id,receipt_id,image_data,thumbnail,width,height,created_at'],
        'reply-plans.sql' => ['qsl_reply_plans'=>'id,plan_kind,source,remote_source,qso_id,call_sign,qso_time,station_id,origin,approval,band,mode,qsl_route,dispatched_date,sync_status,sync_error,received,replied,scheduled,planned_date,recipient_name,address,email,notes,address_source,revision,notice_status,notice_email,notice_language,notice_subject,notice_body,notice_attempts,notice_attempted_at,notice_sent_at,notice_error,created_at,updated_at,request_mail_at,bundle_of,bundle_cards','qsl_reply_mail_templates'=>'language,subject,body'],
        'shipment-requests.sql'=>['qsl_reply_cards'=>'plan_id,card_id'],
        'business-audit.sql'=>['qsl_business_audit'=>'id,actor,entity,entity_id,action,details,created_at'],
        'receipt-alerts.sql'=>['qsl_receipt_alerts'=>'id,enabled,include_message,updated_at'],
        'qso-log.sql'=>['qsl_log_qsos'=>'id,source,qso_id,station_id,call_sign,time_on,band,mode,submode,freq_hz,freq_rx_hz,rst_sent,rst_rcvd,gridsquare,qsl_sent,qsl_sent_date,qsl_rcvd,qsl_rcvd_date,eqsl_rcvd,eqsl_rcvd_date,raw,row_hash,created_at,updated_at'],
        'public-gallery.sql'=>['qsl_gallery_settings'=>'id,public_enabled,updated_at','qsl_gallery_hidden'=>'kind,image_id,hidden_at'],
        'eqsl-images.sql'=>['qsl_eqsl_images'=>'id,source,qso_id,is_public,image_data,thumbnail,width,height,created_at'],
        'tracking.sql'=>['qsl_card_tracking'=>'card_id,carrier,tracking_no,custom_url,status,status_source,status_at,last_event,provider_registered,last_checked_at,check_error,updated_at,manual_checked_at','qsl_tracking_events'=>'id,card_id,occurred_at,description,location,source,event_hash,created_at','qsl_tracking_settings'=>'id,provider,interval_hours,secret,updated_at,public_tracking,auto_query'],
        'eqsl-replies.sql'=>['qsl_eqsl_replies'=>'proof_id,qsl_route,address,language,plan_id'],
        'public-log.sql'=>['qsl_public_log_settings'=>'id,enabled,show_time,search_enabled,map_enabled,recent_count,updated_at'],
        'map-overrides.sql'=>['qsl_map_overrides'=>'map_key,map_type,tile_url,attribution,show_labels,updated_at'],
        'widgets.sql'=>['qsl_widget_settings'=>'widget,enabled,options,updated_at'],
        'card-scan.sql'=>['qsl_card_scan_settings'=>'id,enabled,provider,mode,workspace,monthly_limit,secret,updated_at','qsl_card_scan_usage'=>'month,scans,prompt_tokens,completion_tokens,updated_at'],
        'agreement.sql'=>['qsl_agreements'=>'id,kind,version,language,agreed,actor,created_at'],
        // stations (stations.php) and the account's log key
        'stations.sql'=>['qsl_stations'=>'id,callsign,name,gridsquare,dxcc,cq_zone,itu_zone,requests,active,is_default,sort,created_at,updated_at','qsl_log_settings'=>'id,log_key,upgraded,updated_at'],
        'audit-archive.sql'=>['qsl_audit_retention'=>'log,retention_days,last_run_at,last_moved,updated_at','qsl_audit_archives'=>'log,period,part,first_id,last_id,first_at,last_at,row_count,text_bytes,payload,payload_sha256,updated_at'],
    ];
}

/** Where a schema SQL file lives. */
function qsl_schema_path(string $root, string $file): string
{
    return $root . '/database/' . $file;
}

/** Tracking columns once ENUMs, now text (values kept): key => [table, column, new definition]. */
function qsl_tracking_text_columns(): array {
    return [
        'tracking-provider' => ['qsl_tracking_settings', 'provider', "VARCHAR(16) NOT NULL DEFAULT 'none'"],
        'tracking-status-source' => ['qsl_card_tracking', 'status_source', "VARCHAR(16) NOT NULL DEFAULT 'manual'"],
        'tracking-event-source' => ['qsl_tracking_events', 'source', "VARCHAR(16) NOT NULL DEFAULT 'manual'"],
    ];
}

function qsl_platform_columns(): array {
    return [
        'callsign'=>['qsl_platform_users',"VARCHAR(32) NOT NULL DEFAULT ''"],
        'ban_until'=>['qsl_platform_users','DATETIME NULL'],
        'permissions'=>['qsl_platform_users','TEXT NULL'],
        'code_cipher'=>['qsl_platform_invites','TEXT NULL'],
        'banned'=>['qsl_platform_invites','TINYINT NOT NULL DEFAULT 0'],
        'deleted'=>['qsl_platform_invites','TINYINT NOT NULL DEFAULT 0'],
        'invites_enabled'=>['qsl_platform_settings','TINYINT NOT NULL DEFAULT 1'],
        'invite_days'=>['qsl_platform_settings','INT NOT NULL DEFAULT 7'],
        'email_verified_at'=>['qsl_platform_users','DATETIME NULL'],
        'storage_quota_mb'=>['qsl_platform_users','INT NULL'],
        'default_quota_mb'=>['qsl_platform_settings','INT NOT NULL DEFAULT 200'],
        // Public Log: the system administrator's switch for every account's public log (0 = none may open one)
        'public_log_allowed'=>['qsl_platform_settings','TINYINT NOT NULL DEFAULT 0'],
        // 站点功能 (site-features.php): the site-wide switches kept nowhere else, JSON of those set away from their default
        'site_features'=>['qsl_platform_settings','TEXT NULL'],
        // a member's maps: 1 = the site map (the system administrator's), 0 = their own, NULL = not chosen (map-settings.php)
        'use_site_map'=>['qsl_map_settings','TINYINT NULL'],
        // Eyeball cards: 1 = mailed only after the visitor's card arrives (default), 0 = may be mailed first
        'eyeball_requires_card'=>['qsl_request_options','TINYINT NOT NULL DEFAULT 1'],
        // what is mailed (shipment-records.php): qso, eyeball, item; '' = as the request says, else a QSO card
        'card_kind'=>['qsl_cards',"VARCHAR(8) NOT NULL DEFAULT ''"],
        'plan_kind'=>['qsl_reply_plans',"VARCHAR(8) NOT NULL DEFAULT ''"],
        // when the applicant was told their request has been received (request-mails.php); NULL = not yet
        'request_mail_at'=>['qsl_reply_plans','DATETIME NULL'],
        // one-envelope bundles (request-bundles.php): a member's lead request; on a lead, 'one' card listing every QSO or 'each' QSO its own card
        'bundle_of'=>['qsl_reply_plans','BIGINT UNSIGNED NULL'],
        'bundle_cards'=>['qsl_reply_plans',"VARCHAR(8) NOT NULL DEFAULT 'one'"],
        // mail templates (mail-templates.php): per type, the on/off switch (NULL = default) and the five-language texts (JSON)
        'mail_enabled'=>['qsl_mail_template_options','TINYINT NULL'],
        'mail_texts'=>['qsl_mail_template_options','MEDIUMTEXT NULL'],
        // visitor mails (visitor-mails.php): days after the trigger before sending (NULL = the type's default)
        'mail_delay_days'=>['qsl_mail_template_options','INT NULL'],
        // tracking.php: carrier / number / status on the visitor's QR confirmation page (0 = hidden, the default)
        'public_tracking'=>['qsl_tracking_settings','TINYINT NOT NULL DEFAULT 0'],
        // tracking.php: 1 = scheduled lookups of unfinished parcels; 0 (default) = only "立即查询" or visitors allowed to look up
        'auto_query'=>['qsl_tracking_settings','TINYINT NOT NULL DEFAULT 0'],
        // when the owner last ran "立即查询" for this number: with visitor tracking off, that cached result is what visitors see
        'manual_checked_at'=>['qsl_card_tracking','DATETIME NULL'],
    ];
}

// Secondary indexes for list/sort queries. Added online by name; existing indexes are never altered or dropped.
// Kept separate from qsl_schema_manifest() so backup table/column checks are unaffected.
function qsl_schema_indexes(): array {
    return [
        'idx_cards_created'=>['qsl_cards','created_at,id'],                                  // cards.php / shipments list ORDER BY created_at DESC,id DESC
        'idx_cards_incoming'=>['qsl_cards','incoming_card_received,id'],                     // received.php WHERE incoming_card_received=1
        'idx_qso_receipts_received'=>['qsl_qso_receipts','received,id'],                     // received.php WHERE received=1
        'idx_reply_plans_scope'=>['qsl_reply_plans','source,remote_source,station_id,id'],   // shipment_rows WHERE source,remote_source,station_id
        'idx_reply_plans_bundle'=>['qsl_reply_plans','bundle_of'],                          // request-bundles.php members of a request
        'idx_eqsl_proofs_created'=>['qsl_eqsl_proofs','created_at'],                         // eqsl-proofs.php ORDER BY created_at DESC LIMIT 200
    ];
}

function qsl_schema_pending(PDO $pdo): array
{
    $columns = [];
    $types = [];
    $rows = $pdo->query('SELECT TABLE_NAME,COLUMN_NAME,DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()');
    foreach ($rows->fetchAll(PDO::FETCH_NUM) as [$table, $column, $type]) {
        $columns[strtolower($table)][strtolower($column)] = true;
        $types[strtolower($table)][strtolower($column)] = strtolower((string) $type);
    }
    // databases made by earlier versions are upgraded first (lib/legacy-upgrade.php): renamed tables and columns would
    // otherwise look incompatible below
    require_once __DIR__ . '/legacy-upgrade.php';
    if ($legacy = legacy_structure_pending($columns)) return $legacy;
    $pending = [];
    foreach (qsl_schema_manifest() as $file => $tables) {
        foreach ($tables as $table => $required) {
            if (!isset($columns[$table])) { $pending[$file] = true; continue; }
            foreach (explode(',', $required) as $column) {
                if (isset($columns[$table][$column])) continue;
                if ($table === 'qsl_cards' && $column === 'incoming_card_received') {
                    $pending['incoming-card.sql'] = true;
                } elseif (isset(qsl_platform_columns()[$column]) && qsl_platform_columns()[$column][0] === $table) {
                    $pending['platform-column-' . $column] = true;
                } else {
                    throw new QslSchemaException('本站已有数据表结构不兼容，自动初始化已停止；请联系管理员检查结构，已有数据不会被删除。');
                }
            }
        }
    }
    // tracking service names were ENUMs of three; they are plain text now so services can be added (51Tracking, …)
    foreach (qsl_tracking_text_columns() as $key => [$table, $column]) if (($types[$table][$column] ?? '') === 'enum') $pending['text-column-' . $key] = true;
    // Index items come after table files, so on a fresh schema they run once the tables exist.
    $indexes = [];
    $rows = $pdo->query('SELECT DISTINCT TABLE_NAME,INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()');
    foreach ($rows->fetchAll(PDO::FETCH_NUM) as [$table, $index]) {
        $indexes[strtolower($table)][strtolower($index)] = true;
    }
    foreach (qsl_schema_indexes() as $name => [$table, $list]) {
        if (isset($indexes[$table][$name])) continue;
        // an index on a column added later (qsl_platform_columns) waits for the pass after that column exists: on a
        // fresh schema the table is made in one pass, the column added in the next, the index in the one after
        foreach (explode(',', $list) as $column) {
            if (isset(qsl_platform_columns()[$column]) && !isset($columns[$table][$column])) continue 2;
        }
        $pending['index-' . $name] = true;
    }
    // one-time data upgrade, once the tables it needs exist (fresh installs: a pass after they are created)
    if (!$pending) foreach (legacy_data_pending($pdo, $columns) as $step) $pending[$step] = true;
    return array_keys($pending);
}

function ensure_qsl_schema(PDO $pdo, string $root): void
{
    $locked = false;
    $lockName = '';
    try {
        if (!qsl_schema_pending($pdo)) return;
        if ($pdo->inTransaction()) throw new QslSchemaException('数据库初始化必须在业务事务开始前完成，请重试。');
        $name = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($name === '') throw new QslSchemaException('请先配置本站数据库名称。');
        $lockName = 'qsl-schema-' . substr(hash('sha256', $name), 0, 48);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 10)'); $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) throw new QslSchemaException('数据库正在初始化，请稍后重试。');
        $locked = true;
        // Recheck after locking: another request may already have applied the migrations.
        // A few passes: a column added to an existing table (qsl_platform_columns) can only be seen as missing once its
        // table has been created by the pass before (fresh installs).
        for ($pass = 0; $pass < 5; $pass++) foreach (qsl_schema_pending($pdo) as $file) {
            if (strpos($file, 'legacy-') === 0) { legacy_run($pdo, $file); continue; }
            if (strpos($file, 'platform-column-') === 0) {
                $column=substr($file,16); [$table,$definition]=qsl_platform_columns()[$column];
                $pdo->exec('ALTER TABLE `'.$table.'` ADD COLUMN `'.$column.'` '.$definition);
                continue;
            }
            if (strpos($file, 'text-column-') === 0) {
                [$table, $column, $definition] = qsl_tracking_text_columns()[substr($file, 12)];
                $pdo->exec('ALTER TABLE `' . $table . '` MODIFY `' . $column . '` ' . $definition);
                continue;
            }
            if (strpos($file, 'index-') === 0) {
                $name = substr($file, 6); [$table, $columns] = qsl_schema_indexes()[$name];
                $list = implode(',', array_map(static fn(string $c): string => '`' . $c . '`', explode(',', $columns)));
                $pdo->exec('ALTER TABLE `' . $table . '` ADD INDEX `' . $name . '` (' . $list . ')');
                continue;
            }
            $path = qsl_schema_path($root, $file);
            $sql = is_readable($path) ? file_get_contents($path) : false;
            if ($sql === false || trim($sql) === '') throw new QslSchemaException('自动初始化缺少 SQL 文件，请完整上传 database 目录后重试。');
            $pdo->exec($sql);
        }
        if (qsl_schema_pending($pdo)) throw new QslSchemaException('数据库初始化尚未完成，请检查 SQL 文件后重试。');
    } catch (PDOException $error) {
        error_log('QSL schema initialization failed: SQLSTATE ' . $error->getCode());
        throw new QslSchemaException('数据库自动初始化失败，请检查本站数据库 CREATE / ALTER 权限及连接；修复后重试，已有数据不会被清空。', 0, $error);
    } finally {
        if ($locked) {
            try { $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)'); $stmt->execute([$lockName]); }
            catch (PDOException $error) { error_log('QSL schema lock release failed'); }
        }
    }
}
