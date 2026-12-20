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

use Luracast\Restler\RestException;

require_once __DIR__.'/datenormalizer.class.php';
require_once __DIR__.'/serializer.class.php';
require_once __DIR__.'/journalentry.class.php';

/**
 * Read-only queries over Dolibarr's accountancy tables.
 *
 * Every query scopes on the entity, including single-row fetches. Core never
 * shares accountancy data across entities ("Do not use getEntity for
 * accounting features" throughout bookkeeping.class.php), so the clause is
 * entity = current, NOT the IN (0, current) pattern used for shared
 * reference data like tax rates.
 * Amounts are summed in major units and converted at this class boundary.
 */
class RestplusAccounting
{
	/**
	 * @var DoliDB|null Database handler
	 */
	protected $db;

	/**
	 * @var callable|null Optional trigger firer, signature fn(array $line, array $common, int $rowid, string $accountLabel, object $user): int
	 */
	protected $triggerFirer;

	/**
	 * Constructor.
	 *
	 * @param DoliDB|null   $db            Database handler
	 * @param callable|null $triggerFirer Optional BOOKKEEPING_CREATE firer, injected by tests
	 */
	public function __construct($db = null, ?callable $triggerFirer = null)
	{
		$this->db = $db;
		$this->triggerFirer = $triggerFirer;
	}

	/**
	 * Validate and normalize a date filter to a Y-m-d day string.
	 *
	 * @param string $value Raw date parameter
	 * @param string $name  Parameter name used in the error
	 * @return string|null Y-m-d date, null when the parameter is empty
	 * @throws RestException 400 When the value cannot be parsed
	 */
	public static function normalizeDateFilter(string $value, string $name): ?string
	{
		if (trim($value) === '') {
			return null;
		}
		// Validate the full input first, then keep the calendar day written in
		// it. Converting to epoch then UTC shifts a zoned day by one.
		if (RestplusDateNormalizer::fromInput($value) === null) {
			throw new RestException(400, 'Bad value for parameter '.$name.'. Expected a date');
		}
		return RestplusDateNormalizer::toDateOnly($value);
	}

	/**
	 * Enforce the rights required by accounting read endpoints.
	 *
	 * External portal users are refused even with a right attached, because
	 * ledger rows span every thirdparty in the entity.
	 *
	 * @param object $user User with public socid and hasRight()
	 * @return void
	 * @throws RestException 403 When the caller cannot read the ledger
	 */
	public static function requireReadRight(object $user): void
	{
		if ((int) ($user->socid ?? 0) > 0) {
			throw new RestException(403, 'External users cannot access accounting data');
		}
		if (!method_exists($user, 'hasRight') || !$user->hasRight('accounting', 'mouvements', 'lire')) {
			throw new RestException(403, 'Permission to read the accounting ledger required');
		}
	}

	/**
	 * Enforce the rights required by the journal entry write endpoint.
	 *
	 * Same shape as the read guard, with the core write right the
	 * bookkeeping card checks (accounting->mouvements->creer).
	 *
	 * @param object $user User with public socid and hasRight()
	 * @return void
	 * @throws RestException 403 When the caller cannot write the ledger
	 */
	public static function requireWriteRight(object $user): void
	{
		if ((int) ($user->socid ?? 0) > 0) {
			throw new RestException(403, 'External users cannot write accounting data');
		}
		if (!method_exists($user, 'hasRight') || !$user->hasRight('accounting', 'mouvements', 'creer')) {
			throw new RestException(403, 'Permission to write the accounting ledger required');
		}
	}

	/**
	 * List journal entries with filters and paging.
	 *
	 * @param int                  $entity     Current entity
	 * @param array<string,string> $filters    Optional date_from, date_to, account, piece, thirdparty
	 * @param int                  $page       Zero-based page
	 * @param int                  $pageSize   Rows per page
	 * @param string               $sortColumn Whitelisted SQL column
	 * @param string               $sortOrder  ASC or DESC
	 * @return array{rows: array<int,object>, total: int}
	 * @throws RestException 400 or 503
	 */
	public function fetchJournalEntries(int $entity, array $filters, int $page, int $pageSize, string $sortColumn, string $sortOrder): array
	{
		$where = $this->journalWhere($entity, $filters);
		$select = 'SELECT t.rowid AS id, t.entity, t.ref, t.piece_num, t.doc_date, t.doc_date_hour,';
		$select .= ' t.doc_type, t.doc_ref, t.fk_doc, t.fk_docdet, t.thirdparty_code,';
		$select .= ' t.subledger_account, t.subledger_label, t.numero_compte, t.label_compte,';
		$select .= ' t.label_operation, t.debit, t.credit, t.montant, t.sens,';
		$select .= ' t.multicurrency_amount, t.multicurrency_code, t.matching_general,';
		$select .= ' t.lettering_code, t.date_lettering, t.date_lim_reglement, t.fk_user_author,';
		$select .= ' t.fk_user_modif, t.date_creation, t.fk_user, t.code_journal, t.journal_label,';
		$select .= ' t.date_validated, t.date_export, t.import_key';
		$sql = $select.' FROM '.$this->db->prefix().'accounting_bookkeeping AS t'.$where;
		$sql .= $this->db->order($sortColumn, $sortOrder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when retrieving journal entries: '.$this->db->lasterror());
		}
		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[] = $obj;
		}
		$this->db->free($resql);

		$sqlCount = 'SELECT COUNT(t.rowid) AS total FROM '.$this->db->prefix().'accounting_bookkeeping AS t'.$where;
		$resqlCount = $this->db->query($sqlCount);
		if (!$resqlCount) {
			throw new RestException(503, 'Error when counting journal entries: '.$this->db->lasterror());
		}
		$totalObj = $this->db->fetch_object($resqlCount);
		$total = $totalObj ? (int) $totalObj->total : 0;
		$this->db->free($resqlCount);

		return array('rows' => $rows, 'total' => $total);
	}

	/**
	 * Fetch one journal entry by rowid.
	 *
	 * @param int $id     Journal entry rowid
	 * @param int $entity Current entity
	 * @return object Row object
	 * @throws RestException 404 or 503
	 */
	public function fetchJournalEntry(int $id, int $entity): object
	{
		$sql = 'SELECT t.rowid AS id, t.entity, t.ref, t.piece_num, t.doc_date, t.doc_date_hour,';
		$sql .= ' t.doc_type, t.doc_ref, t.fk_doc, t.fk_docdet, t.thirdparty_code,';
		$sql .= ' t.subledger_account, t.subledger_label, t.numero_compte, t.label_compte,';
		$sql .= ' t.label_operation, t.debit, t.credit, t.montant, t.sens,';
		$sql .= ' t.multicurrency_amount, t.multicurrency_code, t.matching_general,';
		$sql .= ' t.lettering_code, t.date_lettering, t.date_lim_reglement, t.fk_user_author,';
		$sql .= ' t.fk_user_modif, t.date_creation, t.fk_user, t.code_journal, t.journal_label,';
		$sql .= ' t.date_validated, t.date_export, t.import_key';
		$sql .= ' FROM '.$this->db->prefix().'accounting_bookkeeping AS t';
		$sql .= ' WHERE t.rowid = '.$id.' AND t.entity = '.$entity;
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when retrieving journal entry: '.$this->db->lasterror());
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if (!$obj) {
			throw new RestException(404, 'Journal entry with id='.$id.' not found');
		}
		return $obj;
	}

	/**
	 * List chart of accounts with filters and paging.
	 *
	 * @param int                  $entity     Current entity
	 * @param array<string,string> $filters    Optional account_number, label, pcg_type, active
	 * @param int                  $page       Zero-based page
	 * @param int                  $pageSize   Rows per page
	 * @param string               $sortColumn Whitelisted SQL column
	 * @param string               $sortOrder  ASC or DESC
	 * @return array{rows: array<int,object>, total: int}
	 * @throws RestException 400 or 503
	 */
	public function fetchAccounts(int $entity, array $filters, int $page, int $pageSize, string $sortColumn, string $sortOrder): array
	{
		$where = $this->accountWhere($entity, $filters);
		$select = 'SELECT t.rowid AS id, t.entity, t.datec, t.fk_pcg_version, t.pcg_type,';
		$select .= ' t.account_number, t.account_parent, t.label, t.labelshort,';
		$select .= ' t.fk_accounting_category, t.fk_user_author, t.fk_user_modif, t.active,';
		$select .= ' t.centralized, t.reconcilable, t.import_key';
		$sql = $select.' FROM '.$this->db->prefix().'accounting_account AS t'.$where;
		$sql .= $this->db->order($sortColumn, $sortOrder);
		$sql .= $this->db->plimit($pageSize, $pageSize * $page);

		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when retrieving accounting accounts: '.$this->db->lasterror());
		}
		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[] = $obj;
		}
		$this->db->free($resql);

		$sqlCount = 'SELECT COUNT(t.rowid) AS total FROM '.$this->db->prefix().'accounting_account AS t'.$where;
		$resqlCount = $this->db->query($sqlCount);
		if (!$resqlCount) {
			throw new RestException(503, 'Error when counting accounting accounts: '.$this->db->lasterror());
		}
		$totalObj = $this->db->fetch_object($resqlCount);
		$total = $totalObj ? (int) $totalObj->total : 0;
		$this->db->free($resqlCount);

		return array('rows' => $rows, 'total' => $total);
	}

	/**
	 * Fetch one chart of accounts row by rowid.
	 *
	 * @param int $id     Account rowid
	 * @param int $entity Current entity
	 * @return object Account row
	 * @throws RestException 404 or 503
	 */
	public function fetchAccount(int $id, int $entity): object
	{
		$sql = 'SELECT t.rowid AS id, t.entity, t.datec, t.fk_pcg_version, t.pcg_type,';
		$sql .= ' t.account_number, t.account_parent, t.label, t.labelshort,';
		$sql .= ' t.fk_accounting_category, t.fk_user_author, t.fk_user_modif, t.active,';
		$sql .= ' t.centralized, t.reconcilable, t.import_key';
		$sql .= ' FROM '.$this->db->prefix().'accounting_account AS t';
		$sql .= ' WHERE t.rowid = '.$id.' AND t.entity = '.$entity;
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when retrieving accounting account: '.$this->db->lasterror());
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if (!$obj) {
			throw new RestException(404, 'Accounting account with id='.$id.' not found');
		}
		return $obj;
	}

	/**
	 * Compute one account's debit and credit totals over an optional date range.
	 *
	 * A zero-match account gets integer zero totals instead of null.
	 *
	 * @param int         $id       Account rowid
	 * @param int         $entity   Current entity
	 * @param string|null $dateFrom Y-m-d lower bound, null for unbounded
	 * @param string|null $dateTo   Y-m-d upper bound, null for unbounded
	 * @return object Balance row with debit, credit and balance in minor units
	 * @throws RestException 404 or 503
	 */
	public function fetchAccountBalance(int $id, int $entity, ?string $dateFrom, ?string $dateTo): object
	{
		$account = $this->fetchAccount($id, $entity);
		$where = $this->journalDateWhere($entity, $dateFrom, $dateTo);
		$sql = 'SELECT SUM(t.debit) AS debit, SUM(t.credit) AS credit';
		$sql .= ' FROM '.$this->db->prefix().'accounting_bookkeeping AS t';
		$sql .= " WHERE t.numero_compte = '".$this->db->escape((string) $account->account_number)."'".$where;
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when computing account balance: '.$this->db->lasterror());
		}
		$sum = $this->db->fetch_object($resql);
		$this->db->free($resql);

		$debit = RestplusSerializer::toMinorUnits($sum ? $sum->debit : 0);
		$credit = RestplusSerializer::toMinorUnits($sum ? $sum->credit : 0);

		return (object) array(
			'account_id' => (int) $account->id,
			'account_number' => (string) $account->account_number,
			'label' => (string) $account->label,
			'date_from' => $dateFrom,
			'date_to' => $dateTo,
			'debit' => $debit,
			'credit' => $credit,
			'balance' => $debit - $credit,
		);
	}

	/**
	 * Compute per-account debit, credit and balance totals over a period.
	 *
	 * Only accounts with journal movement appear. An empty period returns
	 * an empty data set and zero totals.
	 *
	 * @param int         $entity     Current entity
	 * @param string|null $dateFrom   Y-m-d lower bound, null for unbounded
	 * @param string|null $dateTo     Y-m-d upper bound, null for unbounded
	 * @param int         $page       Zero-based page
	 * @param int         $pageSize   Rows per page
	 * @param string      $sortColumn Whitelisted SQL column
	 * @param string      $sortOrder  ASC or DESC
	 * @return array{rows: array<int,object>, total: int, totals: array{debit: int, credit: int, balance: int}}
	 * @throws RestException 503
	 */
	public function fetchTrialBalance(int $entity, ?string $dateFrom, ?string $dateTo, int $page, int $pageSize, string $sortColumn, string $sortOrder): array
	{
		$where = $this->journalDateWhere($entity, $dateFrom, $dateTo);
		$aggregate = 'SELECT t.numero_compte, SUM(t.debit) AS debit, SUM(t.credit) AS credit';
		$aggregate .= ' FROM '.$this->db->prefix().'accounting_bookkeeping AS t'.$where;
		$aggregate .= ' GROUP BY t.numero_compte';

		$accounts = 'SELECT aa.account_number, MAX(aa.label) AS label';
		$accounts .= ' FROM '.$this->db->prefix().'accounting_account AS aa';
		$accounts .= ' WHERE aa.entity = '.$entity.' GROUP BY aa.account_number';

		$sql = 'SELECT agg.numero_compte AS account_number, COALESCE(acc.label, \'\') AS label,';
		$sql .= ' agg.debit AS debit, agg.credit AS credit';
		$sql .= ' FROM ('.$aggregate.') AS agg';
		$sql .= ' LEFT JOIN ('.$accounts.') AS acc ON acc.account_number = agg.numero_compte';
		$sql .= $this->db->order($sortColumn, $sortOrder);

		// One ledger scan feeds the rows, the count and the period totals.
		// The grouped result holds one row per account, so paging in PHP
		// avoids two extra aggregate scans with the same numbers.
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when retrieving trial balance: '.$this->db->lasterror());
		}
		$all = array();
		$totalDebit = 0;
		$totalCredit = 0;
		while ($obj = $this->db->fetch_object($resql)) {
			$debit = RestplusSerializer::toMinorUnits($obj->debit);
			$credit = RestplusSerializer::toMinorUnits($obj->credit);
			$all[] = (object) array(
				'account_number' => (string) $obj->account_number,
				'label' => (string) $obj->label,
				'debit' => $debit,
				'credit' => $credit,
				'balance' => $debit - $credit,
			);
			$totalDebit += $debit;
			$totalCredit += $credit;
		}
		$this->db->free($resql);

		$total = count($all);
		$rows = $pageSize > 0 ? array_slice($all, $pageSize * $page, $pageSize) : $all;

		return array(
			'rows' => $rows,
			'total' => $total,
			'totals' => array(
				'debit' => $totalDebit,
				'credit' => $totalCredit,
				'balance' => $totalDebit - $totalCredit,
			),
		);
	}

	/**
	 * Create a whole balanced manual piece in one transaction.
	 *
	 * The payload comes from RestplusJournalEntry::parse(), so the pure
	 * invariants (balanced, one-sided lines) already hold. This method adds
	 * the database-backed rules — fiscal period, known active accounts,
	 * known active journal, fresh piece number — then inserts every line
	 * mirroring the core BookKeeping::create() column list, fires the core
	 * BOOKKEEPING_CREATE trigger per line, and commits once. Any failure
	 * rolls the whole piece back: a half-written piece would unbalance the
	 * journal, which is what the endpoint exists to prevent.
	 *
	 * @param array<string,mixed> $payload    Normalized payload from RestplusJournalEntry::parse()
	 * @param int                 $entity     Current entity
	 * @param object              $user       Session user (id used as author, passed to triggers)
	 * @param string              $fiscalMode Value of ACCOUNTANCY_FISCAL_PERIOD_MODE
	 * @return array{piece_num: int, ref: string, journal_label: string, rows: array<int,object>}
	 * @throws RestException 400 On a closed/inactive period, unknown account or journal, reused piece_num
	 * @throws RestException 500 On an insert or trigger failure (rolled back)
	 */
	public function createJournalEntry(array $payload, int $entity, object $user, string $fiscalMode): array
	{
		$periods = $this->fetchFiscalPeriods($entity);
		RestplusJournalEntry::assertDateOnOpenPeriod($payload['doc_date'], $periods, $fiscalMode);

		$accountNumbers = array_values(array_unique(array_column($payload['lines'], 'account_number')));
		$labels = $this->fetchAccountLabels($accountNumbers, $entity);
		$journal = $this->fetchActiveJournal($payload['code_journal'], $entity);

		$pieceNum = $payload['piece_num'] ?? $this->nextPieceNum($entity);
		if ($payload['piece_num'] !== null && $this->pieceNumExists($pieceNum, $entity)) {
			// Appending to an existing piece would silently merge two
			// pieces; refuse instead of corrupting the earlier one.
			throw new RestException(400, 'piece_num '.$pieceNum.' already exists in this entity');
		}
		$ref = $payload['ref'] ?? (string) $pieceNum;
		$journalLabel = $payload['journal_label'] ?? (string) $journal->label;

		$common = array(
			'doc_date' => $payload['doc_date'],
			'doc_type' => $payload['doc_type'],
			'doc_ref' => $payload['doc_ref'],
			'code_journal' => $payload['code_journal'],
			'journal_label' => $journalLabel,
			'piece_num' => $pieceNum,
			'ref' => $ref,
			'entity' => $entity,
			'fk_user_author' => (int) ($user->id ?? 0),
		);

		$this->db->begin();
		$rowids = array();
		foreach ($payload['lines'] as $line) {
			$accountLabel = $labels[$line['account_number']];
			$rowid = $this->insertJournalLine($line, $common, $accountLabel);
			if ($rowid <= 0) {
				$this->db->rollback();
				throw new RestException(500, 'Journal entry creation failed: '.$this->db->lasterror());
			}
			$rowids[] = $rowid;
			if ($this->fireBookkeepingCreateTrigger($line, $common, $rowid, $accountLabel, $user) < 0) {
				$this->db->rollback();
				throw new RestException(500, 'Journal entry creation failed: BOOKKEEPING_CREATE trigger rejected the line');
			}
		}
		$this->db->commit();

		return array(
			'piece_num' => $pieceNum,
			'ref' => $ref,
			'journal_label' => $journalLabel,
			'rows' => $this->fetchPieceRows($pieceNum, $entity, $payload['doc_ref']),
		);
	}

	/**
	 * Load the fiscal years of the entity as day-string periods.
	 *
	 * @param int $entity Current entity
	 * @return array<int,array{date_start: string, date_end: string|null, statut: int}>
	 * @throws RestException 503 Database error
	 */
	public function fetchFiscalPeriods(int $entity): array
	{
		$sql = 'SELECT date_start, date_end, statut FROM '.$this->db->prefix().'accounting_fiscalyear';
		$sql .= ' WHERE entity = '.$entity;
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when retrieving fiscal periods: '.$this->db->lasterror());
		}
		$periods = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$periods[] = array(
				'date_start' => (string) $obj->date_start,
				'date_end' => $obj->date_end === null ? null : (string) $obj->date_end,
				'statut' => (int) $obj->statut,
			);
		}
		$this->db->free($resql);
		return $periods;
	}

	/**
	 * Map account numbers to their chart label, refusing unknown or inactive accounts.
	 *
	 * @param array<int,string> $accountNumbers Account numbers to resolve
	 * @param int               $entity         Current entity
	 * @return array<string,string> Map of account number to label
	 * @throws RestException 400 When an account is unknown or inactive
	 * @throws RestException 503 Database error
	 */
	public function fetchAccountLabels(array $accountNumbers, int $entity): array
	{
		$escaped = array();
		foreach ($accountNumbers as $number) {
			$escaped[] = "'".$this->db->escape($number)."'";
		}
		$sql = 'SELECT account_number, label FROM '.$this->db->prefix().'accounting_account';
		$sql .= ' WHERE entity = '.$entity.' AND active = 1';
		$sql .= ' AND account_number IN ('.implode(',', $escaped).')';
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when retrieving accounting accounts: '.$this->db->lasterror());
		}
		$labels = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$labels[(string) $obj->account_number] = (string) $obj->label;
		}
		$this->db->free($resql);

		$missing = array_diff($accountNumbers, array_keys($labels));
		if ($missing !== array()) {
			throw new RestException(400, 'Unknown or inactive account_number(s): '.implode(', ', $missing));
		}
		return $labels;
	}

	/**
	 * Fetch an active journal by code, refusing unknown or inactive codes.
	 *
	 * The core UI only offers active journals, so the API enforces the same.
	 *
	 * @param string $code   Journal code
	 * @param int    $entity Current entity
	 * @return object Row with code and label
	 * @throws RestException 400 When the journal is unknown or inactive
	 * @throws RestException 503 Database error
	 */
	public function fetchActiveJournal(string $code, int $entity): object
	{
		$sql = 'SELECT code, label FROM '.$this->db->prefix().'accounting_journal';
		$sql .= " WHERE entity = ".$entity." AND active = 1 AND code = '".$this->db->escape($code)."'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when retrieving the accounting journal: '.$this->db->lasterror());
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if (!$obj) {
			throw new RestException(400, "Unknown or inactive journal code '".$code."'");
		}
		return $obj;
	}

	/**
	 * Insert one journal line, mirroring the core BookKeeping::create() columns.
	 *
	 * Amounts leave the boundary as integer minor units and are stored as
	 * major units like core stores them. doc_date_hour takes the core noon
	 * convention when the source hour is unknown.
	 *
	 * @param array<string,mixed> $line         Normalized line (minor-unit amounts)
	 * @param array<string,mixed> $common       Piece-level values (day, refs, journal, entity, author)
	 * @param string              $accountLabel Chart label of the line account
	 * @return int New rowid, -1 on failure
	 */
	private function insertJournalLine(array $line, array $common, string $accountLabel): int
	{
		$day = $common['doc_date'];
		$debit = self::minorToMajorSql($line['debit']);
		$credit = self::minorToMajorSql($line['credit']);
		$sens = $line['debit'] > 0 ? 'D' : 'C';
		$montant = $line['debit'] > 0 ? $debit : $credit;

		$sql = 'INSERT INTO '.$this->db->prefix().'accounting_bookkeeping (';
		$sql .= 'doc_date, doc_date_hour, date_lim_reglement, doc_type, doc_ref, fk_doc, fk_docdet,';
		$sql .= ' thirdparty_code, subledger_account, subledger_label, numero_compte, label_compte,';
		$sql .= ' label_operation, debit, credit, montant, sens, fk_user_author, date_creation,';
		$sql .= ' code_journal, journal_label, piece_num, ref, entity';
		$sql .= ') VALUES (';
		$sql .= "'".$this->db->escape($day.' 00:00:00')."'";
		$sql .= ", '".$this->db->escape($day.' 12:00:00')."'";
		$sql .= ', NULL';
		$sql .= ", '".$this->db->escape($common['doc_type'])."'";
		$sql .= ", '".$this->db->escape($common['doc_ref'])."'";
		$sql .= ', 0, 0';
		$sql .= ', NULL';
		$sql .= $line['subledger_account'] !== null ? ", '".$this->db->escape($line['subledger_account'])."'" : ', NULL';
		$sql .= $line['subledger_label'] !== null ? ", '".$this->db->escape($line['subledger_label'])."'" : ', NULL';
		$sql .= ", '".$this->db->escape($line['account_number'])."'";
		$sql .= ", '".$this->db->escape($accountLabel)."'";
		$sql .= ", '".$this->db->escape($line['label'])."'";
		$sql .= ', '.$debit.', '.$credit.', '.$montant;
		$sql .= ", '".$sens."'";
		$sql .= ', '.((int) $common['fk_user_author']);
		$sql .= ", '".$this->db->idate(dol_now())."'";
		$sql .= ", '".$this->db->escape($common['code_journal'])."'";
		$sql .= ", '".$this->db->escape($common['journal_label'])."'";
		$sql .= ', '.((int) $common['piece_num']);
		$sql .= ", '".$this->db->escape($common['ref'])."'";
		$sql .= ', '.((int) $common['entity']);
		$sql .= ')';

		$resql = $this->db->query($sql);
		if (!$resql) {
			return -1;
		}
		return (int) $this->db->last_insert_id($this->db->prefix().'accounting_bookkeeping');
	}

	/**
	 * Fire the core BOOKKEEPING_CREATE trigger for one inserted line.
	 *
	 * Other modules react to ledger writes through this trigger, so an
	 * API-created line must fire it exactly like a UI-created one. The
	 * firer is injectable so the unit suite can script it.
	 *
	 * @param array<string,mixed> $line         Normalized line (minor-unit amounts)
	 * @param array<string,mixed> $common       Piece-level values
	 * @param int                 $rowid        Inserted rowid
	 * @param string              $accountLabel Chart label of the line account
	 * @param object              $user         Session user
	 * @return int Trigger result, < 0 on failure
	 */
	private function fireBookkeepingCreateTrigger(array $line, array $common, int $rowid, string $accountLabel, object $user): int
	{
		if ($this->triggerFirer !== null) {
			return (int) call_user_func($this->triggerFirer, $line, $common, $rowid, $accountLabel, $user);
		}

		require_once DOL_DOCUMENT_ROOT.'/accountancy/class/bookkeeping.class.php';
		$bookkeeping = new BookKeeping($this->db);
		$bookkeeping->id = $rowid;
		$bookkeeping->entity = (int) $common['entity'];
		$bookkeeping->doc_date = strtotime($common['doc_date'].' 00:00:00');
		$bookkeeping->doc_date_hour = strtotime($common['doc_date'].' 12:00:00');
		$bookkeeping->doc_type = $common['doc_type'];
		$bookkeeping->doc_ref = $common['doc_ref'];
		$bookkeeping->fk_doc = 0;
		$bookkeeping->fk_docdet = 0;
		$bookkeeping->subledger_account = $line['subledger_account'];
		$bookkeeping->subledger_label = $line['subledger_label'];
		$bookkeeping->numero_compte = $line['account_number'];
		$bookkeeping->label_compte = $accountLabel;
		$bookkeeping->label_operation = $line['label'];
		$bookkeeping->debit = $line['debit'] / 100.0;
		$bookkeeping->credit = $line['credit'] / 100.0;
		$bookkeeping->montant = $line['debit'] > 0 ? $bookkeeping->debit : $bookkeeping->credit;
		$bookkeeping->amount = $bookkeeping->montant;
		$bookkeeping->sens = $line['debit'] > 0 ? 'D' : 'C';
		$bookkeeping->piece_num = (int) $common['piece_num'];
		$bookkeeping->ref = $common['ref'];
		$bookkeeping->code_journal = $common['code_journal'];
		$bookkeeping->journal_label = $common['journal_label'];
		$bookkeeping->fk_user_author = (int) $common['fk_user_author'];
		return $bookkeeping->call_trigger('BOOKKEEPING_CREATE', $user);
	}

	/**
	 * Next free piece number of the entity, like core (MAX + 1, 1 when empty).
	 *
	 * @param int $entity Current entity
	 * @return int Next piece number
	 * @throws RestException 503 Database error
	 */
	private function nextPieceNum(int $entity): int
	{
		$sql = 'SELECT COALESCE(MAX(piece_num), 0) + 1 AS maxpiecenum FROM '.$this->db->prefix().'accounting_bookkeeping';
		$sql .= ' WHERE entity = '.$entity;
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when computing the next piece number: '.$this->db->lasterror());
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		$next = $obj ? (int) $obj->maxpiecenum : 0;
		return $next > 0 ? $next : 1;
	}

	/**
	 * Tell whether a piece number is already used in the entity.
	 *
	 * @param int $pieceNum Piece number
	 * @param int $entity   Current entity
	 * @return bool
	 * @throws RestException 503 Database error
	 */
	private function pieceNumExists(int $pieceNum, int $entity): bool
	{
		$sql = 'SELECT COUNT(*) AS nb FROM '.$this->db->prefix().'accounting_bookkeeping';
		$sql .= ' WHERE entity = '.$entity.' AND piece_num = '.$pieceNum;
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when checking the piece number: '.$this->db->lasterror());
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		return $obj && (int) $obj->nb > 0;
	}

	/**
	 * Fetch back the inserted lines of a piece for the 201 response.
	 *
	 * @param int    $pieceNum Piece number
	 * @param int    $entity   Current entity
	 * @param string $docRef   Piece reference, belt and braces with the fresh piece number
	 * @return array<int,object> Journal entry rows
	 * @throws RestException 503 Database error
	 */
	private function fetchPieceRows(int $pieceNum, int $entity, string $docRef): array
	{
		$sql = 'SELECT t.rowid AS id, t.entity, t.ref, t.piece_num, t.doc_date, t.doc_date_hour,';
		$sql .= ' t.doc_type, t.doc_ref, t.fk_doc, t.fk_docdet, t.thirdparty_code,';
		$sql .= ' t.subledger_account, t.subledger_label, t.numero_compte, t.label_compte,';
		$sql .= ' t.label_operation, t.debit, t.credit, t.montant, t.sens,';
		$sql .= ' t.multicurrency_amount, t.multicurrency_code, t.matching_general,';
		$sql .= ' t.lettering_code, t.date_lettering, t.date_lim_reglement, t.fk_user_author,';
		$sql .= ' t.fk_user_modif, t.date_creation, t.fk_user, t.code_journal, t.journal_label,';
		$sql .= ' t.date_validated, t.date_export, t.import_key';
		$sql .= ' FROM '.$this->db->prefix().'accounting_bookkeeping AS t';
		$sql .= ' WHERE t.entity = '.$entity.' AND t.piece_num = '.$pieceNum;
		$sql .= " AND t.doc_ref = '".$this->db->escape($docRef)."'";
		$sql .= $this->db->order('t.rowid', 'ASC');
		$resql = $this->db->query($sql);
		if (!$resql) {
			throw new RestException(503, 'Error when retrieving the created journal entry: '.$this->db->lasterror());
		}
		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[] = $obj;
		}
		$this->db->free($resql);
		return $rows;
	}

	/**
	 * Format a minor-unit integer as a major-unit SQL numeric literal.
	 *
	 * number_format on the divided value keeps the decimal string exact;
	 * the output is digits and one dot only, so it is safe unquoted.
	 *
	 * @param int $minor Integer minor units
	 * @return string Major-unit numeric literal, e.g. 123.45
	 */
	private static function minorToMajorSql(int $minor): string
	{
		return number_format($minor / 100, 2, '.', '');
	}

	/**
	 * Build the journal entries WHERE clause.
	 *
	 * @param int                  $entity  Current entity
	 * @param array<string,string> $filters Raw filter values
	 * @return string SQL WHERE clause with leading keyword
	 * @throws RestException 400 on an invalid date
	 */
	private function journalWhere(int $entity, array $filters): string
	{
		$dateFrom = self::normalizeDateFilter((string) ($filters['date_from'] ?? ''), 'date_from');
		$dateTo = self::normalizeDateFilter((string) ($filters['date_to'] ?? ''), 'date_to');
		$where = ' WHERE t.entity = '.$entity;
		if ($dateFrom !== null) {
			$where .= " AND t.doc_date >= '".$dateFrom."'";
		}
		if ($dateTo !== null) {
			$where .= " AND t.doc_date <= '".$dateTo."'";
		}
		$account = trim((string) ($filters['account'] ?? ''));
		if ($account !== '') {
			$where .= " AND t.numero_compte = '".$this->db->escape($account)."'";
		}
		$piece = trim((string) ($filters['piece'] ?? ''));
		if ($piece !== '') {
			// Prefix match can use an index. A leading wildcard forces a full
			// scan of a bookkeeping table that grows to millions of rows.
			$escaped = $this->db->escape($piece);
			$where .= " AND (t.doc_ref LIKE '".$escaped."%' OR t.ref LIKE '".$escaped."%'";
			if (ctype_digit($piece)) {
				$where .= ' OR t.piece_num = '.((int) $piece);
			}
			$where .= ')';
		}
		$thirdparty = trim((string) ($filters['thirdparty'] ?? ''));
		if ($thirdparty !== '') {
			$where .= " AND t.thirdparty_code = '".$this->db->escape($thirdparty)."'";
		}
		return $where;
	}

	/**
	 * Build the chart of accounts WHERE clause.
	 *
	 * @param int                  $entity  Current entity
	 * @param array<string,string> $filters Raw filter values
	 * @return string SQL WHERE clause with leading keyword
	 * @throws RestException 400 on an invalid active value
	 */
	private function accountWhere(int $entity, array $filters): string
	{
		$where = ' WHERE t.entity = '.$entity;
		$number = trim((string) ($filters['account_number'] ?? ''));
		if ($number !== '') {
			$where .= " AND t.account_number LIKE '%".$this->db->escape($number)."%'";
		}
		$label = trim((string) ($filters['label'] ?? ''));
		if ($label !== '') {
			$where .= " AND t.label LIKE '%".$this->db->escape($label)."%'";
		}
		$type = trim((string) ($filters['pcg_type'] ?? ''));
		if ($type !== '') {
			$where .= " AND t.pcg_type = '".$this->db->escape($type)."'";
		}
		$active = trim((string) ($filters['active'] ?? ''));
		if ($active !== '') {
			if ($active !== '0' && $active !== '1') {
				throw new RestException(400, 'Bad value for parameter active. Expected 0 or 1');
			}
			$where .= ' AND t.active = '.((int) $active);
		}
		return $where;
	}

	/**
	 * Build the journal WHERE clause scoped by entity and optional dates.
	 *
	 * @param int         $entity   Current entity
	 * @param string|null $dateFrom Y-m-d lower bound
	 * @param string|null $dateTo   Y-m-d upper bound
	 * @return string SQL WHERE clause with leading keyword
	 */
	private function journalDateWhere(int $entity, ?string $dateFrom, ?string $dateTo): string
	{
		$where = ' WHERE t.entity = '.$entity;
		if ($dateFrom !== null && $dateFrom !== '') {
			$where .= " AND t.doc_date >= '".$this->db->escape($dateFrom)."'";
		}
		if ($dateTo !== null && $dateTo !== '') {
			$where .= " AND t.doc_date <= '".$this->db->escape($dateTo)."'";
		}
		return $where;
	}
}
