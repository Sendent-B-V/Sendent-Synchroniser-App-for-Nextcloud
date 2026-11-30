<?php
declare(strict_types=1);

namespace OCA\SendentSynchroniser\Tests\Integration\ChangeNotification;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\SendentSynchroniser\Db\EventChangeRowMapper;
use OCA\SendentSynchroniser\Service\ChangeNotification\RestoredEventUidReader;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A failed read of the UID inside an open transaction, against the real
 * database. Only a real database shows that the transaction stays usable:
 * on PostgreSQL a failed statement stops the whole transaction unless the
 * code rolls back to a savepoint.
 */
class RestoredEventUidReadFailureTest extends TestCase {

	private const PRINCIPAL = 'principals/users/cn-uid-read-integration';

	private IDBConnection $db;
	private EventChangeRowMapper $eventRows;

	protected function setUp(): void {
		parent::setUp();
		$this->db = \OCP\Server::get(IDBConnection::class);
		$this->eventRows = \OCP\Server::get(EventChangeRowMapper::class);
	}

	protected function tearDown(): void {
		while ($this->db->inTransaction()) {
			$this->db->rollBack();
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete(EventChangeRowMapper::TABLE)
			->where($qb->expr()->eq('principal_uri', $qb->createNamedParameter(self::PRINCIPAL)))
			->executeStatement();
		parent::tearDown();
	}

	private function rowsOfThisTest(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from(EventChangeRowMapper::TABLE)
			->where($qb->expr()->eq('principal_uri', $qb->createNamedParameter(self::PRINCIPAL)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();

		return $count;
	}

	public function testAFailedReadLeavesTheOpenTransactionUsable(): void {
		// The backend runs a query that the database refuses.
		$backend = $this->createMock(CalDavBackend::class);
		$backend->method('getCalendarObject')->willReturnCallback(function (): array {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('sndntsync_no_such_table')->executeQuery();
			return [];
		});
		$reader = new RestoredEventUidReader($backend, new NullLogger(), $this->db);
		$number = $this->eventRows->maxSeq() + 1000;

		// The transaction of the restore.
		$this->db->beginTransaction();
		$uid = $reader->uidFor(42, ['uri' => 'meeting.ics', 'calendartype' => 0]);
		// What the restore and the ledger do after the read.
		$this->eventRows->append(self::PRINCIPAL, 'personal', 'meeting.ics', 'created', $number, 1, $uid);
		$this->db->commit();

		$this->assertNull($uid);
		$this->assertSame(1, $this->rowsOfThisTest(), 'the write after the failed read must be committed');
	}
}
