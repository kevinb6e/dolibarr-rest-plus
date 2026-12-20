<?php
/* Copyright (C) 2026		Kevin Bataille		<kevin.bataille@cyanet.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    restplus/api-doc.php
 * \ingroup restplus
 * \brief   Swagger UI for the Restplus API.
 *
 * Serves an interactive OpenAPI explorer at /custom/restplus/api-doc.php.
 * Any logged-in Dolibarr user can access it. The OpenAPI spec is served
 * from the same endpoint with ?spec=1, with the server URL rewritten to
 * the current Dolibarr instance.
 */

declare(strict_types=1);

// Load Dolibarr environment — find main.inc.php relative to this file.
$res = 0;
if (!$res && file_exists("../main.inc.php")) {
	$res = include_once "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = include_once "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = include_once "../../../main.inc.php";
}
if (!$res && file_exists("../../../../main.inc.php")) {
	$res = include_once "../../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

// Any logged-in user can view the API documentation.
if (empty($user->id)) {
	accessforbidden();
}

// Serve the OpenAPI spec as JSON.
if (GETPOST('spec', 'aZ09') === '1') {
	$specFile = __DIR__.'/openapi.json';
	if (!file_exists($specFile)) {
		http_response_code(404);
		header('Content-Type: application/json');
		print json_encode(array('error' => 'OpenAPI spec not found. Run composer openapi to generate it.'));
		exit;
	}

	$spec = json_decode(file_get_contents($specFile), true);
	if ($spec === null) {
		http_response_code(500);
		header('Content-Type: application/json');
		print json_encode(array('error' => 'Failed to parse OpenAPI spec.'));
		exit;
	}

	// Rewrite the server URL to point to this Dolibarr instance.
	// Protocol detection must handle reverse proxy SSL termination
	// (Traefik, nginx): $_SERVER['HTTPS'] is not set when the proxy
	// forwards HTTP to the container. Same checks as Dolibarr isHTTPS().
	$protocol = 'http';
	if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
		|| (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
		|| (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && $_SERVER['HTTP_X_FORWARDED_SSL'] === 'on')
		|| (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
	) {
		$protocol = 'https';
	}
	$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
	$spec['servers'] = array(
		array(
			'url' => $protocol.'://'.$host.DOL_URL_ROOT.'/api/index.php',
			'description' => 'This Dolibarr instance',
		),
	);

	header('Content-Type: application/json');
	print json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
	exit;
}

// Serve the Swagger UI page.
$langs->loadLangs(array("restplus@restplus"));

$title = $langs->trans('RestplusApiDocTitle');
$apiBaseUrl = DOL_URL_ROOT.'/api/index.php/restplus/v1';
?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php print dol_escape_htmltag($title); ?></title>
	<link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5/swagger-ui.css">
	<style>
		body { margin: 0; }
		.topbar { display: none; }
		.restplus-header {
			background: #1b1b1b; color: #fff; padding: 12px 20px;
			font-family: sans-serif; font-size: 14px;
			display: flex; align-items: center; gap: 16px; flex-wrap: wrap;
		}
		.restplus-header strong { font-size: 16px; }
		.restplus-header code {
			background: #333; padding: 2px 8px; border-radius: 4px;
			font-size: 13px; user-select: all;
		}
		.restplus-header a { color: #7ab8ff; }
	</style>
</head>
<body>
	<div class="restplus-header">
		<strong><?php print dol_escape_htmltag($title); ?></strong>
		<span>Base URL: <code><?php print dol_escape_htmltag($apiBaseUrl); ?></code></span>
		<span>Auth: header <code>DOLAPIKEY</code> (user settings → API key)</span>
		<a href="<?php print DOL_URL_ROOT; ?>/custom/restplus/admin/setup.php">Admin setup</a>
	</div>
	<div id="swagger-ui"></div>
	<script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-bundle.js" crossorigin></script>
	<script>
	window.onload = () => {
		window.ui = SwaggerUIBundle({
			url: '<?php print dol_escape_js($_SERVER['PHP_SELF']); ?>?spec=1',
			dom_id: '#swagger-ui',
			deepLinking: true,
			presets: [SwaggerUIBundle.presets.apis],
			layout: 'BaseLayout',
			tryItOutEnabled: true,
			requestInterceptor: (req) => {
				// Rewrite URL to current browser origin — bypasses any
				// reverse proxy protocol detection issues (Traefik, nginx).
				// The spec may have http:// while the page is https:// (or vice versa).
				try {
					const url = new URL(req.url, window.location.origin);
					url.protocol = window.location.protocol;
					url.host = window.location.host;
					req.url = url.toString();
				} catch (e) { /* keep original URL if parsing fails */ }
				// Pre-fill DOLAPIKEY from user input stored in localStorage.
				const key = localStorage.getItem('restplus_dolapikey');
				if (key && !req.headers.DOLAPIKEY) {
					req.headers.DOLAPIKEY = key;
				}
				return req;
			},
		});
		// Prompt for API key on first load.
		if (!localStorage.getItem('restplus_dolapikey')) {
			const key = prompt('Enter your Dolibarr API key (DOLAPIKEY) to enable "Try it out":\n\n(Found in Dolibarr user settings → API key. Stored only in your browser localStorage.)');
			if (key) localStorage.setItem('restplus_dolapikey', key);
		}
	};
	</script>
</body>
</html>
<?php
$db->close();
