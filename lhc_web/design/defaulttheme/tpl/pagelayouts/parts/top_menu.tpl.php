<?php $currentUser = erLhcoreClassUser::instance(); $vipvCompact=in_array($Result['body_class']??'', ['vipv-inbox-page','vipv-accounts-page'],true); ?>
<nav class="navbar navbar-expand-lg border-bottom p-0 ps-1 top-menu-bar-lhc" translate="no">
    <?php include_once(erLhcoreClassDesign::designtpl('pagelayouts/parts/page_head_logo_back_office.tpl.php'));?>

    <?php include_once(erLhcoreClassDesign::designtpl('pagelayouts/parts/page_head_side_control.tpl.php'));?>

    <lhc-status <?php if($vipvCompact):?>style="display:none"<?php endif;?> hide_quick_notifications="<?php echo (int)erLhcoreClassModelUserSetting::getSetting('hide_quick_notifications',0) == 1 ? 1 : 0?>"></lhc-status>

    <?php /*
    <div ng-cloak class="version-updated float-start" ng-if="lhc.lhcPendingRefresh == true || lhc.lhcConnectivityProblem == true || lhc.inActive == true">
        <div ng-if="lhc.lhcPendingRefresh == true"><i class="material-icons">update</i><?php echo erTranslationClassLhTranslation::getInstance()->getTranslation('pagelayout/pagelayout','This window will be automatically refreshed in {{lhc.lhcVersionCounter}} seconds due to a version update.');?></div>
        <div ng-if="lhc.lhcConnectivityProblem == true"><?php echo erTranslationClassLhTranslation::getInstance()->getTranslation('pagelayout/pagelayout','You have weak internet connection or the server has problems. Try to refresh the  page. Error code {{lhc.lhcConnectivityProblemExplain}}');?></div>
        <div ng-if="lhc.inActive == true"><?php echo erTranslationClassLhTranslation::getInstance()->getTranslation('pagelayout/pagelayout','You went offline because of inactivity. Please close other chat windows if you have any');?></div>
    </div>

    <?php if (erLhcoreClassModelUserSetting::getSetting('hide_quick_notifications',0) == 0) : ?>
    <div ng-cloak class="text-muted float-start fs12 abbr-list d-none d-sm-block" ng-if="!(lhc.lhcPendingRefresh == true || lhc.lhcConnectivityProblem == true || lhc.inActive == true) && lhc.last_actions.length > 0">
            <span class="material-icons action-image" ng-click="lhc.last_actions_index = lhc.last_actions_index + 1" ng-if="lhc.last_actions_index < lhc.last_actions.length - 1">
                expand_more
            </span>
            <span ng-if="lhc.last_actions_index > 0" ng-click="lhc.last_actions_index = lhc.last_actions_index - 1" class="material-icons action-image">
                expand_less
            </span>
            <span class="material-icons" ng-if="lhc.last_actions_index > 0">
                hourglass_full
            </span>
            <span ng-if="lhc.last_actions[lhc.last_actions_index].type == 'user_wrote'"><b>{{lhc.last_actions[lhc.last_actions_index].nick}}</b> - <i>{{lhc.last_actions[lhc.last_actions_index].msg}}</i> <?php echo erTranslationClassLhTranslation::getInstance()->getTranslation('pagelayout/pagelayout','in chat');?> - {{lhc.last_actions[lhc.last_actions_index].chat_id}}</span>
            <span ng-if="lhc.last_actions[lhc.last_actions_index].type != 'user_wrote' && lhc.last_actions[lhc.last_actions_index].type != 'mac' && lhc.last_actions[lhc.last_actions_index].type != 'mac_history'"><b>{{lhc.last_actions[lhc.last_actions_index].nick}}</b> - <i>{{lhc.last_actions[lhc.last_actions_index].msg}}</i> - {{lhc.last_actions[lhc.last_actions_index].chat_id}}</span>
            <span ng-if="lhc.last_actions[lhc.last_actions_index].type == 'mac'"><b>{{lhc.last_actions[lhc.last_actions_index].nick}}</b> - <?php echo erTranslationClassLhTranslation::getInstance()->getTranslation('pagelayout/pagelayout','active chat was opened');?> - {{lhc.last_actions[lhc.last_actions_index].chat_id}}</span>
            <span ng-if="lhc.last_actions[lhc.last_actions_index].type == 'mac_history'"><b>{{lhc.last_actions[lhc.last_actions_index].nick}}</b> - <?php echo erTranslationClassLhTranslation::getInstance()->getTranslation('pagelayout/pagelayout','previously loaded chat was opened');?> - {{lhc.last_actions[lhc.last_actions_index].chat_id}}</span>
    </div>
    <?php endif; ?>*/ ?>

    <button class="navbar-toggler btn border-0 btn-outline-secondary pb-2" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNavDropdown" aria-controls="navbarNavDropdown" aria-expanded="false" aria-label="Toggle navigation">
        <span class="material-icons me-0">menu</span>
    </button>

    <div class="collapse navbar-collapse" id="navbarNavDropdown">
        <ul class="navbar-nav ms-auto">

            <?php if(!$vipvCompact) include_once(erLhcoreClassDesign::designtpl('pagelayouts/parts/top_menu_multiinclude.tpl.php'));?>

            <li class="nav-item d-flex align-items-center px-2">
                <select id="vipv-admin-theme" class="form-select form-select-sm" aria-label="Тема интерфейса" title="Тема интерфейса" onchange="if(window.vipvAdminTheme)window.vipvAdminTheme.set(this.value)">
                    <option value="auto">Авто</option>
                    <option value="light">Светлая</option>
                    <option value="dark">Тёмная</option>
                </select>
            </li>
            <browser-notification <?php if($vipvCompact):?>style="display:none"<?php endif;?>></browser-notification>
            <audio-checker <?php if($vipvCompact):?>style="display:none"<?php endif;?>></audio-checker>

            <?php if ($currentUser->hasAccessTo('lhchat','use') && $currentUser->hasAccessTo('lhuser','changeonlinestatus'))  : ?>
                    <li class="list-inline-item nav-item dropstart" <?php if($vipvCompact):?>style="display:none"<?php endif;?>>
                        <change-online-status enable_shortcut="true"></change-online-status>
                        <?php /* <a href="#" class="nav-link"><i id="online-offline-user" class="material-icons ng-cloak" ng-click="lhc.changeOnline()" title="<?php echo erTranslationClassLhTranslation::getInstance()->getTranslation('chat/user_settings','Change my status to online/offline');?>" >{{lhc.hideOnline == true ? 'flash_off' : 'flash_on'}}</i></a> */ ?>
                    </li>
            <?php endif; ?>
            
            <?php include_once(erLhcoreClassDesign::designtpl('pagelayouts/parts/user_box.tpl.php'));?>

        </ul>
    </div>

</nav>