<?php if (in_array($Result['body_class']??'', ['vipv-inbox-page','vipv-accounts-page','vipv-profile-page','vipv-settings-page','vipv-infrastructure-page','vipv-operators-page'],true)):
$vipvAccounts=$Result['body_class']==='vipv-accounts-page';
$vipvProfile=$Result['body_class']==='vipv-profile-page';
$vipvSettings=$Result['body_class']==='vipv-settings-page';
$vipvInfra=$Result['body_class']==='vipv-infrastructure-page';
$vipvOperators=$Result['body_class']==='vipv-operators-page';
$vipvTitle=$vipvOperators?'Операторы':($vipvInfra?'Инфраструктура':($vipvSettings?'Настройки':($vipvProfile?'Мой аккаунт':($vipvAccounts?'Клиенты':'Обращения клиентов'))));
$vipvUser=erLhcoreClassUser::instance();
$vipvBuild=trim((string)@file_get_contents('/var/www/html/settings/.vipv-build'));
if(!preg_match('/^[0-9a-f]{7,40}$/D',$vipvBuild))$vipvBuild='не определена';
$vipvUrl=[erLhcoreClassDesign::class,'baseurl'];
$vipvEsc=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
if((int)$vipvUser->getUserData(true)->force_logout===1){$vipvUser->logout();erLhcoreClassModule::redirect('user/login');exit;}
?><!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title><?=$vipvEsc($vipvTitle)?> · vipv123chat</title>
<script>(function(){const m=matchMedia('(prefers-color-scheme: dark)');let v='auto';try{v=localStorage.getItem('vipv-admin-theme')||'auto'}catch(e){}function apply(){document.documentElement.dataset.theme=v==='auto'?(m.matches?'dark':'light'):v;document.querySelectorAll('[data-mode]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.mode===v)))}window.vipMode=function(x){v=x;try{localStorage.setItem('vipv-admin-theme',v)}catch(e){}apply()};m.addEventListener('change',apply);document.addEventListener('DOMContentLoaded',apply);apply()})();</script>
<style>
:root{color-scheme:light;--vipv-bg:#f4f6fa;--vipv-surface:#fff;--vipv-line:#e3e8f1;--vipv-selected:#e4edff;--vipv-accent:#1765ed;--vipv-muted:#65738a;--ink:#182236;--incoming:#edf0f5;--sidebar:#f3f6fd;--bs-border-color:var(--vipv-line);font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",system-ui,sans-serif}
:root[data-theme=dark]{color-scheme:dark;--vipv-bg:#182334;--vipv-surface:#202d40;--vipv-line:#35455c;--vipv-selected:#304c78;--vipv-accent:#8eb8ff;--vipv-muted:#aab9ce;--ink:#edf3ff;--incoming:#2b3b50;--sidebar:#192536}
*{box-sizing:border-box}body{margin:0;color:var(--ink);background:var(--vipv-surface)}a{color:inherit;text-decoration:none}button,input,textarea{font:inherit;color:inherit}button,a,label{touch-action:manipulation}button{cursor:pointer}button:disabled{opacity:.45;cursor:default}button:focus-visible,a:focus-visible,input:focus-visible,textarea:focus-visible{outline:2px solid var(--vipv-accent);outline-offset:2px}
.vip-shell{display:grid;grid-template-columns:238px minmax(0,1fr);height:100dvh;overflow:hidden}.vip-rail{display:flex;flex-direction:column;gap:24px;padding:24px 14px;background:var(--sidebar);border-right:1px solid var(--vipv-line);overflow:auto}.vip-brand{display:flex;align-items:center;gap:10px;font-size:21px;font-weight:750;letter-spacing:-.8px;padding:0 8px}.vip-logo{display:grid;place-items:center;width:37px;height:37px;border-radius:14px;background:#1765ed;color:white;font-size:17px;letter-spacing:1px}.vip-group{color:var(--vipv-muted);font-size:11px;font-weight:700;letter-spacing:.7px;padding:12px 12px 6px}.vip-nav{display:flex;align-items:center;gap:12px;padding:12px;border-radius:11px;font-weight:550;margin:3px 0}.vip-nav svg{width:20px;height:20px;flex:none}.vip-nav.active,.vip-nav:hover{background:var(--vipv-selected);color:var(--vipv-accent)}.vip-main{display:flex;flex-direction:column;min-width:0;min-height:0;overflow:hidden}.vip-header{min-height:70px;border-bottom:1px solid var(--vipv-line);display:flex;gap:14px;align-items:center;padding:12px 22px;flex:none}.vip-header h1{margin:0 auto 0 0;font-size:24px;letter-spacing:-.8px;line-height:1.2}.vip-modes{display:flex;padding:3px;background:var(--vipv-bg);border:1px solid var(--vipv-line);border-radius:11px}.vip-modes button{border:0;background:transparent;padding:7px 10px;border-radius:8px;font-size:13px;white-space:nowrap}.vip-modes button[aria-pressed=true]{background:var(--vipv-selected);color:var(--vipv-accent);font-weight:650}.vip-profile{display:flex;align-items:center;gap:8px;position:relative}.vip-profile summary{cursor:pointer;list-style:none;font-weight:600}.vip-profile div{position:absolute;right:0;top:38px;z-index:10;background:var(--vipv-surface);border:1px solid var(--vipv-line);border-radius:12px;padding:8px;min-width:200px;box-shadow:0 10px 30px #0002}.vip-profile a{display:block;padding:8px}.vip-content{display:flex;flex-direction:column;min-height:0;flex:1;overflow:hidden}.vip-content .vipv-toolbar{padding:8px 18px;margin:0!important;border-bottom:1px solid var(--vipv-line);justify-content:flex-end;min-height:44px}.vip-content .vipv-toolbar h1{display:none}.vip-content .vipv-inbox{flex:1;height:auto;min-height:0;border:0;border-radius:0;box-shadow:none;grid-template-columns:minmax(240px,30%) minmax(0,1fr)}.vip-content .vipv-history{padding:20px 28px;gap:8px}.vip-content .vipv-msg{background:var(--incoming);padding:9px 14px;line-height:1.45;font-size:15px;max-width:min(80%,760px)}.vip-content .vipv-msg.op{background:var(--vipv-selected)}.vip-content .vipv-msg small{font-size:11px;color:var(--vipv-muted);margin-top:2px}.vip-content .vipv-client{margin:3px 10px;padding:12px;min-height:72px}.vip-content .vipv-client-info strong{font-size:15px}.vip-content .vipv-thread>header{min-height:72px}.vip-content .vipv-history img{max-height:280px}.vip-content #vipv-composer{flex:none}.vip-content #vipv-reply-text{min-height:46px;max-height:100px}
.d-flex{display:flex}.flex-wrap{flex-wrap:wrap}.align-items-center{align-items:center}.align-items-end{align-items:flex-end}.justify-content-between{justify-content:space-between}.gap-1{gap:4px}.gap-2{gap:8px}.me-auto{margin-right:auto}.me-2{margin-right:8px}.p-2{padding:8px}.p-3{padding:16px}.p-4{padding:24px}.mt-1{margin-top:4px}.mb-0{margin-bottom:0}.small,small{font-size:12px}.text-muted{color:var(--vipv-muted)}.border-bottom{border-bottom:1px solid var(--vipv-line)}.border-top{border-top:1px solid var(--vipv-line)}.btn{display:inline-flex;align-items:center;justify-content:center;border:1px solid var(--vipv-line);border-radius:9px;background:var(--vipv-surface);padding:8px 12px;font-size:13px;white-space:nowrap}.btn-primary{background:#1765ed;color:white;border-color:#1765ed}.btn[aria-pressed=true]{background:var(--vipv-selected);color:var(--vipv-accent)}.form-control{width:100%;min-width:0;border:1px solid var(--vipv-line);border-radius:10px;background:var(--vipv-bg);padding:10px 12px}.badge{background:#1765ed;color:white;border-radius:99px;padding:2px 7px;font-size:12px}.alert{padding:10px 16px;color:#b91c1c}.vip-mobile{display:none}
@media(max-width:767px){.vip-shell{display:flex;flex-direction:column}.vip-rail{display:none}.vip-main{flex:1}.vip-header{padding:10px;gap:8px;flex-wrap:wrap;min-height:56px}.vip-header h1{font-size:18px}.vip-modes button{padding:5px;font-size:11px}.vip-mobile{display:block;font-size:12px}.vip-profile{font-size:12px}.vip-content .vipv-toolbar{padding:6px;gap:4px}.vip-content .vipv-toolbar .btn{padding:6px;font-size:11px}.vip-content .vipv-history{padding:12px}.vip-content .vipv-msg{max-width:90%}.vip-content .vipv-inbox{height:auto;min-height:0}.vip-content #vipv-composer{padding-bottom:max(10px,env(safe-area-inset-bottom))!important}}

.vip-accounts{overflow:auto;background:var(--vipv-bg);display:block;padding:28px}
.vip-accounts .vipv-page-title{display:none}
.vip-accounts .account-intro{margin:0 0 22px;color:var(--vipv-muted)}
.vip-accounts .card,.vip-accounts .table-responsive{background:var(--vipv-surface);border:1px solid var(--vipv-line);border-radius:16px;padding:22px;margin-bottom:20px}
.vip-accounts h2{font-size:18px;margin:0 0 16px;letter-spacing:-.4px}
.vip-accounts .row{display:grid;grid-template-columns:minmax(140px,1fr) minmax(260px,2fr) auto;gap:14px;align-items:end}
.vip-accounts label{display:block;font-size:13px;font-weight:600;margin-bottom:6px}
.vip-accounts .input-group{display:flex;gap:6px;align-items:center}
.vip-accounts .input-group input{flex:1;width:0}
.vip-accounts .btn{min-height:40px}
.vip-accounts .table-responsive{overflow:auto;padding:0}
.vip-accounts table{width:100%;border-collapse:collapse;text-align:left}
.vip-accounts th,.vip-accounts td{padding:15px 18px;border-bottom:1px solid var(--vipv-line);vertical-align:middle}
.vip-accounts th{font-size:12px;color:var(--vipv-muted);font-weight:650;background:var(--vipv-bg)}
.vip-accounts tr:last-child td{border-bottom:0}
.vip-accounts .account-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.vip-accounts details summary{cursor:pointer;list-style:none}
.vip-accounts details[open]{flex:1 1 100%}
.vip-accounts details form{margin-top:10px}
.vip-accounts .account-reset{display:flex;flex-wrap:wrap;gap:8px}
.vip-accounts .account-reset input{flex:1 1 140px;width:auto}
.vip-accounts .account-person{display:flex;align-items:center;gap:10px;font-weight:650}
.vip-accounts .account-avatar{display:grid;place-items:center;width:36px;height:36px;border-radius:50%;background:var(--vipv-selected);color:var(--vipv-accent)}
.vip-accounts .account-status{display:inline-flex;align-items:center;gap:6px;white-space:nowrap;font-size:13px}
.vip-accounts .account-status:before{content:"";width:8px;height:8px;border-radius:50%;background:#159b62}
.vip-accounts .account-status.blocked:before{background:#dc6470}
.vip-accounts .account-status.locked:before{background:#d99b36}
.vip-accounts .btn-outline-danger{color:#d95d68}.vip-accounts .btn-outline-success{color:#159b62}
.vip-accounts .alert-success{color:#159b62}.vip-accounts .mb-3{margin-bottom:18px}.vip-accounts .mb-2{margin-bottom:10px}.vip-accounts .gap-3{gap:16px}
.vip-accounts .account-search{display:flex;align-items:center;gap:12px;margin-bottom:16px}.vip-accounts .account-search form{flex:1;max-width:460px}.vip-accounts .account-search span{margin-left:auto;color:var(--vipv-muted);font-size:13px}
@media(max-width:900px){.vip-accounts{padding:14px}.vip-accounts .row{grid-template-columns:1fr}.vip-accounts .input-group{flex-wrap:wrap}.vip-accounts .input-group input{flex-basis:100%}.vip-accounts .card{padding:16px}.vip-accounts table{min-width:560px}}
.vip-head-button{display:grid;place-items:center;width:36px;height:36px;flex:none;background:transparent;border:1px solid var(--vipv-line);border-radius:9px}.vip-head-actions{display:flex;align-items:center;gap:6px}.vip-head-actions .btn{width:36px;height:36px;padding:0;display:grid;place-items:center}.vip-head-actions svg{width:19px;height:19px}.vip-head-actions .btn[aria-pressed=true]{color:var(--vipv-accent);background:var(--vipv-selected)}.vip-head-actions .btn[data-pending=true]{border-color:#d99b36}.vip-head-actions #vipv-sync-status{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}.vip-head-actions #vipv-refresh[data-error=true]{color:#e77e86}.vip-shell.rail-collapsed{grid-template-columns:68px minmax(0,1fr)}.vip-shell.rail-collapsed .vip-rail{padding:24px 9px}.vip-shell.rail-collapsed .vip-brand{font-size:0;padding:0;justify-content:center}.vip-shell.rail-collapsed .vip-group{font-size:0;padding:7px 0;border-top:1px solid var(--vipv-line);margin-top:12px}.vip-shell.rail-collapsed .vip-nav{font-size:0;gap:0;justify-content:center;padding:12px 0}.vip-shell.rail-collapsed .vip-nav svg{width:22px;height:22px}
@media(max-width:767px){.vip-shell.rail-collapsed{display:flex}.vip-shell.mobile-rail-open .vip-rail{display:flex;position:fixed;z-index:20;inset:0 auto 0 0;width:min(238px,85vw);box-shadow:0 0 0 100vmax #0006}.vip-shell.mobile-rail-open .vip-header #vip-rail-toggle{position:fixed;left:190px;top:12px;z-index:21;background:var(--vipv-surface)}.vip-header h1{flex:1}.vip-head-actions .btn{width:32px;height:32px}}

.vip-controls{display:contents}.vip-controls>summary{display:none}.vip-controls-body{display:contents}
@media(max-width:767px){.vip-controls{display:block;position:relative}.vip-controls>summary{display:block;list-style:none;font-size:26px;cursor:pointer;padding:0 10px}.vip-controls>summary::-webkit-details-marker{display:none}.vip-controls-body{display:flex;flex-direction:column;align-items:stretch;gap:10px;position:absolute;right:0;top:100%;z-index:25;width:235px;padding:12px;background:var(--vipv-surface);border:1px solid var(--vipv-line);border-radius:12px;box-shadow:0 8px 24px #0003}.vip-controls:not([open]) .vip-controls-body{display:none}.vip-controls .vip-profile div{position:static;box-shadow:none}.vip-header{flex-wrap:nowrap;min-height:52px;padding:6px 10px}.vip-header h1{font-size:17px}.vip-content:has(#vipv-inbox) .vipv-toolbar{display:none!important}.vip-main:has(#vipv-inbox.mobile-thread)>.vip-header{display:none}.vip-content .vipv-inbox{min-height:0}}
@media(min-width:768px){
.vip-header{min-height:58px;padding:8px 16px;gap:10px;flex-wrap:nowrap}
.vip-header h1{font-size:21px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;min-width:0}
.vip-controls{display:flex;align-items:center;min-width:0;flex:none}
.vip-controls>.vip-controls-body,.vip-controls:not([open])>.vip-controls-body{display:flex;align-items:center;gap:10px;flex-wrap:nowrap}
.vip-profile{white-space:nowrap}.vip-modes button{padding:5px 7px}.vip-head-actions .btn{width:31px;height:31px}
}
@media(min-width:768px) and (max-width:1100px){.vip-header{gap:6px;padding:7px 10px}.vip-controls>.vip-controls-body{gap:6px}.vip-header h1{font-size:17px}.vip-modes button{padding:5px;font-size:11px}#vip-infra-label{display:none}}

.vip-build{display:block;margin-top:auto;padding:8px 10px;color:var(--vipv-muted);font-size:10px;font-weight:400;overflow-wrap:anywhere}.vip-shell.rail-collapsed .vip-build{font-size:8px;padding:4px;text-align:center}
@media(max-width:767px){.vip-header{flex-wrap:nowrap;gap:9px;padding:10px 12px}.vip-header h1{font-size:17px;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;flex:1}.vip-controls{flex:none}.vip-controls:not([open])>.vip-controls-body{display:none!important}.vip-controls[open]>.vip-controls-body{max-width:calc(100vw - 24px)}.vip-controls>summary{min-width:40px;min-height:40px;display:grid;place-items:center}.vip-head-button{flex:none}}
.vip-controls-toggle{display:none}
@media(max-width:767px){.vip-controls{display:block;position:relative}.vip-controls-toggle{display:grid;place-items:center;width:40px;height:40px;border:0;border-radius:9px;background:transparent;color:inherit;font-size:26px;line-height:1;padding:0}.vip-controls-toggle[aria-expanded=true]{background:var(--vipv-selected)}.vip-controls>.vip-controls-body{display:none!important}.vip-controls.is-open>.vip-controls-body{display:flex!important;flex-direction:column;align-items:stretch;position:absolute;right:0;top:100%;width:235px;max-width:calc(100vw - 24px);z-index:25}}
</style></head><body><div class="vip-shell"><aside class="vip-rail" id="vip-rail"><a class="vip-brand" href="<?=$vipvEsc($vipvUrl('chat/portalinbox'))?>"><span class="vip-logo">•••</span>vipv123chat</a><nav><div class="vip-group">РАБОЧЕЕ ПРОСТРАНСТВО</div><a class="vip-nav <?=!$vipvAccounts&&!$vipvProfile&&!$vipvSettings&&!$vipvInfra&&!$vipvOperators?'active':''?>" href="<?=$vipvEsc($vipvUrl('chat/portalinbox'))?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M21 11a8 8 0 0 1-8 8H8l-5 3 1-6a8 8 0 1 1 17-5Z"/></svg>Обращения</a>
<?php if((int)$vipvUser->getUserID()===1&&$vipvUser->hasAccessTo('lhuser','createuser')&&$vipvUser->hasAccessTo('lhuser','edituser')):?><a class="vip-nav <?=$vipvAccounts?'active':''?>" href="<?=$vipvEsc($vipvUrl('user/portalaccounts'))?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="7" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg>Клиенты</a><?php endif;?>
<?php if((int)$vipvUser->getUserID()===1&&$vipvUser->hasAccessTo('lhuser','createuser')&&$vipvUser->hasAccessTo('lhuser','edituser')&&$vipvUser->hasAccessTo('lhuser','editusergroupall')):?><a class="vip-nav <?=$vipvOperators?'active':''?>" href="<?=$vipvEsc($vipvUrl('user/portaloperators'))?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="9" cy="7" r="3"/><path d="M2 21v-3a7 7 0 0 1 14 0v3M16 4a3 3 0 0 1 0 6M18 14a5 5 0 0 1 4 5v2"/></svg>Операторы</a><?php endif;?>
<div class="vip-group">ИНСТРУМЕНТЫ</div><?php if((int)$vipvUser->getUserID()===1&&$vipvUser->hasAccessTo('lhuser','selfedit')):?><a class="vip-nav <?=$vipvInfra?'active':''?>" href="<?=$vipvEsc($vipvUrl('user/portalinfrastructure'))?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="3" y="3" width="18" height="8" rx="2"/><rect x="3" y="13" width="18" height="8" rx="2"/><path d="M7 7h2m-2 10h2"/></svg>Инфраструктура</a><a class="vip-nav <?=$vipvSettings?'active':''?>" href="<?=$vipvEsc($vipvUrl('user/portalsettings'))?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="12" r="3"/><path d="M12 2v4m0 12v4M2 12h4m12 0h4M5 5l3 3m8 8 3 3M5 19l3-3m8-8 3-3"/></svg>Настройки</a><?php endif;?><a class="vip-nav" href="/portal.php" target="_blank" rel="noopener"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M14 3h7v7m0-7L10 14M10 3H3v18h18v-7"/></svg>Клиентский чат</a><?php if((int)$vipvUser->getUserID()===1):?><a class="vip-nav" href="<?=$vipvEsc($vipvUrl('/'))?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><path d="m12 3 10 5-10 5L2 8Zm-10 9 10 5 10-5M2 16l10 5 10-5"/></svg>Расширенный режим</a><?php endif;?></nav><small class="vip-build">Сборка <?=$vipvEsc($vipvBuild)?></small></aside><main class="vip-main"><header class="vip-header"><button type="button" id="vip-rail-toggle" class="vip-head-button" aria-label="Свернуть меню" aria-controls="vip-rail" aria-expanded="true" title="Свернуть меню"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" width="20" height="20"><rect x="3" y="4" width="18" height="16" rx="3"/><path d="M9 4v16"/></svg></button><h1><?=$vipvEsc($vipvTitle)?></h1><div class="vip-controls"><button type="button" class="vip-controls-toggle" aria-label="Настройки" aria-expanded="false" aria-controls="vip-controls-panel">⋮</button><div class="vip-controls-body" id="vip-controls-panel"><div class="vip-modes" aria-label="Тема"><button data-mode="auto" onclick="vipMode('auto')">Авто</button><button data-mode="light" onclick="vipMode('light')">Светлая</button><button data-mode="dark" onclick="vipMode('dark')">Тёмная</button></div><?php if(!$vipvAccounts&&!$vipvProfile&&!$vipvSettings&&!$vipvInfra&&!$vipvOperators):?><div id="vip-head-actions" class="vip-head-actions"></div><?php endif;?><?php if((int)$vipvUser->getUserID()===1&&$vipvUser->hasAccessTo('lhuser','selfedit')):?><a id="vip-infra-health" href="<?=$vipvEsc($vipvUrl('user/portalinfrastructure'))?>#infra-events" data-url="<?=$vipvEsc($vipvUrl('user/portalinfrastructure'))?>" title="Состояние мониторинга" aria-label="Состояние мониторинга" style="display:inline-flex;align-items:center;gap:6px;white-space:nowrap;font-size:12px;color:inherit;text-decoration:none"><span id="vip-infra-dot" style="width:9px;height:9px;border-radius:50%;background:#94a3b8;flex:none"></span><span id="vip-infra-label">Мониторинг</span></a><?php endif;?><details class="vip-profile"><summary><?=$vipvEsc($vipvUser->getUserData(true)->username)?> ▾</summary><div><a href="<?=$vipvEsc($vipvUrl('user/portalprofile'))?>">Мой профиль</a><a href="<?=$vipvEsc($vipvUrl('user/portalprofile').'?tab=password')?>">Сменить пароль</a><a href="<?=$vipvEsc($vipvUrl('user/portalprofile').'?tab=notifications')?>">Уведомления</a><a href="<?=$vipvEsc($vipvUrl('user/logout').'/(csfr)/'.$vipvUser->getCSFRToken())?>">Выйти</a></div></details></div></div></header><section class="vip-content <?=$vipvAccounts||$vipvProfile||$vipvSettings||$vipvInfra||$vipvOperators?'vip-accounts':''?>"><?=$Result['content']?></section></main></div><script>(function(){const shell=document.querySelector('.vip-shell'),toggle=document.getElementById('vip-rail-toggle'),mobile=matchMedia('(max-width:767px)');const controls=document.querySelector('.vip-controls'),controlButton=controls.querySelector('.vip-controls-toggle');function setControls(open){controls.classList.toggle('is-open',open);controlButton.setAttribute('aria-expanded',String(open));if(!open){const profile=controls.querySelector('.vip-profile');if(profile)profile.open=false}}function controlMode(){setControls(false)}controlMode();mobile.addEventListener('change',controlMode);controlButton.addEventListener('click',()=>{const open=!controls.classList.contains('is-open');shell.classList.remove('mobile-rail-open');apply();setControls(open)});let collapsed=false;try{collapsed=localStorage.getItem('vipv-rail-collapsed')==='1'}catch(e){}for(const link of shell.querySelectorAll('.vip-nav,.vip-brand')){link.title=link.textContent.trim();link.setAttribute('aria-label',link.title)}function apply(){shell.classList.toggle('rail-collapsed',!mobile.matches&&collapsed);const expanded=mobile.matches?shell.classList.contains('mobile-rail-open'):!collapsed;toggle.setAttribute('aria-expanded',String(expanded));toggle.title=expanded?'Свернуть меню':'Развернуть меню';toggle.setAttribute('aria-label',toggle.title)}toggle.addEventListener('click',()=>{if(mobile.matches){setControls(false);shell.classList.toggle('mobile-rail-open');}else{collapsed=!collapsed;try{localStorage.setItem('vipv-rail-collapsed',collapsed?'1':'0')}catch(e){}}apply()});mobile.addEventListener('change',()=>{shell.classList.remove('mobile-rail-open');apply()});document.addEventListener('keydown',e=>{if(e.key==='Escape'){shell.classList.remove('mobile-rail-open');if(mobile.matches)setControls(false);apply()}});function dismissControls(e){if(!mobile.matches||!controls.classList.contains('is-open'))return;if(!controls.contains(e.target))setControls(false);}document.addEventListener('pointerdown',dismissControls,true);document.addEventListener('touchstart',dismissControls,{capture:true,passive:true});document.addEventListener('click',e=>{dismissControls(e);if(shell.classList.contains('mobile-rail-open')&&!e.target.closest('#vip-rail,#vip-rail-toggle')){shell.classList.remove('mobile-rail-open');apply()}});apply()})();</script><script>(function(){const link=document.getElementById('vip-infra-health');if(!link)return;const dot=document.getElementById('vip-infra-dot'),label=document.getElementById('vip-infra-label');let busy=false;function paint(color,text){dot.style.background=color;label.textContent=text;link.title=text;link.setAttribute('aria-label',text)}async function poll(){if(busy||document.hidden)return;busy=true;try{const u=new URL(link.dataset.url,location.href);u.searchParams.set('events','summary');const res=await fetch(u,{cache:'no-store',credentials:'same-origin'});if(!res.ok)throw Error('HTTP '+res.status);const s=await res.json();if(s.stale)paint('#d97706','Сборщик не отвечает');else if(!s.panels)paint('#94a3b8','Нет панелей');else if(s.active)paint('#dc5555','События: '+s.active);else paint('#16a36a','Нет событий')}catch(e){paint('#94a3b8','Мониторинг недоступен')}finally{busy=false}}poll();setInterval(poll,30000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)poll()})})();</script></body></html><?php return; endif; ?>
<!DOCTYPE html>

<html <?php if (($detect = new Mobile_Detect()) && ($detect->isMobile() || $detect->isTablet())) : ?>data-mobile="true"<?php endif; ?> <?php if (!isset($Result['anonymous']) && (int)erLhcoreClassModelUserSetting::getSetting('dark_mode',0) == 1) : ?>dark="true" data-bs-theme="dark"<?php else : ?>bright="true" data-bs-theme="bright"<?php endif;?> lang="<?php echo erConfigClassLhConfig::getInstance()->getDirLanguage('content_language')?>" dir="<?php echo erConfigClassLhConfig::getInstance()->getDirLanguage('dir_language')?>" ng-app="lhcApp">
	<head>
        <script>
        (function(){
          const root=document.documentElement, media=window.matchMedia('(prefers-color-scheme: dark)');
          const key='vipv-admin-theme';let mode='auto';
          try{const saved=localStorage.getItem(key);if(['light','dark','auto'].includes(saved))mode=saved}catch(e){}
          function apply(){
            const dark=mode==='dark'||(mode==='auto'&&media.matches);
            root.setAttribute('data-bs-theme',dark?'dark':'bright');
            root.toggleAttribute('dark',dark);root.toggleAttribute('bright',!dark);
            if(dark)root.setAttribute('dark','true');else root.setAttribute('bright','true');
            root.style.colorScheme=dark?'dark':'light';
            const css=document.getElementById('vipv-dark-css');if(css)css.media=dark?'all':'not all';
            const select=document.getElementById('vipv-admin-theme');if(select)select.value=mode;
          }
          window.vipvAdminTheme={set:function(value){if(!['light','dark','auto'].includes(value))return;mode=value;try{localStorage.setItem(key,mode)}catch(e){}apply()},apply:apply};
          if(media.addEventListener)media.addEventListener('change',apply);else media.addListener(apply);
          document.addEventListener('DOMContentLoaded',apply);
          apply();
        })();
        </script>
		<?php include_once(erLhcoreClassDesign::designtpl('pagelayouts/parts/page_head.tpl.php'));?>
<?php if(in_array($Result['body_class']??'', ['vipv-inbox-page','vipv-accounts-page'],true)): ?>
<style>
body.vipv-inbox-page,body.vipv-accounts-page{--vipv-accent:#1765ed;--vipv-bg:#f0f4fb;--vipv-surface:#fff;--vipv-muted:#65758c;--vipv-line:#e0e7f1;--vipv-selected:#dce9ff;background:var(--vipv-bg);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",system-ui,sans-serif}
html[data-bs-theme=dark] body:is(.vipv-inbox-page,.vipv-accounts-page){--vipv-bg:#161d29;--vipv-surface:#202a39;--vipv-muted:#a4b4c9;--vipv-line:#344154;--vipv-selected:#2c4166}
body:is(.vipv-inbox-page,.vipv-accounts-page) .top-menu-bar-lhc{background:var(--vipv-surface);min-height:60px;border-color:var(--vipv-line)!important;padding:8px 14px!important}
body:is(.vipv-inbox-page,.vipv-accounts-page) .back-logo{font-size:17px;letter-spacing:-.4px}
body:is(.vipv-inbox-page,.vipv-accounts-page) .vipv-sidebar{background:linear-gradient(155deg,var(--vipv-surface),var(--vipv-bg));border-color:var(--vipv-line);display:flex;flex-direction:column;padding:24px 12px;overflow:hidden}
.vipv-sidebar nav{flex:1}
.vipv-nav-label{font-size:10px;font-weight:700;letter-spacing:1px;color:var(--vipv-muted);padding:15px 10px 7px}
.vipv-nav-link{display:flex;align-items:center;gap:12px;padding:11px 12px;margin:3px 0;border-radius:10px;text-decoration:none;font-size:13px;font-weight:600}
.vipv-nav-link .material-icons{font-size:19px;margin:0;color:var(--vipv-muted)}
.vipv-nav-link:hover,.vipv-nav-link.selected{background:var(--vipv-selected);color:var(--vipv-accent)!important}
.vipv-nav-link.selected .material-icons{color:var(--vipv-accent)}
.vipv-sidebar-footer{font-size:11px;color:var(--vipv-muted);padding:12px 8px}
.vipv-brand-dot{display:inline-block;width:8px;height:8px;background:var(--vipv-accent);border-radius:50%;margin-right:4px}
body:is(.vipv-inbox-page,.vipv-accounts-page) #menu-rmtoggle,body:is(.vipv-inbox-page,.vipv-accounts-page) #path-container{display:none!important}
body:is(.vipv-inbox-page,.vipv-accounts-page) #page-content-wrapper{min-width:0;padding:20px!important;background:var(--vipv-bg);overflow:auto}
body:is(.vipv-inbox-page,.vipv-accounts-page) #wrapper{min-height:0;flex:1;height:auto}
body:is(.vipv-inbox-page,.vipv-accounts-page) #middle-column-page{min-width:0}
body:is(.vipv-inbox-page,.vipv-accounts-page) .vipv-page-title{font-size:25px;font-weight:700;letter-spacing:-.8px;margin:0 0 12px}
body:is(.vipv-inbox-page,.vipv-accounts-page) .btn{border-radius:8px}
body.vipv-accounts-page .card{border:1px solid var(--vipv-line);border-radius:14px;background:var(--vipv-surface)}
body.vipv-accounts-page .table th{font-size:12px;color:var(--vipv-muted);font-weight:600}body.vipv-accounts-page .table td{padding-block:14px}body.vipv-accounts-page .table-responsive{background:var(--vipv-surface);border:1px solid var(--vipv-line);border-radius:14px;padding:8px 12px}
@media(max-width:767px){body:is(.vipv-inbox-page,.vipv-accounts-page) #page-content-wrapper{padding:10px!important}.vipv-sidebar{padding:12px 8px!important}}
</style>
<?php endif; ?>
	</head>
<body id="admin-body" class="pe-0 h-100 dashboard-height <?php isset($Result['body_class']) ? print $Result['body_class'] : ''?>">
<lhc-app></lhc-app>
<?php include(erLhcoreClassDesign::designtpl('pagelayouts/parts/page_top_content_multiinclude.tpl.php'));?>
<?php include(erLhcoreClassDesign::designtpl('pagelayouts/parts/top_head_multiinclude.tpl.php'));?>

<?php include_once(erLhcoreClassDesign::designtpl('pagelayouts/parts/top_menu.tpl.php'));?>

<div id="wrapper">

    <?php include(erLhcoreClassDesign::designtpl('pagelayouts/parts/sidemenu/sidemenu.tpl.php'));?>

    <?php include(erLhcoreClassDesign::designtpl('pagelayouts/parts/sidemenu/sidemenu_chats.tpl.php'));?>

    <div id="page-content-wrapper">

        <?php include(erLhcoreClassDesign::designtpl('pagelayouts/parts/can_use_chat.tpl.php'));?>
    
        <div class="row">
            <div id="middle-column-page" class="col-xl-12 pb-1" ng-cloak ng-controller="LiveHelperChatCtrl as lhc">

                <?php if (isset($Result['path'])) : ?>
                    <div><div>
                    <?php include(erLhcoreClassDesign::designtpl('pagelayouts/parts/path.tpl.php'));?>
                <?php endif; ?>

                    <?php echo $Result['content']; ?>

                <?php if (isset($Result['path'])) : ?>
                    </div></div>
                <?php endif; ?>

            </div>
        </div>
    
    </div>

</div>


<?php include_once(erLhcoreClassDesign::designtpl('pagelayouts/parts/page_footer.tpl.php'));?>

<?php include(erLhcoreClassDesign::designtpl('pagelayouts/parts/page_bottom_content_multiinclude.tpl.php'));?>

<?php if (erConfigClassLhConfig::getInstance()->getSetting( 'site', 'debug_output' ) == true) {
		$debug = ezcDebug::getInstance();
        echo "<div><pre class='bg-light text-dark m-2 p-2 border'>" . json_encode(erLhcoreClassUser::$permissionsChecks, JSON_PRETTY_PRINT) . "</pre></div>";
        echo "<div><pre class='bg-light text-dark m-2 p-2 border'>Max memomry usage: " . round(memory_get_peak_usage() / 1024 / 1024, 2). " MB </pre></div>";
		echo $debug->generateOutput();
} ?>

</body>
</html>