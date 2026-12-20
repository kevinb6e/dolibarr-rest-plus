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

-- Module-owned simple business expenses. Amount is stored in minor units
-- (integer cents) so no money value is ever kept as a float. ADR 0008.
CREATE TABLE llx_restplus_businessexpense(
	rowid INTEGER AUTO_INCREMENT PRIMARY KEY,
	entity INTEGER DEFAULT 1 NOT NULL,
	label VARCHAR(255) NOT NULL,
	category VARCHAR(128) NOT NULL DEFAULT '',
	amount BIGINT NOT NULL DEFAULT 0,
	date_expense DATETIME NOT NULL,
	fk_project INTEGER NOT NULL DEFAULT 0,
	notes TEXT,
	date_creation DATETIME NOT NULL,
	date_modification DATETIME NOT NULL,
	tms TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
