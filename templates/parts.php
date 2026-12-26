<?php
/** Éléments communs aux pages. */

$icons = [
    'down' => '<path d="M5 9l7 7 7-7"/>',
    'plus' => '<path d="M12 5v14M5 12h14"/>',
    'check' => '<path d="M4 12l5 5L20 6"/>',
    'settings' => '<path d="M4 7h9M19 7h1M4 17h1M11 17h9"/><circle cx="16" cy="7" r="3"/><circle cx="8" cy="17" r="3"/>',
    'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21c1-5 4-7 8-7s7 2 8 7"/>',
    'logout' => '<path d="M10 4H5v16h5M15 8l4 4-4 4M19 12H9"/>',
    'light' => '<circle class="fill" cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
    'dark' => '<path class="fill" d="M20 14.5A8.5 8.5 0 0 1 9.5 4a8.5 8.5 0 1 0 10.5 10.5z"/>',
    'system' => '<path d="M3 4h18v12H3zM9 20h6M12 16v4"/>',
    'panel' => '<path d="M3 4h18v16H3zM15 4v16"/>',
];
$icon = static fn (string $name): string => "<svg class=\"pic\" viewBox=\"0 0 24 24\" aria-hidden=\"true\">$icons[$name]</svg>";

/** Adresse d'une page d'un domaine. */
$siteUrl = static fn (string $code, string $page = '', array $query = []): string
    => $e("$base/site/" . rawurlencode($code) . $page . ($query === [] ? '' : '?' . http_build_query($query)));

/** Champs cachés d'un formulaire, avec son jeton CSRF. */
$hidden = static function (array $fields = []) use ($e, $csrf): string {
    $html = '';
    foreach (['csrf' => (string) $csrf] + $fields as $name => $value) {
        $html .= '<input type="hidden" name="' . $e($name) . '" value="' . $e($value) . '">';
    }

    return $html;
};

/**
 * Bouton qui envoie une action. Son adresse est déjà échappée.
 *
 * @param string $about domaine concerné, lu avec le libellé par un lecteur d'écran
 */
$action = static fn (string $url, string $label, string $class = '', array $fields = [], string $about = ''): string
    => "<form method=\"post\" action=\"$url\">" . $hidden($fields) . '<button' . ($class === '' ? '' : " class=\"$class\"")
        . ($about === '' ? '' : ' aria-label="' . $e("$label $about") . '"') . '>' . $e($label) . '</button></form>';

/** Interrupteur : un bouton, pour fonctionner sans JavaScript. Le libellé lui est lié par son identifiant. */
$switch = static fn (string $id, string $url, bool $isOn, array $fields = [], bool $isLocked = false): string
    => "<form method=\"post\" action=\"$url\">" . $hidden($fields + ['on' => $isOn ? '0' : '1'])
        . "<button id=\"$id\" class=\"switch\" role=\"switch\" aria-checked=\"" . ($isOn ? 'true' : 'false') . '"' . ($isLocked ? ' disabled' : '') . '></button></form>';

/** Code à copier. */
$snippet = static fn (string $id, string $code): string
    => "<div class=\"snippet\"><code id=\"$id\">" . $e($code) . "</code><button type=\"button\" class=\"quiet\" data-copy=\"$id\">Copier</button></div>";
