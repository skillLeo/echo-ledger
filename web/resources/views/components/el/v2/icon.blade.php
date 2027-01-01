{{--
    The v2.0 console's one icon family, the same glyphs as the desktop app (desktop/src/components/Icons.tsx): line
    glyphs on a 24-unit grid, one stroke, round ends, currentColor. Outlined at rest; `filled` for the page you are on.
    Its size comes from CSS (.v2-icon), never from here. Directional glyphs (chevrons, back) turn over right to left, and
    so do the help "?" (W-234), Ask's bubble (D-231) and the chat bubble as an action (`mirror`, W-235); as a recording's
    source it never does.
--}}
@props(['name', 'filled' => false, 'mirror' => false])
@php
    $gear = 'M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z';
    $fill = $filled ? 'currentColor' : 'none';
    $dot = fn (float $x, float $y, float $r = 1.3): string => '<circle cx="'.$x.'" cy="'.$y.'" r="'.$r.'" fill="currentColor" stroke="none"/>';
    $glyphs = [
        'home' => '<path d="M3.5 10.5 12 3.8l8.5 6.7V19a1.5 1.5 0 0 1-1.5 1.5h-4.2v-6h-5.6v6H5A1.5 1.5 0 0 1 3.5 19z" fill="'.$fill.'"/>',
        'library' => '<rect x="7.5" y="3.5" width="13" height="13" rx="2.5"/>'.($filled
            ? '<path d="M10 3.5h8A2.5 2.5 0 0 1 20.5 6v8a2.5 2.5 0 0 1-2.5 2.5h-8A2.5 2.5 0 0 1 7.5 14V6A2.5 2.5 0 0 1 10 3.5zM12.3 7.2v5.6l4.5-2.8z" fill="currentColor" fill-rule="evenodd" stroke="none"/>'
            : '<path d="M12.5 7.6v4.8l4-2.4-4-2.4z"/>').'<path d="M3.5 8v10A2.5 2.5 0 0 0 6 20.5h10"/>',
        // The Assistant (Call Assistant): the desktop's headset (Lucide "headset"), the phone's too; never Record's dot.
        'live' => '<path d="M3 11a9 9 0 1 1 18 0M21 16v2a4 4 0 0 1-4 4h-5"/><path d="M3 11h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-5zM21 11v5a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3z" fill="'.$fill.'"/>',
        'ask' => '<path d="M20.5 11.5a8.5 8.5 0 0 1-12.4 7.5L3.5 20l1.1-4.2A8.5 8.5 0 1 1 20.5 11.5z" fill="'.$fill.'"/>',
        'settings' => $filled
            ? '<path d="'.$gear.'M12 8.6a3.4 3.4 0 1 0 0 6.8 3.4 3.4 0 1 0 0-6.8z" fill="currentColor" fill-rule="evenodd"/>'
            : '<circle cx="12" cy="12" r="3"/><path d="'.$gear.'"/>',
        'folder' => '<path d="M3.5 7a2 2 0 0 1 2-2h3.8l2 2.2h7.2a2 2 0 0 1 2 2V17a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2V7z" fill="'.$fill.'"/>',
        'share' => '<path d="M8 10H6.5A1.5 1.5 0 0 0 5 11.5v7A1.5 1.5 0 0 0 6.5 20h11a1.5 1.5 0 0 0 1.5-1.5v-7a1.5 1.5 0 0 0-1.5-1.5H16" fill="'.$fill.'"/><path d="M12 14V3.5M8.5 7 12 3.5 15.5 7"/>',
        'trash' => '<path d="M4 7h16M10 11v6M14 11v6M5 7l1 13h12l1-13M9 7V4h6v3"/>',
        'search' => '<circle cx="11" cy="11" r="6.5"/><path d="m20 20-4.2-4.2"/>',
        // Settings' groups in the panel (STO-C), the desktop's icons for them: Storage's drive (Lucide "hard-drive"),
        // Privacy & data's shield, Appearance's palette, Setup & health's monitor with its tick, Shortcuts' keyboard.
        'hard-drive' => '<path d="M22 12H2M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11zM6 16h.01M10 16h.01"/>',
        'shield' => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/>',
        'palette' => '<path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.926 0 1.648-.746 1.648-1.688 0-.437-.18-.835-.437-1.125-.29-.289-.438-.652-.438-1.125a1.64 1.64 0 0 1 1.668-1.668h1.996c3.051 0 5.555-2.503 5.555-5.554C21.965 6.012 17.461 2 12 2z"/>'
            .$dot(13.5, 6.5, 0.9).$dot(17.5, 10.5, 0.9).$dot(8.5, 7.5, 0.9).$dot(6.5, 12.5, 0.9),
        'monitor-check' => '<path d="m9 10 2 2 4-4"/><rect width="20" height="14" x="2" y="3" rx="2"/><path d="M12 17v4M8 21h8"/>',
        'keyboard' => '<path d="M10 8h.01M12 12h.01M14 8h.01M16 12h.01M18 8h.01M6 8h.01M7 16h10M8 12h.01"/><rect width="20" height="16" x="2" y="4" rx="2"/>',
        'bell' => '<path d="M6 9.5a6 6 0 1 1 12 0c0 4.2 1.6 6.1 2.3 6.8a.4.4 0 0 1-.3.7H4a.4.4 0 0 1-.3-.7C4.4 15.6 6 13.7 6 9.5z" fill="'.$fill.'"/><path d="M10 20.2a2.2 2.2 0 0 0 4 0"/>',
        'help' => '<circle cx="12" cy="12" r="9"/><path d="M9.6 9.3a2.5 2.5 0 0 1 4.8.9c0 1.7-2.4 2.2-2.4 3.8"/>'.$dot(12, 17, 1.1),
        'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'chat' => '<path d="M20.5 11.5a8.5 8.5 0 0 1-12.4 7.5L3.5 20l1.1-4.2A8.5 8.5 0 1 1 20.5 11.5z"/>',
        'store' => '<path d="M4 9.5V20h16V9.5M3 9.5l1.6-5h14.8l1.6 5a2.6 2.6 0 0 1-5.1.6 2.6 2.6 0 0 1-5.1 0 2.6 2.6 0 0 1-5.1 0A2.6 2.6 0 0 1 3 9.5zM10 20v-5h4v5"/>',
        'video' => '<rect x="3" y="6" width="12.5" height="12" rx="2"/><path d="M15.5 10.5 21 7v10l-5.5-3.5"/>',
        // Call Assistant: the desktop's headset (Lucide's, desktop/src/components/Icons.tsx LucideHeadsetIcon), never a
        // sparkle. Its path split in four so the ear cups alone fill for the page you are on: left cup, band, right cup, arm.
        'headset' => '<path d="M3 11h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-5Z" fill="'.$fill.'"/><path d="M3 11a9 9 0 1 1 18 0"/>'
            .'<path d="M21 11v5a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3Z" fill="'.$fill.'"/><path d="M21 16v2a4 4 0 0 1-4 4h-5"/>',
        'mic' => '<rect x="9" y="2.5" width="6" height="12" rx="3"/><path d="M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21"/>',
        'phone' => '<path d="M5 4h3.2l1.6 4-2 1.3a10.5 10.5 0 0 0 4.9 4.9l1.3-2 4 1.6V17a2 2 0 0 1-2.2 2A15 15 0 0 1 3 6.2 2 2 0 0 1 5 4z"/>',
        'device' => '<rect x="7" y="2.5" width="10" height="19" rx="2.2"/><path d="M11 18.5h2"/>',
        'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.7 3.8 5.7 3.8 9s-1.3 6.3-3.8 9c-2.5-2.7-3.8-5.7-3.8-9S9.5 5.7 12 3z"/>',
        'dots' => '<circle cx="12" cy="12" r="9"/>'.$dot(8, 12, 1.1).$dot(12, 12, 1.1).$dot(16, 12, 1.1),
        'more' => $dot(6, 12, 1.6).$dot(12, 12, 1.6).$dot(18, 12, 1.6),
        'upload' => '<path d="M12 15V4M7.5 8.5 12 4l4.5 4.5M5 19.5h14"/>',
        'download' => '<path d="M12 4v11M7.5 10.5 12 15l4.5-4.5M5 19.5h14"/>',
        'link' => '<path d="M10.2 13.8a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1.1 1.1M13.8 10.2a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1.1-1.1"/>',
        'users' => '<circle cx="9" cy="8.5" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M15.5 5.2a3.5 3.5 0 0 1 0 6.6M18 14.2a6.5 6.5 0 0 1 3.5 5.8"/>',
        'user' => '<circle cx="12" cy="8.5" r="3.8"/><path d="M4.5 20.5a7.5 7.5 0 0 1 15 0"/>',
        'file' => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5z"/><path d="M14 3v5h5M9 13h6M9 17h4"/>',
        'sparkle' => '<path d="M12 3.5 13.8 9a2 2 0 0 0 1.2 1.2l5.5 1.8-5.5 1.8a2 2 0 0 0-1.2 1.2L12 20.5 10.2 15a2 2 0 0 0-1.2-1.2L3.5 12 9 10.2A2 2 0 0 0 10.2 9L12 3.5z"/>',
        'captions' => '<rect x="3" y="5" width="18" height="14" rx="2.5"/><path d="M7 11h3M12 11h5M7 15h7"/>',
        // An imported file's sign: a film or a sound (the desktop's Lucide "film" and "audio-lines"), and a failure's triangle.
        'film' => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M7 3v18M3 7.5h4M3 12h18M3 16.5h4M17 3v18M17 7.5h4M17 16.5h4"/>',
        'wave' => '<path d="M2 10v3M6 6v11M10 3v18M14 8v7M18 5v13M22 10v3"/>',
        'warning' => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3M12 9v4M12 17h.01"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'alert' => '<circle cx="12" cy="12" r="9"/><path d="M12 7.5v5.5M12 16.5h.01"/>',
        'check' => '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
        'close' => '<path d="M6 6l12 12M18 6 6 18"/>',
        'chevron-end' => '<path d="m9 6 6 6-6 6"/>',
        'chevron-start' => '<path d="m14.5 6-6 6 6 6"/>',
        'chevron-down' => '<path d="m7 10 5 5 5-5"/>',
        // Back to top (UX-25).
        'arrow-up' => '<path d="M12 19.5v-15M5.5 11 12 4.5l6.5 6.5"/>',
        // Customize the sidebar (2.0.0-cg): Move down, the handle, shown or hidden, and an item that stays put.
        'arrow-down' => '<path d="M12 4.5v15M18.5 13 12 19.5 5.5 13"/>',
        'grip' => $dot(9, 5.5, 1.2).$dot(9, 12, 1.2).$dot(9, 18.5, 1.2).$dot(15, 5.5, 1.2).$dot(15, 12, 1.2).$dot(15, 18.5, 1.2),
        'eye' => '<path d="M2.5 12S6 5 12 5s9.5 7 9.5 7-3.5 7-9.5 7S2.5 12 2.5 12z"/><circle cx="12" cy="12" r="3"/>',
        'eye-off' => '<path d="M10.7 5.1A9.7 9.7 0 0 1 12 5c6 0 9.5 7 9.5 7a17 17 0 0 1-2.2 3.1M6.6 6.6C3.9 8.4 2.5 12 2.5 12s3.5 7 9.5 7a9.4 9.4 0 0 0 5.4-1.6M9.9 9.9a3 3 0 0 0 4.2 4.2M3 3l18 18"/>',
        'lock' => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'play' => '<path d="M8 5.8v12.4a1 1 0 0 0 1.5.86l10-6.2a1 1 0 0 0 0-1.72l-10-6.2A1 1 0 0 0 8 5.8z" fill="currentColor" stroke="none"/>',
        'pin' => '<path d="M9 4h6M10 4v5.5L7 13v1.5h10V13l-3-3.5V4M12 14.5V20"/>',
        // PIN-01: an on/off action's glyph while it is on, so a pinned recording never shows the pin it would pin with:
        // the glyph slashed corner to corner (Unpin, Not important, Delete with plan), an open envelope for Mark as read.
        'pin-off' => '<path d="M9 4h6M10 4v5.5L7 13v1.5h10V13l-3-3.5V4M12 14.5V20"/><path d="M3 3l18 18"/>',
        'star-off' => '<path d="m12 3.8 2.5 5.1 5.6.8-4 3.9.9 5.6-5-2.6-5 2.6.9-5.6-4-3.9 5.6-.8z"/><path d="M3 3l18 18"/>',
        'infinity' => '<path d="M12 12c-2-2.67-4-4-6-4a4 4 0 1 0 0 8c2 0 4-1.33 6-4zm0 0c2 2.67 4 4 6 4a4 4 0 0 0 0-8c-2 0-4 1.33-6 4z"/>',
        'infinity-off' => '<path d="M12 12c-2-2.67-4-4-6-4a4 4 0 1 0 0 8c2 0 4-1.33 6-4zm0 0c2 2.67 4 4 6 4a4 4 0 0 0 0-8c-2 0-4 1.33-6 4z"/><path d="M3 3l18 18"/>',
        'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3.5 7.5 8.5 6 8.5-6"/>',
        'mail-open' => '<path d="M3.5 10 12 4.5l8.5 5.5V19a1.5 1.5 0 0 1-1.5 1.5H5A1.5 1.5 0 0 1 3.5 19z"/><path d="m3.5 10 8.5 5.5 8.5-5.5"/>',
        'archive' => '<rect x="3.5" y="4.5" width="17" height="4" rx="1"/><path d="M5 8.5V18a1.5 1.5 0 0 0 1.5 1.5h11A1.5 1.5 0 0 0 19 18V8.5M10 12.5h4"/>',
        'tune' => '<path d="M4 7h9M17 7h3M4 17h3M11 17h9M15 5v4M9 15v4"/>',
        'inbox' => '<path d="M3.5 13.5 6.2 5.5h11.6l2.7 8M3.5 13.5V18a1.5 1.5 0 0 0 1.5 1.5h14a1.5 1.5 0 0 0 1.5-1.5v-4.5M3.5 13.5h4.8l1.4 2.3h4.6l1.4-2.3h4.8"/>',
        // Request files: the tray with an arrow going in (the desktop's).
        'request-files' => '<path d="M3.5 13.5V18A1.5 1.5 0 0 0 5 19.5h14a1.5 1.5 0 0 0 1.5-1.5v-4.5M3.5 13.5 5 9M20.5 13.5 19 9M3.5 13.5h4.8l1.4 2.3h4.6l1.4-2.3h4.8"/><path d="M12 3v8M8.8 7.8 12 11l3.2-3.2"/>',
        'transcript' => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5z"/><path d="M9 9h2M9 13h6M9 17h6"/>',
        'move' => '<path d="M3.5 7a2 2 0 0 1 2-2h3.8l2 2.2h7.2a2 2 0 0 1 2 2V17a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2V7z"/><path d="M10 13h5M13 11l2 2-2 2"/>',
        'star' => '<path d="m12 3.8 2.5 5.1 5.6.8-4 3.9.9 5.6-5-2.6-5 2.6.9-5.6-4-3.9 5.6-.8z" fill="'.$fill.'"/>',
        // PR-H08: rating an AI answer (Lucide's thumbs), outlined at rest and filled once chosen.
        'thumb-up' => '<path d="M7 10v11"/><path d="M15 5.9 14 10h5.8a2 2 0 0 1 1.9 2.6l-2.3 8a2 2 0 0 1-1.9 1.4H4a2 2 0 0 1-2-2v-8a2 2 0 0 1 2-2h2.8a2 2 0 0 0 1.8-1.1L12 2a3.1 3.1 0 0 1 3 3.9z" fill="'.$fill.'"/>',
        'thumb-down' => '<path d="M17 14V3"/><path d="M9 18.1 10 14H4.2a2 2 0 0 1-1.9-2.6l2.3-8A2 2 0 0 1 6.5 2H20a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2h-2.8a2 2 0 0 0-1.8 1.1L12 22a3.1 3.1 0 0 1-3-3.9z" fill="'.$fill.'"/>',
        'flag' => '<path d="M5.5 20.5V4.5M5.5 4.5h11l-2.2 4 2.2 4h-11" fill="'.$fill.'"/>',
        'list' => '<path d="M9 6.5h11M9 12h11M9 17.5h11"/>'.$dot(4.8, 6.5).$dot(4.8, 12).$dot(4.8, 17.5),
        // A row menu's Select (row_menu_v2): the desktop's (Lucide "list-checks").
        'list-checks' => '<path d="m3 17 2 2 4-4M3 7l2 2 4-4M13 6h8M13 12h8M13 18h8"/>',
        'table' => '<rect x="3.5" y="4.5" width="17" height="15" rx="2"/><path d="M3.5 9.5h17M3.5 14.5h17M9.5 9.5v10"/>',
        'columns' => '<rect x="3.5" y="4.5" width="17" height="15" rx="2"/><path d="M9.2 4.5v15M14.8 4.5v15"/>',
        // All projects (the apps' AllProjectsIcon) and a list's sort (Sort projects).
        'grid' => '<rect x="4" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1.5"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1.5"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.5"/>',
        'sort' => '<path d="m3.5 8.5 3.5-3.5 3.5 3.5M7 5v14M20.5 15.5 17 19l-3.5-3.5M17 19V5"/>',
        'group' => '<path d="M4 5.5h16M4 12.5h16"/><path d="M7 8.5h10M7 15.5h10M7 18.5h7"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'record' => '<circle cx="12" cy="12" r="8"/>'.$dot(12, 12, 4),
        'activity' => '<path d="M3.5 12h3.8l2.4-6.5 4.6 13 2.4-6.5h3.8"/>',
        'copy' => '<rect x="8.5" y="8.5" width="12" height="12" rx="2"/><path d="M15.5 8.5V5.5a2 2 0 0 0-2-2h-8a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h3"/>',
        // A label (the desktop's tag) and Rename (its pencil), for the right-click menus (UX-22).
        'label' => '<path d="M3.5 5.5a2 2 0 0 1 2-2h5.2a2 2 0 0 1 1.4.6l8.3 8.3a2 2 0 0 1 0 2.8l-5.2 5.2a2 2 0 0 1-2.8 0l-8.3-8.3a2 2 0 0 1-.6-1.4z"/>'.$dot(8, 8),
        'rename' => '<path d="M14.5 5.5 18.5 9.5M4 20l1-4.5L16 4.5a2.1 2.1 0 0 1 3 3L8 18.5z"/>',
        // The profile's camera badge: Add or Change photo (UX-18).
        'camera' => '<path d="M3.5 8.5a2 2 0 0 1 2-2h2.2l1.5-2.2h5.6l1.5 2.2h2.2a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2z"/><circle cx="12" cy="12.8" r="3.6"/>',
    ];
    // W-234: right to left the help "?" (Urdu ؟) and Ask's bubble (D-231) read mirrored too, as on the desktop and the
    // phone, and so does a chat bubble where it is an action ([mirror]: Send to WhatsApp…). As a recording's source it is
    // the app's own mark, which never mirrors (D4 §7, W-235). Added only right to left, so English draws them as before.
    $directional = in_array($name, ['chevron-end', 'chevron-start'], true)
        || (in_array($name, ['help', 'ask'], true) || ($name === 'chat' && $mirror)) && \App\Filament\Support\ConsoleV2::rtl();
@endphp
<svg {{ $attributes->class(['v2-icon', 'v2-icon-flip' => $directional]) }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75"
    stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">{!! $glyphs[$name] ?? $glyphs['dots'] !!}</svg>
