<?php /** @var array $_ @var \OCP\IL10N $l */ ?>
<div class="plc-card plc-section">
 <h3><?php p($l->t('Boards without an owner')); ?></h3>
 <p><?php p($l->t('The former owner account no longer exists. Choose a new owner for each board.')); ?></p>
 <div id="plc-orphans" aria-live="polite"><p class="plc-hint"><?php p($l->t('Loading…')); ?></p></div>
</div>
<?php include __DIR__ . '/transfer.php'; ?>
