-- ============================================================
--  MapNotes — Full Database Schema
--  Compatible with MySQL 5.7+ and MariaDB 10.2+
-- ============================================================

CREATE DATABASE IF NOT EXISTS mapnotes
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE mapnotes;

-- Users table
CREATE TABLE IF NOT EXISTS users (
    id            INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    email         VARCHAR(255)    NOT NULL,
    username      VARCHAR(50)     NOT NULL,
    password      VARCHAR(255)    NOT NULL,
    profile_image VARCHAR(500)    DEFAULT NULL,
    date_created  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_email (email),
    UNIQUE KEY uk_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Notes table
CREATE TABLE IF NOT EXISTS notes (
    id          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    user_id     INT UNSIGNED    NOT NULL,
    note_text   TEXT            NOT NULL,
    latitude    DECIMAL(10,7)   NOT NULL,
    longitude   DECIMAL(10,7)   NOT NULL,
    address     VARCHAR(500)    DEFAULT NULL,
    song_url    VARCHAR(2048)   DEFAULT NULL,
    song_title  VARCHAR(255)    DEFAULT NULL,
    song_thumb  VARCHAR(500)    DEFAULT NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_user (user_id),
    INDEX idx_location (latitude, longitude),
    INDEX idx_created (created_at DESC),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Likes table (bonus)
CREATE TABLE IF NOT EXISTS note_likes (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    note_id    INT UNSIGNED NOT NULL,
    user_id    INT UNSIGNED NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_like (note_id, user_id),
    FOREIGN KEY (note_id) REFERENCES notes(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id)  REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
