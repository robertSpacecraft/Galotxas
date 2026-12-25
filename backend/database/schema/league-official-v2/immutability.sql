CREATE TRIGGER cor_sources_no_update BEFORE UPDATE ON category_official_result_sources FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La fuente oficial de Liga es inmutable';
CREATE TRIGGER cor_sources_no_delete BEFORE DELETE ON category_official_result_sources FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La fuente oficial de Liga es inmutable';
CREATE TRIGGER cor_participants_no_update BEFORE UPDATE ON category_official_result_participants FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los participantes oficiales de Liga son inmutables';
CREATE TRIGGER cor_participants_no_delete BEFORE DELETE ON category_official_result_participants FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los participantes oficiales de Liga son inmutables';
