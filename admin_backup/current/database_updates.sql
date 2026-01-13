-- Update relief_goods table to add description field if it doesn't exist

-- Check and add description column
SET @sql = 'SELECT COUNT(*) INTO @count FROM INFORMATION_SCHEMA.COLUMNS 
            WHERE TABLE_SCHEMA = DATABASE() 
            AND TABLE_NAME = "relief_goods" 
            AND COLUMN_NAME = "description"';
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(@count = 0, 
    'ALTER TABLE relief_goods ADD COLUMN description TEXT AFTER unit',
    'SELECT "Description column already exists" as message'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Update existing status values if needed (from Available/Low Stock/Out of Stock to the same)
-- This is just to ensure consistency
UPDATE relief_goods SET status = 'Available' WHERE status = 'In Stock' OR status = 'Available';
UPDATE relief_goods SET status = 'Low Stock' WHERE status = 'Low Stock';
UPDATE relief_goods SET status = 'Out of Stock' WHERE status = 'Out of Stock';