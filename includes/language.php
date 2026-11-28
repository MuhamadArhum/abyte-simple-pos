<?php

$requestedLanguage = $_GET['lang'] ?? null;
$savedLanguage = $_COOKIE['pos_language'] ?? 'en';
$language = in_array($requestedLanguage, ['en', 'ur'], true) ? $requestedLanguage : $savedLanguage;
$language = $language === 'ur' ? 'ur' : 'en';

if ($requestedLanguage === $language && $language !== $savedLanguage) {
    setcookie('pos_language', $language, [
        'expires' => time() + 365 * 86400,
        'path' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function translate(string $message): string
{
    global $language;
    if ($language !== 'ur') {
        return $message;
    }
    static $urdu;
    $urdu ??= require __DIR__ . '/urdu.php';
    return $urdu[$message] ?? $message;
}

function ui(string $message): string
{
    return htmlspecialchars(translate($message), ENT_QUOTES, 'UTF-8');
}
