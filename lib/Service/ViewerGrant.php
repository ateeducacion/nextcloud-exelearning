<?php

declare(strict_types=1);

namespace OCA\ExeLearning\Service;

use OCA\ExeLearning\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Security\ICrypto;

/**
 * An opaque frame cannot depend on Nextcloud session cookies. Delegate read
 * access to one revision, without exposing the account name in the URL.
 *
 * The frame cannot change its URL without losing the learner's progress. While
 * the view page is open it asks for more time for the same grant. The new expiry
 * is a preference of that user, because the grant itself cannot change.
 */
class ViewerGrant {
	private const PURPOSE = 'exelearning.read.v1';
	private const RENEWAL_PREFIX = 'renewed-grant-';
	public const LIFETIME = 3600;

	public function __construct(
		private readonly ICrypto $crypto,
		private readonly ITimeFactory $clock,
		private readonly IUserManager $users,
		private readonly ElpxPackageService $packages,
		private readonly IConfig $config,
	) {
	}

	public function issue(File $file, string $uid): string {
		$now = $this->clock->getTime();
		// Not while renewing: pages that wake together would delete each other's renewal.
		foreach ($this->config->getUserKeys($uid, Application::APP_ID) as $key) {
			if (str_starts_with($key, self::RENEWAL_PREFIX)
				&& (int)$this->config->getUserValue($uid, Application::APP_ID, $key, '0') <= $now) {
				$this->config->deleteUserValue($uid, Application::APP_ID, $key);
			}
		}
		$data = json_encode([self::PURPOSE, $uid, $file->getId(), $file->getEtag(),
			$now + self::LIFETIME], JSON_THROW_ON_ERROR);
		return rtrim(strtr(base64_encode($this->crypto->encrypt($data)), '+/', '-_'), '=');
	}

	public function resolve(string $grant): ?File {
		$data = $this->read($grant);
		if ($data === null) {
			return null;
		}
		return $this->revision(...$data);
	}

	/**
	 * Extend an active grant. A lapsed grant must never become valid again.
	 *
	 * @param string $uid The user of the current session, never one named by the request.
	 * @return bool False if it is not this user's grant or they can no longer read that revision.
	 */
	public function renew(string $grant, string $uid): bool {
		$data = $this->read($grant);
		if ($data === null || $data[0] !== $uid || $this->revision(...$data) === null) {
			return false;
		}
		$this->config->setUserValue($uid, Application::APP_ID, self::renewalKey($grant),
			(string)($this->clock->getTime() + self::LIFETIME));
		return true;
	}

	private static function renewalKey(string $grant): string {
		return self::RENEWAL_PREFIX . substr(hash('sha256', $grant), 0, 40);
	}

	/** @return array{string, int, string}|null User, file and ETag of an active grant. */
	private function read(string $grant): ?array {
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
		if (!is_string($uid) || !is_int($id) || !is_string($etag) || $etag === '' || !is_int($expires)) {
			return null;
		}
		$now = $this->clock->getTime();
		if ($expires <= $now
			&& (int)$this->config->getUserValue($uid, Application::APP_ID, self::renewalKey($grant), '0') <= $now) {
			return null;
		}
		return [$uid, $id, $etag];
	}

	/** The file, if the account is active and can still read this exact revision. */
	private function revision(string $uid, int $id, string $etag): ?File {
		if (!$this->users->get($uid)?->isEnabled()) {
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
