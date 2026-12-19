<?php

declare(strict_types=1);

namespace OCA\ExeLearning\Service;

use OCP\Files\File;
use ZipArchive;

/** Keep the archive (and any local copy) alive until the last response byte. */
final class PackageArchive {
	private function __construct(
		public readonly ZipArchive $zip,
		private readonly ?string $temporaryPath = null,
	) {
	}

	public static function open(File $file): ?self {
		$path = $file->getStorage()->getLocalFile($file->getInternalPath());
		$zip = new ZipArchive();
		if (is_string($path) && $path !== '' && $zip->open($path, ZipArchive::RDONLY) === true) {
			return new self($zip);
		}

		// Object storage and the browser Playground may have no usable local path.
		$tmp = tempnam(sys_get_temp_dir(), 'elpx_');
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
			$archive = new self($zip, $tmp);
			$tmp = null;
			return $archive;
		} finally {
			is_resource($source) && fclose($source);
			is_resource($dest) && fclose($dest);
			if ($tmp !== null) {
				@unlink($tmp);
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
