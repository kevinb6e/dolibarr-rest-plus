<?php
/* Copyright (C) 2026		Kevin Bataille		<kevin.bataille@cyanet.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

require_once __DIR__.'/webhookenqueue.class.php';

/**
 * Admin side helper for the Restplus module.
 *
 * Holds the target CRUD, subscription and delivery log queries so the admin
 * pages stay thin, plus the pure validation helpers the pages share. Pure
 * methods stay free of Dolibarr dependencies so the unit suite runs without
 * an install. Database methods need a real $db and are covered by the admin
 * pages on a live instance.
 */
class RestplusTargetAdmin
{
	/**
	 * @var DoliDB|null Database handler, null in the unit suite
	 */
	protected $db;

	/**
	 * Constructor.
	 *
	 * @param DoliDB|null $db Database handler, null when only pure methods are used
	 */
	public function __construct($db = null)
	{
		$this->db = $db;
	}

	/**
	 * Generate a new target secret.
	 *
	 * @return string 64 lowercase hex chars, 32 random bytes
	 */
	public function generateSecret(): string
	{
		return bin2hex(random_bytes(32));
	}

	/**
	 * Mask a secret for display in lists.
	 *
	 * @param string $secret Stored secret
	 * @return string Fixed length mask, empty string for an empty secret
	 */
	public function maskSecret(string $secret): string
	{
		// A fixed length mask leaks neither the secret chars nor its length.
		return $secret === '' ? '' : str_repeat('*', 12);
	}

	/**
	 * Tell whether a target URL is deliverable.
	 *
	 * Plain http stays allowed on purpose: local receivers without TLS are a
	 * documented use case. https remains the recommendation in the docs.
	 *
	 * @param string $url Candidate URL
	 * @return bool True for http and https URLs with a host, 255 chars max
	 */
	public function isValidTargetUrl(string $url): bool
	{
		// The url column is VARCHAR(255). A longer URL would truncate silently.
		if (strlen($url) > 255) {
			return false;
		}
		if ($url === '') {
			return false;
		}
		$parts = parse_url($url);
		if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
			return false;
		}
		if (!in_array(strtolower($parts['scheme']), array('http', 'https'), true)) {
			return false;
		}
		// A host with spaces or quotes would break the delivery request line.
		return (bool) preg_match('/^[a-z0-9.\-:\[\]]+$/i', $parts['host']);
	}

	/**
	 * Validate a target label.
	 *
	 * @param string $label Candidate label
	 * @return string|null Null when valid, a translation key otherwise
	 */
	public function validateLabel(string $label): ?string
	{
		if (trim($label) === '') {
			return 'ErrorFieldRequired';
		}
		if (strlen($label) > 255) {
			return 'ErrorLabelTooLong';
		}
		return null;
	}

	/**
	 * List the subscribable event types.
	 *
	 * @return array<string> The trigger-derived event types
	 */
	public function eventTypes(): array
	{
		return array_values(array_unique(array_merge(
			RestplusWebhookEnqueue::TRIGGER_EVENT_MAP,
			RestplusWebhookEnqueue::API_EVENT_TYPES,
			RestplusWebhookEnqueue::CREDITNOTE_EVENT_TYPES
		)));
	}

	/**
	 * Group the event types by resource for the subscription checkboxes.
	 *
	 * @return array<string,array<string>> Map of resource name to event types
	 */
	public function eventTypesGroupedByResource(): array
	{
		// Groups are created from the event types themselves. A hardcoded
		// list silently drops every type of a newly mapped resource.
		$groups = array();
		foreach ($this->eventTypes() as $eventType) {
			// A dot-less type lands in "other" instead of crashing on a false key.
			$resource = strstr($eventType, '.', true) ?: 'other';
			if (!isset($groups[$resource])) {
				$groups[$resource] = array();
			}
			$groups[$resource][] = $eventType;
		}
		return $groups;
	}

	/**
	 * Keep only known event types from posted checkbox values.
	 *
	 * @param array<string> $candidates Raw posted values
	 * @return array<string> Known event types, deduplicated, order preserved
	 */
	public function filterValidEventTypes(array $candidates): array
	{
		$known = $this->eventTypes();
		$filtered = array();
		foreach ($candidates as $candidate) {
			$candidate = (string) $candidate;
			if (in_array($candidate, $known, true) && !in_array($candidate, $filtered, true)) {
				$filtered[] = $candidate;
			}
		}
		return $filtered;
	}

	/**
	 * Tell whether a delivery status can be replayed from the admin UI.
	 *
	 * @param string $status Delivery status
	 * @return bool True for failed only
	 */
	public function isReplayableStatus(string $status): bool
	{
		return $status === RestplusWebhookEnqueue::STATUS_FAILED;
	}

	/**
	 * Sanitize a status filter coming from the request.
	 *
	 * @param string $status Raw filter value
	 * @return string|null A known status, null when absent or unknown
	 */
	public function sanitizeStatusFilter(string $status): ?string
	{
		$known = array(
			RestplusWebhookEnqueue::STATUS_PENDING,
			RestplusWebhookEnqueue::STATUS_SENT,
			RestplusWebhookEnqueue::STATUS_FAILED,
		);
		return in_array($status, $known, true) ? $status : null;
	}

	/**
	 * Sanitize an event type filter coming from the request.
	 *
	 * @param string $eventType Raw filter value
	 * @return string|null A known event type, null when absent or unknown
	 */
	public function sanitizeEventTypeFilter(string $eventType): ?string
	{
		return in_array($eventType, $this->eventTypes(), true) ? $eventType : null;
	}

	/**
	 * List targets of an entity with their subscription count.
	 *
	 * @param int $entity Entity to scope the list
	 * @return array<object> Rows with target columns plus nb_events
	 */
	public function listTargets(int $entity): array
	{
		$sql = 'SELECT t.rowid, t.label, t.url, t.secret, t.active, t.date_creation,';
		$sql .= ' COUNT(te.rowid) as nb_events';
		$sql .= ' FROM '.$this->db->prefix().'restplus_target t';
		$sql .= ' LEFT JOIN '.$this->db->prefix().'restplus_target_event te ON te.fk_target = t.rowid';
		$sql .= ' WHERE t.entity = '.((int) $entity);
		$sql .= ' GROUP BY t.rowid, t.label, t.url, t.secret, t.active, t.date_creation';
		$sql .= ' ORDER BY t.rowid DESC';

		return $this->fetchAll($sql);
	}

	/**
	 * Fetch one target scoped to an entity.
	 *
	 * @param int $rowid Target id
	 * @param int $entity Entity owning the target
	 * @return object|null The target row, null when not found
	 */
	public function fetchTarget(int $rowid, int $entity): ?object
	{
		$sql = 'SELECT rowid, label, url, secret, active, date_creation';
		$sql .= ' FROM '.$this->db->prefix().'restplus_target';
		$sql .= ' WHERE rowid = '.((int) $rowid).' AND entity = '.((int) $entity);

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Failed to read webhook target: '.$this->db->lasterror());
		}
		$obj = $this->db->fetch_object($resql);
		return $obj ?: null;
	}

	/**
	 * Insert a target.
	 *
	 * @param int $entity Entity owning the target
	 * @param string $label Human label
	 * @param string $url Delivery URL
	 * @param string $secret HMAC secret
	 * @param bool $active Whether the target receives events
	 * @return int The new rowid
	 */
	public function createTarget(int $entity, string $label, string $url, string $secret, bool $active): int
	{
		$sql = 'INSERT INTO '.$this->db->prefix().'restplus_target';
		$sql .= ' (entity, label, url, secret, active, date_creation)';
		$sql .= ' VALUES ('.((int) $entity).", '".$this->db->escape($label)."', '".$this->db->escape($url)."'";
		$sql .= ", '".$this->db->escape($secret)."', ".($active ? 1 : 0).", '".$this->db->idate(dol_now())."')";

		if (!$this->db->query($sql)) {
			throw new RuntimeException('Failed to create webhook target: '.$this->db->lasterror());
		}
		return (int) $this->db->last_insert_id($this->db->prefix().'restplus_target');
	}

	/**
	 * Update a target. The secret changes only when a new one is provided.
	 *
	 * @param int $rowid Target id
	 * @param int $entity Entity owning the target
	 * @param string $label Human label
	 * @param string $url Delivery URL
	 * @param bool $active Whether the target receives events
	 * @param string|null $secret New secret, null keeps the stored one
	 * @return bool True when a row was updated, false when no row matched
	 */
	public function updateTarget(int $rowid, int $entity, string $label, string $url, bool $active, ?string $secret = null): bool
	{
		$sql = 'UPDATE '.$this->db->prefix().'restplus_target SET';
		$sql .= " label = '".$this->db->escape($label)."', url = '".$this->db->escape($url)."'";
		$sql .= ', active = '.($active ? 1 : 0);
		if ($secret !== null) {
			$sql .= ", secret = '".$this->db->escape($secret)."'";
		}
		$sql .= ' WHERE rowid = '.((int) $rowid).' AND entity = '.((int) $entity);

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Failed to update webhook target: '.$this->db->lasterror());
		}
		// Zero rows means the target is missing or owned by another entity.
		return $this->db->affected_rows($resql) > 0;
	}

	/**
	 * Replace the secret of a target with a freshly generated one.
	 *
	 * @param int $rowid Target id
	 * @param int $entity Entity owning the target
	 * @return string|null The new secret, null when no row matched
	 */
	public function regenerateSecret(int $rowid, int $entity): ?string
	{
		// Receivers verify signatures with the stored secret, so rotation must
		// produce a value no one has seen before.
		$secret = $this->generateSecret();

		$sql = 'UPDATE '.$this->db->prefix().'restplus_target';
		$sql .= " SET secret = '".$this->db->escape($secret)."'";
		$sql .= ' WHERE rowid = '.((int) $rowid).' AND entity = '.((int) $entity);

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Failed to regenerate target secret: '.$this->db->lasterror());
		}
		// Handing out a secret that no row stored would lock the receiver out.
		if ($this->db->affected_rows($resql) === 0) {
			return null;
		}
		return $secret;
	}

	/**
	 * Delete a target, its subscription rows and its delivery rows.
	 *
	 * A delivery without its target can never be sent, so the rows go with
	 * the target instead of lingering as orphans no cron would ever read.
	 *
	 * @param int $rowid Target id
	 * @param int $entity Entity owning the target
	 * @return bool True when the target was deleted, false when not found in the entity
	 */
	public function deleteTarget(int $rowid, int $entity): bool
	{
		// The subscription table has no entity column, so this fetch is the
		// only guard against deleting another entity's subscriptions.
		if ($this->fetchTarget($rowid, $entity) === null) {
			return false;
		}

		$this->db->begin();

		$sql = 'DELETE FROM '.$this->db->prefix().'restplus_target_event';
		$sql .= ' WHERE fk_target = '.((int) $rowid);
		if (!$this->db->query($sql)) {
			$this->db->rollback();
			throw new RuntimeException('Failed to delete target subscriptions: '.$this->db->lasterror());
		}

		$sql = 'DELETE FROM '.$this->db->prefix().'restplus_delivery';
		$sql .= ' WHERE fk_target = '.((int) $rowid);
		if (!$this->db->query($sql)) {
			$this->db->rollback();
			throw new RuntimeException('Failed to delete target deliveries: '.$this->db->lasterror());
		}

		$sql = 'DELETE FROM '.$this->db->prefix().'restplus_target';
		$sql .= ' WHERE rowid = '.((int) $rowid).' AND entity = '.((int) $entity);
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->db->rollback();
			throw new RuntimeException('Failed to delete webhook target: '.$this->db->lasterror());
		}
		if ($this->db->affected_rows($resql) === 0) {
			$this->db->rollback();
			return false;
		}

		$this->db->commit();
		return true;
	}

	/**
	 * Read the subscribed event types of a target.
	 *
	 * @param int $targetId Target id
	 * @return array<string> Event types
	 */
	public function getSubscribedEventTypes(int $targetId): array
	{
		$sql = 'SELECT event_type FROM '.$this->db->prefix().'restplus_target_event';
		$sql .= ' WHERE fk_target = '.((int) $targetId).' ORDER BY event_type';

		$types = array();
		foreach ($this->fetchAll($sql) as $row) {
			$types[] = $row->event_type;
		}
		return $types;
	}

	/**
	 * Replace the subscriptions of a target with the given event types.
	 *
	 * @param int $targetId Target id
	 * @param array<string> $eventTypes Candidate event types, filtered internally
	 * @return void
	 */
	public function saveSubscriptions(int $targetId, array $eventTypes): void
	{
		$valid = $this->filterValidEventTypes($eventTypes);

		$this->db->begin();

		$sql = 'DELETE FROM '.$this->db->prefix().'restplus_target_event';
		$sql .= ' WHERE fk_target = '.((int) $targetId);
		if (!$this->db->query($sql)) {
			$this->db->rollback();
			throw new RuntimeException('Failed to clear target subscriptions: '.$this->db->lasterror());
		}

		foreach ($valid as $eventType) {
			$sql = 'INSERT INTO '.$this->db->prefix().'restplus_target_event (fk_target, event_type)';
			$sql .= " VALUES (".((int) $targetId).", '".$this->db->escape($eventType)."')";
			if (!$this->db->query($sql)) {
				$this->db->rollback();
				throw new RuntimeException('Failed to save target subscription: '.$this->db->lasterror());
			}
		}

		$this->db->commit();
	}

	/**
	 * List recent deliveries with event and target context, newest first.
	 *
	 * @param int $entity Entity to scope the list
	 * @param int|null $targetId Optional target filter
	 * @param string|null $status Optional status filter
	 * @param string|null $eventType Optional event type filter
	 * @param int $limit Max rows
	 * @param int $offset Rows to skip for pagination
	 * @return array<object> Delivery rows joined with event type and target label
	 */
	public function listDeliveries(int $entity, ?int $targetId = null, ?string $status = null, ?string $eventType = null, int $limit = 100, int $offset = 0): array
	{
		$sql = 'SELECT d.rowid, d.fk_event, d.fk_target, d.status, d.attempts,';
		$sql .= ' d.next_attempt_at, d.last_http_code, d.last_error, d.last_attempt_at, d.date_creation,';
		$sql .= ' COALESCE(e.type, d.fk_event) as event_type, t.label as target_label';
		$sql .= ' FROM '.$this->db->prefix().'restplus_delivery d';
		// A purged event must not hide its deliveries, the log keeps them listed.
		$sql .= ' LEFT JOIN '.$this->db->prefix().'restplus_event e ON e.event_id = d.fk_event';
		$sql .= ' LEFT JOIN '.$this->db->prefix().'restplus_target t ON t.rowid = d.fk_target';
		$sql .= ' WHERE (e.entity = '.((int) $entity).' OR e.event_id IS NULL)';
		if ($targetId !== null) {
			$sql .= ' AND d.fk_target = '.((int) $targetId);
		}
		if ($status !== null) {
			$sql .= " AND d.status = '".$this->db->escape($status)."'";
		}
		if ($eventType !== null) {
			$sql .= " AND e.type = '".$this->db->escape($eventType)."'";
		}
		$sql .= ' ORDER BY d.date_creation DESC, d.rowid DESC';
		$sql .= ' LIMIT '.((int) $offset).', '.((int) $limit);

		return $this->fetchAll($sql);
	}

	/**
	 * Re-queue a failed delivery for the delivery cron.
	 *
	 * The stored payload is resent with a fresh signature timestamp, so the
	 * event id stays stable and receivers can deduplicate. Last attempt
	 * fields are cleared because a new attempt cycle starts.
	 *
	 * @param int $rowid Delivery id
	 * @param int $entity Entity owning the delivery
	 * @return bool True when a failed delivery was re-queued
	 */
	public function replayDelivery(int $rowid, int $entity): bool
	{
		// EXISTS instead of UPDATE with JOIN keeps the statement portable to PostgreSQL.
		$sql = 'UPDATE '.$this->db->prefix().'restplus_delivery';
		$sql .= " SET status = '".$this->db->escape(RestplusWebhookEnqueue::STATUS_PENDING)."'";
		$sql .= ', attempts = 0, next_attempt_at = \''.$this->db->idate(dol_now()).'\'';
		$sql .= ', last_http_code = NULL, last_error = NULL, last_attempt_at = NULL';
		$sql .= ' WHERE rowid = '.((int) $rowid);
		$sql .= " AND status = '".$this->db->escape(RestplusWebhookEnqueue::STATUS_FAILED)."'";
		$sql .= ' AND EXISTS (SELECT 1 FROM '.$this->db->prefix().'restplus_event e';
		$sql .= ' WHERE e.event_id = '.$this->db->prefix().'restplus_delivery.fk_event';
		$sql .= ' AND e.entity = '.((int) $entity).')';

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Failed to replay delivery: '.$this->db->lasterror());
		}
		return $this->db->affected_rows($resql) > 0;
	}

	/**
	 * Run a select query and return all rows.
	 *
	 * @param string $sql SQL query
	 * @return array<object> Fetched rows
	 */
	private function fetchAll(string $sql): array
	{
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Failed to read restplus data: '.$this->db->lasterror());
		}
		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[] = $obj;
		}
		return $rows;
	}
}
