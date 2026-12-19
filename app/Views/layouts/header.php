<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/bootstrap.php';
$basePath = getBasePath();
$pageTitle = $pageTitle ?? "Nature's Touch Connect";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= sanitize($pageTitle) ?></title>

    <!-- Favicon & PWA Manifest -->
    <link rel="icon" type="image/png" href="<?= sanitize(getLogoUrl()) ?>">
    <link rel="manifest" href="<?= sanitize($basePath) ?>/manifest.webmanifest">
    <meta name="theme-color" content="#1B4332">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Nature's Touch">
    <link rel="apple-touch-icon" href="<?= sanitize(getLogoUrl()) ?>">

    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.2/font/bootstrap-icons.min.css" rel="stylesheet">
    <!-- SweetAlert2 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">

    <!-- Google Fonts: Fraunces (Editorial Display), Plus Jakarta Sans (UI/Body), JetBrains Mono (Tabular Data) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fraunces:ital,opsz,wght@0,9..144,500;0,9..144,600;0,9..144,700;1,9..144,500&family=JetBrains+Mono:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- Custom CSS with filemtime cache-buster -->
    <?php
    $cssPath = (defined('NT_ROOT') ? NT_ROOT : dirname(__DIR__, 3)) . '/assets/css/style.css';
    $cssVer = file_exists($cssPath) ? (string)filemtime($cssPath) : '2.0';
    ?>
    <link rel="stylesheet" href="<?= sanitize($basePath) ?>/assets/css/style.css?v=<?= $cssVer ?>">

    <?php if (isset($extraHead)) echo $extraHead; ?>
</head>
<?php
$isPosPage = str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/pos/');
$isLoginPage = str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/auth/login.php');
$bodyClasses = [];
if ($isPosPage) $bodyClasses[] = 'is-pos-page';
if ($isLoginPage) $bodyClasses[] = 'is-login-page';
?>
<body class="<?= implode(' ', $bodyClasses) ?>">
