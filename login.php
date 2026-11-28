<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/csrf.php';

if (!empty($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';

    $stmt = $pdo->prepare('SELECT id, name, password_hash FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if ($user && password_verify($password, $user['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['user_name'] = $user['name'];
        header('Location: index.php');
        exit;
    } else {
        $error = 'Invalid email or password.';
    }
}

require_once __DIR__ . '/includes/header.php';
?>
<div class="auth-wrap">
  <div class="auth-card">
    <div class="pos-card p-4">
      <div class="text-center mb-4">
        <span class="brand-mark mb-3"><i class="bi bi-shop"></i></span>
        <h1 class="h3 fw-bold mb-1"><?= ui('Sign In') ?></h1>
        <div class="text-muted small"><?= ui('Sign in with your cashier or admin account.') ?></div>
      </div>

      <?php if ($error !== ''): ?>
        <div class="alert alert-danger py-2 small"><?= ui($error) ?></div>
      <?php endif; ?>

      <form method="post">
        <?= csrf_field() ?>
        <div class="mb-3">
          <label class="form-label fw-semibold" for="login-email"><?= ui('Email') ?></label>
          <input type="email" id="login-email" name="email" autocomplete="username" class="form-control" placeholder="name@example.com" required autofocus>
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold"><?= ui('Password') ?></label>
          <input type="password" name="password" class="form-control" placeholder="••••••••" required>
        </div>
        <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold"><i class="bi bi-box-arrow-in-right"></i> <?= ui('Login') ?></button>
      </form>

      <hr class="my-4">
      <div class="text-center small">
        <span class="text-muted"><?= ui('Need an account?') ?></span>
        <a href="register.php" class="fw-semibold text-decoration-none"><i class="bi bi-person-plus"></i> <?= ui('Register here') ?></a>
      </div>
    </div>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
