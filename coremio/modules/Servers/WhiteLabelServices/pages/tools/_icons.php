<?php
defined('CORE_FOLDER') or exit;
$icon=static function(string $key): string {
    $shape=match ($key) {
        'success'=>'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0M8 12l3 3 5-6',
        'info'=>'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0M12 11v5M12 7v.5',
        'warning','danger'=>'M12 3L2 20h20L12 3zM12 9v4M12 16v.5',
        'scale'=>'M3 7V3h4M17 3h4v4M21 17v4h-4M7 21H3v-4M7 8h10v8H7z',
        'fullscreen'=>'M3 9V3h6M15 3h6v6M21 15v6h-6M9 21H3v-6',
        'keyboard'=>'M2 5h20v14H2zM6 9h.5M10 9h.5M14 9h.5M18 9h.5M6 12h.5M10 12h.5M14 12h.5M18 12h.5M8 15h8',
        'dashboard'=>'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z',
        'graphs','bandwidth-usage'=>'M3 3v18h18M6 16l4-6 4 3 6-8',
        'start-server'=>'M7 4v16l13-8z',
        'stop-server'=>'M12 2v10M6 5a9 9 0 1 0 12 0',
        'poweroff-server'=>'M5 5h14v14H5z',
        'restart-server','refresh'=>'M3 4v6h6M21 20v-6h-6M4 10a8 8 0 0 1 15-3M20 14a8 8 0 0 1-15 3',
        'reset-server'=>'M14 2L4 14h7l-1 8 10-13h-7z',
        'reinstall-os','os'=>'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0M15 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0M6 10l3-4M15 18l3-4',
        'vnc-console'=>'M4 5l7 7-7 7M13 19h8',
        'hostname-change'=>'M4 15L16 3l5 5L9 20l-6 1zM13 6l5 5',
        'firewall-rules'=>'M12 2l8 3v6q0 7-8 11-8-4-8-11V5zM8 12l3 3 5-6',
        'snapshots'=>'M3 7h4l2-3h6l2 3h4v13H3zM16 13a4 4 0 1 1-8 0 4 4 0 1 1 8 0',
        'server-backups'=>'M3 4h18v5H3zM5 9v11h14V9M10 13h4',
        'backup-schedules'=>'M4 5h16v16H4zM4 10h16M8 3v4M16 3v4M8 14h1M12 14h1M16 14h1M8 17h1M12 17h1',
        'location'=>'M19 10q0 5-7 12-7-7-7-12a7 7 0 1 1 14 0M14 10a2 2 0 1 1-4 0 2 2 0 1 1 4 0',
        'activity-log'=>'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0M12 7v5l4 2',
        'reset-password'=>'M3 10h18v11H3zM7 10V7a5 5 0 0 1 10 0v3M12 14v3',
        'chevron'=>'M6 9l6 6 6-6',
        'menu'=>'M4 6h16M4 12h16M4 18h16',
        'theme'=>'M21 13a9 9 0 1 1-10-10 8 8 0 0 0 10 10z',
        'copy'=>'M8 8h12v13H8zM4 16V3h12',
        'cpu'=>'M5 5h14v14H5zM9 9h6v6H9zM9 2v3M15 2v3M9 19v3M15 19v3M2 9h3M2 15h3M19 9h3M19 15h3',
        'ram'=>'M2 6h20v11H2zM5 17v2M9 17v2M15 17v2M19 17v2M6 10v3M10 10v3M14 10v3M18 10v3',
        'disks','disk'=>'M3 14l3-9h12l3 9v5H3zM3 14h18M16 16.5h1',
        'network-config'=>'M9 3h6v5H9zM3 16h6v5H3zM15 16h6v5h-6zM12 8v4M6 16v-4h12v4',
        default=>'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0M3 12h18M12 3q-8 9 0 18 8-9 0-18',
    };
    return '<svg class="wls-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'.$shape.'"/></svg>';
};
