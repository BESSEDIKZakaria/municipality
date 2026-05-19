-- Optional seed: Arabic labels that match the HTML forms.
-- Run once in phpMyAdmin after creating the main schema, so `designation_id` and `usage_id` resolve to FKs.

USE municipal_assets;

INSERT IGNORE INTO property_designations (name_ar, is_revenue_generating) VALUES
  ('مدرسة', 0),
  ('مستشفى', 0),
  ('ملعب رياضي', 0),
  ('حديقة عامة', 0),
  ('مكتب إداري', 0),
  ('سكن', 1),
  ('محل تجاري', 1),
  ('مستودع', 1),
  ('قاعة', 1),
  ('أخرى', 0);

INSERT IGNORE INTO property_usages (name_ar) VALUES
  ('مستأجر'),
  ('شاغر'),
  ('تحت الصيانة');
