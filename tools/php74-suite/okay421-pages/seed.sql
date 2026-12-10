-- Minimal synthetic data for an Okay 4.2.1 storefront (no real shop data). Prefix ok_.
INSERT INTO ok_languages (id, name, label, href_lang, enabled, position, name_ru, name_ua, name_en)
VALUES (1, 'Русский', 'ru', 'ru', 1, 1, 'Русский', 'Російська', 'Russian');
INSERT INTO ok_currencies (id, name, sign, code, rate_from, rate_to, cents, position, enabled)
VALUES (1, 'Рубль', '₽', 'RUB', 1.00, 1.00, 2, 1, 1);
INSERT INTO ok_settings (param, value) VALUES
 ('theme', 'artaz'), ('site_name', 'Synthetic shop'), ('products_num', '24'), ('products_num_admin', '25'),
 ('max_order_amount', '50'), ('decimals_point', ','), ('thousands_separator', ' '), ('missing_products', 'default'),
 ('admin_email', 'admin@example.invalid'), ('date_format', 'd.m.Y'), ('site_work', 'on'), ('comparison_count', '5'),
 ('units', 'шт.'), ('captcha_product', '0'), ('captcha_post', '0'), ('captcha_cart', '0'), ('captcha_register', '0'),
 ('captcha_feedback', '0'), ('captcha_callback', '0'), ('captcha_contact', '0'), ('captcha_comment', '0'), ('captcha_blog', '0');
INSERT INTO ok_categories (id, parent_id, name, url, position, visible, level_depth, excluded_features, `index`)
VALUES (5, 0, 'Synthetic category', 'synthetic-category', 1, 1, 1, '', 1);
INSERT INTO ok_lang_categories (lang_id, category_id, name) VALUES (1, 5, 'Synthetic category');
INSERT INTO ok_products (id, url, name, visible, approved, position, featured, main_category_id, annotation, description)
VALUES (1, 'synthetic-product-one', 'Synthetic Product One', 1, 1, 1, 1, 5, 'Synthetic annotation', 'Synthetic description');
INSERT INTO ok_lang_products (lang_id, product_id, name) VALUES (1, 1, 'Synthetic Product One');
INSERT INTO ok_variants (id, product_id, sku, name, price, compare_price, stock, position, currency_id)
VALUES (1, 1, 'SYN-1', '', 100.00, 0.00, 5, 1, 1);
INSERT INTO ok_products_categories (product_id, category_id, position) VALUES (1, 5, 0);
INSERT INTO ok_features (id, name, position, in_filter, url, visible) VALUES (10, 'Color', 1, 1, 'color', 1);
INSERT INTO ok_lang_features (lang_id, feature_id, name) VALUES (1, 10, 'Color');
INSERT INTO ok_features_values (id, feature_id, value, translit, position, to_index) VALUES (100, 10, 'Red', 'red', 1, 1);
INSERT INTO ok_lang_features_values (lang_id, feature_value_id, value, translit) VALUES (1, 100, 'Red', 'red');
INSERT INTO ok_products_features_values (product_id, value_id) VALUES (1, 100);
INSERT INTO ok_categories_features (category_id, feature_id, in_filter, in_preview, position) VALUES (5, 10, 1, 1, 0);
INSERT INTO ok_categories (id, parent_id, name, url, position, visible, level_depth, excluded_features, `index`)
VALUES (6, 0, 'Unmanaged category', 'unmanaged-category', 2, 1, 1, '', 1);
INSERT INTO ok_lang_categories (lang_id, category_id, name) VALUES (1, 6, 'Unmanaged category');
INSERT INTO ok_categories_features (category_id, feature_id, in_filter, in_preview, position) VALUES (6, 10, 1, 0, 0);
INSERT INTO ok_variants (id, product_id, sku, name, price, compare_price, stock, position, currency_id) VALUES
 (2, 1, 'SYN-2', 'Second variant', 120.00, 0.00, 3, 2, 1),
 (3, 1, 'SYN-3', 'Third variant', 130.00, 0.00, 2, 3, 1);
