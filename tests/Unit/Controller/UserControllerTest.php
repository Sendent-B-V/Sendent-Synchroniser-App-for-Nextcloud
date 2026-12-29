<?php
declare(strict_types=1);

namespace OCA\SendentSynchroniser\Tests\Unit\Controller;

use OC\Authentication\Token\IProvider;
use OCA\SendentSynchroniser\Constants;
use OCA\SendentSynchroniser\Controller\UserController;
use OCA\SendentSynchroniser\Db\SyncUserMapper;
use OCA\SendentSynchroniser\Service\CollectionService;
use OCA\SendentSynchroniser\Service\SyncUserService;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Authentication\LoginCredentials\ICredentials;
use OCP\Authentication\LoginCredentials\IStore;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\ISession;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class UserControllerTest extends TestCase {

	private IRequest&MockObject $request;
	private IStore&MockObject $credentialStore;
	private SyncUserService&MockObject $syncUserService;
	private UserController $controller;

	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->credentialStore = $this->createMock(IStore::class);
		$this->syncUserService = $this->createMock(SyncUserService::class);
		$this->controller = new UserController(
			new NullLogger(),
			'sendentsynchroniser',
			$this->request,
			$this->createMock(IAppConfig::class),
			$this->createMock(IAppManager::class),
			$this->createMock(CollectionService::class),
			$this->createMock(IEventDispatcher::class),
			$this->createMock(IGroupManager::class),
			$this->createMock(IProvider::class),
			$this->createMock(ISecureRandom::class),
			$this->createMock(ISession::class),
			$this->credentialStore,
			$this->createMock(SyncUserMapper::class),
			$this->syncUserService
		);
	}

	private function loginAs(string $uid): void {
		$credentials = $this->createMock(ICredentials::class);
		$credentials->method('getUID')->willReturn($uid);
		$this->credentialStore->method('getLoginCredentials')->willReturn($credentials);
	}

	/** Same contract as IRequest::getParam(): a sent parameter wins over the default. */
	private function givenRequestParams(array $params): void {
		$this->request->method('getParam')
			->willReturnCallback(fn (string $key, $default = null) => $params[$key] ?? $default);
	}

	public function testInvalidateSelfIgnoresUserIdFromRequest(): void {
		$this->loginAs('alice');
		$this->givenRequestParams(['userId' => 'bob']);

		$invalidated = [];
		$this->syncUserService->method('invalidateUser')
			->willReturnCallback(function (string $uid, int $status) use (&$invalidated) {
				$invalidated[] = [$uid, $status];
				return ['status' => 'success'];
			});

		$response = $this->controller->invalidateSelf();

		$this->assertSame([['alice', Constants::USER_STATUS_NOCONSENT]], $invalidated);
		$this->assertSame(['status' => 'success'], $response->getData());
	}

	public function testInvalidateUsesUserIdFromRequest(): void {
		$this->givenRequestParams(['userId' => 'bob']);
		$this->syncUserService->expects($this->once())->method('invalidateUser')
			->with('bob', Constants::USER_STATUS_INACTIVE)
			->willReturn(['status' => 'success']);

		$this->assertSame(['status' => 'success'], $this->controller->invalidate()->getData());
	}
}
