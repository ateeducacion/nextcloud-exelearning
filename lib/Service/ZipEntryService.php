<?php

declare(strict_types=1);

namespace OCA\ExeLearning\Service;

use OCP\Files\File;
use OCP\IConfig;
use OCP\ITempManager;
use RuntimeException;

/** Inspect the ZIP directory and open named entries without interpreting editor data. */
class ZipEntryService {
	public const MAX_ENTRIES = 5000;
	public const MAX_UNCOMPRESSED_SIZE_BYTES = 500 * 1024 * 1024;
	/**
	 * Cap for `screenshot.png`. Thumbnails run in cron and the Files grid, so
	 * a package declaring a huge screenshot must not reserve a buffer anywhere
	 * near `memory_limit`.
	 */
	public const MAX_SCREENSHOT_BYTES = 10 * 1024 * 1024;

	/**
	 * The limits are injectable so tests can exercise them with small
	 * archives; production callers rely on the defaults.
	 */
	public function __construct(
		private readonly int $maxEntries = self::MAX_ENTRIES,
		private readonly int $maxUncompressedSizeBytes = self::MAX_UNCOMPRESSED_SIZE_BYTES,
		private readonly ?ITempManager $temp = null,
		private readonly ?IConfig $config = null,
	) {
	}

	/**
	 * Open a package for the viewer, which reads many entries in separate
	 * requests. The caller must have checked read access to `$file`.
	 */
	public function open(File $file): ?PackageArchive {
		return PackageArchive::open($file, $this->temp?->getTempBaseDir(), $this->config?->getSystemValueString('instanceid'));
	}

	/**
	 * Reads a single entry from the package. Returns the raw bytes or null if
	 * the entry is not present.
	 *
	 * Entry names that are not already canonical — traversal, absolute paths,
	 * dot segments, doubled slashes, backslashes — are rejected outright by
	 * {@see self::normalizeEntry()} rather than repaired.
	 *
	 * `$maxBytes` tightens the uncompressed-size limit for this one read.
	 */
	public function readEntry(File $file, string $entry, ?int $maxBytes = null): ?string {
		$normalized = $this->normalizeEntry($entry);
		if ($normalized === null) {
			return null;
		}

		$archive = PackageArchive::open($file);
		if ($archive === null) {
			return null;
		}
		$zip = $archive->zip;
		if ($zip->numFiles > $this->maxEntries) {
			return null;
		}
		$stat = $zip->statName($entry);
		if ($stat === false) {
			return null;
		}
		$declaredSize = $stat['size'];
		if ($declaredSize > min($this->maxUncompressedSizeBytes, $maxBytes ?? PHP_INT_MAX)) {
			throw new RuntimeException('Uncompressed entry exceeds limit');
		}
		// getFromName() allocates its whole $len buffer up front, so the read
		// must be bounded by the (already limit-checked) declared size rather
		// than the limit itself. The extra byte exposes archives whose
		// central directory understates the real entry size.
		$contents = $zip->getFromName($entry, $declaredSize + 1);
		if ($contents === false) {
			return null;
		}
		if (strlen($contents) > $declaredSize) {
			throw new RuntimeException('Entry is larger than its declared size');
		}
		return $contents;
	}

	/**
	 * Validate the directory once, before granting access to this file revision.
	 * Directory records are never served. No package is extracted to a directory.
	 *
	 * @return 'index.html'|'index.htm'|'legacy'|null
	 */
	public function viewerEntry(File $file): ?string {
		$archive = $this->open($file);
		if ($archive === null || $archive->zip->numFiles > $this->maxEntries) {
			return null;
		}
		$seen = [];
		$total = 0;
		$legacy = str_ends_with(strtolower($file->getName()), '.elp');
		for ($i = 0; $i < $archive->zip->numFiles; $i++) {
			$stat = $archive->zip->statIndex($i);
			if ($stat === false || $stat['size'] < 0 || $stat['size'] > $this->maxUncompressedSizeBytes - $total) {
				return null;
			}
			$total += $stat['size'];
			$name = $stat['name'];
			$isDirectory = str_ends_with($name, '/');
			if ($this->normalizeEntry($isDirectory ? substr($name, 0, -1) : $name) === null || isset($seen[$name])) {
				return null;
			}
			$seen[$name] = true;
			if (!$isDirectory && preg_match('/^contentv[0-9]+(?:\.|$)/', $name)) {
				$legacy = true;
			}
		}
		foreach (['index.html', 'index.htm'] as $entry) {
			if (isset($seen[$entry])) {
				return $entry;
			}
		}
		return $legacy ? 'legacy' : null;
	}

	/**
	 * Validates an entry name and returns it **unchanged**, or null when it is
	 * not already a canonical path inside the package.
	 *
	 * This method never rewrites its input: an accepted name is byte-identical
	 * to the one passed in. A name is accepted only when it is non-empty, free
	 * of NUL bytes and backslashes, and made exclusively of segments that are
	 * non-empty and are neither `.` nor `..`. That rejects leading, doubled and
	 * trailing slashes, dot segments, and Windows separators.
	 *
	 * Rewriting would be unsound here: `readEntry()` hands the result straight
	 * to `ZipArchive::statName()`, which matches central-directory names
	 * verbatim, so resolving `a/b/../c` into `a/c` would serve a *different*
	 * entry than the one that was asked for.
	 *
	 * The canonical-path vectors are in tests/fixtures/entry-path-vectors.json.
	 */
	public function normalizeEntry(string $entry): ?string {
		if ($entry === '' || str_contains($entry, "\0") || str_contains($entry, '\\')) {
			return null;
		}
		foreach (explode('/', $entry) as $segment) {
			if ($segment === '' || $segment === '.' || $segment === '..') {
				return null;
			}
		}
		return $entry;
	}
}
