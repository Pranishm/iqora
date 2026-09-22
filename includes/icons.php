<?php
/**
 * Inline SVG icon set (stroke style, 24x24 viewBox).
 *
 * Inlined rather than loaded as a font or sprite so icons inherit currentColor
 * and need no extra request.
 */
declare(strict_types=1);

function icon(string $name, int $size = 18, string $class = ''): string
{
    static $paths = [
        'mail'      => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 6 9 7 9-7"/>',
        'lock'      => '<rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3M12 14v3"/>',
        'eye'       => '<path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'menu'      => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'info'      => '<circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7h.01"/>',
        'arrow'     => '<path d="M4 12h16m-6-6 6 6-6 6"/>',
        'home'      => '<path d="M3 9.5 12 3l9 6.5V20a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 20z"/><path d="M9.5 21.5v-7h5v7"/>',
        'quiz'      => '<path d="M8.5 3.5h7a1 1 0 0 1 1 1v1a1 1 0 0 1-1 1h-7a1 1 0 0 1-1-1v-1a1 1 0 0 1 1-1z"/><path d="M16.5 5h2A1.5 1.5 0 0 1 20 6.5v13A1.5 1.5 0 0 1 18.5 21h-13A1.5 1.5 0 0 1 4 19.5v-13A1.5 1.5 0 0 1 5.5 5h2"/><path d="m8.5 12.5 2 2 4-4"/>',
        'path'      => '<circle cx="6" cy="6" r="2.5"/><circle cx="18" cy="18" r="2.5"/><path d="M8.5 6h5a3.5 3.5 0 0 1 0 7h-3a3.5 3.5 0 0 0 0 7h5"/>',
        'book'      => '<path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H19a1 1 0 0 1 1 1v13"/><path d="M6.5 17H20v3.5a.5.5 0 0 1-.5.5H6.5A2.5 2.5 0 0 1 4 18.5v-13"/><path d="M8 7.5h7"/>',
        'progress'  => '<path d="M3 20h18"/><path d="m4 15 5-5 3.5 3.5L20 6"/><path d="M15.5 6H20v4.5"/>',
        'results'   => '<path d="M14 3H6.5A1.5 1.5 0 0 0 5 4.5v15A1.5 1.5 0 0 0 6.5 21h11a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h4"/>',
        'award'     => '<circle cx="12" cy="9" r="5.5"/><path d="m8.5 13.8-1.3 7 4.8-2.6 4.8 2.6-1.3-7"/>',
        'chat'      => '<path d="M20.5 11.5a7.7 7.7 0 0 1-8.3 7.9 8.6 8.6 0 0 1-3.1-.6L4 20.5l1.6-4.6a8 8 0 0 1-.8-3.6 7.7 7.7 0 0 1 8-7.8 7.8 7.8 0 0 1 7.7 7z"/><path d="M9 11.5h.01M12.5 11.5h.01M16 11.5h.01"/>',
        'clock'     => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
        'bell'      => '<path d="M18 8.5a6 6 0 1 0-12 0c0 6-2.5 8-2.5 8h17s-2.5-2-2.5-8"/><path d="M13.7 20.5a2 2 0 0 1-3.4 0"/>',
        'users'     => '<path d="M16 20.5v-1.8a3.7 3.7 0 0 0-3.7-3.7H6.7A3.7 3.7 0 0 0 3 18.7v1.8"/><circle cx="9.5" cy="8" r="3.7"/><path d="M21 20.5v-1.8a3.7 3.7 0 0 0-2.8-3.6"/><path d="M15.5 4.5a3.7 3.7 0 0 1 0 7"/>',
        'grid'      => '<rect x="3.5" y="3.5" width="7" height="7" rx="1.2"/><rect x="13.5" y="3.5" width="7" height="7" rx="1.2"/><rect x="3.5" y="13.5" width="7" height="7" rx="1.2"/><rect x="13.5" y="13.5" width="7" height="7" rx="1.2"/>',
        'chart'     => '<path d="M3 20.5h18"/><rect x="5" y="11" width="3.5" height="6" rx="1"/><rect x="10.2" y="6.5" width="3.5" height="10.5" rx="1"/><rect x="15.5" y="9" width="3.5" height="8" rx="1"/>',
        'layers'    => '<path d="m12 3 8.5 4.5L12 12 3.5 7.5z"/><path d="m3.5 12 8.5 4.5 8.5-4.5"/><path d="m3.5 16.5 8.5 4.5 8.5-4.5"/>',
        'activity'  => '<path d="M21 12h-3.5L15 19l-6-14-2.5 7H3"/>',
        'edit'      => '<path d="M11.5 4.5H5.5A1.5 1.5 0 0 0 4 6v12.5A1.5 1.5 0 0 0 5.5 20H18a1.5 1.5 0 0 0 1.5-1.5v-6"/><path d="M17.6 3.4a2 2 0 0 1 2.9 2.8L12.8 14l-3.6.8.8-3.6z"/>',
        'logout'    => '<path d="M9 20.5H5.5A1.5 1.5 0 0 1 4 19V5a1.5 1.5 0 0 1 1.5-1.5H9"/><path d="m15.5 16 4.5-4-4.5-4"/><path d="M20 12H9"/>',
        'search'    => '<circle cx="11" cy="11" r="6.5"/><path d="m20 20-3.5-3.5"/>',
        'filter'    => '<path d="M4 5h16l-6.2 7.3v5.4L10.2 20v-7.7z"/>',
        'download'  => '<path d="M12 3.5v11"/><path d="m8 11 4 4 4-4"/><path d="M4.5 18.5v1A1.5 1.5 0 0 0 6 21h12a1.5 1.5 0 0 0 1.5-1.5v-1"/>',
        'plus'      => '<path d="M12 5v14M5 12h14"/>',
        'check'     => '<path d="m5 12.5 5 5L19 7"/>',
        'alert'     => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5v5M12 16h.01"/>',
        'target'    => '<circle cx="12" cy="12" r="8.5"/><circle cx="12" cy="12" r="4.5"/><circle cx="12" cy="12" r="1"/>',
        'zap'       => '<path d="M13 3 5 13.5h6l-1 7.5 8-10.5h-6z"/>',
        'play'      => '<path d="M7 4.5 19 12 7 19.5z"/>',
        'external'  => '<path d="M14 4.5h5.5V10"/><path d="M19.5 4.5 11 13"/><path d="M18 14.5v4A1.5 1.5 0 0 1 16.5 20h-11A1.5 1.5 0 0 1 4 18.5v-11A1.5 1.5 0 0 1 5.5 6h4"/>',
        'chevron'   => '<path d="m9 5 7 7-7 7"/>',
        'trash'     => '<path d="M4.5 6.5h15"/><path d="M9 6.5V5a1.5 1.5 0 0 1 1.5-1.5h3A1.5 1.5 0 0 1 15 5v1.5"/><path d="M6.5 6.5 7.4 19a1.5 1.5 0 0 0 1.5 1.4h6.2a1.5 1.5 0 0 0 1.5-1.4l.9-12.5"/>',
        'refresh'   => '<path d="M20 12a8 8 0 1 1-2.6-5.9"/><path d="M20 4v4.5h-4.5"/>',
        'send'      => '<path d="M20.5 3.5 10.5 13.5"/><path d="M20.5 3.5 14 20.5l-3.5-7-7-3.5z"/>',
        'flame'     => '<path d="M12 21c3.6 0 6-2.4 6-5.6 0-4-3-5.9-3.6-9.4-1.5 1.3-2.1 3-2.1 4.6-1.1-.6-1.6-1.8-1.6-3.2C8.6 8.7 6 11 6 15.4 6 18.6 8.4 21 12 21z"/>',
    ];

    $d = $paths[$name] ?? $paths['grid'];
    return sprintf(
        '<svg class="ico %s" width="%d" height="%d" viewBox="0 0 24 24" fill="none" '
      . 'stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" '
      . 'aria-hidden="true" focusable="false">%s</svg>',
        htmlspecialchars($class, ENT_QUOTES), $size, $size, $d
    );
}
