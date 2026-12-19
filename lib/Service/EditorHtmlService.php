<?php

declare(strict_types=1);

namespace OCA\ExeLearning\Service;

/**
 * Builds the HTML shell used to embed the static eXeLearning editor.
 */
class EditorHtmlService {
	public function prepare(string $html, string $editorBaseHref): string {
		$staticConfig = json_encode([
			'hideUI' => (object)[
				'fileMenu' => true,
				'saveButton' => true,
				'shareButton' => false,
				'userMenu' => true,
				'downloadButton' => false,
				'helpMenu' => false,
			],
		], JSON_UNESCAPED_SLASHES);

		$configScript = '<script>(function(){'
			. 'var base=new URL(".",document.baseURI).href.replace(/\\/+$/,"");'
			. 'var origin=window.location.origin;'
			. 'window.__EXE_EMBEDDING_CONFIG__=Object.assign(' . $staticConfig . ','
			. '{basePath:base,parentOrigin:origin,trustedOrigins:[origin]});'
			. '})();</script>';

		$headInject = '<base href="' . htmlspecialchars($editorBaseHref, ENT_QUOTES) . '">' . $configScript;
		if (preg_match('/<head[^>]*>/i', $html, $match, PREG_OFFSET_CAPTURE)) {
			$position = $match[0][1] + strlen($match[0][0]);
			$html = substr($html, 0, $position) . $headInject . substr($html, $position);
		}

		$bridge = '<script>' . $this->bridgeScript() . '</script>';
		return str_ireplace('</body>', $bridge . '</body>', $html);
	}

	private function bridgeScript(): string {
		return <<<'JS'
(() => {
    const send = (msg) => { try { window.parent.postMessage(msg, window.location.origin); } catch (e) { void e; } };
    window.addEventListener('keydown', (event) => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
            event.preventDefault();
            send({ type: 'REQUEST_SAVE', requestId: 'nextcloud-exelearning-shortcut-' + Date.now() });
        }
    }, true);
})();
JS;
	}
}
