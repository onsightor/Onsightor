<?php /** Shared link: password page, or a short message (not found, ended, paused, not shared). */ ?>
<?php if (!empty($password)): ?>
<form method="post" action="share.php?t=<?= h($token) ?>" class="card auth">
  <div class="brand dark"><span class="logo"></span><?= h($heading) ?></div>
  <h1>Shared report</h1>
  <p class="sub">This report is protected. Enter the password you were given.</p>
  <?php if (!empty($error)): ?><div class="flash err"><?= h($error) ?></div><?php endif; ?>
  <label>Password<input type="password" name="password" autocomplete="current-password" required autofocus></label>
  <button class="btn primary" type="submit">Open the report</button>
</form>
<?php elseif (!empty($shared)): ?>
<div class="top"><h1><?= h($heading) ?></h1></div>
<section class="card pad"><p><?= h($msg) ?></p><?php if (!empty($back)): ?><p><a class="btn" href="<?= h($back) ?>">Back to the shared report</a></p><?php endif; ?></section>
<?php else: ?>
<div class="card auth">
  <div class="brand dark"><span class="logo"></span><?= h(app_name()) ?></div>
  <h1><?= h($heading) ?></h1>
  <p><?= h($msg) ?></p>
</div>
<?php endif; ?>
