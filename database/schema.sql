CREATE DATABASE IF NOT EXISTS farmconnect_v2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE farmconnect_v2;

CREATE TABLE IF NOT EXISTS users (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 full_name VARCHAR(120) NOT NULL,
 email VARCHAR(160) NOT NULL UNIQUE,
 phone VARCHAR(30) NOT NULL,
 password_hash VARCHAR(255) NOT NULL,
 role ENUM('consumer','farmer','admin') NOT NULL DEFAULT 'consumer',
 status ENUM('pending','active','suspended') NOT NULL DEFAULT 'pending',
 verification_otp VARCHAR(255) NULL,
 otp_expires_at DATETIME NULL,
 email_verified_at DATETIME NULL,
 failed_login_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 locked_until DATETIME NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 KEY idx_users_role_status(role,status)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS farmer_profiles (
 user_id INT UNSIGNED PRIMARY KEY,
 farm_name VARCHAR(150) NOT NULL,
 bio TEXT NULL,
 region VARCHAR(80) NOT NULL,
 city VARCHAR(80) NOT NULL,
 address_line VARCHAR(255) NULL,
 whatsapp_number VARCHAR(30) NULL,
 verification_status ENUM('unverified','pending','verified','rejected') DEFAULT 'unverified',
 avatar_path VARCHAR(255) NULL,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_farmer_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
 KEY idx_farmer_region(region)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS consumer_profiles (
 user_id INT UNSIGNED PRIMARY KEY,
 preferred_region VARCHAR(80) NULL,
 city VARCHAR(80) NULL,
 delivery_notes VARCHAR(255) NULL,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_consumer_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS categories (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(100) NOT NULL,
 slug VARCHAR(120) NOT NULL UNIQUE,
 icon_name VARCHAR(50) NOT NULL DEFAULT 'sprout',
 description VARCHAR(255) NULL,
 is_active TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS products (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 farmer_id INT UNSIGNED NOT NULL,
 category_id INT UNSIGNED NOT NULL,
 title VARCHAR(160) NOT NULL,
 slug VARCHAR(180) NOT NULL UNIQUE,
 description TEXT NOT NULL,
 price DECIMAL(12,2) UNSIGNED NOT NULL,
 unit VARCHAR(40) NOT NULL DEFAULT 'kg',
 stock_quantity INT UNSIGNED NOT NULL DEFAULT 0,
 min_order_quantity INT UNSIGNED NOT NULL DEFAULT 1,
 location_region VARCHAR(80) NOT NULL,
 location_city VARCHAR(80) NOT NULL,
 status ENUM('active','out_of_stock','archived','flagged') NOT NULL DEFAULT 'active',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY(farmer_id) REFERENCES users(id) ON DELETE CASCADE,
 FOREIGN KEY(category_id) REFERENCES categories(id) ON DELETE RESTRICT,
 KEY idx_products_search(status,category_id,location_region,price),
 KEY idx_products_farmer(farmer_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS product_images (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 product_id INT UNSIGNED NOT NULL,
 file_path VARCHAR(255) NOT NULL,
 is_primary TINYINT(1) NOT NULL DEFAULT 0,
 sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS orders (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 order_reference VARCHAR(32) NOT NULL UNIQUE,
 consumer_id INT UNSIGNED NOT NULL,
 farmer_id INT UNSIGNED NOT NULL,
 status ENUM('pending','accepted','rejected','awaiting_buyer_confirmation','confirmed','completed','cancelled','expired') DEFAULT 'pending',
 total_amount DECIMAL(12,2) UNSIGNED NOT NULL,
 buyer_note TEXT NULL,
 farmer_note TEXT NULL,
 expires_at DATETIME NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY(consumer_id) REFERENCES users(id) ON DELETE RESTRICT,
 FOREIGN KEY(farmer_id) REFERENCES users(id) ON DELETE RESTRICT,
 KEY idx_orders_consumer(consumer_id,status),
 KEY idx_orders_farmer(farmer_id,status)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS order_items (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 order_id INT UNSIGNED NOT NULL,
 product_id INT UNSIGNED NOT NULL,
 quantity INT UNSIGNED NOT NULL,
 unit_price DECIMAL(12,2) UNSIGNED NOT NULL,
 unit_label VARCHAR(40) NOT NULL,
 subtotal DECIMAL(12,2) UNSIGNED NOT NULL,
 FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE CASCADE,
 FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS notifications (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id INT UNSIGNED NOT NULL,
 type VARCHAR(50) NOT NULL DEFAULT 'system',
 title VARCHAR(150) NOT NULL,
 message VARCHAR(255) NOT NULL,
 link_url VARCHAR(255) NULL,
 is_read TINYINT(1) NOT NULL DEFAULT 0,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
 KEY idx_notifications_user_read(user_id,is_read)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS farmer_verifications (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 farmer_id INT UNSIGNED NOT NULL,
 farm_registration_no VARCHAR(100) NULL,
 document_path VARCHAR(255) NULL,
 notes TEXT NULL,
 status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
 reviewed_by INT UNSIGNED NULL,
 reviewed_at DATETIME NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(farmer_id) REFERENCES users(id) ON DELETE CASCADE,
 FOREIGN KEY(reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS audit_logs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 actor_id INT UNSIGNED NULL,
 action VARCHAR(100) NOT NULL,
 target_type VARCHAR(80) NULL,
 target_id BIGINT UNSIGNED NULL,
 outcome VARCHAR(40) NOT NULL DEFAULT 'success',
 ip_address VARCHAR(45) NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(actor_id) REFERENCES users(id) ON DELETE SET NULL,
 KEY idx_audit_created(created_at)
) ENGINE=InnoDB;

INSERT IGNORE INTO categories(name,slug,description) VALUES
('Vegetables','vegetables','Fresh farm vegetables'),
('Fruits','fruits','Fresh seasonal fruits'),
('Grains','grains','Maize, rice, beans and other grains'),
('Tubers','tubers','Cassava, potatoes, yams and related crops'),
('Livestock','livestock','Farm animals and animal products'),
('Other','other','Other agricultural products');


-- FarmConnect feature-completion tables and fields (safe to import repeatedly)
ALTER TABLE users ADD COLUMN IF NOT EXISTS otp_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE products
  ADD COLUMN IF NOT EXISTS harvest_date DATE NULL,
  ADD COLUMN IF NOT EXISTS fulfillment_options VARCHAR(180) NOT NULL DEFAULT 'Pickup',
  ADD COLUMN IF NOT EXISTS is_available TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN IF NOT EXISTS last_stock_update TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  ADD COLUMN IF NOT EXISTS views_count INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE farmer_profiles
  ADD COLUMN IF NOT EXISTS quarter_village VARCHAR(120) NULL,
  ADD COLUMN IF NOT EXISTS landmark VARCHAR(180) NULL,
  ADD COLUMN IF NOT EXISTS gps_lat DECIMAL(10,7) NULL,
  ADD COLUMN IF NOT EXISTS gps_lng DECIMAL(10,7) NULL;
ALTER TABLE orders
  ADD COLUMN IF NOT EXISTS requested_quantity INT UNSIGNED NOT NULL DEFAULT 1,
  ADD COLUMN IF NOT EXISTS requested_unit VARCHAR(40) NOT NULL DEFAULT 'kg',
  ADD COLUMN IF NOT EXISTS fulfillment_method VARCHAR(30) NOT NULL DEFAULT 'pickup',
  ADD COLUMN IF NOT EXISTS preferred_date DATE NULL,
  ADD COLUMN IF NOT EXISTS buyer_phone VARCHAR(30) NULL,
  ADD COLUMN IF NOT EXISTS status_note VARCHAR(255) NULL;
CREATE TABLE IF NOT EXISTS inquiries (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, product_id INT UNSIGNED NOT NULL,
 farmer_id INT UNSIGNED NOT NULL, consumer_id INT UNSIGNED NULL,
 inquiry_type ENUM('whatsapp','call','message') NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE CASCADE,
 FOREIGN KEY(farmer_id) REFERENCES users(id) ON DELETE CASCADE,
 FOREIGN KEY(consumer_id) REFERENCES users(id) ON DELETE SET NULL,
 KEY idx_inquiry_farmer(farmer_id,created_at)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS reviews (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, product_id INT UNSIGNED NOT NULL,
 farmer_id INT UNSIGNED NOT NULL, consumer_id INT UNSIGNED NOT NULL,
 order_id INT UNSIGNED NULL, rating TINYINT UNSIGNED NOT NULL,
 comment TEXT NULL, status ENUM('pending','published','hidden') NOT NULL DEFAULT 'pending',
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_review_consumer_order(consumer_id,order_id),
 FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE CASCADE,
 FOREIGN KEY(farmer_id) REFERENCES users(id) ON DELETE CASCADE,
 FOREIGN KEY(consumer_id) REFERENCES users(id) ON DELETE CASCADE,
 FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE SET NULL
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS content_reports (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, reporter_id INT UNSIGNED NULL,
 target_type ENUM('product','user') NOT NULL, target_id BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(255) NOT NULL, status ENUM('open','reviewed','dismissed') NOT NULL DEFAULT 'open',
 reviewed_by INT UNSIGNED NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(reporter_id) REFERENCES users(id) ON DELETE SET NULL,
 FOREIGN KEY(reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS password_reset_otps (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id INT UNSIGNED NOT NULL,
 otp_hash VARCHAR(255) NOT NULL,
 expires_at DATETIME NOT NULL,
 attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 used_at DATETIME NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
 KEY idx_reset_user(user_id,expires_at)
) ENGINE=InnoDB;


-- Location directory and marketplace search analytics
CREATE TABLE IF NOT EXISTS locations (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 region VARCHAR(80) NOT NULL, city VARCHAR(80) NOT NULL, quarter_village VARCHAR(120) NULL,
 is_active TINYINT(1) NOT NULL DEFAULT 1, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_location(region,city,quarter_village)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS search_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, query_text VARCHAR(180) NULL, category_id INT UNSIGNED NULL,
 region VARCHAR(80) NULL, city VARCHAR(80) NULL, result_count INT UNSIGNED NOT NULL DEFAULT 0,
 visitor_user_id INT UNSIGNED NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(category_id) REFERENCES categories(id) ON DELETE SET NULL,
 FOREIGN KEY(visitor_user_id) REFERENCES users(id) ON DELETE SET NULL, KEY idx_search_created(created_at)
) ENGINE=InnoDB;
