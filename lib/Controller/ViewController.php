<?php

declare(strict_types=1);

namespace OCA\ExeLearning\Controller;

use OCA\ExeLearning\AppInfo\Application;
use OCA\ExeLearning\Service\EditorAssetService;
use OCA\ExeLearning\Service\ElpxPackageService;
use OCA\ExeLearning\Service\PackageResponse;
use OCA\ExeLearning\Service\ViewerGrant;
use OCA\ExeLearning\Service\ZipEntryService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Util;

/**
 * Full-page preview of an `.elpx` package. Renders the package's internal
 * `index.html` inside an opaque iframe backed by a read grant for one revision, with
 * a thin toolbar that exposes a pencil "Edit" button for switching to the
 * eXeLearning editor.
 *
 * The Viewer modal handler is intentionally not used: its built-in chrome
 * (play / three-dots / close) cannot be customised, and we want a clean
 * full-bleed preview with a single Edit affordance.
 */
class ViewController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly ElpxPackageService $packageService,
		private readonly IInitialState $initialState,
		private readonly EditorAssetService $editorAssets,
		private readonly ZipEntryService $entries,
		private readonly ViewerGrant $grants,
		private readonly IConfig $config,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(?int $fileId = null, ?string $path = null, ?string $mode = null): TemplateResponse|DataResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
		}

		$file = null;
		if ($fileId !== null && $fileId > 0) {
			try {
				$file = $this->packageService->getForUserById($user->getUID(), $fileId);
			} catch (NotFoundException|NotPermittedException) {
				$file = null;
			}
		} elseif ($path !== null && $path !== '') {
			try {
				$file = $this->packageService->getForUserByPath($user->getUID(), $path);
			} catch (NotFoundException|NotPermittedException) {
				$file = null;
			}
		}

		$grant = null;
		$editing = $mode === 'editor' && $file?->isUpdateable() && $this->editorAssets->isAvailable();
		if ($file !== null) {
			$entry = $editing ? null : $this->entries->viewerEntry($file);
			// An opaque frame bypasses Playground's virtual server and would send the grant to its static host.
			if ($entry === 'index.html' || $entry === 'index.htm') {
				if ($this->config->getSystemValueBool('exelearning.playground')) {
					$entry = 'playground';
				} else {
					$grant = $this->grants->issue($file, $user->getUID());
				}
			}
			$this->initialState->provideInitialState('file', [
				'id' => $file->getId(),
				'name' => $file->getName(),
				'path' => $file->getPath(),
				'mtime' => $file->getMTime(),
				'etag' => $file->getEtag(),
				'writable' => $file->isUpdateable(),
				'entry' => $entry,
				'grant' => $grant,
				'grantLifetime' => ViewerGrant::LIFETIME,
				'autoRenew' => $grant !== null && $this->config->getSystemValueBool('session_keepalive', true),
			]);
		}
		$this->initialState->provideInitialState('initialMode', $editing ? 'editor' : 'preview');

		$response = new TemplateResponse(Application::APP_ID, 'view', [], TemplateResponse::RENDER_AS_USER);
		$response->addHeader('Cache-Control', 'private, no-store');
		$csp = new ContentSecurityPolicy();
		// A custom frame-src list replaces Nextcloud's default for local frames.
		$csp->addAllowedFrameDomain("'self'");
		foreach (PackageResponse::PLAYER_ORIGINS as $origin) {
			$csp->addAllowedFrameDomain($origin);
		}
		$response->setContentSecurityPolicy($csp);

		if ($grant !== null) {
			Util::addScript(Application::APP_ID, 'exe_external_media/exe-external-media-host.min');
			// Nextcloud keeps fullscreen and autoplay to its own origin. The course frame has
			// none, so only the wildcard lets a game in it, or a player over it, use fullscreen.
			$features = $response->getFeaturePolicy();
			$features->addAllowedFullScreenDomain('*');
			// A player is another origin. Without its name here Chrome refuses the start that
			// follows the learner's Start, and the learner has to press Play as well.
			foreach (PackageResponse::PLAYER_ORIGINS as $origin) {
				$features->addAllowedAutoplayDomain($origin);
			}
		}
		Util::addScript(Application::APP_ID, 'exelearning-view');
		return $response;
	}

	/**
	 * The open view page keeps its frame's grant valid. The grant is in the body
	 * so that it stays out of access logs.
	 *
	 * Public only so that a missing session gets a 403. Nextcloud's 401 makes its
	 * frontend leave for the login page, which would lose the learner's progress.
	 */
	#[PublicPage]
	public function renew(string $grant): DataResponse {
		$user = $this->userSession->getUser();
		return $user !== null && $this->grants->renew($grant, $user->getUID())
			? new DataResponse(['renewed' => true])
			: new DataResponse(['error' => 'Cannot renew'], Http::STATUS_FORBIDDEN);
	}
}
