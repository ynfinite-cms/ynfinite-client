<?php

namespace App\Utils\Twig;

/**
 * Consent checks of the Twig tags isCookieActive, isScriptActive and getCookieConsent, at render time
 * (performance program, Phase 10).
 *
 * Before, the tags decided while the template was compiled, with the visitor's consent of that moment. That is right
 * only when every page view compiles its templates again, so the Twig compile cache had to stay off (every view
 * compiled every template). Now the compiled template asks this class during the render: the same decision, made with
 * the same data (the server's answer for this page view), so the compile cache can be used.
 *
 * The lookups are exactly those the token parsers made (Tokens/IsCookieActive, IsScriptActive, GetCookieConsent).
 */
final class ConsentRuntime
{
    private static $data = array();

    public static function setData($data): void
    {
        self::$data = $data;
    }

    /** isCookieActive: as IsCookieActive::findCookie */
    public static function cookieActive($name)
    {
        $cookie = null;

        if (count(self::$data["cookies"]["available"]) === 0) {
            return array();
        };

        foreach (self::$data["cookies"]["available"] as $c) {
            if ($c["alias"] === $name) {
                $cookie = $c;
                break;
            }
        }

        return !is_null($cookie) && in_array($cookie["_id"], self::$data["cookies"]["active"]);
    }

    /** isScriptActive: as IsScriptActive::findScript */
    public static function scriptActive($name)
    {
        return in_array($name, self::$data["scripts"]);
    }

    /** getCookieConsent: as GetCookieConsent::findCookie */
    public static function cookieConsent($name)
    {
        $cookie = null;
        $active = false;

        foreach (self::$data["cookies"]["available"] as $c) {
            if ($c["alias"] === $name) {
                $cookie = $c;
                break;
            }
        }

        if (!is_null($cookie) && in_array($cookie["_id"], self::$data["cookies"]["active"])) {
            $active = true;
        }

        return array("cookie" => $cookie, "active" => $active);
    }
}
