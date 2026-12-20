<?php
declare(strict_types=1);
namespace WISECP\Modules\Servers\WhiteLabelServices;
defined('CORE_FOLDER') or exit;

/** A display identifier carries no authority. CloudPool still checks live membership for every operation. */
final class GuestReferences
{
    private readonly string $key;
    public function __construct(private Store $store,int $local,string $service)
    {
        ToolContext::check($local>0 && preg_match('/^[1-9][0-9]*$/D',$service)===1);
        $this->key='guest.refs.'.$local.'.'.$service;
    }

    /** Only a verified complete pool inventory may issue aliases. Keep removed guests out of the map. */
    public function listing(array $rows): array
    {
        return $this->store->locked($this->key,function() use ($rows) {
            $before=$this->store->get($this->key,[]);
            $after=[];
            foreach ($rows as $i=>$row) {
                $id=(string)($row['id']??'');
                ToolContext::check($id!=='' && !isset($after[$id]));
                $ref=$before[$id]??'g'.bin2hex(random_bytes(16));
                $rows[$i]['id']=$after[$id]=$ref;
            }
            if ($after!==$before) $this->store->put($this->key,$after);
            return $rows;
        });
    }

    public function internal(string $ref): string
    {
        ToolContext::check(preg_match('/^g[a-f0-9]{32}$/D',$ref)===1);
        $id=array_search($ref,$this->store->get($this->key,[]),true);
        ToolContext::check($id!==false);
        return (string)$id;
    }

    public function visible(string $id): string
    {
        $ref=$this->store->get($this->key,[])[$id]??null;
        ToolContext::check(is_string($ref) && preg_match('/^g[a-f0-9]{32}$/D',$ref)===1);
        return $ref;
    }
}
