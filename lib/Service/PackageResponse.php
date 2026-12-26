<?php

declare(strict_types=1);

namespace OCA\ExeLearning\Service;

use ExeLearningNextcloud\ContentDelivery\AssetResponse;
use OCA\ExeLearning\AppInfo\Application;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IURLGenerator;

require_once __DIR__ . '/../ContentDelivery/AssetResponse.php';

/** Serve a bounded slice of a ZIP entry, with a trusted bootstrap on HTML pages. */
final class PackageResponse extends Response implements ICallbackResponse {
	public const PLAYER_ORIGINS = [
		'https://www.youtube-nocookie.com',
		'https://player.vimeo.com',
		'https://www.dailymotion.com',
		'https://geo.dailymotion.com',
		'https://mediateca.educa.madrid.org',
	];

	private const MIME_MAP = [
		'html' => 'text/html; charset=utf-8',
		'htm' => 'text/html; charset=utf-8',
		'xhtml' => 'application/xhtml+xml; charset=utf-8',
		'css' => 'text/css; charset=utf-8',
		'js' => 'text/javascript; charset=utf-8',
		'mjs' => 'text/javascript; charset=utf-8',
		'json' => 'application/json; charset=utf-8',
		'xml' => 'application/xml; charset=utf-8',
		'txt' => 'text/plain; charset=utf-8',
		'svg' => 'image/svg+xml',
		'png' => 'image/png',
		'jpg' => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'gif' => 'image/gif',
		'webp' => 'image/webp',
		'ico' => 'image/x-icon',
		'mp3' => 'audio/mpeg',
		'mp4' => 'video/mp4',
		'm4a' => 'audio/mp4',
		'm4v' => 'video/mp4',
		'ogg' => 'audio/ogg',
		'oga' => 'audio/ogg',
		'ogv' => 'video/ogg',
		'wav' => 'audio/wav',
		'webm' => 'video/webm',
		'vtt' => 'text/vtt',
		'woff' => 'font/woff',
		'woff2' => 'font/woff2',
		'ttf' => 'font/ttf',
		'otf' => 'font/otf',
		'eot' => 'application/vnd.ms-fontobject',
		'avif' => 'image/avif',
		'wasm' => 'application/wasm',
		'webmanifest' => 'application/manifest+json',
		'pdf' => 'application/pdf',
	];

	private string $prefix = '';
	private bool $embedded = false;
	private int $offset;
	private int $length;

	/** @param resource $stream */
	public function __construct(
		// ZipArchive closes its member streams on destruction, before NC invokes callback().
		private readonly PackageArchive $archive,
		private $stream,
		string $entry,
		int $size,
		string $revision,
		IRequest $request,
		IURLGenerator $urls,
		string $grant,
	) {
		$mime = self::MIME_MAP[strtolower(pathinfo($entry, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
		$policy = "sandbox; default-src 'none'; frame-ancestors 'self'";
		if (str_starts_with($mime, 'text/html')) {
			$child = $urls->linkTo(Application::APP_ID, 'js/exe_external_media/exe-external-media-child.min.js');
			$intro = stream_get_contents($stream, min(8192, $size));
			if ($intro === false) {
				throw new \RuntimeException('Cannot read HTML entry');
			}
			$this->prefix = self::withPlayer($intro, $child);
			$size += strlen($this->prefix) - strlen($intro);
			// WebKit needs the explicit package directory for fetch() in opaque documents.
			$index = $urls->linkToRouteAbsolute('exelearning.asset.fetch', ['grant' => $grant, 'path' => 'index.html']);
			$this->embedded = str_starts_with($entry, 'content/resources/');
			$policy = self::documentPolicy(substr($index, 0, (int)strrpos($index, '/') + 1));
			if (!$this->embedded) {
				$policy .= "; frame-ancestors 'self'";
			}
		}
		$etag = hash('sha256', $revision . "\0" . $entry . "\0" . $this->prefix);
		$plan = AssetResponse::plan($size, $etag, $request->getHeader('Range') ?: null,
			$request->getHeader('If-None-Match') ?: null, $request->getHeader('If-Range') ?: null,
			$request->getMethod() === 'HEAD');
		$this->offset = $plan['offset'];
		$this->length = $plan['length'];
		parent::__construct($plan['status'], $plan['headers'] + [
			'Content-Type' => $mime,
			'Content-Security-Policy' => $policy,
			'Cache-Control' => 'private, no-store, no-transform',
			'X-Content-Type-Options' => 'nosniff',
			'Referrer-Policy' => 'no-referrer',
			// Nextcloud adds a Feature-Policy header that denies fullscreen. A browser that
			// reads both takes this one, so a game's own fullscreen button works.
			'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), fullscreen=(self)',
			'Access-Control-Allow-Origin' => '*',
		]);
	}

	private static function withPlayer(string $intro, string $child): string {
		$script = '<script src="' . htmlspecialchars($child, ENT_QUOTES) . '"></script>';
		$at = 0;
		if (preg_match('/<head\b[^>]*>/i', $intro, $match, PREG_OFFSET_CAPTURE)
			|| preg_match('/<!doctype\b[^>]*>/i', $intro, $match, PREG_OFFSET_CAPTURE)) {
			$at = $match[0][1] + strlen($match[0][0]);
		}
		return substr_replace($intro, $script, $at, 0);
	}

	private static function documentPolicy(string $package): string {
		return implode('; ', [
			'sandbox allow-scripts allow-forms allow-downloads',
			"default-src 'self'", "object-src 'none'", "base-uri 'self'", "form-action 'none'",
			"script-src 'self' 'unsafe-inline' 'unsafe-eval' https://www.youtube.com https://youtu.be https://s.ytimg.com https://cdn.jsdelivr.net " . implode(' ', self::PLAYER_ORIGINS),
			"style-src 'self' 'unsafe-inline'", "font-src 'self' data:", "worker-src 'self' blob:",
			"img-src 'self' data: blob: https:", "media-src 'self' data: blob: https:",
			"connect-src 'self' " . $package,
			"frame-src 'self'",
		]);
	}

	public function callback(IOutput $output): void {
		// An opaque course page cannot match SAMEORIGIN. See DEVELOPMENT.md for web server headers.
		if ($this->embedded) {
			header_remove('X-Frame-Options');
		}
		try {
			$length = $this->length;
			$offset = $this->offset;
			if ($length === 0) {
				return;
			}
			// The HTML prefix has already been consumed from the ZIP stream.
			if ($offset < strlen($this->prefix)) {
				$first = substr($this->prefix, $offset, $length);
				$output->setOutput($first);
				$length -= strlen($first);
			}
			$skip = max(0, $offset - strlen($this->prefix));
			if ($skip > 0 && stream_get_meta_data($this->stream)['seekable'] && fseek($this->stream, $skip, SEEK_CUR) === 0) {
				$skip = 0;
			}
			// Deflated entries are forward-only. Discard in chunks, never allocate the skipped range.
			while (($length > 0 || $skip > 0) && !connection_aborted()) {
				$bytes = fread($this->stream, min(65536, $skip ?: $length));
				if ($bytes === false || $bytes === '') {
					break;
				}
				if ($skip > 0) {
					$skip -= strlen($bytes);
				} else {
					$output->setOutput($bytes);
					$length -= strlen($bytes);
				}
			}
		} finally {
			fclose($this->stream);
		}
	}
}
