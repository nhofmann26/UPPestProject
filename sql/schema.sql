-- ============================================================
-- Pest Control App - Database Schema
-- In phpMyAdmin: select the pestapp database, then Import this file,
-- then Import seed.sql. Re-importing wipes and rebuilds all tables.
-- ============================================================

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS service_products, job_services, jobs, products,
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

-- A customer can have more than one property
CREATE TABLE properties (
    property_id   INT AUTO_INCREMENT PRIMARY KEY,
    customer_id   INT NOT NULL,
    address       VARCHAR(150) NOT NULL,
    city          VARCHAR(50)  NOT NULL,
    state         CHAR(2)      NOT NULL DEFAULT 'WI',
    zip           VARCHAR(10)  NOT NULL,
    lot_size_sqft INT,                             -- used for gallon predictions
    latitude      DECIMAL(9,6),                    -- used for routing (filled in later)
    longitude     DECIMAL(9,6),
    notes         TEXT,                            -- gate codes, dogs, etc.
    FOREIGN KEY (customer_id) REFERENCES customers(customer_id)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- SERVICES AND PRODUCTS
-- ------------------------------------------------------------

-- Each kind of service. Add new services as new rows.
CREATE TABLE treatment_types (
    type_id       INT AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(50) NOT NULL UNIQUE,
    interval_days INT,                             -- how long it's good for; NULL = one-time service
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

-- Chemicals. Amounts are stored in the product's unit (oz, blocks, cans...).
CREATE TABLE products (
    product_id       INT AUTO_INCREMENT PRIMARY KEY,
    name             VARCHAR(100) NOT NULL,
    epa_reg_number   VARCHAR(30),
    unit             VARCHAR(10)  NOT NULL DEFAULT 'oz',
    mix_rate         DECIMAL(6,3),                 -- concentrate per gallon of spray (e.g. 0.8 oz/gal); NULL = used as-is (bait, aerosol)
    quantity_on_hand DECIMAL(10,2) NOT NULL DEFAULT 0,
    reorder_level    DECIMAL(10,2) NOT NULL DEFAULT 0,
    active           TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- THE WORK
-- ------------------------------------------------------------

-- One visit to one property. Date, times, applicator and weather are
-- entered ONCE here, no matter how many services are done on the visit.
CREATE TABLE jobs (
    job_id         INT AUTO_INCREMENT PRIMARY KEY,
    property_id    INT  NOT NULL,
    employee_id    INT,                            -- NULL until the manager assigns it
    scheduled_date DATE NOT NULL,
    route_order    INT,                            -- stop number for the day
    status         ENUM('scheduled', 'completed', 'skipped') NOT NULL DEFAULT 'scheduled',
    start_time     DATETIME,                       -- required on the record
    end_time       DATETIME,                       -- required on the record
    temperature_f  DECIMAL(5,1),                   -- for our own data / predictions
    wind_mph       DECIMAL(5,1),
    conditions     VARCHAR(50),                    -- sunny, cloudy, light rain...
    notes          TEXT,
    FOREIGN KEY (property_id) REFERENCES properties(property_id),
    FOREIGN KEY (employee_id) REFERENCES employees(employee_id)
) ENGINE=InnoDB;

-- Each service done during a visit (mosquito, spider, etc.)
CREATE TABLE job_services (
    job_service_id INT AUTO_INCREMENT PRIMARY KEY,
    job_id         INT NOT NULL,
    type_id        INT NOT NULL,
    notes          TEXT,
    UNIQUE (job_id, type_id),
    FOREIGN KEY (job_id)  REFERENCES jobs(job_id) ON DELETE CASCADE,
    FOREIGN KEY (type_id) REFERENCES treatment_types(type_id)
) ENGINE=InnoDB;

-- Each product used for a service.
-- gallons_applied = finished spray (e.g. 4 gal); NULL for products used as-is
-- amount_used     = concentrate in the product's unit (e.g. 4 gal x 0.8 = 3.2 oz),
--                   or the plain amount for as-is products (e.g. 6 bait blocks)
-- amount_used is saved, not just calculated, so the record stays correct
-- even if the product's mix rate is changed later.
CREATE TABLE service_products (
    service_product_id INT AUTO_INCREMENT PRIMARY KEY,
    job_service_id     INT NOT NULL,
    product_id         INT NOT NULL,
    gallons_applied    DECIMAL(8,2),
    amount_used        DECIMAL(8,2) NOT NULL,
    FOREIGN KEY (job_service_id) REFERENCES job_services(job_service_id) ON DELETE CASCADE,
    FOREIGN KEY (product_id)     REFERENCES products(product_id)
) ENGINE=InnoDB;

-- Speeds up "today's jobs" and "jobs for this applicator" lookups
CREATE INDEX idx_jobs_date     ON jobs (scheduled_date);
CREATE INDEX idx_jobs_employee ON jobs (employee_id, scheduled_date);
