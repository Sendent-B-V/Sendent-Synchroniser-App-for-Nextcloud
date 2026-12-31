<?php
declare(strict_types=1);

namespace OCA\SendentSynchroniser\Tests\Unit\Controller;

use OC\AppFramework\Utility\ControllerMethodReflector;
use OCA\SendentSynchroniser\Controller\LicenseApiController;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use PHPUnit\Framework\TestCase;

/**
 * The license status contains the license key and email address, so only
 * administrators may read it: the admin settings page and the sync service's
 * Nextcloud service account (an administrator, as it also calls user/actives).
 *
 * The check goes through Nextcloud's own ControllerMethodReflector, the class
 * SecurityMiddleware uses, so it covers both docblock annotations and attributes.
 */
class LicenseApiControllerTest extends TestCase {
	private function reflect(string $method): ControllerMethodReflector {
		$controller = (new \ReflectionClass(LicenseApiController::class))->newInstanceWithoutConstructor();
		// Resolved through the server container: its constructor differs between Nextcloud versions.
		$reflector = \OCP\Server::get(ControllerMethodReflector::class);
		$reflector->reflect($controller, $method);
		return $reflector;
	}

	private function assertAdminOnly(string $method): void {
		$reflector = $this->reflect($method);
		$this->assertFalse($reflector->hasAnnotationOrAttribute('NoAdminRequired', NoAdminRequired::class), $method . ' must be admin-only');
		$this->assertFalse($reflector->hasAnnotationOrAttribute('PublicPage', PublicPage::class), $method . ' must require a login');
	}

	public function testLicenseStatusIsAdminOnly(): void {
		$this->assertAdminOnly('show');
	}

	public function testLicenseStatusInternalIsAdminOnly(): void {
		$this->assertAdminOnly('showInternal');
	}

	public function testCreateAndDeleteAreAdminOnly(): void {
		$this->assertAdminOnly('create');
		$this->assertAdminOnly('delete');
	}
}
