// Grocy service worker
//
// Provides an installable-offline PWA experience by caching the static app shell
// (versioned CSS/JS/font/image assets under /css, /js, /viewjs, /img, /packages).
// It deliberately does NOT cache API responses or page navigations: Grocy is a live
// household-data app, so serving a stale stock/shopping list offline would be worse
// than a clear "you're offline" message.
//
// The cache is versioned via the "?v=<appVersion>" query string that the page uses
// when registering this script, so a new Grocy release automatically busts the cache
// (mirroring the existing "?v=" asset cache-busting used throughout the app).

'use strict';

// The app version is passed as the "v" query parameter of this script's URL at
// registration time (e.g. /sw.js?v=4.5.0). Fall back to a static name in dev.
var APP_VERSION = new URL(self.location).searchParams.get('v') || 'dev';
var CACHE_NAME = 'grocy-shell-' + APP_VERSION;

// Path segments that identify cacheable, already-versioned static assets.
// These are matched anywhere in the path so the logic is independent of Grocy's
// configurable base path (subdirectory installs, index.php routing, etc.).
var STATIC_ASSET_PATH_SEGMENTS = ['/packages/', '/css/', '/js/', '/viewjs/', '/img/', '/uisounds/'];

function isStaticAsset(url)
{
	for (var i = 0; i < STATIC_ASSET_PATH_SEGMENTS.length; i++)
	{
		if (url.pathname.indexOf(STATIC_ASSET_PATH_SEGMENTS[i]) !== -1)
		{
			return true;
		}
	}

	return false;
}

// Minimal, self-contained offline fallback for failed page navigations.
// Kept inline so it needs no network and no precached URL.
function offlineFallbackResponse()
{
	var html = '<!DOCTYPE html>' +
		'<html><head><meta charset="utf-8">' +
		'<meta name="viewport" content="width=device-width, initial-scale=1">' +
		'<title>Offline</title>' +
		'<style>' +
		'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;' +
		'display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;' +
		'background:#333131;color:#f4f4f4;text-align:center;padding:1rem;box-sizing:border-box}' +
		'.offline-box{max-width:22rem}h1{font-size:1.4rem;margin:0 0 .5rem}' +
		'p{opacity:.8;line-height:1.5}button{margin-top:1.25rem;padding:.6rem 1.4rem;' +
		'font-size:1rem;border:0;border-radius:.35rem;background:#4b9ce2;color:#fff;cursor:pointer}' +
		'</style></head><body><div class="offline-box">' +
		'<h1>You are offline</h1>' +
		'<p>Grocy needs a connection to show live data. Please reconnect and try again.</p>' +
		'<button onclick="location.reload()">Retry</button>' +
		'</div></body></html>';

	return new Response(html, {
		status: 503,
		statusText: 'Offline',
		headers: { 'Content-Type': 'text/html; charset=utf-8' }
	});
}

self.addEventListener('install', function (event)
{
	// Activate this worker as soon as it finishes installing, instead of waiting
	// for all tabs using the old worker to close.
	self.skipWaiting();
});

self.addEventListener('activate', function (event)
{
	// Take control of already-open clients and purge caches from previous versions
	// to avoid the classic "stale service worker after update" PWA footgun.
	event.waitUntil(
		caches.keys().then(function (cacheNames)
		{
			return Promise.all(cacheNames.map(function (cacheName)
			{
				if (cacheName.indexOf('grocy-shell-') === 0 && cacheName !== CACHE_NAME)
				{
					return caches.delete(cacheName);
				}
			}));
		}).then(function ()
		{
			return self.clients.claim();
		})
	);
});

self.addEventListener('fetch', function (event)
{
	var request = event.request;

	// Only ever handle GET requests; let everything else hit the network untouched.
	if (request.method !== 'GET')
	{
		return;
	}

	var url = new URL(request.url);

	// Only handle same-origin requests (never cache cross-origin resources).
	if (url.origin !== self.location.origin)
	{
		return;
	}

	// Never cache the API - always go to the network for live data.
	if (url.pathname.indexOf('/api/') !== -1)
	{
		return;
	}

	// Static, already-versioned assets: cache-first for instant loads and offline shell.
	if (isStaticAsset(url))
	{
		event.respondWith(
			caches.match(request).then(function (cachedResponse)
			{
				if (cachedResponse)
				{
					return cachedResponse;
				}

				return fetch(request).then(function (networkResponse)
				{
					// Only cache successful, complete (non-opaque) responses.
					if (networkResponse && networkResponse.ok && networkResponse.type === 'basic')
					{
						var responseToCache = networkResponse.clone();
						caches.open(CACHE_NAME).then(function (cache)
						{
							cache.put(request, responseToCache);
						});
					}

					return networkResponse;
				});
			})
		);

		return;
	}

	// Page navigations: network-only (never serve stale household data), with a
	// friendly offline fallback when the network is unavailable.
	if (request.mode === 'navigate')
	{
		event.respondWith(
			fetch(request).catch(function ()
			{
				return offlineFallbackResponse();
			})
		);

		return;
	}

	// Everything else: default network behavior (no interception).
});
