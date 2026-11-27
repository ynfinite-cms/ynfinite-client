<?php

namespace App\Utils\Performance;

/**
 * What this client can do beyond the first released clients (performance program, 2026-11).
 *
 * Sent to the Ynfinite server with every request (header ynfinite-client-features). The server uses a feature only
 * for clients that announce it, so old and new clients work side by side:
 *   compression   the answer may be compressed (also announced by Accept-Encoding, CURLOPT_ENCODING)
 *   cacheable     the client stores a page as finished HTML only when the server marks it cacheable
 *   parts         unchanged large parts of the answer (templates, global data) may be replaced by a reference to the
 *                 copy the client keeps (PartCache)
 *   warm          the client accepts signed warm-up views after an edit (ynfinite-warm header)
 *   templates-once the template list may come once (data.templates); the other place is marked {"$ynSameAs": ...}
 *   signed-purge  the client's cache endpoints accept only signed calls (ynfinite-signature) or the site's API key
 *   static-pages  the client keeps finished HTML pages (STATIC_PAGES=true)
 *   timing        the client reports timing (YN_TIMING=true)
 */
final class ClientFeatures
{
    public const HEADER = 'ynfinite-client-features';

    public static function list(): array
    {
        $features = ['compression', 'cacheable', 'parts', 'warm', 'templates-once', 'signed-purge'];
        if (filter_var($_ENV['STATIC_PAGES'] ?? 'false', FILTER_VALIDATE_BOOLEAN) === true) {
            $features[] = 'static-pages';
        }
        if (Timing::enabled()) {
            $features[] = 'timing';
        }
        return $features;
    }

    public static function header(): string
    {
        return implode(', ', self::list());
    }
}
