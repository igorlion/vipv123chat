<?php if (erConfigClassLhConfig::getInstance()->getDirLanguage('dir_language') == 'ltr' || erConfigClassLhConfig::getInstance()->getDirLanguage('dir_language') == '') : ?>
<link rel="stylesheet" type="text/css" href="<?php echo erLhcoreClassDesign::designCSS('vendor/bootstrap/css/bootstrap.min.css;css/material_font.css;css/app.css');?>" />
<link id="vipv-dark-css" rel="stylesheet" type="text/css" media="not all" href="<?php echo erLhcoreClassDesign::designCSS('css/app-dark.css');?>" />
<link rel="stylesheet" type="text/css" href="<?php echo erLhcoreClassDesign::designCSS('css/override.css;css/datepicker.css;css/gbot.css;css/color-picker.css');?>" />
<?php else : ?>
<link rel="stylesheet" type="text/css" href="<?php echo erLhcoreClassDesign::designCSS('vendor/bootstrap/css/bootstrap.min.css;css/bootstrap-rtl.min.css;css/material_font.css;css/app.css;css/app-rtl.css;css/override_rtl.css;css/datepicker.css;css/gbot.css;css/color-picker.css');?>" />
<link id="vipv-dark-css" rel="stylesheet" type="text/css" media="not all" href="<?php echo erLhcoreClassDesign::designCSS('css/app-dark.css');?>" />
<?php endif;?>
<script>if(window.vipvAdminTheme){window.vipvAdminTheme.apply()}else if(document.documentElement.getAttribute('dark')==='true'){document.getElementById('vipv-dark-css').media='all'}</script>
<?php echo isset($Result['additional_header_css']) ? $Result['additional_header_css'] : ''?>
