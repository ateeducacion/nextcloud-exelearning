<?php

declare(strict_types=1);

return [
	'routes' => [
		[
			'name' => 'package#byFileId',
			'url' => '/package/by-file-id/{fileId}',
			'verb' => 'GET',
			'requirements' => ['fileId' => '\d+'],
		],
		[
			'name' => 'package#byPath',
			'url' => '/package/by-path',
			'verb' => 'GET',
		],
		[
			'name' => 'asset#fetch',
			'url' => '/content/{grant}/{path}',
			'verb' => 'GET',
			'requirements' => ['grant' => '[A-Za-z0-9_-]+', 'path' => '.+'],
		],
		[
			'name' => 'thumbnail#byFileId',
			'url' => '/thumbnail/by-file-id/{fileId}',
			'verb' => 'GET',
			'requirements' => ['fileId' => '\d+'],
		],
		[
			'name' => 'editor#index',
			'url' => '/editor',
			'verb' => 'GET',
		],
		[
			'name' => 'editor#save',
			'url' => '/editor/save',
			'verb' => 'POST',
		],
		[
			'name' => 'editor#iframe',
			'url' => '/editor/iframe',
			'verb' => 'GET',
		],
		[
			'name' => 'view#index',
			'url' => '/view',
			'verb' => 'GET',
		],
		[
			'name' => 'view#renew',
			'url' => '/view/renew',
			'verb' => 'POST',
		],
		[
			'name' => 'template#blank',
			'url' => '/template/blank',
			'verb' => 'GET',
		],
	],
];
