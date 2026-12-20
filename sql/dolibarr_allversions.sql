-- Copyright (C) 2026 Kevin Bataille <kevin.bataille@cyanet.fr>
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program.  If not, see <https://www.gnu.org/licenses/>.

-- One statement per line, like the core migration files.
-- It runs once per version bump, so no statement is idempotent, same as
-- the individual llx_*.sql files it mirrors.
-- Webhook schema from ticket #8, idempotency schema from ticket #7, rate limit from ticket #19.
CREATE TABLE llx_restplus_target (rowid INTEGER AUTO_INCREMENT PRIMARY KEY, entity INTEGER DEFAULT 1 NOT NULL, label VARCHAR(255) NOT NULL, url VARCHAR(255) NOT NULL, secret VARCHAR(128) NOT NULL, active INTEGER DEFAULT 1 NOT NULL, date_creation DATETIME NOT NULL, tms TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=innodb;
CREATE TABLE llx_restplus_target_event (rowid INTEGER AUTO_INCREMENT PRIMARY KEY, fk_target INTEGER NOT NULL, event_type VARCHAR(64) NOT NULL) ENGINE=innodb;
CREATE TABLE llx_restplus_event (event_id VARCHAR(64) NOT NULL PRIMARY KEY, entity INTEGER DEFAULT 1 NOT NULL, type VARCHAR(64) NOT NULL, payload TEXT NOT NULL, date_creation DATETIME NOT NULL) ENGINE=innodb;
CREATE TABLE llx_restplus_delivery (rowid INTEGER AUTO_INCREMENT PRIMARY KEY, fk_event VARCHAR(64) NOT NULL, fk_target INTEGER NOT NULL, status VARCHAR(16) DEFAULT 'pending' NOT NULL, attempts INTEGER DEFAULT 0 NOT NULL, next_attempt_at DATETIME, last_http_code INTEGER, last_error VARCHAR(255), last_attempt_at DATETIME, date_creation DATETIME NOT NULL, tms TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=innodb;
CREATE TABLE llx_restplus_idempotencykey (rowid integer AUTO_INCREMENT PRIMARY KEY, entity integer NOT NULL DEFAULT 1, user_id integer NOT NULL, endpoint varchar(64) NOT NULL, key_hash varchar(64) NOT NULL, request_hash varchar(64) NOT NULL, response_code integer DEFAULT NULL, response_body text, date_creation datetime NOT NULL) ENGINE=innodb;
CREATE TABLE llx_restplus_businessexpense (rowid INTEGER AUTO_INCREMENT PRIMARY KEY, entity INTEGER DEFAULT 1 NOT NULL, label VARCHAR(255) NOT NULL, category VARCHAR(128) NOT NULL DEFAULT '', amount BIGINT NOT NULL DEFAULT 0, date_expense DATETIME NOT NULL, fk_project INTEGER NOT NULL DEFAULT 0, notes TEXT, date_creation DATETIME NOT NULL, date_modification DATETIME NOT NULL, tms TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=innodb;
CREATE TABLE llx_restplus_ratelimit (rowid integer AUTO_INCREMENT PRIMARY KEY, entity integer NOT NULL DEFAULT 1, api_key_hash varchar(64) NOT NULL, tokens double NOT NULL, last_refill integer NOT NULL) ENGINE=innodb;
ALTER TABLE llx_restplus_target ADD INDEX idx_restplus_target_entity (entity);
ALTER TABLE llx_restplus_target_event ADD UNIQUE INDEX uk_restplus_target_event (fk_target, event_type);
ALTER TABLE llx_restplus_target_event ADD INDEX idx_restplus_target_event_type (event_type);
ALTER TABLE llx_restplus_event ADD INDEX idx_restplus_event_type (type);
ALTER TABLE llx_restplus_event ADD INDEX idx_restplus_event_date_creation (date_creation);
ALTER TABLE llx_restplus_delivery ADD UNIQUE INDEX uk_restplus_delivery_event_target (fk_event, fk_target);
ALTER TABLE llx_restplus_delivery ADD INDEX idx_restplus_delivery_status_next (status, next_attempt_at);
ALTER TABLE llx_restplus_delivery ADD INDEX idx_restplus_delivery_target (fk_target);
ALTER TABLE llx_restplus_idempotencykey ADD UNIQUE INDEX uk_restplus_idempotencykey (entity, user_id, endpoint, key_hash);
ALTER TABLE llx_restplus_ratelimit ADD UNIQUE INDEX uk_restplus_ratelimit (entity, api_key_hash);
ALTER TABLE llx_restplus_businessexpense ADD INDEX idx_restplus_businessexpense_entity (entity);
ALTER TABLE llx_restplus_businessexpense ADD INDEX idx_restplus_businessexpense_date (entity, date_expense);
ALTER TABLE llx_restplus_businessexpense ADD INDEX idx_restplus_businessexpense_category (entity, category);
