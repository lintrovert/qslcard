<?php
return [
    'subject_ja' => '{station} QSLカード発送予定のお知らせ - {card_id}',
    'body_ja' => "{callsign} 様\n\nQSLカードのお申し込みありがとうございます。カード番号は {card_id} です。3日以内（{dispatch_by} まで）に発送する予定です。\n\nこのメールは発送予定のご案内であり、発送や配達の完了通知ではありません。カードがお手元に届きましたら、印刷されたQRコードを読み取り、受取確認をお願いします。メッセージも残せます。\n\n交信ありがとうございました。またお空でお会いしましょう。\n73\n{station}\n{site_name}",
    'subject_fr' => '{station} - Envoi prévu de votre carte QSL - {card_id}',
    'body_fr' => "Bonjour {callsign},\n\nMerci pour votre demande de carte QSL. Votre carte porte le numéro {card_id}. Nous prévoyons de l’expédier sous trois jours, au plus tard le {dispatch_by}.\n\nCe message annonce un envoi prévu, et ne confirme ni l’expédition ni la livraison. À réception de la carte, veuillez scanner son code QR pour confirmer sa réception. Vous pourrez également laisser un message.\n\nMerci pour le contact et au plaisir de vous retrouver sur les ondes !\n73,\n{station}\n{site_name}",
    'subject_ru' => '{station} - Планируемая отправка QSL-карточки - {card_id}',
    'body_ru' => "Здравствуйте, {callsign}!\n\nСпасибо за запрос QSL-карточки. Номер вашей карточки: {card_id}. Мы планируем отправить её в течение трёх дней, не позднее {dispatch_by}.\n\nЭто уведомление о планируемой отправке, а не подтверждение отправки или доставки. Получив карточку, отсканируйте напечатанный QR-код, чтобы подтвердить получение. При желании можно оставить сообщение.\n\nСпасибо за радиосвязь! До новых встреч в эфире!\n73,\n{station}\n{site_name}"
];
