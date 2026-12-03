CREATE DATABASE IF NOT EXISTS scheduler;
CREATE DATABASE IF NOT EXISTS scheduler_test;
CREATE USER IF NOT EXISTS 'scheduler'@'%' IDENTIFIED BY 'scheduler';
GRANT ALL PRIVILEGES ON scheduler.* TO 'scheduler'@'%';
GRANT ALL PRIVILEGES ON scheduler_test.* TO 'scheduler'@'%';
