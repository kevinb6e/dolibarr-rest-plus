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

-- Token bucket state per API key hash. tokens accrues continuously at the
-- configured limit per minute, last_refill is the epoch of the last update.
CREATE TABLE llx_restplus_ratelimit (
  rowid integer AUTO_INCREMENT PRIMARY KEY,
  entity integer NOT NULL DEFAULT 1,
  api_key_hash varchar(64) NOT NULL,
  tokens double NOT NULL,
  last_refill integer NOT NULL
) ENGINE=innodb;
