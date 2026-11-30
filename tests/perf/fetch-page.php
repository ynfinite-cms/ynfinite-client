<?php
/**
 * Compatibility proof (Phase 10): fetches one page through a client's real request code (RequestPageService,
 * CurlHandler, and in the new client PartCache) and prints what the client hands to Twig, as JSON.
 *
 *   php fetch-page.php <client root> <vendor dir> <server base url> <api key> <page url> [<referer>]
 *
 * <client root>: the old client (master) or the new one; their App\ classes are loaded from <client root>/src.
 * Run it from a working directory whose ../tmp is writable (the new client keeps parts there). One page view per
 * PHP process, as on a customer site.
 */

[$script, $root, $vendor, $server, $apiKey, $pageUrl] = $argv;
$referer = $argv[6] ?? '';

require $vendor . '/autoload.php';
spl_autoload_register(function ($class) use ($root) {
    if (strpos($class, 'App\\') !== 0) return;
    $file = $root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (file_exists($file)) require $file;
}, true, true);

$parsedServer = parse_url($server);
$settings = ['ynfinite' => [
    'services' => ['frontend' => [
        'host' => $parsedServer['scheme'] . '://' . $parsedServer['host'],
        'port' => $parsedServer['port'] ?? 80,
        'controller' => '/v1/api/frontend/page',
    ]],
    'auth' => ['api_key' => $apiKey, 'service_id' => 'compat-test'],
    'dev' => 'false',
    'static_pages' => 'false',
    'static_requests' => 'false',
]];
$container = new class($settings) implements \Psr\Container\ContainerInterface {
    private $settings;
    public function __construct($settings) { $this->settings = $settings; }
    public function get(string $id) { return $id === 'settings' ? $this->settings : null; }
    public function has(string $id): bool { return $id === 'settings'; }
};

$page = parse_url($pageUrl);
$_SERVER['HTTP_HOST'] = $page['host'];
$_SERVER['REQUEST_URI'] = ($page['path'] ?? '/') . (isset($page['query']) ? '?' . $page['query'] : '');
$_SERVER['HTTPS'] = ($page['scheme'] ?? 'https') === 'https' ? 'on' : '';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
if ($referer !== '') $_SERVER['HTTP_REFERER'] = $referer;
$_SESSION = [];
$_COOKIE = [];

$request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', $pageUrl, $_SERVER);
$service = new \App\Domain\Request\Service\RequestPageService(new \SlimSession\Helper(), $container);
$data = $service->getPage($request);

echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
