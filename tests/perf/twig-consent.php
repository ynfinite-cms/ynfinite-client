<?php
/**
 * Phase 10 proof: the consent tags give the same output as before, also with the Twig compile cache.
 *
 *   php twig-consent.php <client root> <cache dir or "off"> <vendor dir> [<state>]
 *
 * Loads App\ classes from <client root>/src (so the old client and the new one can be compared), renders a set of
 * templates with the consent tags for a consent state and prints the outputs as JSON. Run once per state (one page
 * view per process, as on a customer site). With a cache dir shared by the runs, the first run compiles and the later
 * runs use the compiled templates with other consent states. Old client without cache = new client with cache.
 */

[$script, $root, $cacheDir, $vendor] = $argv;
// one page view per PHP process, as on a customer site: PHP keeps a compiled template's class for the whole process
$only = $argv[4] ?? null;
require $vendor . '/autoload.php';
spl_autoload_register(function ($class) use ($root) {
    if (strpos($class, 'App\\') !== 0) return;
    $file = $root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (file_exists($file)) require $file;
}, true, true);

$templates = [
    'cookie.twig' => '[{% isCookieActive "tracking" %}TRACK{% endIsCookieActive %}]',
    'script.twig' => '[{% isScriptActive "video:youtube" %}YT{% endIsScriptActive %}]',
    'consent.twig' => '[{% getCookieConsent "maps" %}MAP{{ x }}{% endGetCookieConsent %}]',
    'nested.twig' => '[{% getCookieConsent "maps" %}M{% isCookieActive "tracking" %}T{% endIsCookieActive %}{% getCookieConsent "video" %}V{% endGetCookieConsent %}{% endGetCookieConsent %}]',
    'loop.twig' => '{% for i in 1..2 %}<{% isCookieActive "tracking" %}{{ i }}{% endIsCookieActive %}{% isScriptActive "x" %}x{% endIsScriptActive %}>{% endfor %}',
    'seo.twig' => '[{% isCookieActiveSeo name %}SEO{% endIsCookieActiveSeo %}]',
    'yn/module/consentManager/consent.twig' => 'CONSENT({{ cookie.alias|default("none") }},{{ cookie.headline|default("") }})',
];

$cookies = [
    ['_id' => 'c1', 'alias' => 'tracking', 'headline' => 'Tracking'],
    ['_id' => 'c2', 'alias' => 'maps', 'headline' => 'Karten'],
    ['_id' => 'c3', 'alias' => 'video', 'headline' => 'Video'],
];
$states = [
    'no cookies' => ['cookies' => ['available' => [], 'active' => []], 'scripts' => []],
    'none active' => ['cookies' => ['available' => $cookies, 'active' => []], 'scripts' => []],
    'tracking' => ['cookies' => ['available' => $cookies, 'active' => ['c1']], 'scripts' => ['video:youtube']],
    'maps' => ['cookies' => ['available' => $cookies, 'active' => ['c2']], 'scripts' => ['x']],
    'maps+tracking' => ['cookies' => ['available' => $cookies, 'active' => ['c2', 'c1']], 'scripts' => []],
    'all' => ['cookies' => ['available' => $cookies, 'active' => ['c1', 'c2', 'c3']], 'scripts' => ['video:youtube', 'x']],
    'none active again' => ['cookies' => ['available' => $cookies, 'active' => []], 'scripts' => []],
];

$out = [];
foreach ($states as $stateName => $data) {
    if ($only !== null && $only !== $stateName) continue;
    // as TwigRenderer: a new environment per page view, the token parsers get the view's data
    $twig = new \Twig\Environment(new \Twig\Loader\ArrayLoader($templates), [
        'debug' => true,
        'use_yield' => true,
        'cache' => $cacheDir === 'off' ? false : $cacheDir,
        'auto_reload' => true,
    ]);
    if (class_exists('App\\Utils\\Twig\\ConsentRuntime')) {
        \App\Utils\Twig\ConsentRuntime::setData($data);
    }
    $twig->addTokenParser(new \App\Utils\Twig\Tokens\IsCookieActive($data));
    $twig->addTokenParser(new \App\Utils\Twig\Tokens\IsCookieActiveSeo($data));
    $twig->addTokenParser(new \App\Utils\Twig\Tokens\IsScriptActive($data));
    $twig->addTokenParser(new \App\Utils\Twig\Tokens\GetCookieConsent($data, $twig));
    foreach (array_keys($templates) as $name) {
        if (strpos($name, 'yn/') === 0) continue;
        try {
            $out[$stateName][$name] = $twig->render($name, ['x' => '!', 'name' => in_array('c1', $data['cookies']['active'])]);
        } catch (\Throwable $e) {
            $out[$stateName][$name] = 'ERROR ' . get_class($e);
        }
    }
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
