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
check('features without static pages', ClientFeatures::header() === 'compression, cacheable, parts, warm, timing');
$_ENV['STATIC_PAGES'] = 'true';
check('features with static pages', strpos(ClientFeatures::header(), 'static-pages') !== false);

exec('rm -rf ' . escapeshellarg($base));
echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit($failures ? 1 : 0);
