<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'add_manual') {
        $sku = trim((string) ($_POST['sku'] ?? ''));
        $name = trim((string) ($_POST['name'] ?? ''));
        $category = trim((string) ($_POST['category'] ?? ''));
        $priceRaw = trim((string) ($_POST['price'] ?? ''));

        if ($name === '') {
            $error = 'Enter an item name.';
        } elseif (!is_numeric($priceRaw) || (float) $priceRaw < 0) {
            $error = 'Enter a valid price.';
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO menu_items (sku, name, category, price, is_active) VALUES (?, ?, ?, ?, 1)'
            );
            $stmt->execute([
                $sku !== '' ? $sku : null,
                $name,
                $category !== '' ? $category : 'General',
                round((float) $priceRaw, 2),
            ]);
            header('Location: menu_import.php?msg=added');
            exit;
        }
    } elseif ($action === 'import_csv' && isset($_FILES['csv_file'])) {
        if ($_FILES['csv_file']['error'] === UPLOAD_ERR_OK) {
            $tmpPath = $_FILES['csv_file']['tmp_name'];
            $handle = fopen($tmpPath, 'r');

            if ($handle === false) {
                $error = 'The CSV file could not be opened.';
            } else {
                $rowNum = 0;
                $imported = 0;
                $skipped = 0;

                $stmt = $pdo->prepare(
                    'INSERT INTO menu_items (sku, name, category, price, is_active) VALUES (?, ?, ?, ?, 1)'
                );

                $pdo->beginTransaction();
                try {
                    while (($row = fgetcsv($handle, 1000, ',')) !== false) {
                        $rowNum++;

                        if ($rowNum === 1 && isset($row[0])) {
                            $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', $row[0]);
                        }

                        $sku = trim((string) ($row[0] ?? ''));
                        $name = trim((string) ($row[1] ?? ''));
                        $category = trim((string) ($row[2] ?? ''));
                        $priceRaw = trim((string) ($row[3] ?? ''));

                        if ($sku === '' && $name === '' && $priceRaw === '') {
                            continue;
                        }

                        if ($rowNum === 1 && strtolower($name) === 'name' && strtolower($priceRaw) === 'price') {
                            continue;
                        }

                        if ($name === '' || !is_numeric($priceRaw) || (float) $priceRaw < 0) {
                            $skipped++;
                            continue;
                        }

                        $stmt->execute([
                            $sku !== '' ? $sku : null,
                            $name,
                            $category !== '' ? $category : 'General',
                            round((float) $priceRaw, 2),
                        ]);
                        $imported++;
                    }

                    $pdo->commit();
                    $success = $skipped > 0
                        ? sprintf(translate('Imported %d items (skipped %d invalid rows).'), $imported, $skipped)
                        : sprintf(translate('Imported %d items.'), $imported);
                } catch (Throwable $e) {
                    $pdo->rollBack();
                    $error = 'The CSV import failed.';
                }

                fclose($handle);
            }
        } else {
            $error = 'Select a valid CSV file.';
        }
    }
}

$msg = (string) ($_GET['msg'] ?? '');
if ($msg === 'added') {
    $success = 'Menu item added.';
} elseif ($msg === 'updated') {
    $success = 'Menu item updated.';
} elseif ($msg === 'deleted') {
    $success = 'Menu item removed.';
}

$items = $pdo->query(
    'SELECT id, sku, name, category, price, is_active FROM menu_items WHERE is_active = 1 ORDER BY id DESC'
)->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>
<h3 class="mb-3 page-heading"><i class="bi bi-card-list me-2"></i><?= ui('Menu Management (CSV + Manual)') ?></h3>

<?php if ($error !== ''): ?>
  <div class="alert alert-danger"><?= ui($error) ?></div>
<?php endif; ?>
<?php if ($success !== ''): ?>
  <div class="alert alert-success"><?= ui($success) ?></div>
<?php endif; ?>

<div class="row g-3 mb-4">
  <!-- Manual Add Form -->
  <div class="col-lg-6">
    <div class="card card-body h-100">
      <h5 class="card-title"><i class="bi bi-plus-circle me-1"></i><?= ui('Add Single Item Manually') ?></h5>
      <form method="post" class="row g-2">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add_manual">
        <div class="col-md-4">
          <label class="form-label"><?= ui('SKU (Optional)') ?></label>
          <input type="text" name="sku" class="form-control" placeholder="D01">
        </div>
        <div class="col-md-8">
          <label class="form-label"><?= ui('Item Name') ?></label>
          <input type="text" name="name" class="form-control" placeholder="Cold Drink" required>
        </div>
        <div class="col-md-6">
          <label class="form-label"><?= ui('Category') ?></label>
          <input type="text" name="category" class="form-control" placeholder="Drinks">
        </div>
        <div class="col-md-6">
          <label class="form-label"><?= ui('Price') ?></label>
          <input type="number" step="0.01" min="0" name="price" class="form-control" placeholder="120.00" required>
        </div>
        <div class="col-12 mt-2">
          <button type="submit" class="btn btn-success w-100"><i class="bi bi-plus-lg"></i> <?= ui('Add Item') ?></button>
        </div>
      </form>
    </div>
  </div>

  <!-- CSV Import Form -->
  <div class="col-lg-6">
    <div class="card card-body h-100">
      <h5 class="card-title"><i class="bi bi-upload me-1"></i><?= ui('Import Menu via CSV') ?></h5>
      <p class="text-muted small mb-2">
        <?= ui('Format') ?>: <code dir="ltr">sku,name,category,price</code>
        (<?= ui('Example') ?>: <code dir="ltr">B01,Zinger Burger,Burgers,550</code>)
      </p>
      <form method="post" enctype="multipart/form-data" class="row g-2">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="import_csv">
        <div class="col-12">
          <label class="form-label"><?= ui('Select CSV File') ?></label>
          <input type="file" name="csv_file" accept=".csv,text/csv" class="form-control" required>
        </div>
        <div class="col-12 mt-2">
          <button type="submit" class="btn btn-primary w-100"><i class="bi bi-upload"></i> <?= ui('Import CSV') ?></button>
        </div>
      </form>
    </div>
  </div>
</div>

<h5 class="page-heading mb-3"><i class="bi bi-egg-fried me-1"></i><?= ui('Active Menu Items (') ?><?= count($items) ?>)</h5>
<div class="table-responsive">
  <table class="table table-bordered table-striped bg-white">
    <thead>
      <tr>
        <th><?= ui('SKU') ?></th>
        <th><?= ui('Name') ?></th>
        <th><?= ui('Category') ?></th>
        <th><?= ui('Price') ?></th>
        <th class="text-end no-print"><?= ui('Actions') ?></th>
      </tr>
    </thead>
    <tbody>
      <?php if (!$items): ?>
        <tr><td colspan="5" class="text-center text-muted py-4"><i class="bi bi-inbox d-block fs-4 mb-1"></i><?= ui('No menu items yet.') ?></td></tr>
      <?php else: ?>
        <?php foreach ($items as $item): ?>
          <tr>
            <td><?= htmlspecialchars((string) ($item['sku'] ?? '-')) ?></td>
            <td><?= htmlspecialchars($item['name']) ?></td>
            <td><?= htmlspecialchars($item['category']) ?></td>
            <td><?= number_format((float) $item['price'], 2) ?></td>
            <td class="text-end no-print">
              <a href="menu_edit.php?id=<?= (int) $item['id'] ?>" class="btn btn-outline-primary btn-sm"><i class="bi bi-pencil-square"></i> <?= ui('Edit') ?></a>
            </td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
