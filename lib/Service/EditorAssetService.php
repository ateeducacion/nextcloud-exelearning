<?php

declare(strict_types=1);

namespace OCA\ExeLearning\Service;

/** The optional editor must support the same isolated preview as the viewer. */
class EditorAssetService {
	private const DEFAULT_INDEX_PATH = __DIR__ . '/../../js/editor/index.html';

	public function __construct(
		private readonly string $editorIndexPath = self::DEFAULT_INDEX_PATH,
	) {
	}

	public function isAvailable(): bool {
		$root = dirname($this->editorIndexPath);
		$dist = $root . '/app/common/exe_external_media/dist/';
		foreach ([$this->editorIndexPath, $root . '/app/preview.html', $root . '/app/embedding/manifest.json'] as $path) {
			if (!is_file($path) || !is_readable($path) || !filesize($path)) {
				return false;
			}
		}
		// Playground and manual installations can overlay a different editor after packaging.
		foreach (['exe-external-media.manifest.json', 'exe-external-media-host.min.js', 'exe-external-media-child.min.js'] as $name) {
			$expected = __DIR__ . '/../../js/exe_external_media/' . $name;
			if (!is_file($dist . $name) || !is_readable($dist . $name) || !is_readable($expected)
				|| hash_file('sha256', $dist . $name) !== hash_file('sha256', $expected)) {
				return false;
			}
		}
		return true;
	}

	public function readIndexHtml(): ?string {
		if (!$this->isAvailable()) {
			return null;
		}
		$html = file_get_contents($this->editorIndexPath);
		return $html === false ? null : $html;
	}
}
