<?php
defined('CORE_FOLDER') or exit;
echo implode('',Hook::run('ui:client.service_dashboard.before',$module,$cards,$tools));
require __DIR__.'/_panel.php';
echo implode('',Hook::run('ui:client.service_dashboard.after',$module,$cards,$tools));
