-- ============================================================
-- Pest Control App - Sample Data
-- Import AFTER schema.sql
-- All names, addresses and emails are made up.
-- Demo login for every employee: password = demo123
-- ============================================================

-- ------------------------------------------------------------
-- Employees (1 manager, 3 applicators)
-- ------------------------------------------------------------
INSERT INTO employees (employee_id, first_name, last_name, email, password_hash, role, certification_number) VALUES
(1, 'Dana',  'Krueger', 'manager@pestapp.test', '$2y$10$.mShFk1nh7LXHZgM44jUcePHuochys6s4Zk1bKav3q1iVWEEbJNam', 'manager',    'CERT-10001'),
(2, 'Tyler', 'Schmidt', 'tyler@pestapp.test',   '$2y$10$.mShFk1nh7LXHZgM44jUcePHuochys6s4Zk1bKav3q1iVWEEbJNam', 'applicator', 'CERT-20417'),
(3, 'Jake',  'Vang',    'jake@pestapp.test',    '$2y$10$.mShFk1nh7LXHZgM44jUcePHuochys6s4Zk1bKav3q1iVWEEbJNam', 'applicator', 'CERT-20533'),
(4, 'Emma',  'Reinke',  'emma@pestapp.test',    '$2y$10$.mShFk1nh7LXHZgM44jUcePHuochys6s4Zk1bKav3q1iVWEEbJNam', 'applicator', 'CERT-20871');

-- ------------------------------------------------------------
-- Customers and properties
-- ------------------------------------------------------------
INSERT INTO customers (customer_id, first_name, last_name, phone, email, notes) VALUES
(1, 'Mark',    'Jansen',   '920-555-0101', 'mjansen@example.com',  NULL),
(2, 'Lisa',    'Peterson', '920-555-0102', 'lisap@example.com',    'Prefers text before visits'),
(3, 'Greg',    'Wolf',     '920-555-0103', 'gwolf@example.com',    NULL),
(4, 'Karen',   'Hoffman',  '920-555-0104', NULL,                   NULL),
(5, 'Brian',   'Nguyen',   '920-555-0105', 'bnguyen@example.com',  'Has two properties'),
(6, 'Rachel',  'Brandt',   '920-555-0106', 'rbrandt@example.com',  NULL);

INSERT INTO properties (property_id, customer_id, address, city, state, zip, lot_size_sqft, notes) VALUES
(1, 1, '1420 N Maple Ridge Dr', 'Appleton',     'WI', '54914', 12000, 'Dog in backyard'),
(2, 2, '815 Cedar Hollow Ln',   'Neenah',       'WI', '54956',  9500, NULL),
(3, 3, '2210 Riverbend Ct',     'Kaukauna',     'WI', '54130', 18000, 'Wooded lot, treat tree line'),
(4, 4, '330 Elm Park Ave',      'Menasha',      'WI', '54952',  8000, NULL),
(5, 5, '97 Prairie View Rd',    'Little Chute', 'WI', '54140', 10500, 'Gate code 4412'),
(6, 5, '1650 Lakeshore Trl',    'Kimberly',     'WI', '54136', 22000, 'Cabin rental - call before'),
(7, 6, '402 W Birch St',        'Appleton',     'WI', '54911',  7500, NULL);

-- ------------------------------------------------------------
-- Treatment types
-- NOTE: interval_days values are placeholders - adjust to the real
-- "good for" times. NULL = one-time service (no auto-reschedule).
-- ------------------------------------------------------------
INSERT INTO treatment_types (type_id, name, interval_days) VALUES
(1, 'Mosquito & Tick',  21),
(2, 'Exterior Spider',  30),
(3, 'Interior Spider',  60),
(4, 'Exterior Ant',     30),
(5, 'Interior Ant',     60),
(6, 'Wasp',             NULL),
(7, 'Mice',             30);

-- Which services each property gets
INSERT INTO property_services (property_id, type_id, auto_reschedule) VALUES
(1, 1, 1), (1, 2, 1),
(2, 1, 1), (2, 3, 1),
(3, 1, 1), (3, 4, 0),
(4, 6, 0),
(5, 7, 1), (5, 3, 1),
(6, 7, 1),
(7, 3, 1), (7, 5, 1);

-- ------------------------------------------------------------
-- Products
-- NOTE: Bifen rate is from real use (0.8 oz/gal). The "Sample" products
-- are placeholders - replace with real products, label rates and EPA numbers.
-- ------------------------------------------------------------
INSERT INTO products (product_id, name, epa_reg_number, unit, mix_rate, quantity_on_hand, reorder_level) VALUES
(1, 'Bifen I/T',                      NULL, 'oz',    0.800, 640.00, 128.00),
(2, 'Sample Spider/Ant Concentrate',  NULL, 'oz',    1.000, 256.00,  64.00),
(3, 'Sample Wasp Aerosol',            NULL, 'can',   NULL,   24.00,   6.00),
(4, 'Sample Rodent Bait Block',       NULL, 'block', NULL,  200.00,  50.00);

-- ------------------------------------------------------------
-- Jobs (visits)
-- 1-6 are completed history, 7-9 are scheduled for 2026-12-01
-- ------------------------------------------------------------
INSERT INTO jobs (job_id, property_id, employee_id, scheduled_date, route_order, status, start_time, end_time, temperature_f, wind_mph, conditions, notes) VALUES
(1, 1, 2,    '2026-07-14', 1, 'completed', '2026-07-14 08:05:00', '2026-07-14 08:30:00', 74.0, 5.0, 'Sunny',         NULL),
(2, 2, 2,    '2026-07-14', 2, 'completed', '2026-07-14 08:50:00', '2026-07-14 09:10:00', 76.0, 6.0, 'Sunny',         NULL),
(3, 3, 3,    '2026-07-14', 1, 'completed', '2026-07-14 08:10:00', '2026-07-14 08:40:00', 73.0, 4.0, 'Cloudy',        'Heavy mosquito activity by creek'),
(4, 1, 2,    '2026-08-04', 1, 'completed', '2026-08-04 08:00:00', '2026-08-04 08:22:00', 79.0, 3.0, 'Sunny',         NULL),
(5, 4, 3,    '2026-08-04', 2, 'completed', '2026-08-04 09:00:00', '2026-08-04 09:15:00', 81.0, 7.0, 'Partly cloudy', 'Nest under back deck'),
(6, 5, 4,    '2026-11-10', 1, 'completed', '2026-11-10 13:00:00', '2026-11-10 13:30:00', 41.0, 9.0, 'Cloudy',        NULL),
(7, 6, 4,    '2026-12-01', 1, 'scheduled', NULL, NULL, NULL, NULL, NULL, NULL),
(8, 7, 4,    '2026-12-01', 2, 'scheduled', NULL, NULL, NULL, NULL, NULL, NULL),
(9, 2, NULL, '2026-12-01', NULL, 'scheduled', NULL, NULL, NULL, NULL, NULL, 'Not assigned yet');

-- Services done on each visit (jobs 1, 3, 6 and 8 have more than one)
INSERT INTO job_services (job_service_id, job_id, type_id) VALUES
(1, 1, 1), (2, 1, 2),
(3, 2, 1),
(4, 3, 1), (5, 3, 4),
(6, 4, 1),
(7, 5, 6),
(8, 6, 7), (9, 6, 3),
(10, 7, 7),
(11, 8, 3), (12, 8, 5),
(13, 9, 3);

-- Products used (completed jobs only)
-- Example: row 1 = 4 gal of Bifen spray x 0.8 oz/gal = 3.2 oz concentrate
INSERT INTO service_products (job_service_id, product_id, gallons_applied, amount_used) VALUES
(1, 1, 4.00, 3.20),
(2, 2, 1.50, 1.50),
(3, 1, 3.00, 2.40),
(4, 1, 5.50, 4.40),
(5, 2, 1.00, 1.00),
(6, 1, 4.00, 3.20),
(7, 3, NULL, 1.00),
(8, 4, NULL, 6.00),
(9, 2, 0.50, 0.50);
