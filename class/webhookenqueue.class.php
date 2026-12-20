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

require_once __DIR__.'/serializer.class.php';
require_once __DIR__.'/creditnote.class.php';
require_once __DIR__.'/paymentallocations.class.php';

/**
 * Webhook event enqueue helper for the Restplus module.
 *
 * Triggers run inside the business object transaction, so this helper only
 * inserts queue rows and never performs HTTP. The delivery cron reads the
 * queue later, outside any transaction. Pure methods stay free of Dolibarr
 * dependencies so the unit suite runs without an install.
 */
class RestplusWebhookEnqueue
{
	public const EVENT_INVOICE_CREATED = 'invoice.created';
	public const EVENT_INVOICE_UPDATED = 'invoice.updated';
	public const EVENT_INVOICE_DELETED = 'invoice.deleted';
	public const EVENT_INVOICE_VALIDATED = 'invoice.validated';
	public const EVENT_INVOICE_UNVALIDATED = 'invoice.unvalidated';
	public const EVENT_INVOICE_CANCELLED = 'invoice.cancelled';
	public const EVENT_INVOICE_PAID = 'invoice.paid';
	public const EVENT_INVOICE_UNPAID = 'invoice.unpaid';
	public const EVENT_CREDITNOTE_CREATED = 'creditnote.created';
	public const EVENT_CREDITNOTE_UPDATED = 'creditnote.updated';
	public const EVENT_CREDITNOTE_DELETED = 'creditnote.deleted';
	public const EVENT_CREDITNOTE_VALIDATED = 'creditnote.validated';
	public const EVENT_CREDITNOTE_UNVALIDATED = 'creditnote.unvalidated';
	public const EVENT_CREDITNOTE_CANCELLED = 'creditnote.cancelled';
	public const EVENT_CREDITNOTE_PAID = 'creditnote.paid';
	public const EVENT_CREDITNOTE_UNPAID = 'creditnote.unpaid';
	public const EVENT_CREDITNOTE_SENT = 'creditnote.sent';
	public const EVENT_THIRDPARTY_CREATED = 'thirdparty.created';
	public const EVENT_THIRDPARTY_UPDATED = 'thirdparty.updated';
	public const EVENT_THIRDPARTY_DELETED = 'thirdparty.deleted';
	public const EVENT_THIRDPARTY_LINKED = 'thirdparty.linked';
	public const EVENT_THIRDPARTY_UNLINKED = 'thirdparty.unlinked';
	public const EVENT_CONTACT_CREATED = 'contact.created';
	public const EVENT_CONTACT_UPDATED = 'contact.updated';
	public const EVENT_CONTACT_DELETED = 'contact.deleted';
	public const EVENT_CONTACT_STATUS_CHANGED = 'contact.status-changed';
	public const EVENT_RECURRINGINVOICE_CREATED = 'recurringinvoice.created';
	public const EVENT_RECURRINGINVOICE_UPDATED = 'recurringinvoice.updated';
	public const EVENT_RECURRINGINVOICE_DELETED = 'recurringinvoice.deleted';
	public const EVENT_ORDER_CREATED = 'order.created';
	public const EVENT_ORDER_UPDATED = 'order.updated';
	public const EVENT_ORDER_DELETED = 'order.deleted';
	public const EVENT_ORDER_VALIDATED = 'order.validated';
	public const EVENT_ORDER_UNVALIDATED = 'order.unvalidated';
	public const EVENT_ORDER_REOPENED = 'order.reopened';
	public const EVENT_ORDER_CLOSED = 'order.closed';
	public const EVENT_ORDER_CANCELLED = 'order.cancelled';
	public const EVENT_ORDER_BILLED = 'order.billed';
	public const EVENT_PROPOSAL_CREATED = 'proposal.created';
	public const EVENT_PROPOSAL_UPDATED = 'proposal.updated';
	public const EVENT_PROPOSAL_DELETED = 'proposal.deleted';
	public const EVENT_PROPOSAL_VALIDATED = 'proposal.validated';
	public const EVENT_PROPOSAL_CLOSED = 'proposal.closed';
	public const EVENT_PROPOSAL_SENT = 'proposal.sent';
	public const EVENT_PROPOSAL_CONVERTED = 'proposal.converted';
	public const EVENT_PAYMENT_CREATED = 'payment.created';
	public const EVENT_PAYMENT_UPDATED = 'payment.updated';
	public const EVENT_PAYMENT_DELETED = 'payment.deleted';
	public const EVENT_PAYMENT_SENT = 'payment.sent';
	public const EVENT_PRODUCT_CREATED = 'product.created';
	public const EVENT_PRODUCT_UPDATED = 'product.updated';
	public const EVENT_PRODUCT_DELETED = 'product.deleted';
	public const EVENT_EXPENSE_CREATED = 'expense.created';
	public const EVENT_EXPENSE_UPDATED = 'expense.updated';
	public const EVENT_EXPENSE_DELETED = 'expense.deleted';
	public const EVENT_EXPENSE_VALIDATED = 'expense.validated';
	public const EVENT_EXPENSE_APPROVED = 'expense.approved';
	public const EVENT_EXPENSE_PAID = 'expense.paid';
	public const EVENT_INVOICE_SENT = 'invoice.sent';
	public const EVENT_BUSINESS_EXPENSE_CREATED = 'businessexpense.created';
	public const EVENT_BUSINESS_EXPENSE_UPDATED = 'businessexpense.updated';
	public const EVENT_BUSINESS_EXPENSE_DELETED = 'businessexpense.deleted';
	public const EVENT_BANKLINE_UPDATED = 'bankline.updated';
	public const EVENT_BANKLINE_DELETED = 'bankline.deleted';

	/**
	 * @var string Test event sent by the admin ping button, not trigger-derived
	 */
	public const EVENT_PING = 'ping';

	public const STATUS_PENDING = 'pending';
	public const STATUS_SENT = 'sent';
	public const STATUS_FAILED = 'failed';

	/**
	 * @var array<string,string> Map of Dolibarr trigger code to dot notation event type
	 */
	public const TRIGGER_EVENT_MAP = [
		'BILL_CREATE' => self::EVENT_INVOICE_CREATED,
		'BILL_MODIFY' => self::EVENT_INVOICE_UPDATED,
		'BILL_DELETE' => self::EVENT_INVOICE_DELETED,
		'BILL_VALIDATE' => self::EVENT_INVOICE_VALIDATED,
		'BILL_UNVALIDATE' => self::EVENT_INVOICE_UNVALIDATED,
		'BILL_CANCEL' => self::EVENT_INVOICE_CANCELLED,
		'BILL_PAYED' => self::EVENT_INVOICE_PAID,
		'BILL_UNPAYED' => self::EVENT_INVOICE_UNPAID,
		'COMPANY_CREATE' => self::EVENT_THIRDPARTY_CREATED,
		'COMPANY_MODIFY' => self::EVENT_THIRDPARTY_UPDATED,
		'COMPANY_DELETE' => self::EVENT_THIRDPARTY_DELETED,
		'COMPANY_LINK' => self::EVENT_THIRDPARTY_LINKED,
		'COMPANY_UNLINK' => self::EVENT_THIRDPARTY_UNLINKED,
		'CONTACT_CREATE' => self::EVENT_CONTACT_CREATED,
		'CONTACT_MODIFY' => self::EVENT_CONTACT_UPDATED,
		'CONTACT_DELETE' => self::EVENT_CONTACT_DELETED,
		'CONTACT_ENABLEDISABLE' => self::EVENT_CONTACT_STATUS_CHANGED,
		'BILLREC_CREATE' => self::EVENT_RECURRINGINVOICE_CREATED,
		'BILLREC_MODIFY' => self::EVENT_RECURRINGINVOICE_UPDATED,
		'BILLREC_DELETE' => self::EVENT_RECURRINGINVOICE_DELETED,
		'ORDER_CREATE' => self::EVENT_ORDER_CREATED,
		'ORDER_MODIFY' => self::EVENT_ORDER_UPDATED,
		'ORDER_DELETE' => self::EVENT_ORDER_DELETED,
		'ORDER_VALIDATE' => self::EVENT_ORDER_VALIDATED,
		'ORDER_UNVALIDATE' => self::EVENT_ORDER_UNVALIDATED,
		'ORDER_REOPEN' => self::EVENT_ORDER_REOPENED,
		'ORDER_CLOSE' => self::EVENT_ORDER_CLOSED,
		'ORDER_CANCEL' => self::EVENT_ORDER_CANCELLED,
		'ORDER_CLASSIFY_BILLED' => self::EVENT_ORDER_BILLED,
		'PROPAL_CREATE' => self::EVENT_PROPOSAL_CREATED,
		'PROPAL_MODIFY' => self::EVENT_PROPOSAL_UPDATED,
		'PROPAL_DELETE' => self::EVENT_PROPOSAL_DELETED,
		'PROPAL_VALIDATE' => self::EVENT_PROPOSAL_VALIDATED,
		'PROPAL_CLOSE_SIGNED' => self::EVENT_PROPOSAL_CLOSED,
		'PROPAL_CLOSE_REFUSED' => self::EVENT_PROPOSAL_CLOSED,
		'PROPAL_SENTBYMAIL' => self::EVENT_PROPOSAL_SENT,
		'PROPAL_CLASSIFY_BILLED' => self::EVENT_PROPOSAL_CONVERTED,
		'PAYMENT_CUSTOMER_CREATE' => self::EVENT_PAYMENT_CREATED,
		'PAYMENT_CUSTOMER_MODIFY' => self::EVENT_PAYMENT_UPDATED,
		'PAYMENT_CUSTOMER_DELETE' => self::EVENT_PAYMENT_DELETED,
		'PAYMENT_CUSTOMER_SENT' => self::EVENT_PAYMENT_SENT,
		'PRODUCT_CREATE' => self::EVENT_PRODUCT_CREATED,
		'PRODUCT_MODIFY' => self::EVENT_PRODUCT_UPDATED,
		'PRODUCT_DELETE' => self::EVENT_PRODUCT_DELETED,
		'EXPENSE_REPORT_CREATE' => self::EVENT_EXPENSE_CREATED,
		'EXPENSE_REPORT_MODIFY' => self::EVENT_EXPENSE_UPDATED,
		'EXPENSE_REPORT_DELETE' => self::EVENT_EXPENSE_DELETED,
		'EXPENSE_REPORT_VALIDATE' => self::EVENT_EXPENSE_VALIDATED,
		'EXPENSE_REPORT_APPROVE' => self::EVENT_EXPENSE_APPROVED,
		'EXPENSE_REPORT_PAID' => self::EVENT_EXPENSE_PAID,
		'BILL_SENTBYMAIL' => self::EVENT_INVOICE_SENT,
		// Core fires no trigger on bank line insert and shares MODIFY for update and reconciliation.
		'BANKACCOUNTLINE_MODIFY' => self::EVENT_BANKLINE_UPDATED,
		'BANKACCOUNTLINE_DELETE' => self::EVENT_BANKLINE_DELETED,
	];

	/**
	 * @var array<int,string> Event types emitted by module-owned resources
	 */
	public const API_EVENT_TYPES = [
		self::EVENT_BUSINESS_EXPENSE_CREATED,
		self::EVENT_BUSINESS_EXPENSE_UPDATED,
		self::EVENT_BUSINESS_EXPENSE_DELETED,
	];

	/**
	 * @var array<int,string> Credit note event types, derived from the BILL_* triggers at runtime
	 *
	 * Core fires the BILL_* triggers for credit notes (type=2 invoices) too,
	 * so these types never appear as TRIGGER_EVENT_MAP values. They are
	 * listed here so targets can subscribe to them in the admin page.
	 */
	public const CREDITNOTE_EVENT_TYPES = [
		self::EVENT_CREDITNOTE_CREATED,
		self::EVENT_CREDITNOTE_UPDATED,
		self::EVENT_CREDITNOTE_DELETED,
		self::EVENT_CREDITNOTE_VALIDATED,
		self::EVENT_CREDITNOTE_UNVALIDATED,
		self::EVENT_CREDITNOTE_CANCELLED,
		self::EVENT_CREDITNOTE_PAID,
		self::EVENT_CREDITNOTE_UNPAID,
		self::EVENT_CREDITNOTE_SENT,
	];

	/**
	 * @var DoliDB|null Database handler, null in the unit suite
	 */
	protected $db;

	/**
	 * @var RestplusSerializer Shared whitelist serializer, one whitelist feeds both surfaces
	 */
	private RestplusSerializer $serializer;

	/**
	 * Constructor.
	 *
	 * @param DoliDB|null $db Database handler, null when only pure methods are used
	 * @param RestplusSerializer|null $serializer Optional serializer override for tests
	 */
	public function __construct($db = null, ?RestplusSerializer $serializer = null)
	{
		$this->db = $db;
		$this->serializer = $serializer ?? new RestplusSerializer();
	}

	/**
	 * Map a Dolibarr trigger code to its event type.
	 *
	 * Core fires the BILL_* triggers for credit notes as well (a credit note
	 * is a type=2 invoice), so without the object context a credit note
	 * write would publish a mislabeled invoice.* event. When the observed
	 * object carries type=2, the invoice.* type is relabeled creditnote.*
	 * so consumers can distinguish the two resources.
	 *
	 * @param string      $action Trigger code like BILL_CREATE
	 * @param object|null $object Observed business object, null when unknown
	 * @return string|null Event type, null when the code is not subscribed
	 */
	public function eventTypeForTrigger(string $action, ?object $object = null): ?string
	{
		$eventType = self::TRIGGER_EVENT_MAP[$action] ?? null;
		if ($eventType === null || $object === null) {
			return $eventType;
		}
		// Recurring invoices map to recurringinvoice.*, never invoice.*, so
		// the prefix check cannot relabel a BILLREC_* trigger by accident.
		if (str_starts_with($eventType, 'invoice.') && isset($object->type) && (int) $object->type === RestplusCreditNote::TYPE_CREDIT_NOTE) {
			return 'creditnote.'.substr($eventType, strlen('invoice.'));
		}
		return $eventType;
	}

	/**
	 * Tell whether an event type shrinks its payload to identity fields.
	 *
	 * @param string $eventType Event type like invoice.deleted
	 * @return bool True for the deleted suffix only
	 */
	public function isDeleteEvent(string $eventType): bool
	{
		return str_ends_with($eventType, '.deleted');
	}

	/**
	 * Generate a unique event id.
	 *
	 * Receivers deduplicate on this id, so every occurrence needs a globally
	 * unique value. Random bytes avoid any dependency on database sequences.
	 *
	 * @return string Id like evt_ followed by an RFC 4122 version 4 uuid
	 */
	public function generateEventId(): string
	{
		$bytes = random_bytes(16);
		$bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
		$bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
		$hex = bin2hex($bytes);
		return 'evt_'.substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
	}

	/**
	 * Build the Stripe style event envelope around a business object.
	 *
	 * @param string $eventType Event type like invoice.created
	 * @param object $object Business object or stdClass mock carrying an element property
	 * @param string|null $eventId Forced event id, generated when null
	 * @param int|null $created Epoch of the occurrence, now when null
	 * @return array<string,mixed> Envelope with id, type, created epoch and data.object keys
	 */
	public function buildEnvelope(string $eventType, object $object, ?string $eventId = null, ?int $created = null): array
	{
		return [
			'id' => $eventId ?? $this->generateEventId(),
			'type' => $eventType,
			// Stripe carries created as epoch seconds, receivers parse it as an int.
			'created' => $created ?? time(),
			'data' => ['object' => $this->serializeForEvent($eventType, $object)],
		];
	}

	/**
	 * Serialize a business object for an event type.
	 *
	 * Dispatch reads the element string instead of instanceof, so unit tests
	 * use stdClass mocks and no core class loads in the pure suite. Delete
	 * events shrink to identity because a removed object must not publish
	 * its business data to receivers.
	 *
	 * @param string $eventType Event type like invoice.created
	 * @param object $object Business object or stdClass mock carrying an element property
	 * @return array<string,mixed> Cleaned resource, or identity fields for delete events
	 */
	public function serializeForEvent(string $eventType, object $object): array
	{
		if ($this->isDeleteEvent($eventType)) {
			return $this->buildIdentity($object);
		}
		$element = isset($object->element) ? (string) $object->element : '';
		return match ($element) {
			'facture' => $this->serializer->serializeInvoice($object),
			'societe' => $this->serializer->serializeThirdparty($object),
			'contact' => $this->serializer->serializeContact($object),
			'facturerec' => $this->serializer->serializeRecurringInvoice($object),
			'commande' => $this->serializer->serializeOrder($object),
			'propal' => $this->serializer->serializeProposal($object),
			'payment' => $this->serializer->serializePayment($object),
			'product' => $this->serializer->serializeProduct($object),
			'expensereport' => $this->serializer->serializeExpense($object),
			'businessexpense' => $this->serializer->serializeBusinessExpense($object),
			'bank' => $this->serializer->serializeBankLine($object),
			default => throw new InvalidArgumentException('No serializer for element '.$element),
		};
	}

	/**
	 * Build the identity-only payload of a delete event.
	 *
	 * @param object $object Business object or stdClass mock
	 * @return array<string,mixed> Array with id, ref and type keys
	 */
	public function buildIdentity(object $object): array
	{
		return [
			'id' => isset($object->id) ? (int) $object->id : 0,
			'ref' => isset($object->ref) ? (string) $object->ref : null,
			'type' => isset($object->element) ? (string) $object->element : '',
		];
	}

	/**
	 * Build the envelope of a test ping event.
	 *
	 * A ping carries no business data. Receivers only verify the signature
	 * and their connectivity, so a static message is enough.
	 *
	 * @param string|null $eventId Forced event id, generated when null
	 * @param int|null $created Epoch of the occurrence, now when null
	 * @return array<string,mixed> Envelope with id, type, created epoch and data.object keys
	 */
	public function buildPingEnvelope(?string $eventId = null, ?int $created = null): array
	{
		return [
			'id' => $eventId ?? $this->generateEventId(),
			'type' => self::EVENT_PING,
			'created' => $created ?? time(),
			'data' => ['object' => ['message' => 'Restplus test ping']],
		];
	}

	/**
	 * Insert one event row plus one delivery row per subscribed active target.
	 *
	 * No begin or commit happens here. The trigger runs inside the business
	 * object transaction, so these inserts commit or roll back with it.
	 * Provider IO stays out of the transaction because only rows are written.
	 *
	 * @param string $eventType Event type like invoice.created
	 * @param object $object Business object being observed
	 * @return string|null The event id, null when no active target subscribes
	 */
	public function enqueueEvent(string $eventType, object $object): ?string
	{
		global $conf;

		$targetIds = $this->findSubscribedTargetIds($eventType);
		if (empty($targetIds)) {
			// An event without subscriber would stay in the table forever with no reader.
			return null;
		}

		// Payment events carry the invoice allocations, so a receiver can
		// reconcile a split payment with the invoices it settles.
		if (!$this->isDeleteEvent($eventType)) {
			$this->attachPaymentAllocations($object);
		}

		$now = dol_now();
		$eventId = $this->generateEventId();
		$payload = $this->encodePayload($this->buildEnvelope($eventType, $object, $eventId, $now));

		try {
			$sql = 'INSERT INTO '.$this->db->prefix().'restplus_event (event_id, entity, type, payload, date_creation)';
			$sql .= " VALUES ('".$this->db->escape($eventId)."', ".((int) $conf->entity);
			$sql .= ", '".$this->db->escape($eventType)."', '".$this->db->escape($payload)."', '".$this->db->idate($now)."')";
			if (!$this->db->query($sql)) {
				throw new RuntimeException('Failed to insert webhook event: '.$this->db->lasterror());
			}

			foreach ($targetIds as $targetId) {
				$sql = 'INSERT INTO '.$this->db->prefix().'restplus_delivery';
				$sql .= ' (fk_event, fk_target, status, attempts, next_attempt_at, date_creation)';
				$sql .= " VALUES ('".$this->db->escape($eventId)."', ".((int) $targetId);
				$sql .= ", '".$this->db->escape(self::STATUS_PENDING)."', 0, '".$this->db->idate($now)."', '".$this->db->idate($now)."')";
				if (!$this->db->query($sql)) {
					throw new RuntimeException('Failed to insert webhook delivery: '.$this->db->lasterror());
				}
			}
		} catch (RuntimeException $e) {
			// The trigger swallows the error and the business transaction
			// commits, so the rows this call already inserted go first.
			$this->deleteEventRows($eventId);
			throw $e;
		}

		return $eventId;
	}

	/**
	 * Attach the invoice allocations to a payment event object.
	 *
	 * The trigger observes the core Paiement object, which loads no
	 * allocation rows, so the enqueue reads them itself. Other elements
	 * skip the read entirely.
	 *
	 * @param object $object Observed business object
	 * @return void
	 */
	private function attachPaymentAllocations(object $object): void
	{
		if (!isset($object->element) || $object->element !== 'payment' || empty($object->id)) {
			return;
		}
		$allocations = new RestplusPaymentAllocations($this->db);
		$object->allocations = $allocations->fetchForPayment((int) $object->id);
	}

	/**
	 * Insert a ping event plus one delivery row for a chosen target.
	 *
	 * The ping bypasses subscriptions on purpose: it exists to verify one
	 * target end to end, whether or not that target subscribes to ping.
	 * No transaction is opened, the admin action wraps the call.
	 *
	 * @param int $targetId Target rowid the ping is addressed to
	 * @param int $entity Entity owning the target
	 * @return array{event_id: string, delivery_rowid: int} The created rows
	 * @throws RuntimeException When the target does not exist in the entity
	 */
	public function enqueuePing(int $targetId, int $entity): array
	{
		$sql = 'SELECT rowid FROM '.$this->db->prefix().'restplus_target';
		$sql .= ' WHERE rowid = '.((int) $targetId).' AND entity = '.((int) $entity);

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Failed to read webhook target: '.$this->db->lasterror());
		}
		if (!$this->db->fetch_object($resql)) {
			throw new RuntimeException('Target not found: '.$targetId);
		}

		$now = dol_now();
		$eventId = $this->generateEventId();
		$payload = $this->encodePayload($this->buildPingEnvelope($eventId, $now));

		try {
			$sql = 'INSERT INTO '.$this->db->prefix().'restplus_event (event_id, entity, type, payload, date_creation)';
			$sql .= " VALUES ('".$this->db->escape($eventId)."', ".((int) $entity);
			$sql .= ", '".$this->db->escape(self::EVENT_PING)."', '".$this->db->escape($payload)."', '".$this->db->idate($now)."')";
			if (!$this->db->query($sql)) {
				throw new RuntimeException('Failed to insert ping event: '.$this->db->lasterror());
			}

			$sql = 'INSERT INTO '.$this->db->prefix().'restplus_delivery';
			$sql .= ' (fk_event, fk_target, status, attempts, next_attempt_at, date_creation)';
			$sql .= " VALUES ('".$this->db->escape($eventId)."', ".((int) $targetId);
			$sql .= ", '".$this->db->escape(self::STATUS_PENDING)."', 0, '".$this->db->idate($now)."', '".$this->db->idate($now)."')";
			if (!$this->db->query($sql)) {
				throw new RuntimeException('Failed to insert ping delivery: '.$this->db->lasterror());
			}
		} catch (RuntimeException $e) {
			// No transaction wraps the ping, the partial rows go before the error leaves.
			$this->deleteEventRows($eventId);
			throw $e;
		}

		return array(
			'event_id' => $eventId,
			'delivery_rowid' => (int) $this->db->last_insert_id($this->db->prefix().'restplus_delivery'),
		);
	}

	/**
	 * Encode an envelope for storage.
	 *
	 * @param array<string,mixed> $envelope Envelope from buildEnvelope or buildPingEnvelope
	 * @return string JSON payload
	 * @throws RuntimeException When the payload cannot be encoded
	 */
	private function encodePayload(array $envelope): string
	{
		// A payload that fails to encode must abort the enqueue, storing
		// false would deliver an empty body under a valid signature.
		try {
			return json_encode($envelope, JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new RuntimeException('Failed to encode webhook payload: '.$e->getMessage(), 0, $e);
		}
	}

	/**
	 * Remove the event row and its delivery rows after a failed enqueue.
	 *
	 * @param string $eventId Event id of the failed enqueue
	 * @return void
	 */
	private function deleteEventRows(string $eventId): void
	{
		// Best effort only, the original exception is the one that matters.
		$this->db->query('DELETE FROM '.$this->db->prefix().'restplus_delivery'
			." WHERE fk_event = '".$this->db->escape($eventId)."'");
		$this->db->query('DELETE FROM '.$this->db->prefix().'restplus_event'
			." WHERE event_id = '".$this->db->escape($eventId)."'");
	}

	/**
	 * Find active targets of the current entity subscribed to an event type.
	 *
	 * @param string $eventType Event type like invoice.created
	 * @return array<int> List of target rowids
	 */
	private function findSubscribedTargetIds(string $eventType): array
	{
		global $conf;

		$sql = 'SELECT t.rowid FROM '.$this->db->prefix().'restplus_target t';
		$sql .= ' INNER JOIN '.$this->db->prefix().'restplus_target_event te ON te.fk_target = t.rowid';
		$sql .= " WHERE te.event_type = '".$this->db->escape($eventType)."'";
		$sql .= ' AND t.active = 1 AND t.entity = '.((int) $conf->entity);

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RuntimeException('Failed to read webhook targets: '.$this->db->lasterror());
		}
		$ids = [];
		while ($obj = $this->db->fetch_object($resql)) {
			$ids[] = (int) $obj->rowid;
		}
		return $ids;
	}
}
