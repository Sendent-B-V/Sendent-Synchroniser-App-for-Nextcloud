<?php
declare(strict_types=1);

namespace OCA\SendentSynchroniser\Tests\Unit\Settings;

use OCA\SendentSynchroniser\Service\SyncUserService;
use OCA\SendentSynchroniser\Settings\Admin;
use OCP\App\IAppManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Services\IInitialState;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class AdminTest extends TestCase {

	/**
	 * @param array<string, bool> $systemConfig values set in config.php
	 */
	private function emailLockSetting(array $systemConfig, string $emailTemplate = ''): ?string {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValue')->willReturnCallback(
			fn (string $key, $default = '') => $key === 'emailTemplate' ? $emailTemplate : $default
		);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturnCallback(
			fn (string $key, bool $default = false) => $systemConfig[$key] ?? $default
		);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('search')->willReturn([]);
		$syncUserService = $this->createMock(SyncUserService::class);
		$syncUserService->method('getValidUsers')->willReturn([]);

		$state = [];
		$initialState = $this->createMock(IInitialState::class);
		$initialState->method('provideInitialState')->willReturnCallback(
			function (string $key, $data) use (&$state): void {
				$state[$key] = $data;
			}
		);

		(new Admin(
			$this->createMock(IAppManager::class),
			$groupManager,
			$initialState,
			$appConfig,
			$syncUserService,
			$this->createMock(IL10N::class),
			$config
		))->getForm();

		$this->assertArrayHasKey('emailLockSetting', $state['admin']);
		return $state['admin']['emailLockSetting'];
	}

	public function testWarnsByDefault(): void {
		$this->assertSame('allow_user_to_change_email', $this->emailLockSetting([]));
	}

	public function testWarnsWhenOnlyTheDisplayNameIsLocked(): void {
		$this->assertSame('allow_user_to_change_email', $this->emailLockSetting([
			'allow_user_to_change_display_name' => false,
			'allow_user_to_change_email' => true,
		]));
	}

	public function testNoWarningWhenEmailIsLocked(): void {
		$this->assertNull($this->emailLockSetting(['allow_user_to_change_email' => false]));
	}

	public function testNoWarningWhenEmailFollowsTheLockedDisplayName(): void {
		$this->assertNull($this->emailLockSetting(['allow_user_to_change_display_name' => false]));
	}

	public function testNoWarningWhenAnEmailTemplateReplacesTheProfileAddress(): void {
		$this->assertNull($this->emailLockSetting([], '{userId}@example.com'));
	}
}
