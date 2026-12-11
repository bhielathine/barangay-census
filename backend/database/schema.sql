CREATE DATABASE IF NOT EXISTS barangay_census CHARACTER SET utf8mb4;
USE barangay_census;
CREATE TABLE barangays(id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL UNIQUE);
CREATE TABLE users(id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(60) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL,
 role ENUM('super','secretary','captain','enumerator','resident') NOT NULL, barangay_id INT NULL, full_name VARCHAR(120) NOT NULL,
 must_change TINYINT(1) NOT NULL DEFAULT 0, password_changed_at DATETIME NULL, fails INT NOT NULL DEFAULT 0, locked_until DATETIME NULL,
 deleted_at DATETIME NULL, purged_at DATETIME NULL, FOREIGN KEY(barangay_id) REFERENCES barangays(id));
CREATE TABLE cycles(id INT AUTO_INCREMENT PRIMARY KEY, barangay_id INT NOT NULL, name VARCHAR(80) NOT NULL,
 status ENUM('Draft','Open','Closed','Approved') NOT NULL DEFAULT 'Draft', FOREIGN KEY(barangay_id) REFERENCES barangays(id));
CREATE TABLE households(id INT AUTO_INCREMENT PRIMARY KEY, barangay_id INT NOT NULL, cycle_id INT NULL, name VARCHAR(100) NOT NULL,
 block VARCHAR(10), lot VARCHAR(10), street VARCHAR(100), purok VARCHAR(10),
 created_by INT, created_at DATETIME, updated_by INT, updated_at DATETIME, deleted_by INT, deleted_at DATETIME NULL, purged_at DATETIME NULL,
 FOREIGN KEY(barangay_id) REFERENCES barangays(id));
CREATE TABLE residents(id INT AUTO_INCREMENT PRIMARY KEY, barangay_id INT NOT NULL, household_id INT NOT NULL, user_id INT NULL,
 first_name VARCHAR(60) NOT NULL, last_name VARCHAR(60) NOT NULL, birthdate DATE NOT NULL, sex VARCHAR(10), contact VARCHAR(30),
 pwd TINYINT(1) NOT NULL DEFAULT 0, photo VARCHAR(60) NULL,
 created_by INT, created_at DATETIME, updated_by INT, updated_at DATETIME, deleted_by INT, deleted_at DATETIME NULL, purged_at DATETIME NULL,
 FOREIGN KEY(household_id) REFERENCES households(id));
CREATE TABLE submissions(id INT AUTO_INCREMENT PRIMARY KEY, barangay_id INT NOT NULL, cycle_id INT NOT NULL, enumerator_id INT NOT NULL,
 payload MEDIUMTEXT NOT NULL, status ENUM('draft','submitted','verified','returned') NOT NULL DEFAULT 'draft', note VARCHAR(255) NULL, updated_at DATETIME);
CREATE TABLE requests(id INT AUTO_INCREMENT PRIMARY KEY, barangay_id INT NOT NULL, user_id INT NOT NULL, type VARCHAR(30) NOT NULL,
 details TEXT NOT NULL, status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending', created_at DATETIME);
CREATE TABLE audit(id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NULL, role VARCHAR(20), action VARCHAR(60), detail VARCHAR(255), at DATETIME);
