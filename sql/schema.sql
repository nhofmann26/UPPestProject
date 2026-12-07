# Pest control app database tables
# Import this file, then seed.sql, into the pestapp database
# Importing again wipes and rebuilds every table

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS service_products, job_services, jobs, recommended_amounts, products,
    property_services, treatment_types, properties, customers, employees,
    prediction_models, prediction_runs;
SET FOREIGN_KEY_CHECKS = 1;

# People

# Managers and applicators who log in
CREATE TABLE employees (
    employee_id          INT AUTO_INCREMENT PRIMARY KEY,
    first_name           VARCHAR(50)  NOT NULL,
    last_name            VARCHAR(50)  NOT NULL,
    email                VARCHAR(100) NOT NULL UNIQUE,
    password_hash        VARCHAR(255) NOT NULL,
    role                 ENUM('manager', 'applicator') NOT NULL DEFAULT 'applicator',
    certification_number VARCHAR(50),              # required on application records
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

# Places

# A customer can have more than one property
# Lot size sets mosquito gallons and house size sets spider and wasp gallons
CREATE TABLE properties (
    property_id       INT AUTO_INCREMENT PRIMARY KEY,
    customer_id       INT NOT NULL,
    address           VARCHAR(150) NOT NULL,
    city              VARCHAR(50)  NOT NULL,
    state             CHAR(2)      NOT NULL DEFAULT 'WI',
    zip               VARCHAR(10)  NOT NULL,
    lot_acres         DECIMAL(5,2),
    house_sqft        INT,
    heavy_woods       TINYINT(1) NOT NULL DEFAULT 0,   # more mosquito spray and Bifen
    heavy_landscaping TINYINT(1) NOT NULL DEFAULT 0,   # about 20 percent more mosquito spray
    near_water        TINYINT(1) NOT NULL DEFAULT 0,   # noted on the record and Bifen
    latitude          DECIMAL(9,6),                # used for routing
    longitude         DECIMAL(9,6),
    notes             TEXT,                        # gate codes, dogs, and so on
    FOREIGN KEY (customer_id) REFERENCES customers(customer_id)
) ENGINE=InnoDB;

# Services and products

# Each kind of service, new services are new rows
# size_basis is lot for mosquito, house for spider and wasp, or none
CREATE TABLE treatment_types (
    type_id       INT AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(50) NOT NULL UNIQUE,
    interval_days INT,                             # days it lasts, empty means no auto reschedule
    size_basis    ENUM('lot', 'house', 'none') NOT NULL DEFAULT 'none',
    outdoor       TINYINT(1) NOT NULL DEFAULT 1,   # outdoor services stop for rain
    default_product_id INT,                        # product the visit form starts with
    active        TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

# Services each property is signed up for
CREATE TABLE property_services (
    property_service_id INT AUTO_INCREMENT PRIMARY KEY,
    property_id         INT NOT NULL,
    type_id             INT NOT NULL,
    auto_reschedule     TINYINT(1) NOT NULL DEFAULT 1,   # most customers opt in
    active              TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE (property_id, type_id),
    FOREIGN KEY (property_id) REFERENCES properties(property_id),
    FOREIGN KEY (type_id)     REFERENCES treatment_types(type_id)
) ENGINE=InnoDB;

# Chemicals and baits, amounts are in the product's unit
CREATE TABLE products (
    product_id       INT AUTO_INCREMENT PRIMARY KEY,
    name             VARCHAR(100) NOT NULL,
    epa_reg_number   VARCHAR(30),
    unit             VARCHAR(10)  NOT NULL DEFAULT 'oz',
    mix_rate         DECIMAL(6,3),                 # concentrate per gallon, empty for bait
    quantity_on_hand DECIMAL(10,2) NOT NULL DEFAULT 0,
    reorder_level    DECIMAL(10,2) NOT NULL DEFAULT 0,
    active           TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB;

# Recommended amounts for each service and size
# Used for properties with no history, and for how far off a visit can be
CREATE TABLE recommended_amounts (
    recommended_id INT AUTO_INCREMENT PRIMARY KEY,
    type_id        INT NOT NULL,
    size_class     ENUM('small', 'medium', 'medium_large', 'large', 'any') NOT NULL,
    min_amount     DECIMAL(6,2) NOT NULL,
    max_amount     DECIMAL(6,2) NOT NULL,
    warn_gallons   DECIMAL(6,2),                   # flag when this many gallons off
    warn_percent   DECIMAL(5,2),                   # or this percent off
    UNIQUE (type_id, size_class),
    FOREIGN KEY (type_id) REFERENCES treatment_types(type_id)
) ENGINE=InnoDB;

# The work

# One visit to one property
# Date, times, applicators, and weather are entered once for all its services
CREATE TABLE jobs (
    job_id             INT AUTO_INCREMENT PRIMARY KEY,
    property_id        INT  NOT NULL,
    employee_id        INT,                        # lead applicator, empty until assigned
    helper_employee_id INT,                        # second applicator when two work together
    scheduled_date     DATE NOT NULL,
    route_order        INT,                        # stop number for the day
    status             ENUM('scheduled', 'completed', 'skipped') NOT NULL DEFAULT 'scheduled',
    start_time         DATETIME,                   # required on the record
    end_time           DATETIME,                   # required on the record
    temperature_f      DECIMAL(5,1),
    wind_mph           DECIMAL(5,1),
    conditions         VARCHAR(50),                # sunny, cloudy, and so on
    notes              TEXT,
    FOREIGN KEY (property_id)        REFERENCES properties(property_id),
    FOREIGN KEY (employee_id)        REFERENCES employees(employee_id),
    FOREIGN KEY (helper_employee_id) REFERENCES employees(employee_id)
) ENGINE=InnoDB;

# Each service done on a visit
# Gallons are for the whole tank and rounded up to the half gallon
# The expected amount and flag are saved with the visit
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

# Each product used for a service
# Saved so the record stays right if a mix rate changes later
CREATE TABLE service_products (
    service_product_id INT AUTO_INCREMENT PRIMARY KEY,
    job_service_id     INT NOT NULL,
    product_id         INT NOT NULL,
    amount_used        DECIMAL(8,2) NOT NULL,
    FOREIGN KEY (job_service_id) REFERENCES job_services(job_service_id) ON DELETE CASCADE,
    FOREIGN KEY (product_id)     REFERENCES products(product_id)
) ENGINE=InnoDB;

# Faster lookups by date, applicator, and property
CREATE INDEX idx_jobs_date     ON jobs (scheduled_date);
CREATE INDEX idx_jobs_employee ON jobs (employee_id, scheduled_date);
CREATE INDEX idx_jobs_helper   ON jobs (helper_employee_id, scheduled_date);
CREATE INDEX idx_jobs_property ON jobs (property_id, status, scheduled_date);

# Predictions, filled in by ml/train_model.py

# The learned gallon models
CREATE TABLE prediction_models (
    type_id     INT NOT NULL,
    feature     VARCHAR(40) NOT NULL,       # (intercept) is the starting amount
    coefficient DECIMAL(12,5) NOT NULL,     # gallons added per unit of the feature
    PRIMARY KEY (type_id, feature)
) ENGINE=InnoDB;

# When each model was trained and how accurate it was
CREATE TABLE prediction_runs (
    type_id           INT PRIMARY KEY,
    trained_at        DATETIME NOT NULL,
    training_rows     INT NOT NULL,
    avg_error_gal     DECIMAL(6,3),         # model's average error
    history_error_gal DECIMAL(6,3)          # property history error to compare
) ENGINE=InnoDB;
