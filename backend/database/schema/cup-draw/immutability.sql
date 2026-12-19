CREATE TRIGGER cup_renunciations_no_update BEFORE UPDATE ON cup_renunciations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La renuncia de Copa es inmutable';
CREATE TRIGGER cup_renunciations_no_delete BEFORE DELETE ON cup_renunciations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La renuncia de Copa es inmutable';
CREATE TRIGGER cup_draw_sources_no_update BEFORE UPDATE ON cup_draw_sources FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La fuente del cuadro de Copa es inmutable';
CREATE TRIGGER cup_draw_sources_no_delete BEFORE DELETE ON cup_draw_sources FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La fuente del cuadro de Copa es inmutable';
