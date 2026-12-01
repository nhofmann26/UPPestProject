-- ============================================================
-- Pest Control App - Database Schema
-- In phpMyAdmin: select the pestapp database, then Import this file,
-- then Import seed.sql. Re-importing wipes and rebuilds all tables.
-- ============================================================

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS service_products, job_services, jobs, recommended_amounts, products,
    property_services, treatment_types, properties, customers, employees;
SET FOREIGN_KEY_CHECKS = 1;

-- ------------------------------------------------------------
-- PEOPLE
-- ------------------------------------------------------------

-- Managers and applicators who log in
CREATE TABLE employees (
    employee_id          INT AUTO_INCREMENT PRIMARY KEY,
    first_name           VARCHAR(50)  NOT NULL,
    last_name            VARCHAR(50)  NOT NULL,
    email                VARCHAR(100) NOT NULL UNIQUE,
    password_hash        VARCHAR(255) NOT NULL,
    role                 ENUM('manager', 'applicator') NOT NULL DEFAULT 'applicator',
    certification_number VARCHAR(50),              -- required on application records
    active               TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE customers (
    customer_id  INT AUTO_INCREMENT PRIMARY KEY,
    first_name   VARCHAR(50)  NOT NULL,
    last_name    VARCHAR(50)  NOT NULL,
    phone        VARCHAR(20),
    email        VARCHAR(100),
    notes        TEXT,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- PLACES
-- ------------------------------------------------------------

-- A customer can have more than one property.
-- Lot size drives mosquito gallons; house size drives spider/wasp gallons.
CREATE TABLE properties (
    property_id       INT AUTO_INCREMENT PRIMARY KEY,
    customer_id       INT NOT NULL,
    address           VARCHAR(150) NOT NULL,
    city              VARCHAR(50)  NOT NULL,
    state             CHAR(2)      NOT NULL DEFAULT 'WI',
    zip               VARCHAR(10)  NOT NULL,
    lot_acres         DECIMAL(5,2),                -- e.g. 0.50
    house_sqft        INT,                         -- e.g. 3600
    heavy_woods       TINYINT(1) NOT NULL DEFAULT 0,   -- mosquito: up to +6 gal, Bifen knockdown
    heavy_landscaping TINYINT(1) NOT NULL DEFAULT 0,   -- mosquito: +20%
    near_water        TINYINT(1) NOT NULL DEFAULT 0,   -- no extra gallons, but noted; Bifen knockdown
    latitude          DECIMAL(9,6),                -- used for routing (filled in later)
    longitude         DECIMAL(9,6),
    notes             TEXT,                        -- gate codes, dogs, etc.
    FOREIGN KEY (customer_id) REFERENCES customers(customer_id)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- SERVICES AND PRODUCTS
-- ------------------------------------------------------------

-- Each kind of service. Add new services as new rows.
-- size_basis: what decides small/medium/large for this service
--   lot   = lot acres (mosquito)
--   house = house square feet (spider, wasp)
--   none  = one size for all
CREATE TABLE treatment_types (
    type_id       INT AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(50) NOT NULL UNIQUE,
    interval_days INT,                             -- how long it's good for; NULL = no auto-reschedule
    size_basis    ENUM('lot', 'house', 'none') NOT NULL DEFAULT 'none',
    outdoor       TINYINT(1) NOT NULL DEFAULT 1,   -- outdoor services are cancelled by rain
    default_product_id INT,                        -- product the visit form starts with
    active        TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- Which services each property is signed up for, and whether to auto-reschedule
CREATE TABLE property_services (
    property_service_id INT AUTO_INCREMENT PRIMARY KEY,
    property_id         INT NOT NULL,
    type_id             INT NOT NULL,
    auto_reschedule     TINYINT(1) NOT NULL DEFAULT 1,   -- most customers opt in
    active              TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE (property_id, type_id),
    FOREIGN KEY (property_id) REFERENCES properties(property_id),
    FOREIGN KEY (type_id)     REFERENCES treatment_types(type_id)
) ENGINE=InnoDB;

-- Chemicals and baits. Amounts are stored in the product's unit (oz, block, trap...).
CREATE TABLE products (
    product_id       INT AUTO_INCREMENT PRIMARY KEY,
    name             VARCHAR(100) NOT NULL,
    epa_reg_number   VARCHAR(30),
    unit             VARCHAR(10)  NOT NULL DEFAULT 'oz',
    mix_rate         DECIMAL(6,3),                 -- concentrate per gallon of spray (e.g. 0.8 oz/gal); NULL = used as-is (bait)
    quantity_on_hand DECIMAL(10,2) NOT NULL DEFAULT 0,
    reorder_level    DECIMAL(10,2) NOT NULL DEFAULT 0,
    active           TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- Recommended amount for each service and size, used when a property
-- has no history yet. warn_gallons / warn_percent = how far off a visit
-- can be from the expected amount before it is flagged.
--   size_class: small / medium / medium_large / large, or 'any' for size_basis = none
--   amount is gallons for sprayed services, or units (traps, blocks) for bait-only services
CREATE TABLE recommended_amounts (
    recommended_id INT AUTO_INCREMENT PRIMARY KEY,
    type_id        INT NOT NULL,
    size_class     ENUM('small', 'medium', 'medium_large', 'large', 'any') NOT NULL,
    min_amount     DECIMAL(6,2) NOT NULL,
    max_amount     DECIMAL(6,2) NOT NULL,
    warn_gallons   DECIMAL(6,2),                   -- e.g. 2 = flag if 2+ gallons off
    warn_percent   DECIMAL(5,2),                   -- e.g. 40 = flag if 40%+ off
    UNIQUE (type_id, size_class),
    FOREIGN KEY (type_id) REFERENCES treatment_types(type_id)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- THE WORK
-- ------------------------------------------------------------

-- One visit to one property. Date, times, applicators and weather are
-- entered ONCE here, no matter how many services are done on the visit.
CREATE TABLE jobs (
    job_id             INT AUTO_INCREMENT PRIMARY KEY,
    property_id        INT  NOT NULL,
    employee_id        INT,                        -- lead applicator; NULL until assigned
    helper_employee_id INT,                        -- second applicator when two work together
    scheduled_date     DATE NOT NULL,
    route_order        INT,                        -- stop number for the day
    status             ENUM('scheduled', 'completed', 'skipped') NOT NULL DEFAULT 'scheduled',
    start_time         DATETIME,                   -- required on the record
    end_time           DATETIME,                   -- required on the record
    temperature_f      DECIMAL(5,1),
    wind_mph           DECIMAL(5,1),
    conditions         VARCHAR(50),                -- sunny, cloudy, light rain...
    notes              TEXT,
    FOREIGN KEY (property_id)        REFERENCES properties(property_id),
    FOREIGN KEY (employee_id)        REFERENCES employees(employee_id),
    FOREIGN KEY (helper_employee_id) REFERENCES employees(employee_id)
) ENGINE=InnoDB;

-- Each service done during a visit (mosquito, spider, etc.)
-- gallons_applied is the spray for the whole service (one tank, even if it
-- holds two products), rounded UP to the nearest half gallon.
-- expected_gallons / amount_flag are filled in when the visit is saved:
--   ok, overspray, or ineffective (sprayed too little)
CREATE TABLE job_services (
    job_service_id   INT AUTO_INCREMENT PRIMARY KEY,
    job_id           INT NOT NULL,
    type_id          INT NOT NULL,
    gallons_applied  DECIMAL(6,1),
    expected_gallons DECIMAL(6,1),
    amount_flag      ENUM('ok', 'overspray', 'ineffective'),
    notes            TEXT,
    UNIQUE (job_id, type_id),
    FOREIGN KEY (job_id)  REFERENCES jobs(job_id) ON DELETE CASCADE,
    FOREIGN KEY (type_id) REFERENCES treatment_types(type_id)
) ENGINE=InnoDB;

-- Each product used for a service.
-- Mixed products: amount_used = service gallons x mix rate (e.g. 10 gal x 0.8 = 8 oz Demand)
-- As-is products: amount_used = what was placed (e.g. 6 bait blocks)
-- amount_used is saved, not just calculated, so the record stays correct
-- even if the product's mix rate is changed later.
CREATE TABLE service_products (
    service_product_id INT AUTO_INCREMENT PRIMARY KEY,
    job_service_id     INT NOT NULL,
    product_id         INT NOT NULL,
    amount_used        DECIMAL(8,2) NOT NULL,
    FOREIGN KEY (job_service_id) REFERENCES job_services(job_service_id) ON DELETE CASCADE,
    FOREIGN KEY (product_id)     REFERENCES products(product_id)
) ENGINE=InnoDB;

-- Speeds up "today's jobs", "jobs for this applicator", and property history lookups
CREATE INDEX idx_jobs_date     ON jobs (scheduled_date);
CREATE INDEX idx_jobs_employee ON jobs (employee_id, scheduled_date);
CREATE INDEX idx_jobs_helper   ON jobs (helper_employee_id, scheduled_date);
CREATE INDEX idx_jobs_property ON jobs (property_id, status, scheduled_date);
