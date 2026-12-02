-- Test database used by `php artisan test` (see phpunit.xml).
-- Runs only when the MySQL volume is created for the first time.
CREATE DATABASE IF NOT EXISTS `delivery_testing` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON `delivery_testing`.* TO 'delivery'@'%';
FLUSH PRIVILEGES;
