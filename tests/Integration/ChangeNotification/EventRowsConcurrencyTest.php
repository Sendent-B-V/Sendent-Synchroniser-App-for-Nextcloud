<?php
declare(strict_types=1);

namespace OCA\SendentSynchroniser\Tests\Integration\ChangeNotification;

use OCA\SendentSynchroniser\Constants;
use OCA\SendentSynchroniser\Db\DirtyCollectionMapper;
use OCA\SendentSynchroniser\Db\EventChangeRowMapper;
use OCA\SendentSynchroniser\Service\ChangeNotification\ChangeNotificationConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * The per-event rows of the change feed with real concurrent writers, a real
 * database and a real shared cache. All Nextcloud work is done by worker
 * processes (bin/worker.php); this process gives the steps and checks the
 * results. See ChangeFeedConcurrencyTest for the reason.
 *
 * Run with phpunit.integration.xml. A test skips itself on a setup that
 * cannot show the behaviour.
 */
class EventRowsConcurrencyTest extends TestCase {

	private const PRINCIPAL = 'principals/users/cn-event-integration';
	private const ANSWER_TIMEOUT_SECONDS = 60;

	private IDBConnection $db;
	private DirtyCollectionMapper $ledger;
	private EventChangeRowMapper $eventRows;
	private ChangeNotificationConfig $config;
	private string $run;
	private string $previousTransport;

	/** @var list<array{process: resource, stdin: resource, stdout: resource, stderr: resource}> */
	private array $workers = [];

	protected function setUp(): void {
		parent::setUp();
		$this->db = \OCP\Server::get(IDBConnection::class);
		$this->ledger = \OCP\Server::get(DirtyCollectionMapper::class);
		$this->eventRows = \OCP\Server::get(EventChangeRowMapper::class);
		$this->config = \OCP\Server::get(ChangeNotificationConfig::class);
		$this->run = bin2hex(random_bytes(4));
		// With polling, only a read of the feed reads the rows.
		$this->previousTransport = $this->config->transportMode();
		$this->config->setTransportMode(Constants::TRANSPORT_POLLING);
	}

	protected function tearDown(): void {
		foreach ($this->workers as $worker) {
			fclose($worker['stdin']);
			fclose($worker['stdout']);
			fclose($worker['stderr']);
			proc_terminate($worker['process']);
			proc_close($worker['process']);
		}
		$this->config->setTransportMode($this->previousTransport);

		foreach (['sndntsync_dirty', EventChangeRowMapper::TABLE] as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->eq('principal_uri', $qb->createNamedParameter(self::PRINCIPAL)))
				->executeStatement();
		}
		parent::tearDown();
	}

	public function testAReaderGetsAnEventThatCommitsAfterItsCursorPassedIt(): void {
		$this->requireDistributedCache();
		$start = $this->highestNumber();
		[$slow, $fast, $reader] = [$this->worker(), $this->worker(), $this->worker()];

		$slowNumbers = $this->openEvent($slow, $this->calendar('slow'), $this->file('slow'), 'created', 'uid-slow');
		// Another calendar: a write to the same calendar waits for the open write.
		$this->writeEvent($fast, $this->calendar('fast'), $this->file('fast'), 'updated', 'uid-fast');

		[$cursor, $firstRead] = $this->readEvents($reader, $start);
		$this->assertSame([$this->file('fast')], array_column($firstRead, 'o'), 'the open write is not visible to the read');
		$this->assertGreaterThan($slowNumbers['event'], $cursor, 'precondition: the cursor is past the number of the open row');

		$this->ask($slow, 'commit');

		[, $secondRead] = $this->readEvents($reader, $cursor);
		$this->assertCount(1, $secondRead);
		$this->assertSame($this->calendar('slow'), $secondRead[0]['u']);
		$this->assertSame($this->file('slow'), $secondRead[0]['o']);
		$this->assertSame('created', $secondRead[0]['k']);
		$this->assertSame('uid-slow', $secondRead[0]['i']);
		$this->assertGreaterThan($cursor, $secondRead[0]['q']);
	}

	public function testAnEventThatAReadPassedHasTwoRowsAndTheFirstRowIsNotChanged(): void {
		$this->requireDistributedCache();
		$start = $this->highestNumber();
		[$slow, $fast, $reader] = [$this->worker(), $this->worker(), $this->worker()];

		$slowNumbers = $this->openEvent($slow, $this->calendar('slow'), $this->file('slow'), 'created', 'uid-slow');
		// Another calendar: a write to the same calendar waits for the open write.
		$this->writeEvent($fast, $this->calendar('fast'), $this->file('fast'), 'updated', 'uid-fast');

		[$cursor, $firstRead] = $this->readEvents($reader, $start);
		$this->assertSame([$this->file('fast')], array_column($firstRead, 'o'), 'the open write is not visible to the read');
		$this->assertGreaterThan($slowNumbers['event'], $cursor, 'precondition: the cursor is past the number of the open row');

		$this->ask($slow, 'commit');

		$rows = $this->storedEventRows($this->file('slow'));
		$this->assertCount(2, $rows);
		$this->assertSame($slowNumbers['event'], $rows[0]['number'], 'the first row keeps its number');
		$this->assertGreaterThan($cursor, $rows[1]['number'], 'the second row is above the cursor of the read');

		// The two rows are the same in all columns but the number.
		$expected = ['calendar' => $this->calendar('slow'), 'file' => $this->file('slow'), 'kind' => 'created', 'uid' => 'uid-slow'];
		foreach ($rows as $row) {
			unset($row['number']);
			$this->assertSame($expected, $row);
		}
	}

	public function testAnEventThatNoReadPassedHasOneRow(): void {
		// No skip: with no shared cache there is no fence, and also no second row.
		$writer = $this->worker();

		// A read of an earlier test is no problem: this number is above its fence.
		$numbers = $this->writeEvent($writer, $this->calendar('single'), $this->file('single'), 'updated', 'uid-single');

		$rows = $this->storedEventRows($this->file('single'));
		$this->assertCount(1, $rows);
		$this->assertSame($numbers['event'], $rows[0]['number']);
	}

	public function testTwoWritersInOneCalendarLoseNoRowAndShareNoNumber(): void {
		$this->requireConcurrentDatabase();
		$rounds = 20;
		$calendar = $this->calendar('shared');
		[$first, $second] = [$this->worker(), $this->worker()];

		$given = [];
		$calendarNumbers = [];
		for ($i = 0; $i < $rounds; $i++) {
			// send() does not wait, so the two writes run at the same time.
			$this->send($first, $this->eventCommand('write-event', $calendar, $this->file('first-' . $i), 'created', 'uid-first-' . $i));
			$this->send($second, $this->eventCommand('write-event', $calendar, $this->file('second-' . $i), 'created', 'uid-second-' . $i));
			foreach ([$first, $second] as $writer) {
				$numbers = $this->numbers($this->expectOk($writer));
				$given[] = $numbers['event'];
				$given[] = $numbers['calendar'];
				$calendarNumbers[] = $numbers['calendar'];
			}
		}
		$this->assertSame($given, array_unique($given), 'no number was given two times');

		// Each write left its own per-event row, with the number it got.
		$stored = [];
		for ($i = 0; $i < $rounds; $i++) {
			foreach (['first-', 'second-'] as $name) {
				$rows = $this->storedEventRows($this->file($name . $i));
				$this->assertCount(1, $rows, $name . $i);
				$stored[] = $rows[0]['number'];
			}
		}
		// The calendar has one row. It holds the highest number a write gave it.
		$stored[] = $this->storedCalendarNumber($calendar);
		$this->assertSame(max($calendarNumbers), $this->storedCalendarNumber($calendar));

		$this->assertSame($stored, array_unique($stored), 'no two rows have the same number');
		$this->assertSame([], array_diff($stored, $given), 'each stored number is a number a write got');
	}

	public function testAReaderThatReadsDuringManyWritesSeesEachEvent(): void {
		$this->requireDistributedCache();
		$this->requireConcurrentDatabase();
		// 60 writes: below 1000 rows, so each read is one page.
		$rounds = 30;
		[$first, $second, $reader] = [$this->worker(), $this->worker(), $this->worker()];

		$cursor = $this->highestNumber();
		$expected = [];
		$seen = [];
		// One more turn than there are rounds: the last turn only reads.
		for ($i = 0; $i <= $rounds; $i++) {
			$writing = $i < $rounds;
			if ($writing) {
				// send() does not wait, so the read below runs during the writes.
				$this->send($first, $this->eventCommand('write-event', $this->calendar('first'), $this->file('first-' . $i), 'created', 'uid-first-' . $i));
				$this->send($second, $this->eventCommand('write-event', $this->calendar('second'), $this->file('second-' . $i), 'created', 'uid-second-' . $i));
				$expected[] = $this->file('first-' . $i);
				$expected[] = $this->file('second-' . $i);
			}

			[$cursor, $events] = $this->readEvents($reader, $cursor);
			$numbers = array_column($events, 'q');
			$sorted = $numbers;
			sort($sorted);
			$this->assertSame($sorted, $numbers, 'within one read, the numbers go up');
			foreach ($events as $event) {
				// A file can come in two reads. One time is sufficient.
				$seen[$event['o']] = true;
			}

			if ($writing) {
				$this->expectOk($first);
				$this->expectOk($second);
			}
		}

		sort($expected);
		$seen = array_keys($seen);
		sort($seen);
		$this->assertSame($expected, $seen, 'the reader saw each event');
	}

	public function testAWriteWithAnEventAfterACounterRestoreGetsANumberAboveAllRows(): void {
		$this->requireDistributedCache();
		// Writes until the counter is 50 above the stored floor, at most 200.
		// The restored value below is then above the floor and below the rows.
		$warmup = $this->worker();
		for ($i = 0; $i < 200; $i++) {
			$numbers = $this->writeEvent($warmup, $this->calendar('warmup'), $this->file('warmup-' . $i), 'created', 'uid-warmup-' . $i);
			if ($numbers['calendar'] >= $this->storedSeqFloor() + 50) {
				break;
			}
		}
		$highest = $this->highestNumber();
		$restored = $highest - 20;
		$this->assertGreaterThan($this->storedSeqFloor(), $restored, 'precondition: the restored counter is above the floor');

		// A new process: the only floor it knows is the stored one.
		$writer = $this->worker();
		$this->ask($writer, 'restore-counter ' . $restored);
		$numbers = $this->writeEvent($writer, $this->calendar('after'), $this->file('after'), 'created', 'uid-after');

		$this->assertGreaterThan($highest, $numbers['event']);
		$this->assertGreaterThan($highest, $numbers['calendar']);
		// The rows are in the tables with these numbers: the write did not fail.
		$this->assertSame([$numbers['event']], array_column($this->storedEventRows($this->file('after')), 'number'));
		$this->assertSame($numbers['calendar'], $this->storedCalendarNumber($this->calendar('after')));
	}

	public function testThePerEventRowHasALowerNumberThanThePerCalendarRowOfTheSameWrite(): void {
		// No skip: the order of the two rows needs no cache and no second writer.
		$writer = $this->worker();

		// No read between the write and the checks, so no row gets a new number.
		$this->writeEvent($writer, $this->calendar('order'), $this->file('order'), 'updated', 'uid-order');

		$rows = $this->storedEventRows($this->file('order'));
		$this->assertCount(1, $rows);
		$this->assertLessThan($this->storedCalendarNumber($this->calendar('order')), $rows[0]['number']);
	}

	private function requireDistributedCache(): void {
		if (\OCP\Server::get(IConfig::class)->getSystemValue('memcache.distributed', null) === null) {
			$this->markTestSkipped('needs memcache.distributed (Redis) for the counter and the fence');
		}
	}

	private function requireConcurrentDatabase(): void {
		if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
			$this->markTestSkipped('SQLite locks the whole database; two writers cannot write at the same time');
		}
	}

	/** A calendar name that only this run of this test uses. */
	private function calendar(string $name): string {
		return 'cn-evt-' . $this->run . '-' . $name;
	}

	/** A file name that only this run of this test uses. */
	private function file(string $name): string {
		return 'cn-evt-' . $this->run . '-' . $name . '.ics';
	}

	/** The highest number of a committed row in the two tables, 0 when they are empty. */
	private function highestNumber(): int {
		return max($this->ledger->maxSeq(), $this->eventRows->maxSeq());
	}

	/**
	 * The stored per-event rows of one file, lowest number first.
	 *
	 * @return list<array{calendar: string, file: string, kind: string, number: int, uid: ?string}>
	 */
	private function storedEventRows(string $file): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('calendar_uri', 'event_file_name', 'kind', 'sequence_number', 'event_uid')
			->from(EventChangeRowMapper::TABLE)
			->where($qb->expr()->eq('principal_uri', $qb->createNamedParameter(self::PRINCIPAL)))
			->andWhere($qb->expr()->eq('event_file_name', $qb->createNamedParameter($file)))
			->orderBy('sequence_number');
		$result = $qb->executeQuery();
		$rows = [];
		while (($row = $result->fetch()) !== false) {
			$rows[] = [
				'calendar' => (string)$row['calendar_uri'],
				'file' => (string)$row['event_file_name'],
				'kind' => (string)$row['kind'],
				'number' => (int)$row['sequence_number'],
				'uid' => $row['event_uid'] === null ? null : (string)$row['event_uid'],
			];
		}
		$result->closeCursor();

		return $rows;
	}

	/** The number of the stored per-calendar row, or null when there is no row. */
	private function storedCalendarNumber(string $calendar): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('change_seq')
			->from('sndntsync_dirty')
			->where($qb->expr()->eq('principal_uri', $qb->createNamedParameter(self::PRINCIPAL)))
			->andWhere($qb->expr()->eq('collection_uri', $qb->createNamedParameter($calendar)));
		$result = $qb->executeQuery();
		$value = $result->fetchOne();
		$result->closeCursor();

		return $value === false ? null : (int)$value;
	}

	/** Read from the database: the app config cache of this process does not see the writes of the workers. */
	private function storedSeqFloor(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('configvalue')
			->from('appconfig')
			->where($qb->expr()->eq('appid', $qb->createNamedParameter('sendentsynchroniser')))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter(Constants::CN_SEQ_FLOOR_KEY)));
		$result = $qb->executeQuery();
		$value = $result->fetchOne();
		$result->closeCursor();

		return (int)$value;
	}

	/**
	 * A full write with one event change: transaction, commit, the step after the commit.
	 *
	 * @return array{event: int, calendar: int} the numbers the two rows got
	 */
	private function writeEvent(array $worker, string $calendar, string $file, string $kind, string $uid): array {
		return $this->numbers($this->ask($worker, $this->eventCommand('write-event', $calendar, $file, $kind, $uid)));
	}

	/**
	 * A write with one event change that stays open. The command "commit" ends it.
	 *
	 * @return array{event: int, calendar: int} the numbers the two rows got
	 */
	private function openEvent(array $worker, string $calendar, string $file, string $kind, string $uid): array {
		return $this->numbers($this->ask($worker, $this->eventCommand('open-event', $calendar, $file, $kind, $uid)));
	}

	/** The command line for send(), for a test that must not wait for the answer. */
	private function eventCommand(string $command, string $calendar, string $file, string $kind, string $uid): string {
		return implode(' ', [$command, $calendar, $file, $kind, $uid]);
	}

	/** @return array{event: int, calendar: int} the answer of write-event or open-event */
	private function numbers(string $answer): array {
		[$event, $calendar] = explode(' ', $answer);

		return ['event' => (int)$event, 'calendar' => (int)$calendar];
	}

	/**
	 * One read of the feed from $since. Raises the fence, as each read does.
	 *
	 * @return array{0: int, 1: list<array{u: string, o: string, k: string, q: int, i: ?string}>} the cursor and the per-event rows
	 */
	private function readEvents(array $worker, int $since): array {
		[$cursor, $events] = explode(' ', $this->ask($worker, 'read-events ' . $since), 2);

		return [(int)$cursor, json_decode($events, true)];
	}

	/** @return array{process: resource, stdin: resource, stdout: resource, stderr: resource} */
	private function worker(): array {
		$process = proc_open(
			[PHP_BINARY, __DIR__ . '/bin/worker.php', \OC::$SERVERROOT, self::PRINCIPAL],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes
		);
		$this->assertIsResource($process, 'could not start a worker process');
		$worker = ['process' => $process, 'stdin' => $pipes[0], 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
		$this->workers[] = $worker;

		return $worker;
	}

	/** Sends a command and waits for the answer. */
	private function ask(array $worker, string $command): string {
		$this->send($worker, $command);

		return $this->expectOk($worker);
	}

	/** Sends a command and does not wait. Get the answer later with expectOk(). */
	private function send(array $worker, string $command): void {
		fwrite($worker['stdin'], $command . "\n");
		fflush($worker['stdin']);
	}

	/** @return string the answer after "ok " */
	private function expectOk(array $worker): string {
		$read = [$worker['stdout']];
		$none = null;
		if (stream_select($read, $none, $none, self::ANSWER_TIMEOUT_SECONDS) !== 1) {
			stream_set_blocking($worker['stderr'], false);
			$this->fail('worker silent for ' . self::ANSWER_TIMEOUT_SECONDS . ' s; stderr: ' . stream_get_contents($worker['stderr']));
		}
		$line = trim((string)fgets($worker['stdout']));
		if ($line !== 'ok' && !str_starts_with($line, 'ok ')) {
			stream_set_blocking($worker['stderr'], false);
			$this->fail('worker answered "' . $line . '"; stderr: ' . stream_get_contents($worker['stderr']));
		}

		return substr($line, 3);
	}
}
