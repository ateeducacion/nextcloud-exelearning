<?php

declare(strict_types=1);

namespace OCA\ExeLearning\Tests\Unit\Controller;

use OCA\ExeLearning\AppInfo\Application;
use OCA\ExeLearning\Controller\ViewController;
use OCA\ExeLearning\Service\EditorAssetService;
use OCA\ExeLearning\Service\ElpxPackageService;
use OCA\ExeLearning\Service\ViewerGrant;
use OCA\ExeLearning\Service\ZipEntryService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Services\IInitialState;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Util;
use PHPUnit\Framework\TestCase;

final class ViewControllerTest extends TestCase {
	private IUserSession $session;
	private ElpxPackageService $packages;
	private InitialStateRecorder $initialState;
	private ViewController $controller;
	private EditorAssetService $editor;
	private ZipEntryService $entries;
	private ViewerGrant $grants;
	private IConfig $config;

	protected function setUp(): void {
		Util::reset();
		$this->session = $this->createMock(IUserSession::class);
		$this->packages = $this->createMock(ElpxPackageService::class);
		$this->initialState = new InitialStateRecorder();
		$this->editor = $this->createMock(EditorAssetService::class);
		$this->entries = $this->createMock(ZipEntryService::class);
		$this->grants = $this->createMock(ViewerGrant::class);
		$this->config = $this->createMock(IConfig::class);
		$this->controller = new ViewController(
			'exelearning',
			$this->createMock(IRequest::class),
			$this->session,
			$this->packages,
			$this->initialState,
			$this->editor,
			$this->entries,
			$this->grants,
			$this->config,
		);
	}

	public function testPlaygroundDoesNotSendAReadGrantToTheStaticHost(): void {
		$this->authenticate();
		$this->config->expects(self::once())->method('getSystemValueBool')->with('exelearning.playground')->willReturn(true);
		$this->packages->method('getForUserById')->willReturn($this->packageFile());
		$this->entries->method('viewerEntry')->willReturn('index.html');
		$this->grants->expects(self::never())->method('issue');
		$this->assertPageStateAndPolicy($this->controller->index(42), 'preview');
		self::assertSame('playground', $this->initialState->states['file']['entry']);
		self::assertNull($this->initialState->states['file']['grant']);
	}

	public function testReadOnlyFileNeverEntersEditorOrGrantsLegacyContent(): void {
		$this->authenticate();
		$this->editor->method('isAvailable')->willReturn(true);
		$this->packages->method('getForUserById')->willReturn($this->packageFile(false));
		$this->entries->expects(self::once())->method('viewerEntry')->willReturn('legacy');
		$this->grants->expects(self::never())->method('issue');
		$this->assertPageStateAndPolicy($this->controller->index(42, mode: 'editor'), 'preview');
		self::assertSame('legacy', $this->initialState->states['file']['entry']);
		self::assertNull($this->initialState->states['file']['grant']);
	}

	public function testFallsBackToPreviewWhenTheEditorIsIncompatible(): void {
		$this->authenticate();
		$this->packages->method('getForUserById')->willReturn($this->packageFile());
		$this->entries->expects(self::once())->method('viewerEntry')->willReturn(null);
		$this->grants->expects(self::never())->method('issue');
		$this->assertPageStateAndPolicy($this->controller->index(42, mode: 'editor'), 'preview');
	}

	public function testRequiresAuthentication(): void {
		$this->session->method('getUser')->willReturn(null);

		$response = $this->controller->index(fileId: 42);

		self::assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		self::assertSame(['error' => 'Not authenticated'], $response->getData());
	}

	public function testProvidesFileStateWhenResolvedById(): void {
		$this->authenticate();
		$file = $this->packageFile();
		$this->packages->expects(self::once())
			->method('getForUserById')
			->with('alice', 42)
			->willReturn($file);

		$this->entries->expects(self::once())->method('viewerEntry')->with($file)->willReturn('index.html');
		$this->grants->expects(self::once())->method('issue')->with($file, 'alice')->willReturn('read-grant');
		$response = $this->controller->index(fileId: 42);

		self::assertSame('private, no-store', $response->getHeaders()['Cache-Control']);
		self::assertSame([
			'id' => 42,
			'name' => 'lesson.elpx',
			'path' => '/Lessons/lesson.elpx',
			'mtime' => 123456,
			'etag' => 'etag-1',
			'writable' => true,
			'entry' => 'index.html',
			'grant' => 'read-grant',
			'grantLifetime' => 3600,
			'autoRenew' => false,
		], $this->initialState->states['file']);
		$this->assertPageStateAndPolicy($response, 'preview');
	}

	public function testKeepaliveRespectsTheSystemPreference(): void {
		$this->authenticate();
		$this->packages->method('getForUserById')->willReturn($this->packageFile());
		$this->entries->method('viewerEntry')->willReturn('index.html');
		$this->grants->method('issue')->willReturn('read-grant');
		$this->config->method('getSystemValueBool')->willReturnCallback(static fn ($key, $default = false) => $default);
		$this->controller->index(42);
		self::assertTrue($this->initialState->states['file']['autoRenew']);
	}

	public function testProvidesFileStateWhenResolvedByPathAndEditorMode(): void {
		$this->authenticate();
		$file = $this->packageFile();
		$this->packages->expects(self::once())
			->method('getForUserByPath')
			->with('alice', 'Lessons/lesson.elpx')
			->willReturn($file);

		$this->editor->expects(self::once())->method('isAvailable')->willReturn(true);
		$this->grants->expects(self::never())->method('issue');
		$this->entries->expects(self::never())->method('viewerEntry');
		$response = $this->controller->index(path: 'Lessons/lesson.elpx', mode: 'editor');

		self::assertSame(42, $this->initialState->states['file']['id']);
		$this->assertPageStateAndPolicy($response, 'editor');
	}

	public function testLookupErrorsStillRenderPageWithoutFileState(): void {
		$this->authenticate();
		$this->packages->expects(self::exactly(2))
			->method('getForUserById')
			->willReturnOnConsecutiveCalls(
				self::throwException(new NotFoundException('missing')),
				self::throwException(new NotPermittedException('denied')),
			);

		$missing = $this->controller->index(fileId: 42);
		$denied = $this->controller->index(fileId: 43);

		self::assertSame(Http::STATUS_OK, $missing->getStatus());
		self::assertSame(Http::STATUS_OK, $denied->getStatus());
		self::assertArrayNotHasKey('file', $this->initialState->states);
	}

	public function testPathLookupErrorAndEmptySelectionRenderPreview(): void {
		$this->authenticate();
		$this->packages->method('getForUserByPath')->willThrowException(new NotFoundException('missing'));

		$failed = $this->controller->index(path: 'missing.elpx');
		self::assertSame(Http::STATUS_OK, $failed->getStatus());
		self::assertArrayNotHasKey('file', $this->initialState->states);

		$this->initialState->states = [];
		Util::reset();
		$empty = $this->controller->index(path: '');
		$this->assertPageStateAndPolicy($empty, 'preview');
	}

	public function testRenewsAGrantOnlyForTheSignedInReader(): void {
		$this->authenticate();
		$this->grants->expects(self::exactly(2))->method('renew')->with('read-grant', 'alice')->willReturn(true, false);
		$renewed = $this->controller->renew('read-grant');
		self::assertSame(Http::STATUS_OK, $renewed->getStatus());
		self::assertSame(['renewed' => true], $renewed->getData());
		self::assertSame(Http::STATUS_FORBIDDEN, $this->controller->renew('read-grant')->getStatus());
	}

	public function testRenewingRequiresASessionAndACsrfToken(): void {
		$this->session->method('getUser')->willReturn(null);
		$this->grants->expects(self::never())->method('renew');
		// Core answers any 401 by sending the whole tab to the login page.
		self::assertSame(Http::STATUS_FORBIDDEN, $this->controller->renew('read-grant')->getStatus());
		$attributes = array_map(static fn ($attribute) => $attribute->getName(),
			(new \ReflectionMethod(ViewController::class, 'renew'))->getAttributes());
		self::assertSame([\OCP\AppFramework\Http\Attribute\PublicPage::class], $attributes);
	}

	private function authenticate(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->session->method('getUser')->willReturn($user);
	}

	private function packageFile(bool $writable = true): File {
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(42);
		$file->method('getName')->willReturn('lesson.elpx');
		$file->method('getPath')->willReturn('/Lessons/lesson.elpx');
		$file->method('getMTime')->willReturn(123456);
		$file->method('getEtag')->willReturn('etag-1');
		$file->method('isUpdateable')->willReturn($writable);
		return $file;
	}

	private function assertPageStateAndPolicy(object $response, string $mode): void {
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame($mode, $this->initialState->states['initialMode']);
		$framesCourse = isset($this->initialState->states['file']['grant']);
		$scripts = [];
		if ($framesCourse) {
			$scripts[] = [Application::APP_ID, 'exe_external_media/exe-external-media-host.min'];
		}
		$scripts[] = [Application::APP_ID, 'exelearning-view'];
		self::assertSame($scripts, Util::$scripts);
		$policy = $response->getContentSecurityPolicy();
		self::assertNotNull($policy);
		self::assertSame([], $policy->workerSrc);
		self::assertSame([], $policy->scriptDomains);
		self::assertSame([], $policy->connectDomains);
		// Every origin the shared host builds a player address from.
		$players = [
			'https://www.youtube-nocookie.com',
			'https://player.vimeo.com',
			'https://www.dailymotion.com',
			'https://geo.dailymotion.com',
			'https://mediateca.educa.madrid.org',
		];
		self::assertSame(["'self'", ...$players], $policy->frameDomains);
		// Only a page that frames a course widens Nextcloud's defaults. The course frame has no
		// origin, so the wildcard is the one form that reaches its games. Each player may start its video.
		$features = $response->getFeaturePolicy();
		self::assertSame($framesCourse ? ["'self'", '*'] : ["'self'"], $features->fullscreenDomains);
		self::assertSame($framesCourse ? ["'self'", ...$players] : ["'self'"], $features->autoplayDomains);
	}
}

final class InitialStateRecorder implements IInitialState {
	/** @var array<string, mixed> */
	public array $states = [];

	public function provideLazyInitialState(string $key, \Closure $callback): void {
		$this->states[$key] = $callback();
	}

	public function provideInitialState(string $key, mixed $value): void {
		$this->states[$key] = $value;
	}
}
