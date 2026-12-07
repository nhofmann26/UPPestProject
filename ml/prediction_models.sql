# Gallon prediction models made by ml/train_model.py on 2026-12-04 15:45
# Import into the pestapp database to update the predictions

CREATE TABLE IF NOT EXISTS `prediction_models` (
  `type_id` int(11) NOT NULL,
  `feature` varchar(40) NOT NULL, # (intercept) is the starting amount
  `coefficient` decimal(12,5) NOT NULL, # gallons added per unit of the feature
  PRIMARY KEY (`type_id`, `feature`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `prediction_runs` (
  `type_id` int(11) NOT NULL PRIMARY KEY,
  `trained_at` datetime NOT NULL,
  `training_rows` int(11) NOT NULL,
  `avg_error_gal` decimal(6,3) DEFAULT NULL, # model's average error
  `history_error_gal` decimal(6,3) DEFAULT NULL # property history error to compare
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DELETE FROM `prediction_models`;
DELETE FROM `prediction_runs`;

INSERT INTO `prediction_models` (`type_id`, `feature`, `coefficient`) VALUES
(1, '(intercept)', 1.72081),
(1, 'acres', 3.68729),
(1, 'size_medium', 5.08939),
(1, 'size_medium_large', 7.34782),
(1, 'size_large', 9.85385),
(1, 'heavy_woods', 5.09103),
(1, 'heavy_landscaping', 2.04069),
(1, 'near_water', -0.05695),
(1, 'wind_8_12', 1.48241),
(1, 'wind_12_16', -1.05092),
(1, 'temperature_f', -0.00440),
(1, 'crew_3', 0.38937),
(1, 'crew_4', 0.95085),
(1, 'crew_5', 0.44411);
INSERT INTO `prediction_runs` (`type_id`, `trained_at`, `training_rows`, `avg_error_gal`, `history_error_gal`) VALUES (1, '2026-12-04 15:45:40', 4868, 0.971, 1.079);

INSERT INTO `prediction_models` (`type_id`, `feature`, `coefficient`) VALUES
(2, '(intercept)', -0.23722),
(2, 'house_1000_sqft', 1.19781),
(2, 'size_medium', 2.70995),
(2, 'size_large', 4.71902),
(2, 'wind_over_12', 1.45346),
(2, 'temperature_f', 0.00131),
(2, 'crew_3', -0.02338),
(2, 'crew_4', 0.43611),
(2, 'crew_5', 0.15805);
INSERT INTO `prediction_runs` (`type_id`, `trained_at`, `training_rows`, `avg_error_gal`, `history_error_gal`) VALUES (2, '2026-12-04 15:45:40', 1739, 0.468, 0.534);

INSERT INTO `prediction_models` (`type_id`, `feature`, `coefficient`) VALUES
(3, '(intercept)', -0.24845),
(3, 'house_1000_sqft', 1.21455),
(3, 'size_medium', 2.67882),
(3, 'size_large', 4.57073),
(3, 'wind_over_12', 1.50735),
(3, 'temperature_f', 0.00150),
(3, 'crew_3', -0.08733),
(3, 'crew_4', 0.31825),
(3, 'crew_5', 0.12463);
INSERT INTO `prediction_runs` (`type_id`, `trained_at`, `training_rows`, `avg_error_gal`, `history_error_gal`) VALUES (3, '2026-12-04 15:45:40', 1617, 0.42, 0.505);

INSERT INTO `prediction_models` (`type_id`, `feature`, `coefficient`) VALUES
(4, '(intercept)', 3.03288),
(4, 'house_1000_sqft', -0.10296),
(4, 'temperature_f', 0.00258),
(4, 'crew_3', -0.03196),
(4, 'crew_4', 0.26994),
(4, 'crew_5', 0.18114);
INSERT INTO `prediction_runs` (`type_id`, `trained_at`, `training_rows`, `avg_error_gal`, `history_error_gal`) VALUES (4, '2026-12-04 15:45:40', 633, 0.704, 0.184);

INSERT INTO `prediction_models` (`type_id`, `feature`, `coefficient`) VALUES
(5, '(intercept)', 1.05058),
(5, 'house_1000_sqft', 0.13318),
(5, 'temperature_f', -0.00009),
(5, 'crew_3', 0.00126),
(5, 'crew_4', 0.07831),
(5, 'crew_5', 0.00890);
INSERT INTO `prediction_runs` (`type_id`, `trained_at`, `training_rows`, `avg_error_gal`, `history_error_gal`) VALUES (5, '2026-12-04 15:45:40', 2907, 0.119, 0.073);

INSERT INTO `prediction_models` (`type_id`, `feature`, `coefficient`) VALUES
(6, '(intercept)', 1.71969),
(6, 'house_1000_sqft', 0.05221),
(6, 'temperature_f', -0.00507),
(6, 'crew_3', -0.02713),
(6, 'crew_4', 0.07133),
(6, 'crew_5', 0.11693);
INSERT INTO `prediction_runs` (`type_id`, `trained_at`, `training_rows`, `avg_error_gal`, `history_error_gal`) VALUES (6, '2026-12-04 15:45:40', 191, 0.334, 0.276);
