<?php
declare(strict_types=1);

/** Componentes de interfaz reutilizables (todo el texto pasa por e()). */

function ui_field(string $name, string $label, mixed $value = '', array $o = []): string
{
    $type = $o['type'] ?? 'text';
    $err = error($o['error_key'] ?? $name);
    $val = $type === 'password' ? '' : old($name, $value ?? '');
    $attrs = '';
    foreach (['required', 'autofocus', 'readonly', 'disabled'] as $flag) {
        if (!empty($o[$flag])) {
            $attrs .= " $flag";
        }
    }
    foreach (['placeholder', 'maxlength', 'min', 'max', 'step', 'autocomplete', 'inputmode', 'pattern', 'autocapitalize', 'spellcheck'] as $a) {
        if (isset($o[$a])) {
            $attrs .= ' ' . $a . '="' . e($o[$a]) . '"';
        }
    }
    $id = 'f_' . preg_replace('/\W/', '_', $name);
    $html = '<div class="' . e($o['wrap'] ?? '') . '"><label for="' . $id . '" class="label">' . e($label)
        . (!empty($o['required']) ? ' <span class="text-red-600">*</span>' : '') . '</label>';
    if ($type === 'textarea') {
        $html .= '<textarea id="' . $id . '" name="' . e($name) . '" rows="' . (int) ($o['rows'] ?? 4) . '" class="input' . ($err ? ' input-error' : '') . '"' . $attrs . '>' . e($val) . '</textarea>';
    } else {
        $html .= '<input id="' . $id . '" type="' . e($type) . '" name="' . e($name) . '" value="' . e($val) . '" class="input' . ($err ? ' input-error' : '') . '"' . $attrs . '>';
    }
    if (!empty($o['help'])) {
        $html .= '<p class="help">' . e($o['help']) . '</p>';
    }
    if ($err) {
        $html .= '<p class="error-text">' . e($err) . '</p>';
    }
    return $html . '</div>';
}

function ui_select(string $name, string $label, array $options, mixed $value = null, array $o = []): string
{
    $err = error($name);
    $current = (string) old($name, $value ?? '');
    $id = 'f_' . preg_replace('/\W/', '_', $name);
    $html = '<div class="' . e($o['wrap'] ?? '') . '"><label for="' . $id . '" class="label">' . e($label)
        . (!empty($o['required']) ? ' <span class="text-red-600">*</span>' : '') . '</label>'
        . '<select id="' . $id . '" name="' . e($name) . '" class="input' . ($err ? ' input-error' : '') . '"' . (!empty($o['required']) ? ' required' : '') . '>';
    if (array_key_exists('placeholder', $o)) {
        $html .= '<option value="">' . e($o['placeholder']) . '</option>';
    }
    foreach ($options as $k => $v) {
        $html .= '<option value="' . e($k) . '"' . ((string) $k === $current ? ' selected' : '') . '>' . e($v) . '</option>';
    }
    $html .= '</select>';
    if ($err) {
        $html .= '<p class="error-text">' . e($err) . '</p>';
    }
    return $html . '</div>';
}

function ui_checks(string $name, string $label, array $options, array $selected, array $o = []): string
{
    $err = error($name);
    $selected = array_map('strval', old($name, $selected) ?: []);
    $html = '<fieldset class="' . e($o['wrap'] ?? '') . '"><legend class="label">' . e($label) . (!empty($o['required']) ? ' <span class="text-red-600">*</span>' : '') . '</legend><div class="grid gap-2 sm:grid-cols-2">';
    foreach ($options as $k => $v) {
        $html .= '<label class="check-card"><input type="checkbox" name="' . e($name) . '[]" value="' . e($k) . '"'
            . (in_array((string) $k, $selected, true) ? ' checked' : '') . ' class="checkbox"> <span>' . e($v) . '</span></label>';
    }
    $html .= '</div>';
    if ($err) {
        $html .= '<p class="error-text">' . e($err) . '</p>';
    }
    return $html . '</fieldset>';
}

function ui_badge(string $text, string $tone = 'gray'): string
{
    return '<span class="badge badge-' . e($tone) . '">' . e($text) . '</span>';
}

function status_tone(?string $status): string
{
    return match ($status) {
        'active', 'resuelto', 'paid', 'confirmed', 'green' => 'green',
        'trial', 'en_proceso' => 'blue',
        'past_due', 'esperando_cliente', 'suspended', 'alta', 'partial', 'frozen', 'pending', 'yellow' => 'yellow',
        'expired', 'cancelled', 'disabled', 'critica', 'inactive', 'reversed', 'dropped', 'red' => 'red',
        default => 'gray',
    };
}

/** Botón de acción que envía un POST con confirmación (sin JavaScript en línea, compatible con CSP). */
function ui_post_button(string $action, string $text, string $confirm = '', string $class = 'btn btn-secondary', array $fields = []): string
{
    $html = '<form method="post" action="' . e(url($action)) . '" class="inline"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field();
    foreach ($fields as $k => $v) {
        $html .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    return $html . '<button type="submit" class="' . e($class) . '">' . e($text) . '</button></form>';
}

function icon(string $name, string $class = 'h-5 w-5'): string
{
    $paths = [
        'home' => 'M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z',
        'building' => 'M4 21V5a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v16M16 9h2a2 2 0 0 1 2 2v10M8 7h4M8 11h4M8 15h4M3 21h18',
        'users' => 'M16 19v-1a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v1M9 10a3 3 0 1 0 0-6 3 3 0 0 0 0 6M22 19v-1a4 4 0 0 0-3-3.87M16 4.13a3 3 0 0 1 0 5.75',
        'shield' => 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z',
        'settings' => 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z',
        'file' => 'M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9zM14 3v6h6M8 13h8M8 17h5',
        'card' => 'M2 7a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2zM2 10h20',
        'list' => 'M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01',
        'life' => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20zM12 16a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4.9 4.9l4.3 4.3M14.8 14.8l4.3 4.3M14.8 9.2l4.3-4.3M4.9 19.1l4.3-4.3',
        'chart' => 'M3 3v18h18M7 15l4-4 3 3 5-6',
        'layers' => 'M12 2 2 7l10 5 10-5zM2 17l10 5 10-5M2 12l10 5 10-5',
        'menu' => 'M3 6h18M3 12h18M3 18h18',
        'search' => 'M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16zM21 21l-4.3-4.3',
        'bell' => 'M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.7 21a2 2 0 0 1-3.4 0',
        'logout' => 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9',
        'plus' => 'M12 5v14M5 12h14',
        'download' => 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3',
        'camera' => 'M3 8a2 2 0 0 1 2-2h2.5l1.5-2h6l1.5 2H19a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM12 16.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7',
        'upload' => 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12',
        'chevron' => 'M15 18l-6-6 6-6',
        'cash' => 'M2 6h20v12H2zM12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM6 12h.01M18 12h.01',
        'cart' => 'M3 3h2l2.4 12.2a2 2 0 0 0 2 1.6h8.7a2 2 0 0 0 2-1.6L21.5 7H6M9 21a1 1 0 1 0 0-2 1 1 0 0 0 0 2zM18 21a1 1 0 1 0 0-2 1 1 0 0 0 0 2z',
        'star' => 'M12 3l2.8 5.7 6.2.9-4.5 4.4 1 6.2L12 17.3 6.5 20.2l1-6.2L3 9.6l6.2-.9z',
        'chat' => 'M21 12a8 8 0 0 1-11.6 7.1L4 20.5l1.4-4.9A8 8 0 1 1 21 12z',
        'box' => 'M21 8 12 3 3 8v8l9 5 9-5zM3 8l9 5 9-5M12 13v8',
        'boxes' => 'M3 13h8v8H3zM13 13h8v8h-8zM8 3h8v8H8z',
        'barcode' => 'M3 5v14M7 5v14M10 5v14M14 5v14M17 5v14M21 5v14',
        'receipt' => 'M4 2v20l3-2 3 2 3-2 3 2 3-2 1 .7V2l-3 2-3-2-3 2-3-2-3 2zM8 8h8M8 12h8M8 16h5',
        'calendar' => 'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z',
        'qr' => 'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h3v3h-3zM20 14v.01M14 20h.01M17 17h4v4h-4',
        'door' => 'M3 21h18M6 21V4a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v17M14 12h.01',
        'key' => 'M15 7a4 4 0 1 1-3.9 5H3v4h3v-2h2v2h3.1A4 4 0 0 1 15 7zM16 11h.01',
        'user' => 'M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8',
    ];
    return '<svg class="' . e($class) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . ($paths[$name] ?? '') . '"/></svg>';
}

function ui_empty(string $title, string $text = '', string $actionUrl = '', string $actionText = ''): string
{
    $html = '<div class="empty"><p class="font-medium text-slate-800">' . e($title) . '</p>';
    if ($text) {
        $html .= '<p class="mt-1 text-sm text-slate-500">' . e($text) . '</p>';
    }
    if ($actionUrl) {
        $html .= '<a href="' . e(url($actionUrl)) . '" class="btn btn-primary mt-4">' . e($actionText) . '</a>';
    }
    return $html . '</div>';
}

function feature_value(?string $v, string $type): string
{
    if ($type === 'bool') {
        return $v === '1' ? 'Incluido' : 'No incluido';
    }
    return $v === null ? '0' : ((int) $v === -1 ? 'Ilimitado' : number_format((int) $v));
}
