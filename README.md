# Ynfinite PHP Client

This PHP client package provides integration with the ynfinite platform. You'll need an active [ynfinite account](https://www.ynfinite.de/) to use this package.

## Setup Instructions

### Development Environment

Navigate to the development directory and set up Docker:

```bash
cd development/docker
sudo docker compose build
sudo docker compose up -d
sudo docker compose exec ynfinite-client composer install
```

Verify the Docker container is running correctly.

Start the hot reload development server:

```bash
nvm use 20
npm install
npm run dev:hot
```

Access your development environment at [http://localhost:3100](http://localhost:3100/)

### Available Build Commands

-   `npm run build` - Build all assets (CSS + JS)
-   `npm run build:js` - Build JavaScript only
-   `npm run build:css` - Build CSS only
-   `npm run build:watch` - Watch and build assets
-   `npm run dev` - Standard Vite dev server (port 3000)
-   `npm run dev:hot` - Custom hot reload server (port 3100)
-   `npm run dev:assets` - Asset watching with concurrent builds

### Common Issues

#### Cache Directory Permissions

If you encounter:

```
Uncaught RuntimeException: Route collector cache file directory /var/www/config/../tmp/cache is not writable
```

Fix with:

```bash
sudo docker compose exec ynfinite-client chmod 777 tmp -R
```

#### Node Version Problems

Ensure you're using Node 20:

```bash
nvm use 20
```

#### Hot Reload Issues

Verify the hot reload server is active: `npm run dev:hot`

## Performance features (2026-11)

This client announces what it can do (`ynfinite-client-features` header). The Ynfinite server only uses a new way
for clients that announce it, so older clients keep working unchanged.

| Feature | What it does | Setting |
|---|---|---|
| Compression | The page answer (0.5–3 MB of JSON) arrives compressed (brotli or gzip, about 55–100 KB); curl decodes it | always on |
| Unchanged parts | Large parts that rarely change (templates, global data) are kept in `tmp/static_pages/PARTS/`; the server sends a reference instead when nothing changed. Twig sees exactly the same data | always on |
| Finished HTML only when safe | With `STATIC_PAGES=true`, a page is kept only when the server marks it the same for every visitor (`ynfinite-cacheable: 1`, servers from 2026-11), and never for visitors with a login. Before, a visitor could set the login cookies themselves and read a member's stored page (bug B38) | `STATIC_PAGES` |
| Warm-up after edits | After an edit the Ynfinite cacheservice views the purged pages once (signed `ynfinite-warm` header), so visitors get the new finished page at once | with `STATIC_PAGES=true` |
| Templates once | The template list is in the page answer twice (`templates` and `data.templates`); the server sends it once and the client copies it back before Twig renders | always on |
| Twig compile cache | Twig keeps compiled templates in `tmp/twig_cache/` (if that folder exists and is writable) instead of compiling every template on every page view. The consent tags (`isCookieActive`, `isScriptActive`, `getCookieConsent`) now decide per visitor when the page renders, so the cache gives the same HTML as before | `YN_TWIG_CACHE=true` (default; `false` turns it off) |
| Timeouts | Connecting to Ynfinite gives up after `YN_CONNECT_TIMEOUT` seconds (default 5), the whole request after `YN_TIMEOUT` seconds (default 60, at least 5). Before, a hanging request never ended. On PHP 8.5 and later, connections to Ynfinite are reused between page views | `YN_CONNECT_TIMEOUT`, `YN_TIMEOUT` |
| Signed cache purge | `/yn-cache/invalidate` and `/yn-cache/invalidateAll` only empty stored pages for the Ynfinite cacheservice (header `ynfinite-signature`, signed with this site's API key) or for a call with this site's API key in the header `ynfinite-api-key`. Before, anyone could empty them (bug B39). Other callers get 403 | always on |
| No MySQL on a page view | The list of stored pages in MySQL is only used when a page is stored or purged; before, every page view connected to MySQL to check that its table exists | always on |
| Timing | `Server-Timing` header on every page: total, start-up (boot), request to Ynfinite (connect, wait), JSON decode, Twig, and the server's own largest steps | `YN_TIMING=true` (off by default: it shows internal timings to every visitor) |

Tests of these parts: `docker run --rm -v "$PWD":/app -v <client>/vendor:/app/vendor -w /app/public ynfinite-bootstrap-php php ../tests/perf/run.php`

Rolling out a new version: empty `tmp/cache/` on the host. It holds the compiled container and route cache, which
deploys never delete; without that the host keeps running the old `config/container.php`.

Emptying the stored pages by hand: `curl -H "ynfinite-api-key: <this site's API key>" https://<site>/yn-cache/invalidateAll`

Consent tags with the Twig cache (old client = new client = new client with cache, one PHP process per consent
state): `tests/perf/twig-consent.php`; usage in the file header.

## Migrating Vite Hot Reload to Another Project

### Required Files

Copy these files to your project:

```
vite.config.js
postcss.config.js
build.mjs
hot-reload-snippet.html
scripts/
README.md
```

### Package.json Configuration

Add these to your `package.json`:

```json
"scripts": {
		"dev": "vite",
		"build": "node build.mjs",
		"build:js": "vite build",
		"build:css": "node scripts/build-css.mjs",
		"build:css:verbose": "node scripts/build-css.mjs --verbose",
		"build:watch": "concurrently \"npm run build:css -- --watch\" \"vite build --watch\"",
		"dev:hot": "node scripts/dev-server.mjs",
		"dev:assets": "concurrently \"npm run build:css -- --watch --hot\" \"vite build --watch\"",
		"setup:hot": "node scripts/setup-hot-reload.mjs",
		"preview": "vite preview",
		"clean": "rimraf public/assets/css/* public/assets/js/*",
		"install:deps": "npm install"
	},
	"devDependencies": {
		"vite": "^5.0.0",
		"sass": "^1.69.0",
		"autoprefixer": "^10.4.0",
		"postcss": "^8.4.0",
		"postcss-preset-env": "^9.3.0",
		"postcss-nesting": "^12.0.0",
		"rimraf": "^5.0.0",
		"concurrently": "^8.2.0",
		"chokidar": "^3.5.0",
		"browser-sync": "^2.29.0",
		"ws": "^8.14.0"
	}
```

### Install

run npm install

### Vite Configuration Updates

Modify these paths in `vite.config.js`:

-   Line 4: `root: './your-assets-folder'` (probably already right)
-   Line 7: `outDir: '../../your-public-folder'` (probably already right)
-   Lines ~17: Update input paths to your JS files

Modify these paths in `build-css.mjs`:

-   Line 19: Enter Css files names that needs to compile

Modify the import of the main JS file

-   from text/javascript into module

### Launch

Follow the setup instructions above to start development.
