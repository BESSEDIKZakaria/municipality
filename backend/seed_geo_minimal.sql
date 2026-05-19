-- Minimal geography for FK testing (run after main schema if tables are empty).
USE municipal_assets;

INSERT IGNORE INTO districts (district_id, name_ar, name_fr) VALUES
  (1, 'البلدية — مركز', 'Centre');

INSERT IGNORE INTO neighborhoods (neighborhood_id, district_id, name_ar, name_fr) VALUES
  (1, 1, 'الوسط', 'Centre-ville');

INSERT IGNORE INTO streets (street_id, neighborhood_id, name_ar, name_fr) VALUES
  (1, 1, 'شارع رئيسي', 'Rue principale');
