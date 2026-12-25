CREATE TRIGGER cup_official_sources_no_update BEFORE UPDATE ON cup_official_sources FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La fuente oficial de Copa es inmutable';
CREATE TRIGGER cup_official_sources_no_delete BEFORE DELETE ON cup_official_sources FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La fuente oficial de Copa es inmutable';
CREATE TRIGGER cup_official_participants_no_update BEFORE UPDATE ON cup_official_participants FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las posiciones oficiales de Copa son inmutables';
CREATE TRIGGER cup_official_participants_no_delete BEFORE DELETE ON cup_official_participants FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las posiciones oficiales de Copa son inmutables';
