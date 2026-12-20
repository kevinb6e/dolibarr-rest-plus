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

-- The unique index is the idempotency decision itself. Concurrent claims
-- collapse here, so no application level lock is needed. endpoint stays at
-- 64 characters so the index fits the 767 byte InnoDB key limit.
ALTER TABLE llx_restplus_idempotencykey ADD UNIQUE INDEX uk_restplus_idempotencykey (entity, user_id, endpoint, key_hash);
