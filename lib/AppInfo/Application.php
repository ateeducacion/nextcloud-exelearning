<?php

declare(strict_types=1);

namespace OCA\ExeLearning\AppInfo;

use OCA\ExeLearning\Preview\ElpxPreviewProvider;
use OCA\ExeLearning\Service\EditorAssetService;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Services\IInitialState;
use OCP\Util;

class Application extends App implements IBootstrap {
	public const APP_ID = 'exelearning';

	/** Modern eXeLearning package MIME, registered for both `.elp` and `.elpx`. */
	public const PRIMARY_MIME_TYPE = 'application/vnd.exelearning.elpx';

	/**
	 * MIMEs that unambiguously identify an eXeLearning archive on disk.
	 * Used by {@see \OCA\ExeLearning\Service\PermissionService::isElpxFile()}
	 * to decide whether to claim a file by MIME alone — extensions are
	 * still checked separately.
	 */
	public const VENDOR_MIME_TYPES = [
		self::PRIMARY_MIME_TYPE,
		'application/x-exelearning',
	];

	/**
	 * Broader list of MIMEs an `.elp(x)` file may carry on disk before the
	 * admin has registered the custom mapping (Nextcloud falls back to
	 * `application/zip` or `application/octet-stream` in that case). Kept
	 * for routing decisions where we already know the request is for an
	 * eXeLearning resource — do **not** use this for "is this an
	 * eXeLearning file" checks; that path needs `VENDOR_MIME_TYPES`
	 * combined with an extension check, otherwise every plain ZIP in
	 * the user's Files would be misclassified.
	 */
	public const ALLOWED_MIME_TYPES = [
		self::PRIMARY_MIME_TYPE,
		'application/x-exelearning',
		'application/zip',
		'application/octet-stream',
	];

	public function __construct(array $params = []) {
		parent::__construct(self::APP_ID, $params);
	}

	public function register(IRegistrationContext $context): void {
		// The modern preview-provider registration path. Nextcloud collects
		// these during the bootstrap phase, instantiates the provider lazily
		// when a matching MIME is previewed, and ensures the provider is
		// active for both web requests and CLI/cron preview generation —
		// the legacy `IPreview::registerProviderV2()` call in boot() only
		// covered some of those code paths.
		$context->registerPreviewProvider(ElpxPreviewProvider::class, ElpxPreviewProvider::MIME_REGEX);
	}

	public function boot(IBootContext $context): void {
		// Register the Files actions as an init script. Init scripts are
		// emitted by the server in <head>, so they exist before the Files app
		// collects actions.
		$context->injectFn(static function (IInitialState $state, EditorAssetService $editor): void {
			$state->provideLazyInitialState('editorAvailable', $editor->isAvailable(...));
		});
		Util::addInitScript(self::APP_ID, 'exelearning-main');
	}
}
