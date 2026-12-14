<?php /** @var string $feature */ [$name, $what] = Licence::FEATURES[$feature]; ?>
<div class="top"><div><h1><?= h($name) ?> <span class="prem-badge">Premium</span></h1></div></div>
<section class="card pad prem-lock">
  <p><?= h($what) ?></p>
  <p><?= h($name) ?> <?= str_ends_with($name, 's') ? 'are' : 'is' ?> part of Onsightor Premium, with up to <?= Licence::LIMITS['sites'][1] ?> websites and <?= Licence::LIMITS['users'][1] ?> users. One licence unlocks every premium feature at once, and all your data stays on your server.</p>
  <p class="prem-acts">
    <a class="btn<?= is_demo() ? '' : ' primary' ?>" href="<?= h((string)config('premium_url', 'https://onsightor.com/premium')) ?>" target="_blank" rel="noopener">See Premium on onsightor.com</a>
  </p>
</section>
<?php if ($feature === 'cohorts'): // an example, with made-up numbers ?>
<section class="card pad prem-sample" aria-label="Example cohorts with made-up numbers">
  <p class="sub">Example with made-up numbers</p>
  <div class="tbl-wrap"><table class="tbl cohort">
    <thead><tr><th>First visit</th><th class="r">Visitors</th><?php for ($k = 1; $k <= 4; $k++): ?><th class="r">Week <?= $k ?></th><?php endfor; ?></tr></thead>
    <tbody><?php foreach ([['5 Jan', 840, [22, 14, 11, 9]], ['12 Jan', 910, [25, 16, 12]], ['19 Jan', 760, [19, 12]], ['26 Jan', 1020, [27]]] as [$wk, $n, $back]): ?>
      <tr><th scope="row"><?= $wk ?></th><td class="r num"><?= number_format($n) ?></td>
      <?php for ($k = 0; $k < 4; $k++): if (!isset($back[$k])): ?><td class="cz"></td><?php else: $ca = min(1, $back[$k] / 40); ?><td class="r cc<?= $ca > .6 ? ' hi' : '' ?>" style="--a:<?= round($ca, 3) ?>"><?= $back[$k] ?>%</td><?php endif; endfor; ?></tr>
    <?php endforeach; ?></tbody>
  </table></div>
</section>
<?php endif; ?>
<?php if ($feature === 'funnels'): // an example, with made-up numbers ?>
<section class="card pad prem-sample" aria-label="Example funnel with made-up numbers">
  <p class="sub">Example with made-up numbers</p>
  <ol class="fbars">
    <?php $ex = [['Landing page', 1200], ['Pricing', 540], ['Signup', 190], ['Purchase', 64]];
    foreach ($ex as $i => [$n, $v]): ?>
    <li>
      <div class="fbar-h"><span class="fbar-n"><?= $i + 1 ?></span> <strong><?= h($n) ?></strong></div>
      <div class="fbar-row"><div class="fbar-track"><div class="fbar" style="width:<?= round($v / 1200 * 100, 1) ?>%"></div></div>
        <span class="fbar-v"><strong><?= number_format($v) ?></strong> <span class="sub"><?= $i ? number_format($v / 1200 * 100, 1) . '%' : 'visits' ?></span></span></div>
      <?php if ($i < 3): ?><div class="fdrop sub">↓ <?= number_format($ex[$i + 1][1] / $v * 100, 1) ?>% continue · <?= number_format($v - $ex[$i + 1][1]) ?> drop off</div><?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ol>
</section>
<?php endif; ?>
