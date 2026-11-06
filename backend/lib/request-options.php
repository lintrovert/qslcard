<?php
declare(strict_types=1);
// The public notice shown when eQSL cards are not accepted, in the five site languages. Stored in the eqsl_notice
// column as JSON {"zh":…,"en":…,"ja":…,"fr":…,"ru":…}; an older plain-text value is the Chinese one. A language left
// blank falls back to the built-in text below.
const REQUEST_NOTICE_LANGUAGES = ['zh', 'en', 'ja', 'fr', 'ru'];
function request_notice_defaults(): array {
    return [
        'zh'=>'本站暂不接受任何形式的eQSL卡，包括 eQSL.cc、电子邮件卡片、eQSL卡图片或 PDF、平台电子确认及聊天软件截图；上述资料不能替代QSL卡。请使用直邮或卡片局申请。',
        'en'=>'This station does not accept eQSL cards in any form, including eQSL.cc, cards sent by e-mail, eQSL card images or PDFs, online confirmations and chat screenshots; none of these replace a QSL card. Please request a card direct or via the bureau.',
        'ja'=>'当局はいかなる形式の eQSL カードも受け付けていません（eQSL.cc、メールで届くカード、eQSL カードの画像や PDF、オンライン上の確認、チャットのスクリーンショットを含みます）。これらは QSL カードの代わりになりません。ダイレクトまたはビューロー経由でお申し込みください。',
        'fr'=>'Cette station n\'accepte aucune carte eQSL, sous quelque forme que ce soit : eQSL.cc, cartes envoyées par e-mail, images ou PDF de cartes eQSL, confirmations en ligne et captures de messagerie ne remplacent pas une carte QSL. Merci de demander la carte en direct ou via le bureau.',
        'ru'=>'Станция не принимает eQSL-карточки ни в каком виде: eQSL.cc, карточки по электронной почте, изображения или PDF eQSL-карточек, онлайн-подтверждения и скриншоты из мессенджеров не заменяют QSL-карточку. Пожалуйста, запрашивайте карточку напрямую или через бюро.',
    ];
}
/** Stored value -> the five texts as the owner wrote them ('' = not written). */
function request_notice_stored(?string $value): array {
    $texts = array_fill_keys(REQUEST_NOTICE_LANGUAGES, '');
    if ($value === null || trim($value) === '') return $texts;
    $json = json_decode($value, true);
    if (!is_array($json)) { $texts['zh'] = $value; return $texts; }   // plain text from before the five languages
    foreach (REQUEST_NOTICE_LANGUAGES as $lang) if (is_string($json[$lang] ?? null)) $texts[$lang] = $json[$lang];
    return $texts;
}
function request_options(PDO $pdo): array {
    $row=$pdo->query('SELECT * FROM qsl_request_options WHERE id=1')->fetch();
    $written=request_notice_stored($row['eqsl_notice']??null); $defaults=request_notice_defaults();
    $notices=[];foreach(REQUEST_NOTICE_LANGUAGES as $lang)$notices[$lang]=trim($written[$lang])!==''?$written[$lang]:$defaults[$lang];
    // eqsl_notice: the Chinese text (older pages); eqsl_notices: the text per language; eqsl_notices_written: what the owner wrote
    // eyeball_requires_card: Eyeball cards are mailed only after the visitor's card arrives (default on)
    return ['eqsl_enabled'=>(bool)($row['eqsl_enabled']??false),'eqsl_notice'=>$notices['zh'],'eqsl_notices'=>$notices,'eqsl_notices_written'=>$written,
        'eyeball_requires_card'=>!isset($row['eyeball_requires_card'])||(bool)$row['eyeball_requires_card']];
}
/** PUT input -> the value to store. Accepts eqsl_notices (five languages) or the older single eqsl_notice (Chinese). */
function request_notice_input(array $input): string {
    if (isset($input['eqsl_notices'])) {
        if (!is_array($input['eqsl_notices'])) throw new InvalidArgumentException('提示内容格式无效。');
        $texts = [];
        foreach (REQUEST_NOTICE_LANGUAGES as $lang) {
            $value = $input['eqsl_notices'][$lang] ?? '';
            if (!is_string($value) || strlen($value) > 6000) throw new InvalidArgumentException('每种语言的提示内容最多 6000 字节。');
            $texts[$lang] = trim($value);
        }
        if ($texts['zh'] === '') throw new InvalidArgumentException('请填写中文提示内容。');
        return json_encode($texts, JSON_UNESCAPED_UNICODE);
    }
    $notice = $input['eqsl_notice'] ?? null;
    if (!is_string($notice) || strlen($notice) > 6000 || trim($notice) === '') throw new InvalidArgumentException('请填写接收开关及提示内容（最多 6000 字节）。');
    return json_encode(['zh' => trim($notice)] + array_fill_keys(['en', 'ja', 'fr', 'ru'], ''), JSON_UNESCAPED_UNICODE);
}
function oqrs_band_ranges(): array {
    return [['2190m',.1357,.1378],['630m',.472,.479],['560m',.501,.504],['160m',1.8,2],['80m',3.5,4],['60m',5.06,5.45],['40m',7,7.3],['30m',10.1,10.15],['20m',14,14.35],['17m',18.068,18.168],['15m',21,21.45],['12m',24.89,24.99],['10m',28,29.7],['8m',40,45],['6m',50,54],['5m',54.000001,69.9],['4m',70,71],['2m',144,148],['1.25m',222,225],['70cm',420,450],['33cm',902,928],['23cm',1240,1300],['13cm',2300,2450],['9cm',3300,3500],['6cm',5650,5925],['3cm',10000,10500],['1.25cm',24000,24250],['6mm',47000,47200],['4mm',75500,81000],['2.5mm',119980,123000],['2mm',134000,149000],['1mm',241000,250000],['submm',300000,7500000]];
}
function oqrs_band_options(): array {return array_merge(array_column(oqrs_band_ranges(),0),['SAT']);}
function oqrs_frequency_band(string $value): string {
    if(!preg_match('/^\d{1,7}(?:\.\d{1,6})?$/D',$value))throw new InvalidArgumentException('请填写有效频率，单位 MHz，最多 6 位小数。');
    foreach(oqrs_band_ranges() as [$band,$min,$max])if((float)$value>=$min&&(float)$value<=$max)return $band;
    throw new InvalidArgumentException('频率不在支持的 ADIF 业余波段内，请检查 MHz 单位。');
}
function oqrs_match(PDO $remote,array $config,array $data,string $timezone): array {
    $allowed=array_map('intval',array_column(oqrs_stations($remote,$config),'station_id'));
    if(!in_array($data['station_id'],$allowed,true))throw new InvalidArgumentException('该电台未开放来卡申请。');
    if(!in_array($timezone,['auto','UTC','UTC+8'],true))throw new InvalidArgumentException('请选择 UTC 或 UTC+8。');
    $table=$config['qso_table']??'TABLE_HRD_CONTACTS_V01';
    if(!is_string($table)||!preg_match('/^[A-Za-z0-9_]+$/D',$table))throw new RuntimeException('Invalid QSO table');
    $wall=new DateTimeImmutable($data['date'].' '.$data['time'].':00',new DateTimeZone('UTC'));
    $matches=[];
    foreach($timezone==='auto'?['UTC','UTC+8']:[$timezone] as $zone){
        $utc=$zone==='UTC+8'?$wall->modify('-8 hours'):$wall;
        $stmt=$remote->prepare('SELECT COL_PRIMARY_KEY,COL_TIME_ON FROM `'.$table.'` WHERE station_id=? AND COL_CALL=? AND COL_BAND=? AND (COL_MODE=? OR COL_SUBMODE=?) AND COL_TIME_ON>=? AND COL_TIME_ON<=? ORDER BY COL_TIME_ON LIMIT 2');
        $stmt->execute([$data['station_id'],$data['callsign'],$data['band'],$data['mode'],$data['mode'],$utc->modify('-50 minutes')->format('Y-m-d H:i:s'),$utc->modify('+50 minutes')->format('Y-m-d H:i:s')]);
        foreach($stmt->fetchAll() as $row)$matches[]=['timezone'=>$zone,'utc'=>$utc->format('Y-m-d H:i:s'),'log_utc'=>$row['COL_TIME_ON'],'qso_id'=>(int)$row['COL_PRIMARY_KEY']];
    }
    if(count($matches)>1)throw new InvalidArgumentException('时间窗口内有多条匹配记录，请明确选择时区并核对通联时间后重试。');
    if(!$matches){
        if($timezone==='auto')throw new InvalidArgumentException('前后 50 分钟内未找到唯一记录，无法自动判断时区，请选择 UTC 或 UTC+8 后提交人工核查。');
        $utc=$timezone==='UTC+8'?$wall->modify('-8 hours'):$wall;
        return ['matched'=>false,'timezone'=>$timezone,'utc'=>$utc->format('Y-m-d H:i:s'),'log_utc'=>null,'qso_id'=>null,'band'=>$data['band']];
    }
    return ['matched'=>true,'band'=>$data['band']]+$matches[0];
}
