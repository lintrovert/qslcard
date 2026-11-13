ALTER TABLE qsl_cards
    ADD COLUMN incoming_card_received TINYINT(1) NOT NULL DEFAULT 0 AFTER return_address;
