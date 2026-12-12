<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/accounts.php';
require_once __DIR__.'/telegram-support.php';
require_once __DIR__.'/telegram-replies.php';
while(true){
    try{
        $db=portalDb();
        if((int)$db->query("SELECT GET_LOCK('vipv-support-telegram-worker',0)")->fetchColumn()!==1){sleep(5);continue;}
        try{$worked=vipvTelegramDeliver($db);try{vipvTelegramReceive($db);}catch(Throwable $e){error_log('vipv Telegram reply processing unavailable');}}
        finally{$db->query("SELECT RELEASE_LOCK('vipv-support-telegram-worker')");}
        sleep($worked?1:3);
    }catch(Throwable $e){error_log('vipv Telegram worker: '.get_class($e));sleep(10);exit(1);}
}
