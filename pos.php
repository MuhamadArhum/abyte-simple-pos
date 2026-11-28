<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/order_types.php';

if (!isset($_SESSION['pos_cart']) || !is_array($_SESSION['pos_cart'])) {
    $_SESSION['pos_cart'] = [];
}

function generateOrderNo(PDO $pdo): string
{
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $no = 'ORD-' . date('Ymd-His') . '-' . random_int(1000, 9999);
        $st = $pdo->prepare('SELECT 1 FROM orders WHERE order_no = ? LIMIT 1');
        $st->execute([$no]);
        if (!$st->fetchColumn()) {
            return $no;
        }
    }
    return 'ORD-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4));
}

$error = '';
$success = '';
$printedOrder = null;
$printedItems = [];
$requestedOrderType = $_GET['order_type'] ?? '';
$orderType = is_string($requestedOrderType) && isset(ORDER_TYPES[$requestedOrderType]) ? $requestedOrderType : 'DINE_IN';

$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$selectedCat = is_string($_GET['cat'] ?? null) ? trim($_GET['cat']) : '';
$view = ($_GET['view'] ?? null) === 'list' ? 'list' : 'cards';
$filters = array_filter(['q' => $search, 'cat' => $selectedCat], static fn ($value) => $value !== '');
$catalogParams = $filters + ['view' => $view, 'order_type' => $orderType];
$catalogUrl = 'pos.php?' . http_build_query($catalogParams);

$openShiftStmt = $pdo->query("SELECT id, cashier_name FROM shifts WHERE status = 'OPEN' ORDER BY id DESC LIMIT 1");
$openShift = $openShiftStmt->fetch();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'add_item') {
        $itemId = (int) ($_POST['item_id'] ?? 0);
        if ($itemId > 0) {
            $stmt = $pdo->prepare('SELECT id, name, price FROM menu_items WHERE id = ? AND is_active = 1 LIMIT 1');
            $stmt->execute([$itemId]);
            $menuItem = $stmt->fetch();

            if ($menuItem) {
                $id = (int) $menuItem['id'];
                if (isset($_SESSION['pos_cart'][$id])) {
                    $_SESSION['pos_cart'][$id]['qty'] += 1;
                } else {
                    $_SESSION['pos_cart'][$id] = [
                        'item_id' => $id,
                        'name'    => (string) $menuItem['name'],
                        'price'   => (float) $menuItem['price'],
                        'qty'     => 1,
                    ];
                }
            }
        }
        header('Location: ' . $catalogUrl);
        exit;
    } elseif ($action === 'inc_qty' || $action === 'dec_qty' || $action === 'remove_item') {
        $itemId = (int) ($_POST['item_id'] ?? 0);
        if ($itemId > 0 && isset($_SESSION['pos_cart'][$itemId])) {
            if ($action === 'inc_qty') {
                $_SESSION['pos_cart'][$itemId]['qty'] += 1;
            } elseif ($action === 'dec_qty') {
                $_SESSION['pos_cart'][$itemId]['qty'] -= 1;
                if ($_SESSION['pos_cart'][$itemId]['qty'] <= 0) {
                    unset($_SESSION['pos_cart'][$itemId]);
                }
            } elseif ($action === 'remove_item') {
                unset($_SESSION['pos_cart'][$itemId]);
            }
        }
        header('Location: ' . $catalogUrl);
        exit;
    } elseif ($action === 'clear_cart') {
        $_SESSION['pos_cart'] = [];
        header('Location: ' . $catalogUrl);
        exit;
    } elseif ($action === 'save_order') {
        $savedOrderType = $_POST['order_type'] ?? $orderType;
        if (empty($_SESSION['pos_cart'])) {
            $error = 'Add an item before saving the order.';
        } elseif (!is_string($savedOrderType) || !isset(ORDER_TYPES[$savedOrderType])) {
            $error = 'Select Dine-in, Takeaway, or Delivery.';
        } else {
            try {
                $pdo->beginTransaction();
                // Re-validate every cart line against the DB (ignore session price/name).
                $orderItems = [];
                $totalAmount = 0.0;
                $menuStmt = $pdo->prepare('SELECT id, name, price FROM menu_items WHERE id = ? AND is_active = 1 LIMIT 1');

                foreach ($_SESSION['pos_cart'] as $row) {
                    $itemId = (int) ($row['item_id'] ?? 0);
                    $qty = (int) ($row['qty'] ?? 0);
                    if ($itemId <= 0 || $qty < 1) {
                        throw new RuntimeException('Invalid cart item.');
                    }
                    $menuStmt->execute([$itemId]);
                    $dbItem = $menuStmt->fetch();
                    if (!$dbItem) {
                        throw new DomainException('An item is unavailable. Remove it and save the order again.');
                    }
                    $unitPrice = round((float) $dbItem['price'], 2);
                    $lineTotal = round($unitPrice * $qty, 2);
                    $totalAmount += $lineTotal;
                    $orderItems[] = [
                        'item_id'    => $itemId,
                        'item_name'  => (string) $dbItem['name'],
                        'qty'        => $qty,
                        'unit_price' => $unitPrice,
                        'line_total' => $lineTotal,
                    ];
                }
                $totalAmount = round($totalAmount, 2);

                if (empty($orderItems)) {
                    throw new RuntimeException('Empty cart.');
                }

                $orderNo = generateOrderNo($pdo);

                $orderStmt = $pdo->prepare(
                    'INSERT INTO orders (order_no, total_amount, order_type) VALUES (?, ?, ?)'
                );
                $orderStmt->execute([$orderNo, $totalAmount, $savedOrderType]);
                $orderId = (int) $pdo->lastInsertId();

                $itemStmt = $pdo->prepare(
                    'INSERT INTO order_items (order_id, item_id, item_name, qty, unit_price, line_total)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );

                foreach ($orderItems as $oi) {
                    $itemStmt->execute([
                        $orderId,
                        $oi['item_id'],
                        $oi['item_name'],
                        $oi['qty'],
                        $oi['unit_price'],
                        $oi['line_total'],
                    ]);
                }

                $pdo->commit();
                $_SESSION['pos_cart'] = [];
                header('Location: running_orders.php?type=' . $savedOrderType);
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = $e instanceof DomainException ? $e->getMessage() : 'The order could not be saved.';
            }
        }
    }
}

$receiptId = (int) ($_GET['receipt'] ?? 0);
if ($receiptId > 0) {
    $oStmt = $pdo->prepare('SELECT * FROM orders WHERE id = ? AND paid_at IS NOT NULL LIMIT 1');
    $oStmt->execute([$receiptId]);
    $printedOrder = $oStmt->fetch();

    if ($printedOrder) {
        $iStmt = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY id ASC');
        $iStmt->execute([$receiptId]);
        $printedItems = $iStmt->fetchAll();
        $success = sprintf(translate('Order %s was saved.'), $printedOrder['order_no']);
    }
}

$categories = $pdo->query(
    'SELECT DISTINCT category FROM menu_items WHERE is_active = 1 ORDER BY category ASC'
)->fetchAll(PDO::FETCH_COLUMN);

$sql = 'SELECT id, sku, name, category, price FROM menu_items WHERE is_active = 1';
$params = [];
if ($selectedCat !== '') {
    $sql .= ' AND category = ?';
    $params[] = $selectedCat;
}
if ($search !== '') {
    $sql .= " AND (name LIKE ? ESCAPE '!' OR sku LIKE ? ESCAPE '!')";
    $pattern = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $params[] = $pattern;
    $params[] = $pattern;
}
$sql .= ' ORDER BY category ASC, name ASC';

$menuStmt = $pdo->prepare($sql);
$menuStmt->execute($params);
$menuItems = $menuStmt->fetchAll();

$cartTotal = 0.0;
foreach ($_SESSION['pos_cart'] as $cItem) {
    $cartTotal += ((float) $cItem['price']) * ((int) $cItem['qty']);
}

require_once __DIR__ . '/includes/header.php';
?>

<?php if ($printedOrder): ?>
  <div class="receipt-box p-4 mb-4">
    <div class="text-center border-bottom pb-3 mb-3">
      <h5 class="fw-bold mb-1"><i class="bi bi-receipt me-1"></i><?= ui('POS RECEIPT') ?></h5>
      <div class="small text-muted num-col"><?= ui('Order #') ?>: <?= htmlspecialchars($printedOrder['order_no']) ?></div>
      <div class="small text-muted num-col"><?= ui('Date') ?>: <?= htmlspecialchars($printedOrder['created_at']) ?></div>
    </div>

    <table class="table table-sm table-borderless mb-3">
      <thead class="border-bottom small text-muted">
        <tr>
          <th><?= ui('Item') ?></th>
          <th class="text-center"><?= ui('Qty') ?></th>
          <th class="text-end"><?= ui('Total') ?></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($printedItems as $pItem): ?>
          <tr>
            <td><?= htmlspecialchars($pItem['item_name']) ?></td>
            <td class="text-center num-col"><?= (int) $pItem['qty'] ?></td>
            <td class="text-end num-col"><?= number_format((float) $pItem['line_total'], 2) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>

    <div class="border-top pt-2 mb-3">
      <div class="d-flex justify-content-between small text-muted mb-1">
        <span><?= ui('Payment Method') ?></span>
        <span class="fw-semibold"><?= ui($printedOrder['payment_method']) ?></span>
      </div>
      <div class="d-flex justify-content-between fs-5 fw-bold">
        <span><?= ui('Total') ?></span>
        <span class="num-col"><?= number_format((float) $printedOrder['total_amount'], 2) ?></span>
      </div>
    </div>

    <div class="d-flex gap-2 no-print">
      <button type="button" onclick="window.print()" class="btn btn-dark w-100 fw-semibold"><i class="bi bi-printer"></i> <?= ui('Print Bill') ?></button>
      <a href="pos.php" class="btn btn-primary w-100 fw-semibold"><i class="bi bi-plus-circle"></i> <?= ui('New Order') ?></a>
    </div>
  </div>
<?php else: ?>

  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 no-print">
    <div>
      <h1 class="mb-1 page-heading"><?= ui('POS Counter') ?></h1>
      <small class="text-muted"><?= ui('Add products, adjust quantities, and save the order.') ?></small>
    </div>
    <div>
      <?php if ($openShift): ?>
        <span class="badge text-bg-success px-3 py-2">
          <?= ui('Shift') . ' #' ?><?= (int) $openShift['id'] ?> &middot; <?= htmlspecialchars($openShift['cashier_name']) ?>
        </span>
      <?php else: ?>
        <a href="shifts.php" class="badge text-bg-warning text-dark text-decoration-none px-3 py-2">
          <?= ui('No open shift → Open shift') ?>
        </a>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($error !== ''): ?>
    <div class="alert alert-danger no-print"><?= ui($error) ?></div>
  <?php endif; ?>
  <?php if ($success !== ''): ?>
    <div class="alert alert-success no-print"><?= ui($success) ?></div>
  <?php endif; ?>

  <nav id="pos-order-types" class="pos-card pos-order-types mb-3 no-print" aria-label="<?= ui('Order type') ?>">
    <span class="fw-semibold"><?= ui('Order Type') ?></span>
    <?php foreach (ORDER_TYPES as $type => $label): ?>
      <a href="pos.php?<?= htmlspecialchars(http_build_query(array_replace($catalogParams, ['order_type' => $type]))) ?>"
         data-order-type="<?= $type ?>"
         class="btn btn-outline-primary<?= $orderType === $type ? ' active' : '' ?>"
         <?= $orderType === $type ? 'aria-current="true" aria-keyshortcuts="F3"' : '' ?>><?= ui($label) ?></a>
    <?php endforeach; ?>
  </nav>

  <section class="pos-shortcuts small text-muted mb-3 no-print" aria-labelledby="pos-shortcuts-heading">
    <h2 id="pos-shortcuts-heading" class="small fw-semibold mb-0"><?= ui('Keyboard shortcuts') ?></h2>
    <ul class="d-flex flex-wrap list-unstyled mb-0">
      <li><kbd>F2</kbd> <?= ui('Search') ?></li>
      <li><kbd>F3</kbd> <?= ui('Order type') ?> · <kbd>←</kbd> <kbd>→</kbd> <?= ui('Select with') ?> <kbd>Enter</kbd></li>
      <li><kbd>F4</kbd> <?= ui('First product') ?></li>
      <li><kbd>F7</kbd> <?= ui('Cart quantity') ?></li>
      <li><kbd>F9</kbd> <?= ui('Save order') ?></li>
      <li><kbd>↑</kbd> <kbd>↓</kbd> <?= ui('Browse products') ?></li>
      <li><kbd>Enter</kbd> <?= ui('Add selected or only matching product') ?></li>
      <li><kbd>Esc</kbd> <?= ui('Clear product search') ?></li>
    </ul>
  </section>

  <?php if (!empty($_SESSION['pos_cart'])): ?>
    <a href="#pos-current-bill" class="btn btn-outline-primary d-lg-none mb-3 no-print">
      <i class="bi bi-cart3" aria-hidden="true"></i> <?= ui('View current bill') ?>
    </a>
  <?php endif; ?>

  <div class="pos-workspace">
    <!-- Left: Product catalog -->
    <div class="pos-card pos-panel no-print pos-menu">
      <div class="mb-3 pos-filter">
        <form method="get" action="pos.php" id="pos-search" class="row g-2">
          <input type="hidden" name="view" value="<?= $view ?>">
          <input type="hidden" name="order_type" value="<?= $orderType ?>">
          <div class="col-md-8">
            <div class="input-group">
              <span class="input-group-text"><i class="bi bi-search"></i></span>
              <input type="search" name="q" value="<?= htmlspecialchars($search) ?>" class="form-control" aria-label="<?= ui('Search by product name or code') ?>" aria-keyshortcuts="F2" placeholder="<?= ui('Product name or code') ?>">
            </div>
          </div>
          <div class="col-md-4">
            <select name="cat" class="form-select" aria-label="<?= ui('Category') ?>">
              <option value=""><?= ui('All Categories') ?></option>
              <?php foreach ($categories as $cat): ?>
                <option value="<?= htmlspecialchars($cat) ?>" <?= $selectedCat === $cat ? 'selected' : '' ?>>
                  <?= htmlspecialchars($cat) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
        </form>
      </div>

      <div id="pos-catalog">
      <div id="pos-catalog-toolbar" class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <span class="small text-muted"><?= count($menuItems) ?> <?= ui('products') ?></span>
        <div class="btn-group" role="group" aria-label="<?= ui('Product view') ?>">
          <a href="pos.php?<?= htmlspecialchars(http_build_query(array_replace($catalogParams, ['view' => 'cards']))) ?>"
             class="btn btn-sm btn-outline-primary<?= $view === 'cards' ? ' active' : '' ?>" <?= $view === 'cards' ? 'aria-current="true"' : '' ?>>
            <i class="bi bi-grid" aria-hidden="true"></i> <?= ui('Cards') ?>
          </a>
          <a href="pos.php?<?= htmlspecialchars(http_build_query(array_replace($catalogParams, ['view' => 'list']))) ?>"
             class="btn btn-sm btn-outline-primary<?= $view === 'list' ? ' active' : '' ?>" <?= $view === 'list' ? 'aria-current="true"' : '' ?>>
            <i class="bi bi-list" aria-hidden="true"></i> <?= ui('List') ?>
          </a>
        </div>
      </div>

      <div class="pos-product-scroll" tabindex="0" role="region" aria-label="<?= ui('Product results') ?>">
      <div class="pos-catalog-grid<?= $view === 'list' ? ' pos-catalog-list' : '' ?>">
        <?php if (!$menuItems): ?>
          <div class="pos-catalog-empty">
            <div class="pos-card empty-state">
              <i class="bi bi-search"></i>
              <?= ui('No products found.') ?>
              <?php if ($filters): ?>
                <a href="pos.php?view=<?= $view ?>&amp;order_type=<?= $orderType ?>"><?= ui('Clear filters') ?></a>
              <?php else: ?>
                <a href="menu_import.php"><?= ui('Add menu items or import a CSV') ?></a>
              <?php endif; ?>
            </div>
          </div>
        <?php else: ?>
          <?php foreach ($menuItems as $m): ?>
            <div>
              <form method="post" action="<?= htmlspecialchars($catalogUrl) ?>" class="h-100">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_item">
                <input type="hidden" name="item_id" value="<?= (int) $m['id'] ?>">
                <button type="submit" class="menu-tile <?= $view === 'list' ? 'menu-tile-list' : '' ?> w-100 h-100 text-start p-3">
                  <span class="tile-details">
                    <span class="fw-bold text-dark d-block"><?= htmlspecialchars($m['name']) ?></span>
                    <span class="small text-muted"><?= htmlspecialchars($m['category']) ?><?php if ($m['sku'] !== null && $m['sku'] !== ''): ?> &middot; <?= htmlspecialchars($m['sku']) ?><?php endif; ?></span>
                  </span>
                  <span class="tile-actions">
                    <span class="tile-price num-col"><?= number_format((float) $m['price'], 2) ?></span>
                    <span class="tile-add"><i class="bi bi-plus-circle"></i> <?= ui('Add') ?></span>
                  </span>
                </button>
              </form>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
      </div>
      </div>
      <div id="pos-search-status" data-error="<?= ui('Products could not load. Press Enter to retry.') ?>" class="small text-muted" role="status"></div>
    </div>

    <!-- Right: Current Bill Cart -->
    <div class="pos-cart" id="pos-current-bill" tabindex="-1">
      <div class="pos-card pos-panel">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-bottom pb-2 mb-3 no-print">
          <h5 class="fw-bold mb-0"><i class="bi bi-cart3 me-1"></i><?= ui('Current Bill') ?></h5>
          <?php if (!empty($_SESSION['pos_cart'])): ?>
            <form method="post" class="d-inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="clear_cart">
              <button type="submit" class="btn btn-outline-danger btn-sm"><i class="bi bi-trash3"></i> <?= ui('Clear Cart') ?></button>
            </form>
          <?php endif; ?>
        </div>

        <?php if (empty($_SESSION['pos_cart'])): ?>
          <div class="empty-state py-5">
            <i class="bi bi-cart-x"></i>
            <div class="fw-semibold mb-1"><?= ui('The bill is empty') ?></div>
            <div class="small"><?= ui('Select a product to add it to the bill.') ?></div>
          </div>
        <?php else: ?>
          <div class="table-responsive pos-cart-scroll mb-3" tabindex="0" role="region" aria-label="<?= ui('Cart items') ?>">
            <table class="table table-sm align-middle mb-0 cart-table">
              <thead class="table-light">
                <tr>
                  <th><?= ui('Item') ?></th>
                  <th class="text-center"><?= ui('Qty') ?></th>
                  <th class="text-end"><?= ui('Line Total') ?></th>
                  <th class="no-print"></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($_SESSION['pos_cart'] as $row): ?>
                  <?php $line = ((float) $row['price']) * ((int) $row['qty']); ?>
                  <tr>
                    <td>
                      <div class="fw-semibold"><?= htmlspecialchars($row['name']) ?></div>
                      <div class="small text-muted num-col"><?= number_format((float) $row['price'], 2) ?> <?= ui('each') ?></div>
                    </td>
                    <td class="text-center">
                      <div class="qty-control no-print">
                        <form method="post" class="d-inline">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="dec_qty">
                          <input type="hidden" name="item_id" value="<?= (int) $row['item_id'] ?>">
                          <button type="submit" class="btn btn-outline-secondary qty-btn" aria-label="<?= ui('Decrease quantity') ?>">-</button>
                        </form>
                        <span class="px-1 fw-semibold num-col"><?= (int) $row['qty'] ?></span>
                        <form method="post" class="d-inline">
                          <?= csrf_field() ?>
                          <input type="hidden" name="action" value="inc_qty">
                          <input type="hidden" name="item_id" value="<?= (int) $row['item_id'] ?>">
                          <button type="submit" class="btn btn-outline-secondary qty-btn" aria-label="<?= ui('Increase quantity') ?>">+</button>
                        </form>
                      </div>
                    </td>
                    <td class="text-end fw-semibold num-col"><?= number_format($line, 2) ?></td>
                    <td class="text-end no-print">
                      <form method="post" class="d-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="remove_item">
                        <input type="hidden" name="item_id" value="<?= (int) $row['item_id'] ?>">
                        <button type="submit" class="btn btn-outline-danger btn-sm qty-btn" aria-label="<?= ui('Remove') ?>"><i class="bi bi-x-lg"></i></button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <div class="total-bar mb-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-1">
              <span class="total-label"><?= ui('Grand Total') ?></span>
              <span class="total-value num-col"><?= number_format($cartTotal, 2) ?></span>
            </div>
          </div>

          <form method="post" class="no-print">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_order">
            <button type="submit" id="pos-save-order" class="btn btn-success w-100 py-2 fw-bold fs-6" aria-keyshortcuts="F9"><i class="bi bi-floppy"></i> <?= ui('Save Order') ?></button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <script src="assets/js/pos-search.js?v=<?= filemtime(__DIR__ . '/assets/js/pos-search.js') ?>" defer></script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
