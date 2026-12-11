<?php /** @var array $_ @var \OCP\IL10N $l */ ?>
<section class="plc-settings-wrap">
<?php if (!empty($_['settingsDenied'])): ?>
 <div class="plc-card plc-settings-denied" role="alert">
  <h2><?php p($l->t('No access to this settings page')); ?></h2>
  <p><?php p($l->t('This page is for app admins. Your own settings are under Personal.')); ?></p>
  <p><a class="plc-btn plc-btn--primary" href="<?php p($_['urls']['settingsPersonal']); ?>"><?php p($l->t('Go to your personal settings')); ?></a></p>
 </div>
<?php else: ?>
 <nav class="plc-settings-chips" aria-label="<?php p($l->t('Settings pages')); ?>">
  <ul class="plc-settings-chips__list">
  <?php foreach (($_['settingsNav'] ?? []) as $item): ?>
   <li><a class="plc-settings-chip<?php if (!empty($item['active'])): ?> is-active<?php endif; ?>" href="<?php p($item['href']); ?>"<?php if (!empty($item['active'])): ?> aria-current="page"<?php endif; ?>><?php p($item['label']); ?></a></li>
  <?php endforeach; ?>
  </ul>
 </nav>
 <?php
 $partial = (string)($_['settingsPartial'] ?? '');
 $allowedPartials = ['access', 'boards', 'license', 'import', 'administration', 'personal', 'support'];
 if (in_array($partial, $allowedPartials, true)) {
   include __DIR__ . '/parts/settings/' . $partial . '.php';
 }
 ?>
<?php endif; ?>
</section>
