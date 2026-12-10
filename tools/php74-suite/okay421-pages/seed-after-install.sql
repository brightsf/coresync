-- Runs after Format/CoreSync is installed by the host's Installer (its tables exist).
-- Category 5 is managed by CoreSync (Color for filter and preview), category 6 is not.
-- Scope key = sha256(origin . '\\0' . channel_code) with both empty, like VariantInventoryStore::scope([]).
REPLACE INTO ok_settings (param, value) VALUES
 ('format_coresync_category_feature_settings_enabled', '1'),
 ('format_coresync_category_feature_settings_ready', '1'),
 ('format_coresync_variant_inventory_ready', '1');
INSERT INTO ok_format__coresync_category_feature_settings (scope_key, snapshot_version, projection)
VALUES (SHA2(CONCAT('', '\\0', ''), 256), 1, '{"5":[{"feature_id":10,"show_in_filter":true,"show_in_preview":true}]}');
-- Variant 1: nine-key rows (supplier SKU, offer page, purchase). Variant 3: old six-key row.
-- Variant 2: no inventory data at all.
INSERT INTO ok_format__coresync_variant_inventory (variant_id, scope_key, payload) VALUES
 (1, SHA2(CONCAT('', '\\0', ''), 256), '[{"key":"w1","source":"Supplier Alpha","warehouse":"Warehouse One","quantity":7,"observed_at":"2026-12-01T10:30:00Z","core_path":"/catalog/products/1/edit?tab=variants&variant=1","supplier_sku":"SYN-SUP-1","offer_url":"https://supplier.example.invalid/item/1","purchase":{"amount":"12.50","currency":"USD"}}]'),
 (3, SHA2(CONCAT('', '\\0', ''), 256), '[{"key":"w2","source":"Supplier Beta","warehouse":"Warehouse Two","quantity":4,"observed_at":"2026-12-02T11:45:00Z","core_path":"/catalog/products/1/edit?tab=variants&variant=3"}]');
