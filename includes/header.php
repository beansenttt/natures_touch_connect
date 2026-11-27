<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/security.php';
$basePath = getBasePath();
$pageTitle = $pageTitle ?? "Nature's Touch Connect";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?= sanitize($pageTitle) ?></title>
    
    <!-- Favicon -->
    <link rel="icon" type="image/png" href="<?= sanitize($basePath) ?>/assets/images/logo.png">
    
    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.2/font/bootstrap-icons.min.css" rel="stylesheet">
    <!-- SweetAlert2 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    
    <!-- Google Fonts: Inter (matching LayRate-v.1) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- Custom CSS with filemtime cache-buster for production performance -->
    <?php
    $cssPath = __DIR__ . '/../assets/css/style.css';
    $cssVer = file_exists($cssPath) ? (string)filemtime($cssPath) : '1.0';
    ?>
    <link rel="stylesheet" href="<?= sanitize($basePath) ?>/assets/css/style.css?v=<?= $cssVer ?>">

    <?php if (isset($extraHead)) echo $extraHead; ?>
</head>
<?php
$isPosPage = str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/pos/');
?>
<body class="<?= $isPosPage ? 'is-pos-page' : '' ?>">
