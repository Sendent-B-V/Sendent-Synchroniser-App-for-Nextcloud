<?php
declare(strict_types=1);

namespace OCA\SendentSynchroniser\Tests\Unit\Controller;

use OCA\SendentSynchroniser\Controller\LicenseApiController;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use PHPUnit\Framework\TestCase;

/**
 * The license status contains the license key and email address, so only
 * administrators may read it: the admin settings page and the sync service's
 * Nextcloud service account (an administrator, as it also calls user/actives).
 *
 * SecurityMiddleware honours both docblock annotations and PHP attributes, so
 * both are checked. Plain PHP reflection is used instead of Nextcloud's
 * ControllerMethodReflector::hasAnnotationOrAttribute(), which only exists
 * from Nextcloud 32 on.
 */
class LicenseApiControllerTest extends TestCase {
	private function hasAnnotationOrAttribute(\ReflectionMethod $method, string $annotation, string $attributeClass): bool {
		if ($method->getAttributes($attributeClass) !== []) {
			return true;
		}
		$docComment = $method->getDocComment();
		return $docComment !== false && preg_match('/@' . preg_quote($annotation, '/') . '\b/', $docComment) === 1;
	}

	private function assertAdminOnly(string $methodName): void {
		$method = new \ReflectionMethod(LicenseApiController::class, $methodName);
		$this->assertFalse($this->hasAnnotationOrAttribute($method, 'NoAdminRequired', NoAdminRequired::class), $methodName . ' must be admin-only');
		$this->assertFalse($this->hasAnnotationOrAttribute($method, 'PublicPage', PublicPage::class), $methodName . ' must require a login');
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
