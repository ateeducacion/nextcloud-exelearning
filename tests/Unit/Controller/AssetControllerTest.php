<?php

declare(strict_types=1);

namespace OCA\ExeLearning\Tests\Unit\Controller;

use OCA\ExeLearning\Controller\AssetController;
use OCA\ExeLearning\Service\PackageResponse;
use OCA\ExeLearning\Service\ViewerGrant;
use OCA\ExeLearning\Service\ZipEntryService;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;
use OCP\Files\File;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class AssetControllerTest extends TestCase {
	private ViewerGrant $grants;
	private File $file;
	private string $path;
	private string $media;

	protected function setUp(): void {
		$GLOBALS['removedHeaders'] = [];
		$this->grants = $this->createMock(ViewerGrant::class);
		$this->file = $this->createMock(File::class);
		$this->file->method('getEtag')->willReturn('rev42');
		$this->path = tempnam(sys_get_temp_dir(), 'nc-view-');
		$zip = new ZipArchive();
		self::assertTrue($zip->open($this->path, ZipArchive::OVERWRITE));
		$this->media = str_repeat('0123456789', 16000);
		foreach (['stored.mp4', 'media/clip.mp4'] as $name) {
			$zip->addFromString($name, $this->media);
		}
		$zip->setCompressionName('stored.mp4', ZipArchive::CM_STORE);
		$zip->addFromString('index.html', '<!doctype html><head><title>Lesson</title></head>' . $this->media);
		$zip->addFromString('html/page.htm', '<!doctype html><p>Lesson</p>');
		$zip->addFromString('bare.html', 'Lesson');
		$zip->addFromString('content/resources/site/index.html', 'Embedded website');
		$zip->addFromString('img/heart.svg', '<svg/>');
		$zip->addFromString('data.bin', 'data');
		$zip->addFromString('module.mjs', 'export {}');
		$zip->addFromString('empty.txt', '');
		$zip->close();
		$this->file->method('getStorage')->willReturn(new class($this->path) {
			public function __construct(
				private string $path,
			) {
			}

			public function isLocal(): bool {
				return true;
			}

			public function getLocalFile(): string {
				return $this->path;
			}
		});
	}

	protected function tearDown(): void {
		unlink($this->path);
	}

	private function fetch(string $entry, array $headers = [], string $method = 'GET'): Response {
		$request = $this->createMock(IRequest::class);
		$request->method('getHeader')->willReturnCallback(static fn ($name) => $headers[$name] ?? '');
		$request->method('getMethod')->willReturn($method);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkTo')->willReturn('/cloud/custom_apps/exelearning/js/exe_external_media/exe-external-media-child.min.js');
		$urls->method('linkToRouteAbsolute')->willReturn('https://nc.test/cloud/index.php/apps/exelearning/content/grant/index.html');
		$controller = new AssetController('exelearning', $request, $this->grants, new ZipEntryService(), $urls);
		return $controller->fetch('grant', $entry);
	}

	private function body(Response $response): string {
		self::assertInstanceOf(PackageResponse::class, $response);
		$body = '';
		$output = $this->createMock(IOutput::class);
		$output->method('setOutput')->willReturnCallback(static function (string $chunk) use (&$body): void {
			self::assertLessThanOrEqual(65536, strlen($chunk));
			$body .= $chunk;
		});
		$response->callback($output);
		return $body;
	}

	public function testMissingGrantAndNonCanonicalPathReturnTheSameEmptyError(): void {
		$this->grants->expects(self::once())->method('resolve')->with('grant')->willReturn(null);
		foreach (['images//shape.png', 'index.html'] as $entry) {
			$response = $this->fetch($entry);
			self::assertSame(404, $response->getStatus());
			self::assertStringContainsString('sandbox', $response->getHeaders()['Content-Security-Policy']);
		}
	}

	public function testMissingEntryOrUnreadableArchiveIsNotServed(): void {
		$this->grants->method('resolve')->willReturn($this->file);
		self::assertSame(404, $this->fetch('missing.js')->getStatus());
		file_put_contents($this->path, 'unreadable archive');
		self::assertSame(404, $this->fetch('index.html')->getStatus());
	}

	public function testAppliesSandboxEvenOnDirectNavigationAndBootstrapsNestedPages(): void {
		$this->grants->method('resolve')->willReturn($this->file);
		$original = hash_file('sha256', $this->path);
		foreach (['index.html', 'html/page.htm', 'bare.html'] as $entry) {
			$response = $this->fetch($entry);
			$headers = $response->getHeaders();
			self::assertSame(200, $response->getStatus());
			self::assertSame('text/html; charset=utf-8', $headers['Content-Type']);
			self::assertSame('nosniff', $headers['X-Content-Type-Options']);
			self::assertSame('no-referrer', $headers['Referrer-Policy']);
			self::assertSame('*', $headers['Access-Control-Allow-Origin']);
			self::assertArrayNotHasKey('Access-Control-Allow-Credentials', $headers);
			self::assertStringContainsString('no-store', $headers['Cache-Control']);
			// A game's fullscreen button needs it in the page's own policy, whatever the frame allows.
			self::assertSame('camera=(), microphone=(), geolocation=(), payment=(), fullscreen=(self)', $headers['Permissions-Policy']);
			$csp = $headers['Content-Security-Policy'];
			self::assertStringContainsString('sandbox allow-scripts allow-forms allow-downloads;', $csp);
			self::assertStringNotContainsString('allow-same-origin', $csp);
			self::assertStringContainsString("; frame-src 'self'", $csp);
			self::assertStringContainsString("connect-src 'self' https://nc.test/cloud/index.php/apps/exelearning/content/grant/;", $csp);
			$html = $this->body($response);
			self::assertSame((string)strlen($html), $headers['Content-Length']);
			self::assertSame(1, substr_count($html, 'exe-external-media-child.min.js'));
			self::assertLessThan(strpos($html, 'Lesson'), strpos($html, '<script'));
			self::assertStringNotContainsString('exe-external-media-host', $html);
			$partial = $this->fetch($entry, ['Range' => 'bytes=3-60']);
			self::assertSame(substr($html, 3, 58), $this->body($partial));
		}
		$partial = $this->fetch('index.html', ['Range' => 'bytes=-12']);
		self::assertSame(substr($this->media, -12), $this->body($partial));
		self::assertSame($original, hash_file('sha256', $this->path));
	}

	#[DataProvider('assets')]
	public function testNonPageTypesAreNeverExecutableDocuments(string $name, string $mime, string $value): void {
		$this->grants->method('resolve')->willReturn($this->file);
		$response = $this->fetch($name);
		self::assertSame($mime, $response->getHeaders()['Content-Type']);
		self::assertStringStartsWith("sandbox; default-src 'none'", $response->getHeaders()['Content-Security-Policy']);
		self::assertSame($value, $this->body($response));
	}

	public function testOnlyEmbeddedWebsitesCanBeFramedByAnOpaquePackagePage(): void {
		$this->grants->method('resolve')->willReturn($this->file);
		$page = $this->fetch('content/resources/site/index.html');
		self::assertStringStartsWith('sandbox allow-scripts ', $page->getHeaders()['Content-Security-Policy']);
		self::assertStringNotContainsString('frame-ancestors', $page->getHeaders()['Content-Security-Policy']);
		$this->body($page);
		self::assertSame(['X-Frame-Options'], $GLOBALS['removedHeaders']);

		$GLOBALS['removedHeaders'] = [];
		foreach (['index.html', 'html/page.htm', 'img/heart.svg', 'data.bin', 'empty.txt'] as $entry) {
			$asset = $this->fetch($entry);
			self::assertStringContainsString("frame-ancestors 'self'", $asset->getHeaders()['Content-Security-Policy']);
			$this->body($asset);
		}
		self::assertSame([], $GLOBALS['removedHeaders']);
	}

	public static function assets(): iterable {
		yield ['img/heart.svg', 'image/svg+xml', '<svg/>'];
		yield ['data.bin', 'application/octet-stream', 'data'];
		yield ['module.mjs', 'text/javascript; charset=utf-8', 'export {}'];
		yield ['empty.txt', 'text/plain; charset=utf-8', ''];
	}

	public function testPlansRangesAndConditionalReadsForStoredAndDeflatedEntries(): void {
		$this->grants->method('resolve')->willReturn($this->file);
		foreach (['stored.mp4', 'media/clip.mp4'] as $entry) {
			$head = $this->fetch($entry, [], 'HEAD');
			$headers = $head->getHeaders();
			self::assertSame('video/mp4', $headers['Content-Type']);
			self::assertSame('bytes', $headers['Accept-Ranges']);
			self::assertSame('160000', $headers['Content-Length']);
			self::assertSame('', $this->body($head));
			$tail = $this->fetch($entry, ['Range' => 'bytes=130007-', 'If-Range' => $headers['ETag']]);
			self::assertSame(206, $tail->getStatus());
			self::assertSame('bytes 130007-159999/160000', $tail->getHeaders()['Content-Range']);
			self::assertSame(substr($this->media, 130007), $this->body($tail));
			$full = $this->fetch($entry, ['Range' => 'bytes=1-9', 'If-Range' => '"stale"']);
			self::assertSame(200, $full->getStatus());
			self::assertSame($this->media, $this->body($full));
			$cached = $this->fetch($entry, ['If-None-Match' => $headers['ETag']]);
			self::assertSame(304, $cached->getStatus());
			self::assertSame('', $this->body($cached));
			$invalid = $this->fetch($entry, ['Range' => 'bytes=160000-']);
			self::assertSame(416, $invalid->getStatus());
			self::assertSame('bytes */160000', $invalid->getHeaders()['Content-Range']);
			self::assertSame('', $this->body($invalid));
		}
	}
}
