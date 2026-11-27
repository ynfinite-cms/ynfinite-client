<?php
/**
 * Tests of the performance program's client parts (no framework; the client has no test suite):
 *   docker run --rm -v "$PWD":/app -v <client>/vendor:/app/vendor -w /app/public ynfinite-bootstrap-php php ../tests/perf/run.php
 * Runs in a temporary working directory, so tmp/static_pages of the installation is not touched.
 */

require __DIR__ . '/../../vendor/autoload.php';

use App\Utils\Cache\PartCache;
use App\Utils\Performance\ClientFeatures;
use App\Utils\Performance\Timing;
use App\Utils\Security\PurgeSignature;

$failures = 0;
function check($name, $condition)
{
    global $failures;
    echo ($condition ? "ok   " : "FAIL ") . $name . "\n";
    if (!$condition) {
        $failures++;
    }
}

// a fresh working directory: PartCache writes to getcwd()/../tmp/static_pages/PARTS
$base = sys_get_temp_dir() . '/yn-perf-' . getmypid();
mkdir($base . '/public', 0777, true);
chdir($base . '/public');

// --- PartCache ---------------------------------------------------------------------------------------------------
check('no parts kept: empty request header', PartCache::header() === '');

$templates = ['a' => ['name' => 'Teaser', 'fields' => []], 'b' => ['name' => 'Header']];
$global = ['footer' => ['text' => 'Hallo', 'empty' => []]];
$full = ['templates' => $templates, 'data' => ['global' => $global, 'page' => ['type' => 'single']], 'type' => 'page'];
$answer = $full;
check('a full answer resolves', PartCache::resolve($answer, 'templates=h1,data.global=g1'));
check('a full answer stays unchanged', $answer === $full);
$header = PartCache::header();
check('the kept parts are announced', strpos($header, 'templates=h1') !== false && strpos($header, 'data.global=g1') !== false);

$referenced = ['templates' => [PartCache::MARKER => 'h1'], 'data' => ['global' => [PartCache::MARKER => 'g1'], 'page' => ['type' => 'single']], 'type' => 'page'];
check('a referenced answer resolves', PartCache::resolve($referenced, ''));
check('references are replaced by the kept parts: the same data as the full answer', $referenced === $full);

$unknown = ['templates' => [PartCache::MARKER => 'zz'], 'data' => []];
check('an unknown reference is reported', PartCache::resolve($unknown, '') === false);

$changed = $full;
$changed['templates']['c'] = ['name' => 'New'];
$copy = $changed;
PartCache::resolve($copy, 'templates=h2');
check('a changed part is kept under its new hash and announced', strpos(PartCache::header(), 'templates=h2') !== false);
$again = ['templates' => [PartCache::MARKER => 'h1'], 'data' => []];
check('the previous hash is still there (3 kept per part)', PartCache::resolve($again, '') && $again['templates'] === $templates);

check('response header parsing', PartCache::parseHeader('templates=a1, data.global=b2,broken,=x') === ['templates' => 'a1', 'data.global' => 'b2']);

// a part that is a plain value, an empty object or missing
$odd = ['templates' => [], 'data' => ['global' => []]];
$oddCopy = $odd;
check('empty parts resolve', PartCache::resolve($oddCopy, 'templates=e1,data.global=e2') && $oddCopy === $odd);

// templates-once: the top-level list is marked, the copy in data.templates is put back
$once = ['templates' => [PartCache::MARKER => 'never', PartCache::SAME_AS => 'x'], 'data' => []];
$sameAs = ['templates' => [PartCache::SAME_AS => 'data.templates'], 'data' => ['templates' => $templates, 'page' => 1]];
check('templates-once: the list is put back from data.templates', PartCache::resolve($sameAs, '') && $sameAs['templates'] === $templates);
$keep = ['data' => ['templates' => $templates]];
PartCache::resolve($keep, 'data.templates=d1');
$both = ['templates' => [PartCache::SAME_AS => 'data.templates'], 'data' => ['templates' => [PartCache::MARKER => 'd1']]];
check('templates-once together with a kept part', PartCache::resolve($both, '') && $both['templates'] === $templates && $both['data']['templates'] === $templates);
$broken = ['templates' => [PartCache::SAME_AS => 'data.templates'], 'data' => []];
check('templates-once without data.templates is reported', PartCache::resolve($broken, '') === false);

// a kept part is gone (cleaned up meanwhile): the client asks again without parts; that answer can still carry the
// templates-once marker, which must be resolved too
$fakeCurl = new class {
    public $answers = [];
    public $sent = [];
    public $headers = [];
    public function setUrl($service, $path) {}
    public function addHeader($key, $value) { $this->headers[$key] = $value; }
    public function exec($body) {
        $this->sent[] = $this->headers['ynfinite-parts'] ?? null;
        return ['body' => json_encode(array_shift($this->answers)), 'statusCode' => 200, 'headers' => []];
    }
};
$container = new class implements \Psr\Container\ContainerInterface {
    public function get(string $id) { return ['ynfinite' => ['auth' => ['api_key' => 'k', 'service_id' => 's']]]; }
    public function has(string $id): bool { return true; }
};
$service = new class(new \SlimSession\Helper(), $container) extends \App\Domain\Request\Service\RequestService {
    public function page() { return $this->request('/page', 'svc', [], true, true); }
};
$service->curlHandler = $fakeCurl;
$fakeCurl->answers = [
    ['templates' => [PartCache::SAME_AS => 'data.templates'], 'data' => ['templates' => [PartCache::MARKER => 'gone0000000000000000']], 'type' => 'page'],
    ['templates' => [PartCache::SAME_AS => 'data.templates'], 'data' => ['templates' => $templates], 'type' => 'page'],
];
$retried = $service->page();
check('missing kept part: asked again without parts', count($fakeCurl->sent) === 2 && $fakeCurl->sent[0] !== '' && $fakeCurl->sent[1] === '');
check('missing kept part: the retry answer is resolved (templates-once)', $retried['body']['templates'] === $templates && $retried['body']['data']['templates'] === $templates);

// --- MySQL only when the list of stored pages is used (Phase 17) ---------------------------------------------------
// Every page view built the cache repository, and the container's Manager factory connected to MySQL to ask
// information_schema whether static_cache exists. The repository now checks that on its first use.
$definitions = require __DIR__ . '/../../config/container.php';
$databaseFile = $base . '/static-cache.sqlite';
touch($databaseFile);
$fakeSettings = new class($databaseFile) implements \Psr\Container\ContainerInterface {
    private $file;
    public function __construct($file) { $this->file = $file; }
    public function get(string $id) { return ['ynfinite' => ['db' => ['driver' => 'sqlite', 'database' => $this->file, 'prefix' => '']]]; }
    public function has(string $id): bool { return true; }
};
$capsule = $definitions[\Illuminate\Database\Capsule\Manager::class]($fakeSettings);
check('building the database manager opens no connection', count($capsule->getDatabaseManager()->getConnections()) === 0);
$repository = new \App\Domain\Request\Repository\RequestCacheRepository($capsule);
check('nothing stored yet: purging works without the table', $repository->invalidateCache(['PAGE_none']) === 0);
check('storing a page creates the table and the row', $repository->createCache('PAGE_a', 'file-a') === 1
    && $capsule->getConnection()->table('static_cache')->count() === 1);
check('storing the same page again updates it', $repository->createCache('PAGE_a', 'file-a') === 1
    && $capsule->getConnection()->table('static_cache')->count() === 1);
$columns = $capsule->getConnection()->getSchemaBuilder()->getColumnListing('static_cache');
sort($columns);
check('the table has the same columns as before', $columns === ['cache_key', 'created_at', 'filename', 'id', 'type', 'updated_at']);

// --- error details only in development (B41) ------------------------------------------------------------------------
// Visitors saw the exception, SQL and file paths of the host on an error. Now only with DEV set to something other
// than "false"; without DEV the details stay hidden. One PHP process per case (.env is read once per process).
$settingsFor = function ($env) use ($base) {
    $dir = $base . '/b41-' . md5($env);
    @mkdir($dir . '/config', 0777, true);
    copy(__DIR__ . '/../../config/settings.php', $dir . '/config/settings.php');
    copy(__DIR__ . '/../../config/ynfinite.php', $dir . '/config/ynfinite.php');
    file_put_contents($dir . '/.env', $env . "\nDB_HOST=x\nDB_USER=x\nDB_NAME=x\nDB_PASSWORD=x\n");
    $code = 'require ' . var_export(realpath(__DIR__ . '/../../vendor/autoload.php'), true) . ';'
        . 'function toBoolean($v) { return !(!$v || $v === "false"); }'
        // as public/index.php and config/bootstrap.php: .env first
        . 'Dotenv\\Dotenv::createImmutable(' . var_export($dir, true) . ')->load();'
        . '$s = require ' . var_export($dir . '/config/settings.php', true) . ';'
        . 'echo json_encode([$s["error"]["display_error_details"], ini_get("display_errors")]);';
    return json_decode(shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code)), true);
};
check('production (DEV=false): no error details', $settingsFor('DEV=false') === [false, '0']);
check('without DEV: no error details', $settingsFor('X=1') === [false, '0']);
check('development (DEV=true): error details', $settingsFor('DEV=true') === [true, '1']);
$containerCode = file_get_contents(__DIR__ . '/../../config/container.php');
check('the shutdown handler follows the setting', strpos($containerCode, '$displayErrorDetails = true;') === false
    && strpos($containerCode, "['error']['display_error_details']") !== false);

// --- purge signature (B39) -----------------------------------------------------------------------------------------
$key = 'site-api-key';
$now = 1795800000;
$server = ['HTTP_HOST' => 'WWW.Kunde.de', 'REQUEST_URI' => '/yn-cache/invalidate?x=1'];
$sign = function ($seconds, $host, $path, $keys, $apiKey) {
    return $seconds . '.' . hash_hmac('sha256', PurgeSignature::message($seconds, $host, $path, $keys), $apiKey);
};
$keys = ['PAGE_b', 'PAGE_a'];
check('signed call is allowed (keys in any order)', PurgeSignature::allowed($server + ['HTTP_YNFINITE_SIGNATURE' => $sign($now, 'www.kunde.de', '/yn-cache/invalidate', ['PAGE_a', 'PAGE_b'], $key)], $keys, $key, $now));
check('unsigned call is refused', !PurgeSignature::allowed($server, $keys, $key, $now));
check('wrong key is refused', !PurgeSignature::allowed($server + ['HTTP_YNFINITE_SIGNATURE' => $sign($now, 'www.kunde.de', '/yn-cache/invalidate', $keys, 'other')], $keys, $key, $now));
check('older than 10 minutes is refused', !PurgeSignature::allowed($server + ['HTTP_YNFINITE_SIGNATURE' => $sign($now - 601, 'www.kunde.de', '/yn-cache/invalidate', $keys, $key)], $keys, $key, $now));
check('other keys are refused', !PurgeSignature::allowed($server + ['HTTP_YNFINITE_SIGNATURE' => $sign($now, 'www.kunde.de', '/yn-cache/invalidate', ['PAGE_c'], $key)], $keys, $key, $now));
check('other host is refused', !PurgeSignature::allowed($server + ['HTTP_YNFINITE_SIGNATURE' => $sign($now, 'evil.de', '/yn-cache/invalidate', $keys, $key)], $keys, $key, $now));
check('the site API key by hand is allowed', PurgeSignature::allowed($server + ['HTTP_YNFINITE_API_KEY' => $key], [], $key, $now));
check('a wrong API key by hand is refused', !PurgeSignature::allowed($server + ['HTTP_YNFINITE_API_KEY' => 'nope'], [], $key, $now));
check('without a configured key nothing is allowed', !PurgeSignature::allowed($server + ['HTTP_YNFINITE_API_KEY' => ''], [], '', $now));

// --- Timing ------------------------------------------------------------------------------------------------------
$_ENV['YN_TIMING'] = 'false';
check('timing off by default', Timing::enabled() === false);
$_ENV['YN_TIMING'] = 'true';
check('timing on', Timing::enabled() === true);
Timing::start();
Timing::add('api', 12.34);
Timing::add('api', 1);
$value = Timing::measure('twig', function () {
    usleep(2000);
    return 'rendered';
});
check('measure returns the value', $value === 'rendered');
Timing::addServerTiming('total;dur=150.5, defineSite;dur=10, render.executeCompletePopulation;dur=70');
$out = Timing::header();
check('header has total, own steps and server steps', strpos($out, 'yn-total;dur=') === 0 && strpos($out, 'yn-api;dur=13.3') !== false
    && strpos($out, 'yn-twig;dur=') !== false && strpos($out, 'yn-server-total;dur=150.5') !== false
    && strpos($out, 'yn-server-render.executeCompletePopulation;dur=70') !== false);

// --- features ----------------------------------------------------------------------------------------------------
$_ENV['STATIC_PAGES'] = 'false';
check('features without static pages', ClientFeatures::header() === 'compression, cacheable, parts, warm, templates-once, signed-purge, timing');
$_ENV['STATIC_PAGES'] = 'true';
check('features with static pages', strpos(ClientFeatures::header(), 'static-pages') !== false);

exec('rm -rf ' . escapeshellarg($base));
echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit($failures ? 1 : 0);
