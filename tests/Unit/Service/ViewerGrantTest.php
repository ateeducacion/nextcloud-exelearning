<?php

declare(strict_types=1);

namespace OCA\ExeLearning\Tests\Unit\Service;

use OCA\ExeLearning\Service\ElpxPackageService;
use OCA\ExeLearning\Service\ViewerGrant;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ViewerGrantTest extends TestCase {
	private ViewerGrant $grants;
	private ElpxPackageService $packages;
	private IUserManager $users;
	private IUser $user;
	private File $file;
	private int $now = 1200;
	private string $etag = 'revision';
	private string $payload = '';
	/** @var array<string, array<string, string>> */
	private array $preferences = [];

	protected function setUp(): void {
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(function ($payload) {
			$this->payload = $payload;
			return 'encrypted bytes';
		});
		$crypto->method('decrypt')->willReturnCallback(function ($ciphertext) {
			if ($ciphertext !== 'encrypted bytes') {
				throw new \Exception('Invalid grant');
			}
			return $this->payload;
		});
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('getTime')->willReturnCallback(fn () => $this->now);
		$this->users = $this->createMock(IUserManager::class);
		$this->user = $this->createMock(IUser::class);
		$this->packages = $this->createMock(ElpxPackageService::class);
		$this->file = $this->createMock(File::class);
		$this->file->method('getId')->willReturn(42);
		$this->file->method('getEtag')->willReturnCallback(fn () => $this->etag);
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(fn ($uid, $app, $key, $default = '') => $this->preferences[$uid][$key] ?? $default);
		$config->method('getUserKeys')->willReturnCallback(fn ($uid) => array_keys($this->preferences[$uid] ?? []));
		$config->method('setUserValue')->willReturnCallback(function ($uid, $app, $key, $value): void {
			self::assertLessThanOrEqual(64, strlen($key), 'Preference keys are limited to 64 characters');
			$this->preferences[$uid][$key] = $value;
		});
		$config->method('deleteUserValue')->willReturnCallback(function ($uid, $app, $key): void {
			unset($this->preferences[$uid][$key]);
		});
		$this->grants = new ViewerGrant($crypto, $clock, $this->users, $this->packages, $config);
	}

	public function testGrantsOneRevisionAndChecksTheAccountAndPermissionOnEveryRead(): void {
		$grant = $this->grants->issue($this->file, 'reader');
		self::assertMatchesRegularExpression('/^[a-zA-Z0-9_-]+$/', $grant);
		self::assertStringNotContainsString('reader', $grant);
		$this->users->expects(self::exactly(2))->method('get')->with('reader')->willReturn($this->user);
		$this->user->method('isEnabled')->willReturn(true);
		$this->packages->expects(self::exactly(2))->method('getForUserById')->with('reader', 42)->willReturn($this->file);
		self::assertSame($this->file, $this->grants->resolve($grant));
		$this->etag = 'another-revision';
		self::assertNull($this->grants->resolve($grant));
	}

	public function testDeletedOrDisabledUsersLoseAccess(): void {
		$grant = $this->grants->issue($this->file, 'reader');
		$this->users->method('get')->willReturn(null, $this->user);
		$this->user->method('isEnabled')->willReturn(false);
		$this->packages->expects(self::never())->method('getForUserById');
		self::assertNull($this->grants->resolve($grant), 'Deleted account');
		self::assertNull($this->grants->resolve($grant), 'Disabled account');
	}

	public function testDeletedFilesAndRevokedSharesLoseAccess(): void {
		$grant = $this->grants->issue($this->file, 'reader');
		$this->users->method('get')->willReturn($this->user);
		$this->user->method('isEnabled')->willReturn(true);
		$this->packages->method('getForUserById')
			->willReturnOnConsecutiveCalls(self::throwException(new NotFoundException()), self::throwException(new NotPermittedException()));
		self::assertNull($this->grants->resolve($grant), 'Deleted file');
		self::assertNull($this->grants->resolve($grant), 'Read access revoked');
	}

	public function testExpiresAfterOneHourWithoutLookingUpTheFile(): void {
		$grant = $this->grants->issue($this->file, 'reader');
		$this->now += 3600;
		$this->users->expects(self::never())->method('get');
		self::assertNull($this->grants->resolve($grant));
	}

	private function readable(): void {
		$this->users->method('get')->willReturn($this->user);
		$this->user->method('isEnabled')->willReturn(true);
		$this->packages->method('getForUserById')->willReturnCallback(fn () => $this->file);
	}

	public function testItsReaderKeepsTheSameGrantAliveAndItLapsesOnceNobodyDoes(): void {
		$this->readable();
		$grant = $this->grants->issue($this->file, 'reader');
		$this->now += 3000;
		self::assertTrue($this->grants->renew($grant, 'reader'));
		$this->now += 3599;
		self::assertSame($this->file, $this->grants->resolve($grant));
		$this->now += 1;
		self::assertNull($this->grants->resolve($grant));
		self::assertFalse($this->grants->renew($grant, 'reader'), 'A lapsed grant cannot be reactivated');
		self::assertNull($this->grants->resolve($grant));
	}

	public function testOnlyItsReaderCanRenewTheRevisionTheyCanStillRead(): void {
		$this->readable();
		$grant = $this->grants->issue($this->file, 'reader');
		self::assertFalse($this->grants->renew($grant, 'other'));
		self::assertFalse($this->grants->renew('Zm9v', 'reader'));
		$this->etag = 'another-revision';
		self::assertFalse($this->grants->renew($grant, 'reader'));
		self::assertSame([], $this->preferences);
	}

	public function testRevokedReadersCannotRenewAndARenewalDoesNotOutliveTheRevocation(): void {
		$this->users->method('get')->willReturn($this->user);
		$this->user->method('isEnabled')->willReturn(true);
		$allowed = true;
		$this->packages->method('getForUserById')->willReturnCallback(function () use (&$allowed) {
			return $allowed ? $this->file : throw new NotPermittedException();
		});
		$grant = $this->grants->issue($this->file, 'reader');
		self::assertTrue($this->grants->renew($grant, 'reader'));
		$allowed = false;
		self::assertNull($this->grants->resolve($grant));
		self::assertFalse($this->grants->renew($grant, 'reader'));
	}

	public function testANewGrantForgetsLapsedRenewalsAndNothingElse(): void {
		$this->readable();
		$grant = $this->grants->issue($this->file, 'reader');
		$this->grants->renew($grant, 'reader');
		[$key] = array_keys($this->preferences['reader']);
		self::assertStringNotContainsString($grant, $key);
		$lapsed = substr($key, 0, -4) . 'aaaa';
		$live = substr($key, 0, -4) . 'bbbb';
		$this->preferences['reader'] += [$lapsed => (string)$this->now, $live => (string)($this->now + 1), 'setting' => '1'];
		// Two pages that wake together renew together: neither may delete what the other has just stored.
		$this->grants->renew($grant, 'reader');
		self::assertArrayHasKey($lapsed, $this->preferences['reader']);
		$this->grants->issue($this->file, 'reader');
		self::assertEqualsCanonicalizing([$key, $live, 'setting'], array_keys($this->preferences['reader']));
	}

	#[DataProvider('invalid')]
	public function testRejectsInvalidOrUnrelatedValues(string $input): void {
		$this->users->expects(self::never())->method('get');
		self::assertNull($this->grants->resolve($input));
	}

	public static function invalid(): iterable {
		yield [''];
		yield [str_repeat('a', 2049)];
		yield ['!'];
		yield ['Zm9v'];
		yield [base64_encode('encrypted bytes')];
	}

	public function testOnlyAcceptsReadGrantsWithTheExpectedShape(): void {
		$grant = $this->grants->issue($this->file, 'reader');
		$this->users->expects(self::never())->method('get');
		foreach (['[]', 'null', '["other","reader",1,"tag",9000]', '["exelearning.read.v1","reader",1,"",9000]'] as $json) {
			$this->payload = $json;
			self::assertNull($this->grants->resolve($grant));
		}
	}
}
