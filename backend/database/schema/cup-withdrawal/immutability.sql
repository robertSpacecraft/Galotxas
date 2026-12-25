CREATE TRIGGER cup_withdrawals_no_update BEFORE UPDATE ON cup_withdrawals FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La retirada de Copa es inmutable';
CREATE TRIGGER cup_withdrawals_no_delete BEFORE DELETE ON cup_withdrawals FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La retirada de Copa es inmutable';
CREATE TRIGGER cup_withdrawal_resolutions_no_update BEFORE UPDATE ON cup_withdrawal_resolutions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La resolución por retirada de Copa es inmutable';
CREATE TRIGGER cup_withdrawal_resolutions_no_delete BEFORE DELETE ON cup_withdrawal_resolutions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La resolución por retirada de Copa es inmutable';
