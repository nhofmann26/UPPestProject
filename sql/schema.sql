SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `service_products`, `job_services`, `jobs`, `recommended_amounts`, `products`,
  `property_services`, `treatment_types`, `properties`, `customers`, `employees`,
  `prediction_models`, `prediction_runs`;
SET FOREIGN_KEY_CHECKS = 1;

# Managers and applicators who log in
CREATE TABLE `employees` (
  `employee_id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `first_name` varchar(50) NOT NULL,
  `last_name` varchar(50) NOT NULL,
  # unique means no two rows can have the same value
  `email` varchar(100) NOT NULL UNIQUE,
  `password_hash` varchar(255) NOT NULL,
  # enum only allows the values listed
  `role` enum('manager','applicator') NOT NULL DEFAULT 'applicator',
  `certification_number` varchar(50) DEFAULT NULL, # required on application records
  `active` tinyint(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `customers` (
  `customer_id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `first_name` varchar(50) NOT NULL,
  `last_name` varchar(50) NOT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `email` varchar(100) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

# Lot size sets mosquito gallons and house size sets spider and wasp gallons
CREATE TABLE `properties` (
  `property_id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `customer_id` int(11) NOT NULL,
  `address` varchar(150) NOT NULL,
  `city` varchar(50) NOT NULL,
  `state` char(2) NOT NULL DEFAULT 'WI',
  `zip` varchar(10) NOT NULL,
  `lot_acres` decimal(5,2) DEFAULT NULL,
  `house_sqft` int(11) DEFAULT NULL,
  `heavy_woods` tinyint(1) NOT NULL DEFAULT 0, # more mosquito spray and Bifen
  `heavy_landscaping` tinyint(1) NOT NULL DEFAULT 0, # about 20 percent more mosquito spray
  `near_water` tinyint(1) NOT NULL DEFAULT 0, # noted on record and Bifen
  `latitude` decimal(9,6) DEFAULT NULL, # routing
  `longitude` decimal(9,6) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  FOREIGN KEY (`customer_id`) REFERENCES `customers` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

# Services and products

# Each kind of service, new services are new rows
# size_basis is lot for mosquito, house for spider and wasp, or none
CREATE TABLE `treatment_types` (
  `type_id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `name` varchar(50) NOT NULL UNIQUE,
  `interval_days` int(11) DEFAULT NULL, # days it lasts, empty means no auto reschedule
  `size_basis` enum('lot','house','none') NOT NULL DEFAULT 'none',
  `outdoor` tinyint(1) NOT NULL DEFAULT 1, # outdoor services stop for rain
  `default_product_id` int(11) DEFAULT NULL, # product the visit form starts with
  `active` tinyint(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

# Services each property is signed up for
CREATE TABLE `property_services` (
  `property_service_id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `property_id` int(11) NOT NULL,
  `type_id` int(11) NOT NULL,
  `auto_reschedule` tinyint(1) NOT NULL DEFAULT 1, # most customers opt in
  `active` tinyint(1) NOT NULL DEFAULT 1,
  # unique key stops the same service being added twice
  UNIQUE KEY (`property_id`, `type_id`),
  FOREIGN KEY (`property_id`) REFERENCES `properties` (`property_id`),
  FOREIGN KEY (`type_id`) REFERENCES `treatment_types` (`type_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

# Chemicals and baits, amounts are in the product's unit
CREATE TABLE `products` (
  `product_id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `name` varchar(100) NOT NULL,
  `epa_reg_number` varchar(30) DEFAULT NULL,
  `unit` varchar(10) NOT NULL DEFAULT 'oz',
  `mix_rate` decimal(6,3) DEFAULT NULL, # concentrate per gallon, empty for bait
  `quantity_on_hand` decimal(10,2) NOT NULL DEFAULT 0,
  `reorder_level` decimal(10,2) NOT NULL DEFAULT 0,
  `active` tinyint(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

# Recommended amounts for each service and size
# Used for properties with no history, and for how far off a visit can be
CREATE TABLE `recommended_amounts` (
  `recommended_id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `type_id` int(11) NOT NULL,
  `size_class` enum('small','medium','medium_large','large','any') NOT NULL,
  `min_amount` decimal(6,2) NOT NULL,
  `max_amount` decimal(6,2) NOT NULL,
  `warn_gallons` decimal(6,2) DEFAULT NULL, # flag when this many gallons off
  `warn_percent` decimal(5,2) DEFAULT NULL, # or this percent off
  UNIQUE KEY (`type_id`, `size_class`),
  FOREIGN KEY (`type_id`) REFERENCES `treatment_types` (`type_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

# The work

# One visit to one property
# Date, times, applicators, and weather are entered once for all its services
CREATE TABLE `jobs` (
  `job_id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `property_id` int(11) NOT NULL,
  `employee_id` int(11) DEFAULT NULL, # lead applicator, empty until assigned
  `helper_employee_id` int(11) DEFAULT NULL, # second applicator when two work together
  `scheduled_date` date NOT NULL,
  `route_order` int(11) DEFAULT NULL, # stop number for the day
  `status` enum('scheduled','completed','skipped') NOT NULL DEFAULT 'scheduled',
  `start_time` datetime DEFAULT NULL, # required on the record
  `end_time` datetime DEFAULT NULL, # required on the record
  `temperature_f` decimal(5,1) DEFAULT NULL,
  `wind_mph` decimal(5,1) DEFAULT NULL,
  `conditions` varchar(50) DEFAULT NULL, # sunny, cloudy, and so on
  `notes` text DEFAULT NULL,
  FOREIGN KEY (`property_id`) REFERENCES `properties` (`property_id`),
  FOREIGN KEY (`employee_id`) REFERENCES `employees` (`employee_id`),
  FOREIGN KEY (`helper_employee_id`) REFERENCES `employees` (`employee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

# Each service done on a visit
# Gallons are for the whole tank and rounded up to the half gallon
# The expected amount and flag are saved with the visit
CREATE TABLE `job_services` (
  `job_service_id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `job_id` int(11) NOT NULL,
  `type_id` int(11) NOT NULL,
  `gallons_applied` decimal(6,1) DEFAULT NULL,
  `expected_gallons` decimal(6,1) DEFAULT NULL,
  `amount_flag` enum('ok','overspray','ineffective') DEFAULT NULL,
  `notes` text DEFAULT NULL,
  UNIQUE KEY (`job_id`, `type_id`),
  # on delete cascade removes these rows when the parent row is deleted
  FOREIGN KEY (`job_id`) REFERENCES `jobs` (`job_id`) ON DELETE CASCADE,
  FOREIGN KEY (`type_id`) REFERENCES `treatment_types` (`type_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

# Each product used for a service
# Saved so the record stays right if a mix rate changes later
CREATE TABLE `service_products` (
  `service_product_id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `job_service_id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `amount_used` decimal(8,2) NOT NULL,
  FOREIGN KEY (`job_service_id`) REFERENCES `job_services` (`job_service_id`) ON DELETE CASCADE,
  FOREIGN KEY (`product_id`) REFERENCES `products` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

# Faster lookups by date, applicator, and property
CREATE INDEX `idx_jobs_date` ON `jobs` (`scheduled_date`);
CREATE INDEX `idx_jobs_employee` ON `jobs` (`employee_id`, `scheduled_date`);
CREATE INDEX `idx_jobs_helper` ON `jobs` (`helper_employee_id`, `scheduled_date`);
CREATE INDEX `idx_jobs_property` ON `jobs` (`property_id`, `status`, `scheduled_date`);

# Predictions, filled in by ml/train_model.py

# The learned gallon models
CREATE TABLE `prediction_models` (
  `type_id` int(11) NOT NULL,
  `feature` varchar(40) NOT NULL, # (intercept) is the starting amount
  `coefficient` decimal(12,5) NOT NULL, # gallons added per unit of the feature
  PRIMARY KEY (`type_id`, `feature`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

# When each model was trained and how accurate it was
CREATE TABLE `prediction_runs` (
  `type_id` int(11) NOT NULL PRIMARY KEY,
  `trained_at` datetime NOT NULL,
  `training_rows` int(11) NOT NULL,
  `avg_error_gal` decimal(6,3) DEFAULT NULL, # model's average error
  `history_error_gal` decimal(6,3) DEFAULT NULL # property history error to compare
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
