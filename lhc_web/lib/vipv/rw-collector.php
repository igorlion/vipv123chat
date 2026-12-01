<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/accounts.php';
require_once __DIR__.'/remnawave.php';
require_once __DIR__.'/rw-history.php';
require_once __DIR__.'/rw-events.php';
while(true){
    $start=microtime(true);
    try{
        $db=portalDb();
        // Wait until the administrator has initialized panel settings.
        $panels=$db->query('SELECT * FROM vipv_rw_panels ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        vipvHistorySchema($db);
        vipvEventsSchema($db);
        foreach($panels as $p){
            $id=(int)$p['id'];$inventory=null;$nodes=null;$apiOk=false;$enabled=!empty($p['metrics_secret']);
            try{$raw=vipvPanelGet($p,'/api/nodes');$inventory=array_is_list($raw)?$raw:($raw['nodes']??null);$apiOk=is_array($inventory)&&array_is_list($inventory);if(!$apiOk)$inventory=null;}catch(Throwable $e){}
            if($enabled)try{
                $nodes=vipvMetricsGet($p);$now=time();
                $payload=json_encode($nodes,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
                $db->beginTransaction();
                try{
                    vipvHistoryStore($db,$id,$nodes,$now);
                    $db->prepare("INSERT INTO vipv_rw_snapshots(panel_id,sampled_at,attempted_at,payload,error_text) VALUES (?,?,?,?,'') ON DUPLICATE KEY UPDATE sampled_at=VALUES(sampled_at),attempted_at=VALUES(attempted_at),payload=VALUES(payload),error_text=''")->execute([$id,$now,$now,$payload]);
                    $db->commit();
                }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
            }catch(Throwable $e){
                $nodes=null;
                $error=$e instanceof DomainException?$e->getMessage():'Ошибка сборщика метрик.';
                $db->prepare("INSERT INTO vipv_rw_snapshots(panel_id,sampled_at,attempted_at,payload,error_text) VALUES (?,0,?,'{}',?) ON DUPLICATE KEY UPDATE attempted_at=VALUES(attempted_at),error_text=VALUES(error_text)")->execute([$id,time(),$error]);
            }
            vipvEventCycle($db,$p,$nodes,$inventory,$apiOk,$enabled,time());
            $db->exec('INSERT INTO vipv_rw_collector_health(id,heartbeat) VALUES (1,'.time().') ON DUPLICATE KEY UPDATE heartbeat=VALUES(heartbeat)');
        }
        $db->exec('INSERT INTO vipv_rw_collector_health(id,heartbeat) VALUES (1,'.time().') ON DUPLICATE KEY UPDATE heartbeat=VALUES(heartbeat)');
        $db->prepare('DELETE FROM vipv_rw_events WHERE ended_at IS NOT NULL AND ended_at<? LIMIT 5000')->execute([time()-2592000]);
        $db->prepare('DELETE FROM vipv_rw_history WHERE sampled_at<? LIMIT 5000')->execute([time()-604800]);
    }catch(Throwable $e){error_log('vipv metrics collector: '.get_class($e));exit(1);}
    sleep(max(1,30-(int)(microtime(true)-$start)));
}
