<?php
declare(strict_types=1);

namespace OCA\SendentSynchroniser\Tests\Integration\ChangeNotification;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\DAV\CardDAV\CardDavBackend;
use OCA\SendentSynchroniser\Constants;
use OCA\SendentSynchroniser\Controller\ChangeFeedApiController;
use OCA\SendentSynchroniser\Db\DirtyCollectionMapper;
use OCA\SendentSynchroniser\Db\EventChangeRowMapper;
use OCA\SendentSynchroniser\Db\SyncUser;
use OCA\SendentSynchroniser\Db\SyncUserMapper;
use OCA\SendentSynchroniser\Service\ChangeNotification\ChangeFeedGuard;
use OCA\SendentSynchroniser\Service\ChangeNotification\ChangeLedgerService;
use OCA\SendentSynchroniser\Service\ChangeNotification\ChangeNotificationConfig;
use OCA\SendentSynchroniser\Service\ChangeNotification\CursorService;
use OCA\SendentSynchroniser\Service\ChangeNotification\NotifyPushAvailability;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Sabre\DAV\Xml\Property\Href;

/**
 * Each kind of calendar change, made with the real calendar backend of
 * Nextcloud, and the per-event rows it writes in the real database.
 *
 * Nothing is stubbed on the write path: the backend sends its event, the
 * listener of the app receives it, and the row goes into the table.
 */
class EventKindRowsTest extends TestCase {

	private const APP = 'sendentsynchroniser';
	private const DAV_APP = 'dav';

	/** The value '0' switches the trash bin of the calendar off. */
	private const TRASH_BIN_KEY = 'calendarRetentionObligation';

	private IDBConnection $db;
	private IConfig $config;
	private CalDavBackend $backend;
	private CardDavBackend $cardBackend;
	private EventChangeRowMapper $eventRows;
	private DirtyCollectionMapper $dirty;

	/** The sync user that each test starts with. */
	private string $user;

	/** The id of the calendar 'personal' of the sync user. */
	private int $personal;

	/** The highest row number in the two tables when the test started. */
	private int $startNumber;

	private string $group;

	/** @var list<string> */
	private array $users = [];
	/** @var list<int> */
	private array $calendars = [];
	/** @var list<int> */
	private array $subscriptions = [];
	/** @var list<int> */
	private array $addressBooks = [];
	/** @var list<array{string, string, string|null}> app, key, value before the test */
	private array $savedSettings = [];

	// ── Fixture ─────────────────────────────────────────────────────────

	protected function setUp(): void {
		parent::setUp();
		$this->db = \OCP\Server::get(IDBConnection::class);
		$this->config = \OCP\Server::get(IConfig::class);
		$this->backend = \OCP\Server::get(CalDavBackend::class);
		$this->cardBackend = \OCP\Server::get(CardDavBackend::class);
		$this->eventRows = \OCP\Server::get(EventChangeRowMapper::class);
		$this->dirty = \OCP\Server::get(DirtyCollectionMapper::class);

		$this->saveSetting(self::APP, 'activeGroups');
		$this->saveSetting(self::DAV_APP, self::TRASH_BIN_KEY);
		$this->setTrashBin(true);

		// The group is in the list of active groups for the time of the test.
		$this->group = 'cn-kind-group-' . bin2hex(random_bytes(4));
		\OCP\Server::get(IGroupManager::class)->createGroup($this->group);
		$active = json_decode($this->config->getAppValue(self::APP, 'activeGroups', ''), true);
		$active = is_array($active) ? $active : [];
		$active[] = $this->group;
		$this->config->setAppValue(self::APP, 'activeGroups', json_encode($active));

		$this->user = $this->makeUser(true);
		$this->personal = $this->makeCalendar($this->user, 'personal');

		// Last line: the calendar above gave a per-calendar row already.
		$this->startNumber = max($this->eventRows->maxSeq(), $this->dirty->maxSeq());
	}

	protected function tearDown(): void {
		while ($this->db->inTransaction()) {
			$this->db->rollBack();
		}
		try {
			foreach ($this->calendars as $id) {
				$this->backend->deleteCalendar($id, true);
			}
			foreach ($this->subscriptions as $id) {
				$this->backend->deleteSubscription($id);
			}
			foreach ($this->addressBooks as $id) {
				$this->cardBackend->deleteAddressBook($id);
			}
		} finally {
			foreach ($this->savedSettings as [$app, $key, $value]) {
				if ($value === null) {
					$this->config->deleteAppValue($app, $key);
				} else {
					$this->config->setAppValue($app, $key, $value);
				}
			}
			foreach ($this->users as $uid) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete('sndntsync_users')
					->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid)))
					->executeStatement();
				\OCP\Server::get(IUserManager::class)->get($uid)?->delete();
			}
			\OCP\Server::get(IGroupManager::class)->get($this->group)?->delete();

			// Last: the cleanup above writes rows too.
			foreach ($this->users as $uid) {
				foreach ([EventChangeRowMapper::TABLE, DirtyCollectionMapper::TABLE] as $table) {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)
						->where($qb->expr()->eq('principal_uri', $qb->createNamedParameter($this->principal($uid))))
						->executeStatement();
				}
			}
		}
		parent::tearDown();
	}

	/**
	 * Makes a Nextcloud user. A sync user is in an active group and has an
	 * active row in the table of sync users. The other kind has neither.
	 *
	 * @return string the user id
	 */
	private function makeUser(bool $syncUser): string {
		$uid = 'cn-kind-' . bin2hex(random_bytes(4));
		$user = \OCP\Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(16)) . 'aA1!');
		$this->assertNotFalse($user, 'The test user was not made.');
		$this->users[] = $uid;

		if ($syncUser) {
			\OCP\Server::get(IGroupManager::class)->get($this->group)->addUser($user);
			$row = new SyncUser();
			$row->setUid($uid);
			$row->setUsername($uid);
			$row->setToken('');
			$row->setActive(Constants::USER_STATUS_ACTIVE);
			\OCP\Server::get(SyncUserMapper::class)->insert($row);
		}

		return $uid;
	}

	private function principal(string $uid): string {
		return 'principals/users/' . $uid;
	}

	/** @return int the id of the new calendar, for the backend calls */
	private function makeCalendar(string $uid, string $uri): int {
		$id = (int)$this->backend->createCalendar($this->principal($uid), $uri, []);
		$this->calendars[] = $id;

		return $id;
	}

	/**
	 * A subscription calendar. Its events go in with the backend's functions
	 * for calendar objects and the calendar type CALENDAR_TYPE_SUBSCRIPTION.
	 *
	 * @return int the id of the new subscription
	 */
	private function makeSubscription(string $uid, string $uri): int {
		// A local address: Nextcloud refuses it, so no request leaves the server.
		$id = (int)$this->backend->createSubscription($this->principal($uid), $uri, [
			'{http://calendarserver.org/ns/}source' => new Href('http://127.0.0.1/cn-kind-test.ics'),
		]);
		$this->subscriptions[] = $id;

		return $id;
	}

	/** @return int the id of the new address book */
	private function makeAddressBook(string $uid, string $uri): int {
		$id = (int)$this->cardBackend->createAddressBook($this->principal($uid), $uri, []);
		$this->addressBooks[] = $id;

		return $id;
	}

	/** On: a deleted event goes to the trash bin. Off: it is gone at once. */
	private function setTrashBin(bool $on): void {
		if ($on) {
			$this->config->deleteAppValue(self::DAV_APP, self::TRASH_BIN_KEY);
		} else {
			$this->config->setAppValue(self::DAV_APP, self::TRASH_BIN_KEY, '0');
		}
	}

	/** Keeps the value a setting has now. tearDown() puts it back. */
	private function saveSetting(string $app, string $key): void {
		$isSet = in_array($key, $this->config->getAppKeys($app), true);
		$this->savedSettings[] = [$app, $key, $isSet ? $this->config->getAppValue($app, $key) : null];
	}

	/** The data of one event file with one event. */
	private function ics(string $uid, string $summary = 'Test event'): string {
		return $this->calendarData(
			"BEGIN:VEVENT\r\nUID:$uid\r\nDTSTAMP:20270101T000000Z\r\n"
			. "DTSTART:20270105T100000Z\r\nDTEND:20270105T110000Z\r\nSUMMARY:$summary\r\nEND:VEVENT\r\n"
		);
	}

	/**
	 * The data of one event file with a series of five days. With
	 * $changedOccurrence, the second day has its own time and title.
	 */
	private function seriesIcs(string $uid, bool $changedOccurrence = false): string {
		$events = "BEGIN:VEVENT\r\nUID:$uid\r\nDTSTAMP:20270101T000000Z\r\n"
			. "DTSTART:20270105T100000Z\r\nDTEND:20270105T110000Z\r\nRRULE:FREQ=DAILY;COUNT=5\r\n"
			. "SUMMARY:Series\r\nEND:VEVENT\r\n";
		if ($changedOccurrence) {
			$events .= "BEGIN:VEVENT\r\nUID:$uid\r\nDTSTAMP:20270101T000000Z\r\n"
				. "RECURRENCE-ID:20270106T100000Z\r\nDTSTART:20270106T140000Z\r\nDTEND:20270106T150000Z\r\n"
				. "SUMMARY:Series, changed day\r\nEND:VEVENT\r\n";
		}

		return $this->calendarData($events);
	}

	private function calendarData(string $events): string {
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Sendent//Test//EN\r\n" . $events . "END:VCALENDAR\r\n";
	}

	/** The data of one contact file. */
	private function vcard(string $uid, string $name = 'Test Contact'): string {
		return "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:$uid\r\nFN:$name\r\nEND:VCARD\r\n";
	}

	/**
	 * The per-event rows written after the start of this test, by any user,
	 * lowest number first.
	 *
	 * @return list<array{principal: string, calendar: string, file: string, kind: string, uid: string|null, number: int}>
	 */
	private function eventRows(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('principal_uri', 'calendar_uri', 'event_file_name', 'kind', 'event_uid', 'sequence_number')
			->from(EventChangeRowMapper::TABLE)
			->where($qb->expr()->gt('sequence_number', $qb->createNamedParameter($this->startNumber, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->orderBy('sequence_number', 'ASC');
		$result = $qb->executeQuery();
		$rows = [];
		while (($row = $result->fetch()) !== false) {
			$rows[] = [
				'principal' => (string)$row['principal_uri'],
				'calendar' => (string)$row['calendar_uri'],
				'file' => (string)$row['event_file_name'],
				'kind' => (string)$row['kind'],
				'uid' => $row['event_uid'] === null ? null : (string)$row['event_uid'],
				'number' => (int)$row['sequence_number'],
			];
		}
		$result->closeCursor();

		return $rows;
	}

	/**
	 * The number of the per-calendar row of one calendar or address book, or
	 * null when it has no row. There is one such row for each collection: a
	 * new change gives it a new number.
	 */
	private function collectionRowNumber(string $uid, string $collectionUri): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('change_seq')
			->from(DirtyCollectionMapper::TABLE)
			->where($qb->expr()->eq('principal_uri', $qb->createNamedParameter($this->principal($uid))))
			->andWhere($qb->expr()->eq('collection_uri', $qb->createNamedParameter($collectionUri)));
		$result = $qb->executeQuery();
		$value = $result->fetchOne();
		$result->closeCursor();

		return is_numeric($value) ? (int)$value : null;
	}

	/** One per-event row has the given values, and the given user owns it. */
	private function assertRow(array $row, string $uid, string $calendar, string $file, string $kind, ?string $eventUid): void {
		$this->assertSame(
			['principal' => $this->principal($uid), 'calendar' => $calendar, 'file' => $file, 'kind' => $kind, 'uid' => $eventUid],
			array_diff_key($row, ['number' => true]),
		);
	}

	/**
	 * The read endpoint of the feed over the real tables. changes() of the
	 * result, with $this->startNumber as 'since', gives the rows of this test.
	 * The fence is fixed above all rows, so nothing goes into the shared cache.
	 */
	private function feed(): ChangeFeedApiController {
		$cursor = $this->createMock(CursorService::class);
		$cursor->method('current')->willReturn(PHP_INT_MAX);
		$guard = $this->createMock(ChangeFeedGuard::class);
		$guard->method('isAllowed')->willReturn(true);
		$serverConfig = $this->createMock(IConfig::class);
		$serverConfig->method('getSystemValueString')->willReturn('inst');

		$ledger = new ChangeLedgerService(
			$this->dirty,
			$cursor,
			\OCP\Server::get(ITimeFactory::class),
			$this->db,
			$this->eventRows,
		);

		return new ChangeFeedApiController(
			self::APP,
			$this->createMock(IRequest::class),
			$guard,
			$ledger,
			$this->createMock(ChangeNotificationConfig::class),
			$cursor,
			$this->createMock(NotifyPushAvailability::class),
			$serverConfig,
		);
	}

	// ── The changes of the contract table ───────────────────────────────

	public function testEventCreatedGivesOneCreatedRow(): void {
		$this->backend->createCalendarObject($this->personal, 'one.ics', $this->ics('uid-one'));

		$rows = $this->eventRows();
		$this->assertCount(1, $rows);
		$this->assertRow($rows[0], $this->user, 'personal', 'one.ics', 'created', 'uid-one');
	}

	public function testEventUpdatedGivesOneUpdatedRow(): void {
		$this->backend->createCalendarObject($this->personal, 'one.ics', $this->ics('uid-one'));
		$this->backend->updateCalendarObject($this->personal, 'one.ics', $this->ics('uid-one', 'New title'));

		// The first row is from the create step. The update gives the second.
		$rows = $this->eventRows();
		$this->assertCount(2, $rows);
		$this->assertRow($rows[1], $this->user, 'personal', 'one.ics', 'updated', 'uid-one');
	}

	public function testChangedOccurrenceGivesOneUpdatedRowOnTheSeriesFile(): void {
		$this->backend->createCalendarObject($this->personal, 'series.ics', $this->seriesIcs('uid-series'));
		$this->backend->updateCalendarObject($this->personal, 'series.ics', $this->seriesIcs('uid-series', true));

		// A series is one file: one row for the change, not one for each day.
		$rows = $this->eventRows();
		$this->assertCount(2, $rows);
		$this->assertRow($rows[1], $this->user, 'personal', 'series.ics', 'updated', 'uid-series');
	}

	public function testEventMovedToTrashGivesOneDeletedRowWithTheOriginalFileName(): void {
		$this->backend->createCalendarObject($this->personal, 'one.ics', $this->ics('uid-one'));
		$this->backend->deleteCalendarObject($this->personal, 'one.ics');

		// The file is in the trash with its trash name, not gone.
		$this->assertNotNull($this->backend->getCalendarObject($this->personal, 'one-deleted.ics'));

		$rows = $this->eventRows();
		$this->assertCount(2, $rows);
		$this->assertRow($rows[1], $this->user, 'personal', 'one.ics', 'deleted', 'uid-one');
	}

	public function testEventRestoredFromTrashGivesOneCreatedRowWithTheUid(): void {
		$this->backend->createCalendarObject($this->personal, 'one.ics', $this->ics('uid-one'));
		$this->backend->deleteCalendarObject($this->personal, 'one.ics');

		// The restore takes the object row of the event as it is in the trash.
		$trashed = $this->backend->getCalendarObject($this->personal, 'one-deleted.ics');
		$this->assertNotNull($trashed);
		$this->backend->restoreCalendarObject($trashed);

		// Created, deleted, then the row of the restore.
		$rows = $this->eventRows();
		$this->assertCount(3, $rows);
		$this->assertRow($rows[2], $this->user, 'personal', 'one.ics', 'created', 'uid-one');
	}

	public function testEventPurgedFromTrashGivesNoRow(): void {
		$this->backend->createCalendarObject($this->personal, 'one.ics', $this->ics('uid-one'));
		$this->backend->deleteCalendarObject($this->personal, 'one.ics');
		$trashed = $this->backend->getCalendarObject($this->personal, 'one-deleted.ics');
		$this->assertNotNull($trashed);
		$before = $this->eventRows();
		$this->assertCount(2, $before);

		// A purge is a delete for good of the file that is in the trash.
		$this->backend->deleteCalendarObject($this->personal, 'one-deleted.ics', CalDavBackend::CALENDAR_TYPE_CALENDAR, true);

		// The read by id does not use the backend's memory of earlier reads.
		$this->assertNull($this->backend->getCalendarObjectById($this->principal($this->user), (int)$trashed['id']));
		$this->assertSame($before, $this->eventRows());
	}

	public function testEventDeletedWithTheTrashBinOffGivesOneDeletedRow(): void {
		$this->setTrashBin(false);
		$this->backend->createCalendarObject($this->personal, 'one.ics', $this->ics('uid-one'));
		$id = (int)$this->backend->getCalendarObject($this->personal, 'one.ics')['id'];

		$this->backend->deleteCalendarObject($this->personal, 'one.ics');

		// The event is gone, not in the trash.
		$this->assertNull($this->backend->getCalendarObjectById($this->principal($this->user), $id));

		$rows = $this->eventRows();
		$this->assertCount(2, $rows);
		$this->assertRow($rows[1], $this->user, 'personal', 'one.ics', 'deleted', 'uid-one');
	}

	public function testEventMovedBetweenCalendarsGivesDeletedThenCreated(): void {
		$work = $this->makeCalendar($this->user, 'work');
		$this->backend->createCalendarObject($this->personal, 'one.ics', $this->ics('uid-one'));
		$id = (int)$this->backend->getCalendarObject($this->personal, 'one.ics')['id'];
		$principal = $this->principal($this->user);

		// The file gets a new name in the move, so the test shows which name the rows have.
		$this->assertTrue($this->backend->moveCalendarObject($principal, $id, $principal, $work, 'moved.ics'));

		// Created, then the two rows of the move, in the order of their numbers.
		$rows = $this->eventRows();
		$this->assertCount(3, $rows);
		$this->assertRow($rows[1], $this->user, 'personal', 'moved.ics', 'deleted', 'uid-one');
		$this->assertRow($rows[2], $this->user, 'work', 'moved.ics', 'created', 'uid-one');
	}

	public function testCalendarTrashedRestoredAndDeletedGivesNoPerEventRow(): void {
		// The calendar holds an event, so a wrong row has an event to name.
		$this->backend->createCalendarObject($this->personal, 'one.ics', $this->ics('uid-one'));
		$before = $this->eventRows();
		$this->assertCount(1, $before);
		$calendarNumber = $this->collectionRowNumber($this->user, 'personal');

		$this->backend->deleteCalendar($this->personal);
		$this->backend->restoreCalendar($this->personal);
		$this->backend->deleteCalendar($this->personal, true);

		$this->assertSame($before, $this->eventRows());
		// The steps were seen: the per-calendar row has a new number.
		$this->assertGreaterThan($calendarNumber, $this->collectionRowNumber($this->user, 'personal'));
	}

	public function testChangeInSubscriptionCalendarGivesNoRow(): void {
		$subscription = $this->makeSubscription($this->user, 'feed');
		$type = CalDavBackend::CALENDAR_TYPE_SUBSCRIPTION;

		$this->backend->createCalendarObject($subscription, 'one.ics', $this->ics('uid-one'), $type);
		$this->backend->updateCalendarObject($subscription, 'one.ics', $this->ics('uid-one', 'New title'), $type);

		// The event is there, so the two changes were made.
		$this->assertNotNull($this->backend->getCalendarObject($subscription, 'one.ics', $type));
		$this->assertSame([], $this->eventRows());
	}

	public function testContactCreatedAndChangedGivesNoPerEventRow(): void {
		$book = $this->makeAddressBook($this->user, 'contacts');
		$bookNumber = $this->collectionRowNumber($this->user, 'contacts');
		$this->assertNotNull($bookNumber);

		$this->cardBackend->createCard($book, 'one.vcf', $this->vcard('uid-card'));
		$this->cardBackend->updateCard($book, 'one.vcf', $this->vcard('uid-card', 'New Name'));

		$this->assertSame([], $this->eventRows());
		// The changes were seen: the row of the address book has a new number.
		$this->assertGreaterThan($bookNumber, $this->collectionRowNumber($this->user, 'contacts'));
	}

	// ── Other cases ─────────────────────────────────────────────────────

	public function testChangeInSecondCalendarNamesThatCalendar(): void {
		$work = $this->makeCalendar($this->user, 'work');

		$this->backend->createCalendarObject($work, 'one.ics', $this->ics('uid-one'));

		$rows = $this->eventRows();
		$this->assertCount(1, $rows);
		$this->assertRow($rows[0], $this->user, 'work', 'one.ics', 'created', 'uid-one');
	}

	public function testChangeByUserWhoIsNotASyncUserGivesNoRow(): void {
		$other = $this->makeUser(false);
		$calendar = $this->makeCalendar($other, 'personal');

		$this->backend->createCalendarObject($calendar, 'one.ics', $this->ics('uid-one'));

		// No row of either kind. eventRows() reads the rows of all users.
		$this->assertNotNull($this->backend->getCalendarObject($calendar, 'one.ics'));
		$this->assertSame([], $this->eventRows());
		$this->assertNull($this->collectionRowNumber($other, 'personal'));
	}

	public function testPerEventRowHasLowerNumberThanPerCalendarRow(): void {
		$work = $this->makeCalendar($this->user, 'work');
		$principal = $this->principal($this->user);

		// The check comes after each change: the per-calendar row gets a new
		// number with the next change.
		$this->backend->createCalendarObject($this->personal, 'one.ics', $this->ics('uid-one'));
		$this->assertLastRowIsBelowCalendarRow('personal', 'created');

		$this->backend->updateCalendarObject($this->personal, 'one.ics', $this->ics('uid-one', 'New title'));
		$this->assertLastRowIsBelowCalendarRow('personal', 'updated');

		$this->backend->createCalendarObject($this->personal, 'series.ics', $this->seriesIcs('uid-series'));
		$this->backend->updateCalendarObject($this->personal, 'series.ics', $this->seriesIcs('uid-series', true));
		$this->assertLastRowIsBelowCalendarRow('personal', 'updated');

		$this->backend->deleteCalendarObject($this->personal, 'one.ics');
		$this->assertLastRowIsBelowCalendarRow('personal', 'deleted');

		$this->backend->restoreCalendarObject($this->backend->getCalendarObject($this->personal, 'one-deleted.ics'));
		$this->assertLastRowIsBelowCalendarRow('personal', 'created');

		$id = (int)$this->backend->getCalendarObject($this->personal, 'one.ics')['id'];
		$this->backend->moveCalendarObject($principal, $id, $principal, $work, 'one.ics');
		$this->assertLastRowIsBelowCalendarRow('personal', 'deleted');
		$this->assertLastRowIsBelowCalendarRow('work', 'created');

		$this->setTrashBin(false);
		$this->backend->deleteCalendarObject($this->personal, 'series.ics');
		$this->assertLastRowIsBelowCalendarRow('personal', 'deleted');
	}

	/**
	 * The newest per-event row of one calendar of the sync user has the given
	 * kind and a lower number than the per-calendar row of that calendar.
	 */
	private function assertLastRowIsBelowCalendarRow(string $calendar, string $kind): void {
		$rows = array_values(array_filter(
			$this->eventRows(),
			static fn (array $row): bool => $row['calendar'] === $calendar,
		));
		$this->assertNotSame([], $rows, "No per-event row for calendar $calendar.");
		$last = $rows[count($rows) - 1];

		$this->assertSame($kind, $last['kind']);
		$this->assertLessThan($this->collectionRowNumber($this->user, $calendar), $last['number']);
	}

	public function testFeedResponseRowHasAllFieldsWithTheCorrectValues(): void {
		$this->backend->createCalendarObject($this->personal, 'one.ics', $this->ics('uid-one'));
		$number = $this->eventRows()[0]['number'];

		$data = $this->feed()->changes($this->startNumber)->getData();

		// A per-event row is a row with the fields o and k.
		$eventRefs = array_values(array_filter(
			$data['refs'],
			static fn (array $ref): bool => isset($ref['o'], $ref['k']),
		));
		$this->assertCount(1, $eventRefs);

		// The order of the fields has no meaning, so both sides are sorted.
		$expected = [
			'p' => $this->principal($this->user),
			't' => 'caldav',
			'u' => 'personal',
			'c' => false,
			'q' => $number,
			'o' => 'one.ics',
			'k' => 'created',
			'i' => 'uid-one',
		];
		$actual = $eventRefs[0];
		ksort($expected);
		ksort($actual);
		$this->assertSame($expected, $actual);
	}
}
