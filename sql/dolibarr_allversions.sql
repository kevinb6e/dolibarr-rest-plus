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
-- The table ships before the first release, so early development builds
-- create it here when the module version is bumped.
CREATE TABLE IF NOT EXISTS llx_dolibridge_idempotencykey (rowid integer AUTO_INCREMENT PRIMARY KEY, entity integer NOT NULL DEFAULT 1, user_id integer NOT NULL, endpoint varchar(128) NOT NULL, key_hash varchar(64) NOT NULL, request_hash varchar(64) NOT NULL, response_code integer DEFAULT NULL, response_body text, date_creation datetime NOT NULL) ENGINE=innodb;
ALTER TABLE llx_dolibridge_idempotencykey ADD UNIQUE INDEX uk_dolibridge_idempotencykey (entity, user_id, endpoint, key_hash);
