<?php

declare(strict_types=1);

namespace OCA\ExeLearning\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IUserManager;
use OCP\Security\ICrypto;

/**
 * An opaque frame cannot depend on Nextcloud session cookies. Delegate read
 * access to one revision, without exposing the account name in the URL.
 */
class ViewerGrant {
	private const PURPOSE = 'exelearning.read.v1';
	private const LIFETIME = 3600;

	public function __construct(
		private readonly ICrypto $crypto,
		private readonly ITimeFactory $clock,
		private readonly IUserManager $users,
		private readonly ElpxPackageService $packages,
	) {
	}

	public function issue(File $file, string $uid): string {
		$data = json_encode([self::PURPOSE, $uid, $file->getId(), $file->getEtag(),
			$this->clock->getTime() + self::LIFETIME], JSON_THROW_ON_ERROR);
		return rtrim(strtr(base64_encode($this->crypto->encrypt($data)), '+/', '-_'), '=');
	}

	public function resolve(string $grant): ?File {
		if ($grant === '' || strlen($grant) > 2048) {
			return null;
		}
		$encrypted = base64_decode(strtr($grant, '-_', '+/'), true);
		if ($encrypted === false) {
			return null;
		}
		try {
			$data = json_decode($this->crypto->decrypt($encrypted), true, 3, JSON_THROW_ON_ERROR);
		} catch (\Exception) {
			return null;
		}
		if (!is_array($data) || !array_is_list($data) || count($data) !== 5 || $data[0] !== self::PURPOSE) {
			return null;
		}
		[, $uid, $id, $etag, $expires] = $data;
		if (!is_string($uid) || !is_int($id) || !is_string($etag) || $etag === ''
			|| !is_int($expires) || $expires <= $this->clock->getTime() || !$this->users->get($uid)?->isEnabled()) {
			return null;
		}
		try {
			$file = $this->packages->getForUserById($uid, $id);
			return $file->getEtag() === $etag ? $file : null;
		} catch (NotFoundException|NotPermittedException) {
			return null;
		}
	}
}
