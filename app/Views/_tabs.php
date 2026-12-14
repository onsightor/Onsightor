<?php /** Tabs of a report. A Premium tab this copy doesn't have leads to its Premium page. @var array $report @var string $tab */ ?>
  <nav class="tabs">
    <?php foreach ($report[1] as $k => $label): $lock = $k === 'cohorts' && !onsightor_has('cohorts'); ?>
      <a href="<?= h($lock ? View::url(['p' => 'premium', 'f' => 'cohorts']) : View::here(['tab' => $k, 'q' => null, 'sort' => null, 'dir' => null, 'pg' => null])) ?>" class="<?= $k === $tab ? 'on' : '' ?>"<?= $k === $tab ? ' aria-current="true"' : '' ?>><?= h($label) ?><?= $k === 'cohorts' ? premium_label('cohorts') : '' ?></a>
    <?php endforeach; ?>
  </nav>
