<?php
script('intravox', 'intravox-vendors');
script('intravox', 'intravox-main');
style('intravox', 'main');

// Add Open Graph meta tags if page data is available
if (isset($_['pageData']) && $_['pageData']) {
    $pageTitle = $_['pageData']['title'];
    $pageUrl = \OC::$server->get(\OCP\IURLGenerator::class)->linkToRouteAbsolute('intravox.page.showByUniqueId', ['uniqueId' => $_['uniqueId']]);
    ?>
    <meta property="og:title" content="<?php p($pageTitle); ?>" />
    <meta property="og:type" content="article" />
    <meta property="og:url" content="<?php p($pageUrl); ?>" />
    <meta property="og:site_name" content="Inicio" />
    <meta name="twitter:card" content="summary" />
    <meta name="twitter:title" content="<?php p($pageTitle); ?>" />
    <title><?php p($pageTitle); ?> - Inicio</title>
    <?php
}
?>

<div id="app-intravox"
     data-unique-id="<?php p($_['uniqueId'] ?? ''); ?>"
     data-is-public="<?php p(($_['isPublicShare'] ?? false) ? 'true' : 'false'); ?>"
     data-token="<?php p($_['shareToken'] ?? ''); ?>"><?php print_unescaped(\APS\Common\StartupScreen::html('Inicio')); ?></div>
