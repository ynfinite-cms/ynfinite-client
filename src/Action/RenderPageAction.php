<?php

namespace App\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use App\Domain\Request\Service\RequestPageService;
use App\Domain\Request\Service\RenderPageService;
use App\Domain\Request\Service\CacheService;
use SlimSession\Helper as SessionHelper;

use App\Exception\YnfiniteException;
use App\Utils\Performance\Timing;
use App\Plugin\RunsPlugins;
use Exception;

final class RenderPageAction
{
    use RunsPlugins;
    public $requestPageService;
    public $renderPageService;
    public $cacheService;

    public function __construct(RequestPageService $requestPageService, RenderPageService $renderPageService, CacheService $cacheService) {
        $this->requestPageService = $requestPageService;
        $this->renderPageService = $renderPageService;
        $this->cacheService = $cacheService;
    }

    public function __invoke(
        ServerRequestInterface $request, 
        ResponseInterface $response
    ): ResponseInterface {
        // until here: .env, container, Slim, session, the services this action needs (YN_TIMING)
        Timing::add('boot', Timing::elapsed());
        try {
            if(!$this->requestPageService->isValidUrl()){
                http_response_code(410);
                die();
            }

            if (isset($_SERVER['REQUEST_URI']) && $_SERVER['REQUEST_URI'] == '/logout') {
                $expires = time() - 3600;
                if (isset($_COOKIE['leadGroupIds'])) {
                    setcookie('leadGroupIds', '', $expires, '/');
                    unset($_COOKIE['leadGroupIds']);
                }
                if (isset($_COOKIE['loginToken'])) {
                    setcookie('loginToken', '', $expires, '/');
                    unset($_COOKIE['loginToken']);
                }
                setcookie('ynfinite-session', '', $expires, '/');
                unset($_COOKIE['ynfinite-session']);
                header('Location: /');
                die();
            }
            
            $formRequest = $request->getParsedBody();
            if($formRequest && $formRequest["method"] == "post" && !isset($formRequest["hasProof"])){
                $this->securityError = array(
                    "success" => false,
                    "rendered" => "The form has no proof that is was sent by a human. Sorry for you inconvenience."
                );
            }
            
            $pageContext = ['request' => $request, 'operation' => 'page.fetch'];
            $pluginResult = $this->runPluginHook('page.before_fetch', $pageContext);
            $data = $pluginResult !== null ? $pluginResult : $this->requestPageService->getPage($request);
            $pageContext['result'] = $data;
            $pluginResult = $this->runPluginHook('page.after_fetch', $pageContext);
            if ($pluginResult !== null) {
                $data = $pluginResult;
            }

            if (isset($data['type']) && in_array($data['type'], ['maintenance', 'offline'], true)) {
                $maintenanceStatus = isset($data['statusCode']) ? (int) $data['statusCode'] : 503;
                $maintenanceMessage = $this->toSafeSystemMessage($data['message'] ?? null, 'Service temporarily unavailable');
                $lang = $this->resolveRequestLanguage();
                $rendered = $this->renderSystemTemplate('maintenance.twig', [
                    'message'  => $maintenanceMessage,
                    'statusCode' => $maintenanceStatus,
                    'headline' => $this->getMaintenanceTranslation('yn_maintenanceHeadline', $lang, "We'll be back shortly."),
                    'badge'    => $this->getMaintenanceTranslation('yn_maintenanceBadge', $lang, 'Maintenance in progress'),
                ]);

                $response->getBody()->write($rendered ?? (string) $maintenanceMessage);
                return $response->withStatus($maintenanceStatus);
            }
            
            if ((isset($data['type']) && $data['type'] === 'error') || !isset($data['type'])) {
                $errorStatus = isset($data['statusCode']) ? (int) $data['statusCode'] : 500;
                $errorMessage = $this->toSafeSystemMessage($data['message'] ?? null, 'An unexpected error occurred.');
                $rendered = $this->renderSystemTemplate('error.twig', [
                    'message' => $errorMessage,
                    'statusCode' => $errorStatus,
                ]);

                $response->getBody()->write($rendered ?? 'An error occurred: ' . $errorMessage);
                return $response->withStatus($errorStatus);
            }

            if (isset($data['type']) && $data['type'] === 'redirect') {
                return $response->withHeader('Location', $data['url'])->withStatus($data['statusCode']);
            }

            if (isset($data['type']) && $data['type'] === '404') {
                $renderedTemplate = Timing::measure('twig', function () use ($request, $data) {
                    return $this->renderPageWithPlugins($request, $data["templates"], $data["data"]);
                });
                $response->getBody()->write($renderedTemplate);
                return $this->withTiming($response->withStatus(404));
            }   

            if (is_array($data)) {
                if (isset($data['data']['leadGroupIds'])) {
                    $leadGroupIds = $data['data']['leadGroupIds'];
                    setcookie('leadGroupIds', $leadGroupIds, time() + (86400 * 30), "/");
                    $_COOKIE['leadGroupIds'] = $leadGroupIds;
                } elseif (isset($data['data']['user']) && !isset($_COOKIE['leadGroupIds'])) {
                    setcookie('leadGroupIds', 'empty', time() + (86400 * 30), "/");
                    $_COOKIE['leadGroupIds'] = 'empty';
                }
                if (isset($_COOKIE["loginToken"])) {
                    $_SESSION["loginToken"] = $_COOKIE["loginToken"];
                }
                if (!isset($data["data"]["errors"]) && isset($_POST['fields'])
                    && isset($_POST['fields']['general_e-mail'])
                    && isset($_POST['fields']['general_password'])) {
                    return $response->withHeader('Location', $_SERVER['REQUEST_URI'])->withStatus(302);
                }
                $renderedTemplate = Timing::measure('twig', function () use ($request, $data) {
                    return $this->renderPageWithPlugins($request, $data["templates"], $data["data"]);
                });
                if($data["data"]["page"]["type"] !== "404" && $this->isStaticCacheable($request)) {
                    $this->cacheService->createCache("PAGE", $renderedTemplate);
                }

                $response->getBody()->write($renderedTemplate);
                return $this->withTiming($response->withStatus(200));
            } else {
                $response->getBody()->write($data);
                return $response->withStatus(200);
            }
        }
        catch (YnfiniteException $e) {
            return $this->handleException($e, $response);
        }

        // This should never be reached due to explicit returns above
        return $response->withStatus(500);
    }

    /**
     * Whether this page may be kept as finished HTML (STATIC_PAGES, performance program step 52, bug B38).
     * Only pages the Ynfinite server marks as the same for every visitor (header ynfinite-cacheable: 1, sent by servers
     * from 2026-11 on), only for a visitor without a login, only for GET. Before, every page was kept, under a name
     * taken from the visitor's own cookies: a visitor could set them and read a member's page.
     */
    private function isStaticCacheable(ServerRequestInterface $request): bool
    {
        if ($request->getMethod() !== 'GET') {
            return false;
        }
        if (isset($_COOKIE['loginToken']) || isset($_COOKIE['leadGroupIds'])) {
            return false;
        }
        $headers = $this->requestPageService->lastHeaders ?? array();
        return ($headers['ynfinite-cacheable'] ?? '') === '1';
    }

    /** YN_TIMING=true: the steps of this request as Server-Timing header (step 48) */
    private function withTiming(ResponseInterface $response): ResponseInterface
    {
        if (!Timing::enabled()) {
            return $response;
        }
        return $response->withHeader('Server-Timing', Timing::header());
    }

    private function resolveRequestLanguage(): string
    {
        // Try to extract a 2-letter language prefix from the URL path (e.g. /de/... or /en/...)
        $path = $_SERVER['REQUEST_URI'] ?? '/';
        if (preg_match('#^/([a-z]{2})(/|$)#', $path, $m)) {
            return $m[1];
        }

        // Fall back to the first language in the Accept-Language header
        $acceptLang = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '';
        if ($acceptLang && preg_match('/^([a-z]{2})/i', $acceptLang, $m)) {
            return strtolower($m[1]);
        }

        return 'de';
    }

    private function renderPageWithPlugins(ServerRequestInterface $request, array $templates, array $data): string
    {
        $context = ['request' => $request, 'templates' => $templates, 'data' => $data, 'operation' => 'page.render'];
        $pluginResult = $this->runPluginHook('page.before_render', $context);
        $rendered = is_string($pluginResult)
            ? $pluginResult
            : $this->renderPageService->render($templates, $data);

        $context['result'] = $rendered;
        $pluginResult = $this->runPluginHook('page.after_render', $context);
        return is_string($pluginResult) ? $pluginResult : $rendered;
    }

    private function getMaintenanceTranslation(string $key, string $lang, string $fallback): string
    {
        $localeDir = __DIR__ . '/../locale/';

        foreach ([$lang, 'de', 'en'] as $try) {
            $file = $localeDir . 'lang_' . $try . '.ini';
            if (file_exists($file)) {
                $strings = parse_ini_file($file);
                if ($strings !== false && isset($strings[$key])) {
                    return $strings[$key];
                }
            }
        }

        return $fallback;
    }

    /**
     * Backend messages may echo request input (e.g. an invalid formId), so they are HTML-escaped
     * with only line breaks kept. Returning Markup keeps project-specific system templates that
     * still use |raw safe, while autoescaping templates do not double-escape it.
     */
    private function toSafeSystemMessage($message, string $fallback): \Twig\Markup
    {
        $escaped = htmlspecialchars(is_scalar($message) ? (string) $message : $fallback, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return new \Twig\Markup(preg_replace('#&lt;br\s*/?&gt;#i', '<br>', $escaped), 'UTF-8');
    }

    private function renderSystemTemplate(string $templateName, array $context): ?string
    {
        $templatePath = $this->resolveSystemTemplatePath($templateName);

        if ($templatePath === null) {
            return null;
        }

        $loader = new \Twig\Loader\FilesystemLoader(dirname($templatePath));
        $twig = new \Twig\Environment($loader);

        return $twig->render(basename($templatePath), $context);
    }

    private function resolveSystemTemplatePath(string $templateName): ?string
    {
        $candidates = [
            getcwd() . '/../templates/' . $templateName,
            getcwd() . '/../templates/yn/' . $templateName,
            __DIR__ . '/../templates/yn/' . $templateName,
        ];

        foreach ($candidates as $candidate) {
            if (file_exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function handleException($e, $response) {
        $error = [];
        $error["message"] = $e->getMessage();
        $error["code"] = $e->getCode();
        $error["trace"] = $e->getTraceAsString();

        $response = $response->withStatus($error["code"]);

        switch ($e->getRenderType()) {
            case "error":
                $response->withHeader('Content-Type', 'text/html');
                return $response;
                break;
            case "template":
                if ($e->getRedirect() != null) {
                    return $response->withRedirect($e->getRedirect(), 301);
                }

                $renderedTemplate = $this->renderPageService->render($e->getTemplates(), $e->getData());
                $response->getBody()->write($renderedTemplate);

                return $response;
                break;
        }
    }
}
