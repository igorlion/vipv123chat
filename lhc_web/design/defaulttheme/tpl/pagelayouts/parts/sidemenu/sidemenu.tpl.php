<?php $currentUser = erLhcoreClassUser::instance(); ?>
<?php if (in_array($Result['body_class']??'', ['vipv-inbox-page','vipv-accounts-page'],true)): ?>
<div id="sidebar-wrapper" class="vipv-sidebar" translate="no">
<nav aria-label="Главное меню">
<div class="vipv-nav-label">РАБОЧЕЕ ПРОСТРАНСТВО</div>
<a class="vipv-nav-link <?=($Result['body_class']==='vipv-inbox-page'?'selected':'')?>" href="<?=erLhcoreClassDesign::baseurl('chat/portalinbox')?>"><span class="material-icons">forum</span>Обращения</a>
<?php if($currentUser->hasAccessTo('lhuser','createuser')&&$currentUser->hasAccessTo('lhuser','edituser')): ?>
<a class="vipv-nav-link <?=($Result['body_class']==='vipv-accounts-page'?'selected':'')?>" href="<?=erLhcoreClassDesign::baseurl('user/portalaccounts')?>"><span class="material-icons">group</span>Клиенты</a>
<?php endif;?>
<div class="vipv-nav-label">ИНСТРУМЕНТЫ</div>
<a class="vipv-nav-link" href="/portal.php" target="_blank" rel="noopener"><span class="material-icons">open_in_new</span>Клиентский чат</a>
<a class="vipv-nav-link" href="<?=erLhcoreClassDesign::baseurl('/')?>"><span class="material-icons">settings</span>Расширенный режим</a>
</nav>
<div class="vipv-sidebar-footer"><span class="vipv-brand-dot"></span> Центр поддержки</div>
<lhc-connection-status></lhc-connection-status>
</div>
<?php else: ?>
<div id="sidebar-wrapper" translate="no">
	<div class="navbar-light sidebar" role="navigation">
		<div class="sidebar-nav navbar-collapse">
			<ul class="nav position-relative" id="side-menu">
                <li class="position-absolute me-0 border-0 pt-2" style="right: 0">
                    <a href="#" onclick="ee.emitEvent('svelteToggleList',['rmtoggle']);" title="<?php echo erTranslationClassLhTranslation::getInstance()->getTranslation('pagelayout/pagelayout','Hide/Show chats toolbar')?>"><span class="material-icons me-0">menu</span></a>
                </li>
				<?php if ((int)$currentUser->getUserID()===1 && $currentUser->hasAccessTo('lhchat','use')): ?>
                <li class="nav-item"><a class="nav-link" href="<?php echo erLhcoreClassDesign::baseurl('chat/portalinbox')?>"><i class="material-icons">home</i>Обращения</a></li>
                <?php else: ?>
                <li class="nav-item"><a class="nav-link" href="<?php echo erLhcoreClassDesign::baseurl('/')?>"><i class="material-icons">home</i>Обращения</a></li>
                <?php endif; ?>
                <?php if ($currentUser->hasAccessTo('lhchat','use')): ?>
                <li class="nav-item"><a class="nav-link" href="<?php echo erLhcoreClassDesign::baseurl('chat/list')?>"><i class="material-icons">chat</i>Переписка</a></li>
                <?php endif; ?>
                <?php if ((int)$currentUser->getUserID()===1 && $currentUser->hasAccessTo('lhuser','createuser') && $currentUser->hasAccessTo('lhuser','edituser')): ?>
                <li class="nav-item"><a class="nav-link" href="<?php echo erLhcoreClassDesign::baseurl('user/portalaccounts')?>"><i class="material-icons">people</i>Клиенты</a></li>
                <?php endif; ?>
                <li class="nav-item"><a class="nav-link" href="/portal.php" target="_blank" rel="noopener"><i class="material-icons">open_in_new</i>Клиентский чат</a></li>
                <li class="nav-item"><a class="nav-link" href="#vipv-advanced-menu" data-bs-toggle="collapse" role="button" aria-expanded="false" aria-controls="vipv-advanced-menu"><i class="material-icons">settings</i>Расширенный режим<i class="material-icons arrow">chevron_right</i></a>
                <ul class="nav nav-second-level collapse" id="vipv-advanced-menu">
                <li class="nav-item"><a class="nav-link" href="<?php echo erLhcoreClassDesign::baseurl('/')?>">Исходная панель</a></li>
                <?php include(erLhcoreClassDesign::designtpl('pagelayouts/parts/sidemenu/chat/chat.tpl.php'));?>
                <?php include(erLhcoreClassDesign::designtpl('pagelayouts/parts/sidemenu/settings/settings.tpl.php'));?>
    	        <?php include(erLhcoreClassDesign::designtpl('pagelayouts/parts/top_menu_modules_container.tpl.php.tpl.php'));?>	
    	        <?php include(erLhcoreClassDesign::designtpl('pagelayouts/parts/sidemenu/menu_item_multiinclude.tpl.php'));?>	
                </ul></li>
            </ul>
		</div>
	</div>
	
	<?php include(erLhcoreClassDesign::designtpl('pagelayouts/parts/sidemenu/after_sidemnu_multiinclude.tpl.php'));?>

    <lhc-connection-status></lhc-connection-status>
</div>


<?php endif; ?>
