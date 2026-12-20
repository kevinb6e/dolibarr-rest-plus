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
-- along with this program. If not, see https://www.gnu.org/licenses/.


CREATE TABLE llx_dolibridge_delivery(
	rowid INTEGER AUTO_INCREMENT PRIMARY KEY,
	fk_event VARCHAR(64) NOT NULL,
	fk_target INTEGER NOT NULL,
	status VARCHAR(16) DEFAULT 'pending' NOT NULL,
	attempts INTEGER DEFAULT 0 NOT NULL,
	next_attempt_at DATETIME,
	last_http_code INTEGER,
	last_error VARCHAR(255),
	last_attempt_at DATETIME,
	date_creation DATETIME NOT NULL,
	tms TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
