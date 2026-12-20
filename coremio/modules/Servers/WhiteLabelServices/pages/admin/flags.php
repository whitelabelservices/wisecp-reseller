<?php
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
// Same location marks as the WHMCS reseller catalog.
$flag=static function ($code, $size = 'sm') {
    $c = strtolower(trim((string) $code));
    $cls = 'wls-flag-svg ' . ($size === 'lg' ? 'wls-flag-lg' : ($size === 'xs' ? 'wls-flag-xs' : 'wls-flag-sm'));
    if ($c === 'tr') {
        return '<svg class="' . $cls . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 36 24" aria-label="TR" role="img">'
            . '<rect width="36" height="24" fill="#E30A17"/>'
            . '<circle cx="14.2" cy="12" r="6" fill="#FFFFFF"/>'
            . '<circle cx="15.8" cy="12" r="4.8" fill="#E30A17"/>'
            . '<polygon fill="#FFFFFF" points="19.6,12 21.39,11.41 21.4,9.53 22.51,11.05 24.3,10.47 23.2,12 24.3,13.53 22.51,12.95 21.4,14.47 21.39,12.59"/>'
            . '</svg>';
    }
    if ($c === 'de') {
        return '<svg class="' . $cls . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 36 24" aria-label="DE" role="img">'
            . '<rect width="36" height="8" y="0" fill="#111111"/>'
            . '<rect width="36" height="8" y="8" fill="#DD0000"/>'
            . '<rect width="36" height="8" y="16" fill="#FFCE00"/>'
            . '</svg>';
    }
    if ($c === 'us') {
        return '<svg class="' . $cls . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 36 24" aria-label="US" role="img">'
            . '<rect width="36" height="24" fill="#FFFFFF"/>'
            . '<rect width="36" height="1.85" y="0" fill="#B22234"/>'
            . '<rect width="36" height="1.85" y="3.69" fill="#B22234"/>'
            . '<rect width="36" height="1.85" y="7.38" fill="#B22234"/>'
            . '<rect width="36" height="1.85" y="11.08" fill="#B22234"/>'
            . '<rect width="36" height="1.85" y="14.77" fill="#B22234"/>'
            . '<rect width="36" height="1.85" y="18.46" fill="#B22234"/>'
            . '<rect width="36" height="1.85" y="22.15" fill="#B22234"/>'
            . '<rect width="15.5" height="12.92" fill="#3C3B6E"/>'
            . '<g fill="#FFFFFF">'
            . '<circle cx="2.6" cy="2.6" r="0.85"/><circle cx="6.1" cy="2.6" r="0.85"/><circle cx="9.6" cy="2.6" r="0.85"/><circle cx="13.0" cy="2.6" r="0.85"/>'
            . '<circle cx="4.35" cy="5.1" r="0.85"/><circle cx="7.85" cy="5.1" r="0.85"/><circle cx="11.35" cy="5.1" r="0.85"/>'
            . '<circle cx="2.6" cy="7.6" r="0.85"/><circle cx="6.1" cy="7.6" r="0.85"/><circle cx="9.6" cy="7.6" r="0.85"/><circle cx="13.0" cy="7.6" r="0.85"/>'
            . '<circle cx="4.35" cy="10.1" r="0.85"/><circle cx="7.85" cy="10.1" r="0.85"/><circle cx="11.35" cy="10.1" r="0.85"/>'
            . '</g></svg>';
    }
    return '<svg class="' . $cls . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 36 24" aria-label="Global" role="img">'
        . '<rect width="36" height="24" fill="#4F46E5"/>'
        . '<circle cx="18" cy="12" r="7.5" fill="none" stroke="#FFFFFF" stroke-width="1.4" opacity="0.95"/>'
        . '<ellipse cx="18" cy="12" rx="3.8" ry="7.5" fill="none" stroke="#FFFFFF" stroke-width="1.2" opacity="0.9"/>'
        . '<line x1="10.8" y1="9.5" x2="25.2" y2="9.5" stroke="#FFFFFF" stroke-width="1.15" opacity="0.9"/>'
        . '<line x1="10.8" y1="14.5" x2="25.2" y2="14.5" stroke="#FFFFFF" stroke-width="1.15" opacity="0.9"/>'
        . '</svg>';
};
