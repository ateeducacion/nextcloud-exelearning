<?php

declare(strict_types=1);

namespace OCA\ExeLearning\Controller;

use OCA\ExeLearning\Service\PackageArchive;
use OCA\ExeLearning\Service\PackageResponse;
use OCA\ExeLearning\Service\ViewerGrant;
use OCA\ExeLearning\Service\ZipEntryService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IURLGenerator;

/** The opaque viewer presents a read grant. Never substitute the caller's session. */
class AssetController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly ViewerGrant $grants,
		private readonly ZipEntryService $entries,
		private readonly IURLGenerator $urls,
	) {
		parent::__construct($appName, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	public function fetch(string $grant, string $path): Response {
		$missing = new Response(Http::STATUS_NOT_FOUND, [
			'Content-Security-Policy' => "sandbox; default-src 'none'",
			'Cache-Control' => 'no-store',
		]);
		$entry = $this->entries->normalizeEntry($path);
		if ($entry === null || ($file = $this->grants->resolve($grant)) === null) {
			return $missing;
		}
		$archive = PackageArchive::open($file);
		if ($archive === null || $archive->zip->numFiles > ZipEntryService::MAX_ENTRIES) {
			return $missing;
		}
		$stat = $archive->zip->statName($entry);
		if (!$stat || $stat['size'] < 0 || $stat['size'] > ZipEntryService::MAX_UNCOMPRESSED_SIZE_BYTES) {
			return $missing;
		}
		$stream = $archive->zip->getStream($entry);
		if (!is_resource($stream)) {
			return $missing;
		}
		return new PackageResponse($archive, $stream, $entry, $stat['size'], $file->getEtag(),
			$this->request, $this->urls, $grant);
	}
}
