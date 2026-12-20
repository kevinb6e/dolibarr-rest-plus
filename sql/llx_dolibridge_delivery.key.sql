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


-- One delivery per event and target. The database rejects duplicates, so a
-- retried trigger cannot enqueue the same receiver twice.
ALTER TABLE llx_dolibridge_delivery ADD UNIQUE INDEX uk_dolibridge_delivery_event_target (fk_event, fk_target);
-- The delivery cron scans pending rows due now, so both columns index together.
ALTER TABLE llx_dolibridge_delivery ADD INDEX idx_dolibridge_delivery_status_next (status, next_attempt_at);
ALTER TABLE llx_dolibridge_delivery ADD INDEX idx_dolibridge_delivery_target (fk_target);
