CREATE TABLE `cup_withdrawal_resolutions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `game_match_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(18) NOT NULL,
  `first_withdrawal_id` bigint(20) unsigned NOT NULL,
  `second_withdrawal_id` bigint(20) unsigned DEFAULT NULL,
  `resolved_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cup_withdrawal_resolutions_match_kind` (`game_match_id`,`kind`),
  KEY `ix_cup_withdrawal_resolutions_first` (`first_withdrawal_id`),
  KEY `ix_cup_withdrawal_resolutions_second` (`second_withdrawal_id`),
  CONSTRAINT `fk_cup_withdrawal_resolutions_first` FOREIGN KEY (`first_withdrawal_id`) REFERENCES `cup_withdrawals` (`id`),
  CONSTRAINT `fk_cup_withdrawal_resolutions_match` FOREIGN KEY (`game_match_id`) REFERENCES `game_matches` (`id`),
  CONSTRAINT `fk_cup_withdrawal_resolutions_second` FOREIGN KEY (`second_withdrawal_id`) REFERENCES `cup_withdrawals` (`id`),
  CONSTRAINT `ck_cup_withdrawal_resolutions_kind` CHECK (`game_match_id` > 0 and `first_withdrawal_id` > 0 and (`kind` = 'walkover' and `second_withdrawal_id` is null or `kind` = 'double_withdrawal' and `second_withdrawal_id` is not null and `second_withdrawal_id` > `first_withdrawal_id`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='galotxas:g03-b4-2:TOKEN'
