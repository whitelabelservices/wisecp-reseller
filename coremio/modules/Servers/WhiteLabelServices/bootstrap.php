<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;
spl_autoload_register(static function (string $class): void {
    $prefix=__NAMESPACE__.'\\';
    if (!str_starts_with($class,$prefix)) return;
    $name=substr($class,strlen($prefix));
    if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D',$name)) return;
    $file=__DIR__.'/src/'.$name.'.php';
    if (is_file($file)) require_once $file;
});
