<?php
// Order history + reprint (Simple POS).
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/order_types.php';

$runningOrdersPage = $runningOrdersPage ?? false;
$listPage = $runningOrdersPage ? 'running_orders.php' : 'orders.php';
$orderId = (int) ($_GET['id'] ?? 0);

// ---------- Single order / reprint ----------
if ($orderId > 0) {
    $oStmt = $pdo->prepare(
        'SELECT o.*, s.cashier_name FROM orders o LEFT JOIN shifts s ON s.id = o.shift_id WHERE o.id = ? LIMIT 1'
    );
    $oStmt->execute([$orderId]);
    $order = $oStmt->fetch();

    if (!$order) {
        header('Location: ' . $listPage);
        exit;
    }

    $isPaid = $order['paid_at'] !== null;
    $orderTypeLabel = ORDER_TYPES[$order['order_type'] ?? ''] ?? 'Uncategorized';
    $backUrl = $runningOrdersPage && $order['order_type'] !== null
        ? 'running_orders.php?type=' . $order['order_type']
        : $listPage;
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && $isPaid === $runningOrdersPage) {
        header('Location: ' . ($isPaid ? 'orders.php' : 'running_orders.php') . '?id=' . $orderId);
        exit;
    }
    $paymentError = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        if ($isPaid) {
            header('Location: orders.php?id=' . $orderId);
            exit;
        }
        $method = $_POST['payment_method'] ?? '';
        $shiftId = (int) ($_POST['shift_id'] ?? 0);

        try {
            if (!in_array($method, ['CASH', 'CARD', 'ONLINE'], true)) {
                throw new DomainException('Select a valid payment method.');
            }
            $pdo->beginTransaction();
            $shift = $pdo->prepare("SELECT id FROM shifts WHERE id = ? AND status = 'OPEN' FOR UPDATE");
            $shift->execute([$shiftId]);
            if (!$shift->fetchColumn()) {
                throw new DomainException('Open shift has changed. Select the payment method and try again.');
            }
            $payment = $pdo->prepare(
                'UPDATE orders SET payment_method = ?, shift_id = ?, paid_at = NOW()
                 WHERE id = ? AND paid_at IS NULL'
            );
            $payment->execute([$method, $shiftId, $orderId]);
            $pdo->commit();
            header('Location: orders.php?id=' . $orderId);
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $paymentError = $e instanceof DomainException ? $e->getMessage() : 'Payment could not be recorded. Please try again.';
        }
    }

    $openPaymentShift = !$isPaid ? $pdo->query(
        "SELECT id FROM shifts WHERE status = 'OPEN' ORDER BY id DESC LIMIT 1"
    )->fetchColumn() : false;

    $iStmt = $pdo->prepare('SELECT * FROM order_items WHERE order_id = ? ORDER BY id ASC');
    $iStmt->execute([$orderId]);
    $items = $iStmt->fetchAll();

    require_once __DIR__ . '/includes/header.php';
    ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 no-print">
      <h3 class="mb-0 page-heading"><i class="bi bi-receipt me-2"></i><?= ui('Order') ?> <span class="num-col"><?= htmlspecialchars($order['order_no']) ?></span></h3>
      <a href="<?= htmlspecialchars($backUrl) ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left"></i> <?= ui($runningOrdersPage ? 'Back to Running Orders' : 'Back to Orders') ?></a>
    </div>

    <div class="receipt-box p-4 mb-4">
      <div class="text-center border-bottom pb-3 mb-3">
        <h5 class="fw-bold mb-1"><i class="bi bi-receipt me-1"></i><?= ui($isPaid ? 'POS RECEIPT' : 'SAVED ORDER') ?></h5>
        <div class="small text-muted num-col"><?= ui('Order #') ?>: <?= htmlspecialchars($order['order_no']) ?></div>
        <div class="small text-muted num-col"><?= ui($isPaid ? 'Paid' : 'Saved') ?>: <?= htmlspecialchars($order['paid_at'] ?? $order['created_at']) ?></div>
        <?php if (!$isPaid || $order['order_type'] !== null): ?>
          <div class="small text-muted"><?= ui($orderTypeLabel) ?></div>
        <?php endif; ?>
        <?php if (!empty($order['cashier_name'])): ?>
          <div class="small text-muted"><?= ui('Cashier') ?>: <?= htmlspecialchars($order['cashier_name']) ?></div>
        <?php endif; ?>
      </div>

      <table class="table table-sm table-borderless mb-3">
        <thead class="border-bottom small text-muted">
          <tr><th><?= ui('Item') ?></th><th class="text-center"><?= ui('Qty') ?></th><th class="text-end"><?= ui('Total') ?></th></tr>
        </thead>
        <tbody>
          <?php foreach ($items as $pItem): ?>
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
          <span class="fw-semibold"><?= ui($order['payment_method'] ?? 'Pending') ?></span>
        </div>
        <div class="d-flex justify-content-between fs-5 fw-bold">
          <span><?= ui('Total') ?></span>
          <span class="num-col"><?= number_format((float) $order['total_amount'], 2) ?></span>
        </div>
      </div>

      <?php if ($isPaid): ?>
      <div class="d-flex gap-2 no-print">
        <button type="button" onclick="window.print()" class="btn btn-dark w-100 fw-semibold"><i class="bi bi-printer"></i> <?= ui('Print Bill') ?></button>
      </div>
      <?php else: ?>
        <?php if ($paymentError !== ''): ?>
          <div class="alert alert-danger no-print" role="alert"><?= ui($paymentError) ?></div>
        <?php endif; ?>
        <?php if ($openPaymentShift): ?>
          <form method="post" class="no-print">
            <?= csrf_field() ?>
            <input type="hidden" name="shift_id" value="<?= (int) $openPaymentShift ?>">
            <label class="form-label" for="order-payment"><?= ui('Payment Method') ?></label>
            <select id="order-payment" name="payment_method" class="form-select mb-3" required>
              <option value=""><?= ui('Select payment method') ?></option>
              <option value="CASH"><?= ui('Cash') ?></option>
              <option value="CARD"><?= ui('Card') ?></option>
              <option value="ONLINE"><?= ui('Online') ?></option>
            </select>
            <button type="submit" class="btn btn-primary w-100"><?= ui('Mark Paid') ?></button>
          </form>
        <?php else: ?>
          <a href="shifts.php" class="btn btn-primary w-100 no-print"><?= ui('Open a Shift to Record Payment') ?></a>
        <?php endif; ?>
        <a href="pos.php" class="btn btn-outline-secondary w-100 mt-2 no-print"><?= ui('Back to POS') ?></a>
      <?php endif; ?>
    </div>
    <?php
    require_once __DIR__ . '/includes/footer.php';
    exit;
}

// ---------- Order list ----------
$requestedType = $_GET['type'] ?? '';
$selectedType = $runningOrdersPage && is_string($requestedType) && isset(ORDER_TYPES[$requestedType]) ? $requestedType : '';
$sql = 'SELECT o.id, o.order_no, o.created_at, o.shift_id, o.payment_method, o.order_type, o.total_amount, s.cashier_name
     FROM orders o
     LEFT JOIN shifts s ON s.id = o.shift_id';
if ($runningOrdersPage) {
    $stmt = $pdo->prepare($sql . ' WHERE o.paid_at IS NULL' . ($selectedType !== '' ? ' AND o.order_type = ?' : '') . ' ORDER BY o.id DESC');
    $stmt->execute($selectedType !== '' ? [$selectedType] : []);
} else {
    $stmt = $pdo->query($sql . ' WHERE o.paid_at IS NOT NULL ORDER BY o.paid_at DESC, o.id DESC LIMIT 100');
}
$orders = $stmt->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <div>
    <h1 class="mb-0 page-heading"><?= ui($runningOrdersPage ? 'Running Orders' : 'Order History') ?></h1>
  </div>
  <?php if ($runningOrdersPage): ?>
    <a href="pos.php" class="btn btn-primary btn-sm"><i class="bi bi-plus-lg"></i> <?= ui('New Order') ?></a>
  <?php else: ?>
    <a href="reports.php" class="btn btn-outline-primary btn-sm"><i class="bi bi-graph-up-arrow"></i> <?= ui('Reports') ?></a>
  <?php endif; ?>
</div>

<?php if ($runningOrdersPage): ?>
  <nav class="nav nav-pills flex-wrap gap-2 mb-3" aria-label="<?= ui('Running order categories') ?>">
    <?php foreach (['' => 'All'] + ORDER_TYPES as $type => $label): ?>
      <a href="running_orders.php<?= $type !== '' ? '?type=' . $type : '' ?>" class="nav-link<?= $selectedType === $type ? ' active' : '' ?>"
         <?= $selectedType === $type ? 'aria-current="page"' : '' ?>><?= ui($label) ?></a>
    <?php endforeach; ?>
  </nav>
<?php endif; ?>

<div class="card card-body table-responsive">
  <table class="table table-hover align-middle mb-0">
    <thead class="table-light">
      <tr>
        <th><?= ui('Order #') ?></th>
        <th><?= ui('Date & Time') ?></th>
        <th><?= ui($runningOrdersPage ? 'Order Type' : 'Shift') ?></th>
        <th><?= ui('Payment') ?></th>
        <th class="text-end"><?= ui('Total') ?></th>
        <th class="text-end no-print"><?= ui('Actions') ?></th>
      </tr>
    </thead>
    <tbody>
      <?php if (!$orders): ?>
        <tr><td colspan="6" class="text-center text-muted py-4"><i class="bi bi-inbox d-block fs-4 mb-1"></i><?= ui($runningOrdersPage ? 'No running orders in this view.' : 'No paid orders yet.') ?></td></tr>
      <?php else: ?>
        <?php foreach ($orders as $o): ?>
          <tr>
            <td class="fw-semibold num-col"><?= htmlspecialchars($o['order_no']) ?></td>
            <td class="text-muted small"><?= htmlspecialchars($o['created_at']) ?></td>
            <td>
              <?php if ($runningOrdersPage): ?>
                <?= ui(ORDER_TYPES[$o['order_type'] ?? ''] ?? 'Uncategorized') ?>
              <?php else: ?>
                <?= $o['shift_id'] ? '#' . (int) $o['shift_id'] . ($o['cashier_name'] ? ' (' . htmlspecialchars($o['cashier_name']) . ')' : '') : '-' ?>
              <?php endif; ?>
            </td>
            <td><span class="badge <?= $o['payment_method'] === null ? 'text-bg-warning' : 'text-bg-light border' ?>"><?= ui($o['payment_method'] ?? 'Pending') ?></span></td>
            <td class="text-end fw-semibold num-col"><?= number_format((float) $o['total_amount'], 2) ?></td>
            <td class="text-end no-print">
              <a href="<?= $listPage ?>?id=<?= (int) $o['id'] ?>" class="btn btn-outline-primary btn-sm"><?= ui($runningOrdersPage ? 'Open / Pay' : 'View / Reprint') ?></a>
            </td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
