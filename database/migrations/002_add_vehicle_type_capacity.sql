USE movio;

START TRANSACTION;

-- Add the capacity columns without requiring values for existing vehicle types.
ALTER TABLE vehicle_types
    ADD COLUMN max_weight_kg DECIMAL(10, 3) NULL AFTER type_name,
    ADD COLUMN max_vol_m3 DECIMAL(10, 3) NULL AFTER max_weight_kg;

-- Fill the standard Movio demonstration types from the requested default values.
UPDATE vehicle_types
SET max_weight_kg = 45.000,
    max_vol_m3 = 0.250
WHERE LOWER(type_name) = 'bike';

UPDATE vehicle_types
SET max_weight_kg = 30.000,
    max_vol_m3 = 0.180
WHERE LOWER(type_name) = 'moto';

UPDATE vehicle_types
SET max_weight_kg = 650.000,
    max_vol_m3 = 3.300
WHERE LOWER(type_name) = 'van';

UPDATE vehicle_types
SET max_weight_kg = 3500.000,
    max_vol_m3 = 20.000
WHERE LOWER(type_name) = 'truck';

-- Preserve capacity values for any additional or custom vehicle types:
-- derive a conservative value from existing vehicles of that type.
UPDATE vehicle_types AS vehicle_type
LEFT JOIN (
    SELECT type_id,
           MIN(max_weight_kg) AS max_weight_kg,
           MIN(max_vol_m3) AS max_vol_m3
    FROM vehicles
    GROUP BY type_id
) AS existing_vehicle ON existing_vehicle.type_id = vehicle_type.type_id
SET vehicle_type.max_weight_kg = COALESCE(vehicle_type.max_weight_kg, existing_vehicle.max_weight_kg, 0.000),
    vehicle_type.max_vol_m3 = COALESCE(vehicle_type.max_vol_m3, existing_vehicle.max_vol_m3, 0.000);

-- Apply non-null and non-negative constraints only after every row is populated.
ALTER TABLE vehicle_types
    MODIFY COLUMN max_weight_kg DECIMAL(10, 3) NOT NULL,
    MODIFY COLUMN max_vol_m3 DECIMAL(10, 3) NOT NULL,
    ADD CONSTRAINT chk_vehicle_types_max_weight CHECK (max_weight_kg >= 0),
    ADD CONSTRAINT chk_vehicle_types_max_volume CHECK (max_vol_m3 >= 0);

COMMIT;
