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