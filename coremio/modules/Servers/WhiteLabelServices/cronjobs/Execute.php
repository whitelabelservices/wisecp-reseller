<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices\CronJobs;
use WISECP\CronJobs\CronJobHandler;
use WISECP\Modules\Servers\WhiteLabelServices\{ApiClient,Automation};
defined('CORE_FOLDER') or exit;
final class Execute implements CronJobHandler
{
    public const TYPE='module.wls.execute';
    public function handle(array $payload,array $job): bool|array
    {
        $api=ApiClient::fromId((int)($payload['server']??0));
        return ['success'=>true,'result'=>(new Automation($api))->tick()];
    }
}
