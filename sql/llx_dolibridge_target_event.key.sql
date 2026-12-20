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


-- The unique index makes duplicate subscriptions impossible at the database level.
ALTER TABLE llx_dolibridge_target_event ADD UNIQUE INDEX uk_dolibridge_target_event (fk_target, event_type);
-- The cron joins targets through this column, so the lookup needs its own index.
ALTER TABLE llx_dolibridge_target_event ADD INDEX idx_dolibridge_target_event_type (event_type);
