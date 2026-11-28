<?php
/* includes/lang.php — minimal i18n helper.
   Usage: __('Dashboard')  ->  'Dashboard' (en) or 'ड्यासबोर्ड' (ne)
   Locale is chosen from ?lang=, then the session/cookie, then 'en'.
   Unknown keys are returned verbatim, so untranslated pages still render. */
if (!function_exists('__')) {

    function lang_locale(): string
    {
        if (isset($_GET['lang']) && in_array($_GET['lang'], ['en', 'ne'], true)) {
            if (session_status() === PHP_SESSION_NONE) @session_start();
            $_SESSION['locale'] = $_GET['lang'];
            setcookie('locale', $_GET['lang'], time() + 31536000, '/');
            return $_GET['lang'];
        }
        if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['locale'])) {
            return (string)$_SESSION['locale'];
        }
        if (!empty($_COOKIE['locale']) && in_array($_COOKIE['locale'], ['en', 'ne'], true)) {
            return (string)$_COOKIE['locale'];
        }
        return 'en';
    }

    function lang_load(string $locale): array
    {
        static $cache = [];
        if (isset($cache[$locale])) return $cache[$locale];
        $file = __DIR__ . '/../lang/' . $locale . '.php';
        $data = is_file($file) ? (require $file) : [];
        if (!is_array($data)) $data = [];
        $cache[$locale] = $data;
        return $data;
    }

    function __(string $key, ?string $fallback = null): string
    {
        $locale = lang_locale();
        $dict = lang_load($locale);
        if (isset($dict[$key]) && $dict[$key] !== '') return $dict[$key];
        if ($locale !== 'en') {
            $en = lang_load('en');
            if (isset($en[$key]) && $en[$key] !== '') return $en[$key];
        }
        return $fallback ?? $key;
    }
}