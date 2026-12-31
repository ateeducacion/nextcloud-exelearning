<?php

declare(strict_types=1);

namespace OCA\ExeLearning\Service;

use OCP\Files\File;
use ZipArchive;

/** Keep the archive (and any private copy) alive until the last response byte. */
final class PackageArchive {
	// Core's cron deletes files named oc_tmp_* after an idle hour, if it shares this temporary directory.
	private const TEMPORARY_PREFIX = 'oc_tmp_elpx_';
	private const COPY_PREFIX = 'oc_tmp_exelearning_';
	private const MAX_COPIES_BYTES = 1024 * 1024 * 1024;
	private const MAX_IDLE_SECONDS = 3600;

	private function __construct(
		public readonly ZipArchive $zip,
		private readonly ?string $temporaryPath = null,
	) {
	}

	/**
	 * @param ?string $copies Directory for reusable copies of remote packages.
	 *                        Without it a copy lives only as long as this object.
	 */
	public static function open(File $file, ?string $copies = null, ?string $instance = null): ?self {
		$zip = new ZipArchive();
		$storage = $file->getStorage();
		$etag = (string)$file->getEtag();
		$copy = null;
		// Never leave a plaintext copy of a package that is encrypted at rest.
		if ($copies && $instance && $etag !== '' && !$storage->isLocal() && !$file->isEncrypted()) {
			// File IDs and revisions are local to a Nextcloud instance. The temp directory may be shared.
			$prefix = $copies . '/' . self::COPY_PREFIX . hash('sha256', $instance) . '_';
			$copy = $prefix . hash('sha256', $file->getId() . "\0" . $etag);
			if (self::isOurs($copy)) {
				// Every asset of a page comes through here. One request a minute is enough to keep the copy and sweep the rest.
				$due = (int)@filemtime($copy) <= time() - 60;
				// Keeps it from eviction. Can leave an empty file if it was evicted just now.
				$due && @touch($copy);
				if ($zip->open($copy, ZipArchive::RDONLY) === true && $zip->numFiles > 0) {
					$due && self::evict($prefix);
					return new self($zip);
				}
			}
			self::evict($prefix, (int)$file->getSize());
		} else {
			// On nonlocal storage this downloads the whole file, so it comes after the reusable copy.
			$path = $storage->getLocalFile($file->getInternalPath());
			if (is_string($path) && $path !== '' && $zip->open($path, ZipArchive::RDONLY) === true) {
				return new self($zip);
			}
		}

		// Object storage and the browser Playground may have no usable local path.
		$tmp = tempnam($copies ?? sys_get_temp_dir(), self::TEMPORARY_PREFIX);
		if ($tmp === false) {
			return null;
		}
		$source = $dest = null;
		try {
			$source = $file->fopen('rb');
			$dest = fopen($tmp, 'wb');
			if (!is_resource($source) || !is_resource($dest)) {
				return null;
			}
			$limit = PermissionService::MAX_PACKAGE_SIZE_BYTES;
			$size = stream_copy_to_stream($source, $dest, $limit + 1);
			fclose($dest);
			if ($size === false || $size > $limit || $zip->open($tmp, ZipArchive::RDONLY) !== true) {
				return null;
			}
			// Only publish a complete file. Concurrent first reads may each download a copy.
			$archive = new self($zip, $copy !== null && @rename($tmp, $copy) ? null : $tmp);
			$tmp = null;
			if ($copy !== null) {
				// Others may have finished theirs meanwhile.
				self::evict($prefix);
			}
			return $archive;
		} finally {
			is_resource($source) && fclose($source);
			is_resource($dest) && fclose($dest);
			if ($tmp !== null) {
				@unlink($tmp);
			}
		}
	}

	/** In a shared directory another account could plant this name. A file only we can read is ours. */
	private static function isOurs(string $copy): bool {
		return is_file($copy) && !is_link($copy) && is_readable($copy) && (fileperms($copy) & 0777) === 0600;
	}

	/** Drop idle copies, then the least recently used until a new one fits. */
	private static function evict(string $prefix, int $incoming = 0): void {
		$copies = [];
		foreach (glob($prefix . '*') ?: [] as $path) {
			$copies[$path] = (int)@filemtime($path);
		}
		arsort($copies);
		$room = self::MAX_COPIES_BYTES - $incoming;
		foreach ($copies as $path => $used) {
			$room -= (int)@filesize($path);
			if ($room < 0 || $used < time() - self::MAX_IDLE_SECONDS) {
				// A response that is still reading it keeps its open handle.
				@unlink($path);
			}
		}
	}

	public function __destruct() {
		$this->zip->close();
		if ($this->temporaryPath !== null) {
			@unlink($this->temporaryPath);
		}
	}
}
