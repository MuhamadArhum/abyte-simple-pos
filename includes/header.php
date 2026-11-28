<?php
require_once __DIR__ . '/language.php';
$currentPage = basename($_SERVER['PHP_SELF'] ?? '');
$languageQuery = $_GET;
$isLoggedIn = !empty($_SESSION['user_id']);
$cartCount = 0;
if (!empty($_SESSION['pos_cart']) && is_array($_SESSION['pos_cart'])) {
    foreach ($_SESSION['pos_cart'] as $navCartItem) {
        $cartCount += (int) ($navCartItem['qty'] ?? 0);
    }
}

$navItems = [
    ['href' => 'index.php',       'label' => 'Dashboard', 'icon' => 'bi-speedometer2',    'activeClass' => 'bg-primary'],
    ['href' => 'pos.php',         'label' => 'POS',       'icon' => 'bi-cart3',           'activeClass' => 'bg-success', 'cart' => true],
    ['href' => 'running_orders.php', 'label' => 'Running Orders', 'icon' => 'bi-hourglass-split', 'activeClass' => 'bg-primary'],
    ['href' => 'shifts.php',      'label' => 'Shifts',    'icon' => 'bi-clock-history',   'activeClass' => 'bg-primary'],
    ['href' => 'menu_import.php', 'label' => 'Menu',      'icon' => 'bi-card-list',       'activeClass' => 'bg-primary'],
    ['href' => 'orders.php',      'label' => 'Orders',    'icon' => 'bi-receipt',         'activeClass' => 'bg-primary'],
    ['href' => 'reports.php',     'label' => 'Reports',   'icon' => 'bi-graph-up-arrow',  'activeClass' => 'bg-primary'],
];
?>
<!doctype html>
<html lang="<?= $language ?>" dir="<?= $language === 'ur' ? 'rtl' : 'ltr' ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#30231e">
  <title>Simple POS</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap<?= $language === 'ur' ? '.rtl' : '' ?>.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link href="assets/css/app.css?v=<?= filemtime(__DIR__ . '/../assets/css/app.css') ?>" rel="stylesheet">
</head>
<body<?= $isLoggedIn ? '' : ' class="guest-shell"' ?>>
<nav class="navbar navbar-expand-xl navbar-dark app-nav no-print" aria-label="<?= ui('Main navigation') ?>">
  <div class="container-fluid">
    <a class="navbar-brand" href="index.php">
      <span class="brand-mark"><i class="bi bi-shop"></i></span>
      <span>Simple POS</span>
    </a>

    <div class="nav-language d-flex align-items-center gap-1 ms-auto order-xl-last" aria-label="<?= ui('Language') ?>">
      <?php foreach (['en' => 'English', 'ur' => 'اردو'] as $code => $label): ?>
        <?php $languageQuery['lang'] = $code; ?>
        <a href="?<?= htmlspecialchars(http_build_query($languageQuery)) ?>" lang="<?= $code ?>"
           class="btn btn-sm <?= $language === $code ? 'btn-light' : 'btn-outline-light' ?>"
           <?= $language === $code ? 'aria-current="true"' : '' ?>><?= $label ?></a>
      <?php endforeach; ?>
    </div>

    <?php if ($isLoggedIn): ?>
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#posNav"
              aria-controls="posNav" aria-expanded="false" aria-label="<?= ui('Toggle navigation') ?>">
        <span class="navbar-toggler-icon"></span>
      </button>

      <div class="collapse navbar-collapse" id="posNav">
        <ul class="navbar-nav me-auto gap-1 mt-2 mt-xl-0">
          <?php foreach ($navItems as $navItem): ?>
            <?php $isActive = $currentPage === $navItem['href'] || ($currentPage === 'menu_edit.php' && $navItem['href'] === 'menu_import.php'); ?>
            <li class="nav-item">
              <a class="nav-link px-3 rounded <?= $isActive ? 'active ' . $navItem['activeClass'] : '' ?>"
                 href="<?= $navItem['href'] ?>"
                 <?= $isActive ? 'aria-current="page"' : '' ?>>
                <i class="bi <?= $navItem['icon'] ?>"></i>
                <span><?= ui($navItem['label']) ?></span>
                <?php if (!empty($navItem['cart']) && $cartCount > 0): ?>
                  <span class="badge bg-warning text-dark ms-1 num-col"><?= $cartCount ?></span>
                <?php endif; ?>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>

        <div class="nav-account d-flex flex-wrap align-items-center gap-2 mt-3 mt-xl-0">
          <span class="badge user-chip py-2 px-3">
            <i class="bi bi-person-circle"></i>
            <span><?= htmlspecialchars((string) ($_SESSION['user_name'] ?? 'User')) ?></span>
          </span>
          <a href="logout.php" class="btn btn-outline-light btn-sm">
            <i class="bi bi-box-arrow-right"></i> <?= ui('Logout') ?>
          </a>
        </div>
      </div>
    <?php endif; ?>
  </div>
</nav>

<main class="container-fluid app-main">
