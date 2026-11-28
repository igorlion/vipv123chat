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