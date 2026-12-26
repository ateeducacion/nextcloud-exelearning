<?php

declare(strict_types=1);

namespace OCA\ExeLearning\Tests\Unit\Service;

use OCA\ExeLearning\Service\ZipEntryService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for {@see ZipEntryService}. `readEntry()` takes a Nextcloud `File`,
 * which is mocked here (against the interface stub from
 * `bootstrap-standalone.php`) so the local-path and stream-fallback branches
 * can be exercised without a real Nextcloud server or storage backend.
 */
final class ZipEntryServiceTest extends TestCase {
	private ZipEntryService $service;

	protected function setUp(): void {
		$this->service = new ZipEntryService();
	}

	/**
	 * Canonical package paths are validated at the only remaining lookup boundary.
	 *
	 * @return iterable<string, array{string, ?string}>
	 */
	public static function entryPathVectors(): iterable {
		$path = __DIR__ . '/../../fixtures/entry-path-vectors.json';
		$raw = file_get_contents($path);
		if (!is_string($raw)) {
			throw new RuntimeException("Could not read the shared vector table at {$path}");
		}
		$table = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($table) || !is_array($table['vectors'] ?? null)) {
			throw new RuntimeException('The shared vector table has no "vectors" list');
		}

		foreach ($table['vectors'] as $vector) {
			$name = sprintf(
				'%s => %s (%s)',
				json_encode($vector['input'], JSON_UNESCAPED_UNICODE),
				json_encode($vector['expected'], JSON_UNESCAPED_UNICODE),
				$vector['why'],
			);
			yield $name => [$vector['input'], $vector['expected']];
		}
	}

	#[DataProvider('entryPathVectors')]
	public function testAgreesWithTheSharedEntryPathVectors(string $input, ?string $expected): void {
		self::assertSame($expected, $this->service->normalizeEntry($input));
	}

	public function testNeverRewritesAnAcceptedEntry(): void {
		// The rule validates, it does not repair: whatever comes back is the
		// name that gets looked up verbatim in the archive.
		$accepted = 0;
		foreach (self::entryPathVectors() as [$input, $expected]) {
			if ($expected === null) {
				continue;
			}
			$accepted++;
			self::assertSame($input, $expected, 'A vector claims an entry is rewritten on accept');
			self::assertSame($input, $this->service->normalizeEntry($input));
		}
		self::assertGreaterThan(0, $accepted, 'The shared table accepts nothing at all');
	}

	public function testRejectsNearMissEntriesInsteadOfRepairingThem(): void {
		// Before the three implementations were converged, this method
		// answered 'html/page.html' to all three inputs. Repairing them
		// addresses an entry other than the one stored in the archive —
		// ZipArchive matches central-directory names verbatim — so they are
		// refused instead.
		self::assertNull($this->service->normalizeEntry('/html/page.html'));
		self::assertNull($this->service->normalizeEntry('html/./page.html'));
		self::assertNull($this->service->normalizeEntry('html\\page.html'));
	}

	public function testReadEntryRefusesANonCanonicalName(): void {
		// The refusal happens before the archive is opened, so a near-miss
		// name can never read a different entry than the caller asked for.
		$archive = $this->createTestArchive('index.html', '<h1>Playground</h1>');
		$file = $this->createFakeFile($archive, '');

		self::assertNull($this->service->readEntry($file, '/index.html'));
		self::assertNull($this->service->readEntry($file, './index.html'));
		self::assertNull($this->service->readEntry($file, 'html/../index.html'));
	}

	public function testKeepsAnEmptyFile(): void {
		// Closing an empty file that was opened for writing deletes it.
		$path = tempnam(sys_get_temp_dir(), 'elpx_test_');
		self::assertNotFalse($path);
		$file = $this->createFakeFile('', $path);

		try {
			self::assertNull($this->service->readEntry($file, 'screenshot.png'));
			self::assertFileExists($path);
			self::assertNull($this->service->viewerEntry($file));
			self::assertFileExists($path);
		} finally {
			@unlink($path);
		}
	}

	public function testReadEntryFallsBackToStreamWhenLocalPathCannotBeOpened(): void {
		// Some virtual storage implementations (notably the php-wasm
		// Playground filesystem) expose a nominal local path that native
		// ZipArchive still cannot open.
		$archive = $this->createTestArchive('index.html', '<h1>Playground</h1>');
		$file = $this->createFakeFile($archive, '/virtual/php-wasm/package.elpx');

		self::assertSame('<h1>Playground</h1>', $this->service->readEntry($file, 'index.html'));
	}

	public function testReadEntryFallsBackToStreamWhenLocalFileIsEmptyString(): void {
		// S3/object storage and other non-local primary storages commonly
		// return an empty string — not false/null — from getLocalFile() when
		// there is no local path at all. That empty string must not be
		// handed to ZipArchive::open(), which would emit a PHP warning and
		// leave the entry unreadable.
		$archive = $this->createTestArchive('content.xml', '<content/>');
		$file = $this->createFakeFile($archive, '');

		self::assertSame('<content/>', $this->service->readEntry($file, 'content.xml'));
	}

	public function testReadsZeroByteEntriesAsEmptyString(): void {
		// A declared size of 0 means the bounded read asks for a single byte;
		// getFromName() must still report the empty entry as '' — not false.
		$archive = $this->createTestArchive('empty.txt', '');
		$file = $this->createFakeFile($archive, '');

		self::assertSame('', $this->service->readEntry($file, 'empty.txt'));
	}

	public function testStreamFallbackRejectsEntriesOverTheUncompressedSizeLimit(): void {
		// Both branches must enforce the same limits: an oversized entry has
		// to be rejected whether the package is opened from a local path or
		// through the File::fopen() fallback.
		$service = new ZipEntryService(maxUncompressedSizeBytes: 8);
		$archive = $this->createTestArchive('index.html', '<h1>Playground</h1>');
		$file = $this->createFakeFile($archive, '');

		$this->expectException(RuntimeException::class);
		$service->readEntry($file, 'index.html');
	}

	public function testLocalPathRejectsEntriesOverTheUncompressedSizeLimit(): void {
		$service = new ZipEntryService(maxUncompressedSizeBytes: 8);
		$archive = $this->createTestArchive('index.html', '<h1>Playground</h1>');
		$archivePath = tempnam(sys_get_temp_dir(), 'elpx_test_');
		self::assertNotFalse($archivePath);
		file_put_contents($archivePath, $archive);
		$file = $this->createFakeFile($archive, $archivePath);

		try {
			$this->expectException(RuntimeException::class);
			$service->readEntry($file, 'index.html');
		} finally {
			@unlink($archivePath);
		}
	}

	public function testPerReadCapTightensTheUncompressedSizeLimit(): void {
		$archive = $this->createTestArchive('screenshot.png', '0123456789');
		$file = $this->createFakeFile($archive, '');

		self::assertSame('0123456789', $this->service->readEntry($file, 'screenshot.png', 10));
		$this->expectException(RuntimeException::class);
		$this->service->readEntry($file, 'screenshot.png', 9);
	}

	public function testStreamFallbackReturnsNullWhenArchiveHasTooManyEntries(): void {
		$service = new ZipEntryService(maxEntries: 1);
		$archivePath = tempnam(sys_get_temp_dir(), 'elpx_test_');
		self::assertNotFalse($archivePath);
		$zip = new \ZipArchive();
		self::assertTrue($zip->open($archivePath, \ZipArchive::OVERWRITE) === true);
		$zip->addFromString('index.html', '<h1>Playground</h1>');
		$zip->addFromString('content.xml', '<content/>');
		$zip->close();
		$archive = file_get_contents($archivePath);
		@unlink($archivePath);
		self::assertIsString($archive);
		$file = $this->createFakeFile($archive, '');

		self::assertNull($service->readEntry($file, 'index.html'));
	}

	public function testReadEntryUsesLocalPathAndReturnsNullForMissingEntry(): void {
		$archive = $this->createTestArchive('index.html', '<h1>Local</h1>');
		$archivePath = tempnam(sys_get_temp_dir(), 'elpx_test_');
		self::assertNotFalse($archivePath);
		file_put_contents($archivePath, $archive);
		$file = $this->createFakeFile($archive, $archivePath);

		try {
			self::assertSame('<h1>Local</h1>', $this->service->readEntry($file, 'index.html'));
			self::assertNull($this->service->readEntry($file, 'missing.html'));
		} finally {
			@unlink($archivePath);
		}
	}

	#[DataProvider('viewerPackages')]
	public function testChecksTheDirectoryBeforeGrantingAccess(array $entries, string $filename, ?string $expected): void {
		$archivePath = $this->createArchiveFile($entries);
		try {
			$archive = file_get_contents($archivePath);
			foreach ([$archivePath, false] as $location) {
				$file = $this->createFakeFile($archive, $location);
				$file->method('getName')->willReturn($filename);
				self::assertSame($expected, $this->service->viewerEntry($file));
			}
		} finally {
			unlink($archivePath);
		}
	}

	public static function viewerPackages(): iterable {
		yield 'canonical' => [['index.htm' => '', 'index.html' => 'ok', 'html/' => '', 'html/page 2.html' => ''], 'lesson.elpx', 'index.html'];
		yield 'legacy extension with entry' => [['index.htm' => '', 'contentv3.xml' => ''], 'lesson.elp', 'index.htm'];
		yield 'legacy marker' => [['contentv3.xml' => ''], 'lesson.zip', 'legacy'];
		yield 'legacy extension' => [['content.data' => ''], 'lesson.ELP', 'legacy'];
		yield 'not a project' => [['nested/index.html' => ''], 'lesson.zip', null];
		yield 'invalid path' => [['index.html' => '', 'a//file' => ''], 'lesson.elpx', null];
		yield 'invalid directory' => [['index.html' => '', './' => ''], 'lesson.elpx', null];
	}

	public function testRejectsOversizedDirectoriesAndUnreadableArchives(): void {
		$archivePath = $this->createArchiveFile(['index.html' => '12345', 'video.mp4' => '6789']);
		try {
			$file = $this->createFakeFile('', $archivePath);
			$file->method('getName')->willReturn('lesson.elpx');
			self::assertNull((new ZipEntryService(maxEntries: 1))->viewerEntry($file));
			self::assertNull((new ZipEntryService(maxUncompressedSizeBytes: 8))->viewerEntry($file));
			self::assertNull($this->service->viewerEntry($this->createFakeFile('invalid', false)));
		} finally {
			unlink($archivePath);
		}
	}

	private function remoteFile(string $archive, string $etag, int &$downloads, bool $encrypted = false, int $id = 42, ?callable $during = null): \OCP\Files\File {
		$storage = $this->createMock(RemoteStorage::class);
		$storage->method('isLocal')->willReturn(false);
		// Core copies the whole file here when the storage is not local.
		$storage->method('getLocalFile')->willReturnCallback(static function () use (&$downloads) {
			$downloads++;
			return false;
		});
		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('files/lesson.elpx');
		$file->method('getId')->willReturn($id);
		$file->method('getEtag')->willReturn($etag);
		$file->method('getName')->willReturn('lesson.elpx');
		$file->method('isEncrypted')->willReturn($encrypted);
		$file->method('getSize')->willReturn(strlen($archive));
		$file->method('fopen')->willReturnCallback(static function () use ($archive, &$downloads, $during) {
			$during && $during();
			$downloads++;
			$stream = fopen('php://temp', 'w+b');
			fwrite($stream, $archive);
			rewind($stream);
			return $stream;
		});
		return $file;
	}

	private function page(ZipEntryService $service, \OCP\Files\File $file): string|false {
		$archive = $service->open($file);
		return $archive->zip->getFromName('index.html');
	}

	/** @param callable(ZipEntryService, string): void $test */
	private function withCopies(callable $test): void {
		$directory = sys_get_temp_dir() . '/elpx_copies_' . bin2hex(random_bytes(8));
		mkdir($directory, 0700);
		$temp = $this->createMock(\OCP\ITempManager::class);
		$temp->method('getTempBaseDir')->willReturn($directory);
		try {
			$config = $this->createMock(\OCP\IConfig::class);
			$config->method('getSystemValueString')->with('instanceid')->willReturn('school');
			$test(new ZipEntryService(temp: $temp, config: $config), $directory);
		} finally {
			array_map(unlink(...), glob($directory . '/*'));
			rmdir($directory);
		}
	}

	public function testReusesOnePrivateCopyPerRevisionOfARemotePackage(): void {
		$this->withCopies(function (ZipEntryService $service, string $directory): void {
			$downloads = 0;
			$first = $this->remoteFile($this->createTestArchive('index.html', 'one'), 'rev1', $downloads);
			self::assertSame('index.html', $service->viewerEntry($first));
			$open = $service->open($first);
			self::assertSame('one', $open->zip->getFromName('index.html'));
			self::assertSame(1, $downloads);
			$copies = glob($directory . '/*');
			self::assertCount(1, $copies);
			// Core's cron deletes idle files with this prefix.
			self::assertStringStartsWith('oc_tmp_', basename($copies[0]));
			self::assertSame(0600, fileperms($copies[0]) & 0777);

			$second = $this->remoteFile($this->createTestArchive('index.html', 'two'), 'rev2', $downloads);
			self::assertSame('two', $this->page($service, $second));
			$other = $this->remoteFile($this->createTestArchive('index.html', 'other'), 'rev1', $downloads, id: 43);
			self::assertSame('other', $this->page($service, $other));
			self::assertSame(3, $downloads);

			// Eviction must not break a response that is still being sent.
			array_map(unlink(...), glob($directory . '/*'));
			self::assertSame('one', $open->zip->getFromName('index.html'));
			self::assertSame('one', $this->page($service, $first));
			self::assertSame(4, $downloads);
		});
	}

	public function testCopiesBelongToOneInstanceEvenWithTheSameIdsAndTemporaryDirectory(): void {
		$this->withCopies(function (ZipEntryService $service, string $directory): void {
			$downloads = 0;
			$first = $this->remoteFile($this->createTestArchive('index.html', 'one'), 'rev1', $downloads);
			$second = $this->remoteFile($this->createTestArchive('index.html', 'two'), 'rev1', $downloads);
			self::assertSame('one', $this->page($service, $first));
			$other = \OCA\ExeLearning\Service\PackageArchive::open($second, $directory, 'other');
			self::assertSame('two', $other->zip->getFromName('index.html'));
			self::assertSame(2, $downloads);
		});
	}

	public function testReplacesACopyItCannotTrust(): void {
		$this->withCopies(function (ZipEntryService $service, string $directory): void {
			$downloads = 0;
			$file = $this->remoteFile($this->createTestArchive('index.html', 'good'), 'rev1', $downloads);
			$service->open($file);
			[$copy] = glob($directory . '/*');
			$planted = $this->createTestArchive('index.html', 'planted');
			$tampering = [
				'readable by others' => static fn () => file_put_contents($copy, $planted) && chmod($copy, 0644),
				'link' => static function () use ($copy, $directory, $planted): void {
					unlink($copy);
					file_put_contents($directory . '/target', $planted);
					chmod($directory . '/target', 0600);
					symlink($directory . '/target', $copy);
				},
				'damaged' => static fn () => file_put_contents($copy, 'damaged'),
				'empty' => static fn () => file_put_contents($copy, ''),
			];
			foreach ($tampering as $case => $tamper) {
				$tamper();
				clearstatcache();
				self::assertSame('good', $this->page($service, $file), $case);
			}
			self::assertSame(5, $downloads);
		});
	}

	public function testBoundsTheCopiesByIdleTimeAndTotalSize(): void {
		$this->withCopies(function (ZipEntryService $service, string $directory): void {
			$downloads = 0;
			$archive = $this->createTestArchive('index.html', 'ok');
			$service->open($this->remoteFile($archive, 'seed', $downloads));
			[$seed] = glob($directory . '/*');
			$prefix = substr($seed, 0, -64);
			unlink($seed);
			// Sparse files: the sizes count, the disk is not used.
			$copies = ['idle' => [1, 7200], 'oldest' => [500, 300], 'middle' => [500, 200], 'recent' => [500, 100]];
			foreach ($copies as $name => [$megabytes, $age]) {
				$handle = fopen($prefix . $name, 'w');
				ftruncate($handle, $megabytes * 1024 * 1024);
				fclose($handle);
				touch($prefix . $name, time() - $age);
			}
			file_put_contents($directory . '/oc_tmp_unrelated', '');
			$service->open($this->remoteFile($archive, 'new', $downloads));
			self::assertFileDoesNotExist($prefix . 'idle');
			self::assertFileDoesNotExist($prefix . 'oldest');
			self::assertFileExists($prefix . 'middle');
			self::assertFileExists($prefix . 'recent');
			self::assertFileExists($directory . '/oc_tmp_unrelated');
			self::assertCount(4, glob($directory . '/*'));
		});
	}

	public function testReusingACopyAlsoDropsTheIdleOnes(): void {
		$this->withCopies(function (ZipEntryService $service, string $directory): void {
			$downloads = 0;
			$file = $this->remoteFile($this->createTestArchive('index.html', 'ok'), 'seed', $downloads);
			$service->open($file);
			[$seed] = glob($directory . '/*');
			$idle = substr($seed, 0, -64) . 'idle';
			file_put_contents($idle, 'x');
			touch($idle, time() - 7200);
			clearstatcache();
			// Every asset of a page reuses the copy. Only the first in a minute looks at the others.
			self::assertSame('ok', $this->page($service, $file));
			self::assertFileExists($idle);
			touch($seed, time() - 61);
			clearstatcache();
			self::assertSame('ok', $this->page($service, $file));
			self::assertSame(1, $downloads);
			self::assertFileDoesNotExist($idle);
			self::assertFileExists($seed);
			clearstatcache();
			self::assertGreaterThan(time() - 60, filemtime($seed));
		});
	}

	public function testCountsTheCopiesThatOthersFinishedDuringADownload(): void {
		$this->withCopies(function (ZipEntryService $service, string $directory): void {
			$downloads = 0;
			$archive = $this->createTestArchive('index.html', 'ok');
			$service->open($this->remoteFile($archive, 'seed', $downloads));
			$prefix = substr(glob($directory . '/*')[0], 0, -64);
			$service->open($this->remoteFile($archive, 'new', $downloads, during: static function () use ($prefix): void {
				foreach ([300, 200, 100] as $age) {
					$handle = fopen($prefix . $age, 'w');
					ftruncate($handle, 500 * 1024 * 1024);
					fclose($handle);
					touch($prefix . $age, time() - $age);
				}
			}));
			self::assertFileDoesNotExist($prefix . '300');
			self::assertFileExists($prefix . '100');
		});
	}

	public function testNeverKeepsAPlaintextCopyOfAnEncryptedPackage(): void {
		$this->withCopies(function (ZipEntryService $service, string $directory): void {
			$downloads = 0;
			$file = $this->remoteFile($this->createTestArchive('index.html', 'secret'), 'rev1', $downloads, encrypted: true);
			$open = $service->open($file);
			self::assertSame('secret', $open->zip->getFromName('index.html'));
			unset($open);
			self::assertSame([], glob($directory . '/*'));
		});
	}

	/**
	 * Builds a ZIP archive at a temporary local path.
	 *
	 * @param array<string, string> $entries
	 */
	private function createArchiveFile(array $entries): string {
		$archivePath = tempnam(sys_get_temp_dir(), 'elpx_test_');
		self::assertNotFalse($archivePath);
		$zip = new \ZipArchive();
		self::assertTrue($zip->open($archivePath, \ZipArchive::OVERWRITE) === true);
		foreach ($entries as $name => $contents) {
			$zip->addFromString($name, $contents);
		}
		$zip->close();
		return $archivePath;
	}

	/**
	 * Builds a minimal in-memory ZIP archive and returns its raw bytes.
	 */
	private function createTestArchive(string $entryName, string $entryContents): string {
		$archivePath = tempnam(sys_get_temp_dir(), 'elpx_test_');
		self::assertNotFalse($archivePath);
		$zip = new \ZipArchive();
		self::assertTrue($zip->open($archivePath, \ZipArchive::OVERWRITE) === true);
		$zip->addFromString($entryName, $entryContents);
		$zip->close();
		$archive = file_get_contents($archivePath);
		@unlink($archivePath);
		self::assertIsString($archive);
		return $archive;
	}

	/**
	 * Mocks a Nextcloud `File` whose storage reports `$localPath` as the
	 * local path (any value `ZipEntryService` should NOT be able to open
	 * directly — e.g. a virtual path or an empty string) and whose
	 * `fopen()` streams the given archive bytes.
	 */
	private function createFakeFile(string $archive, string|false|null $localPath): \OCP\Files\File {
		$storage = new class($localPath) {
			public function __construct(
				private readonly string|false|null $localPath,
			) {
			}

			public function isLocal(): bool {
				return true;
			}

			public function getLocalFile(string $path): string|false|null {
				return $this->localPath;
			}
		};

		$file = $this->createMock(\OCP\Files\File::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('files/package.elpx');
		$file->method('fopen')->with('rb')->willReturnCallback(
			static function () use ($archive) {
				$stream = fopen('php://temp', 'w+b');
				fwrite($stream, $archive);
				rewind($stream);
				return $stream;
			},
		);

		return $file;
	}
}

interface RemoteStorage {
	public function isLocal(): bool;
	public function getLocalFile(string $path): string|false;
}
