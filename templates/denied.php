<?php /** @var array $_ @var \OCP\IL10N $l */ ?>
<section class="plc-card plc-denied-card" role="alert">
 <h2><?php p($l->t('No access')); ?></h2>
 <p><?php p($l->t('You do not have access to PlanCheck on this instance. Ask an administrator if you need access.')); ?></p>
 <p><a class="plc-btn plc-btn--primary" href="<?php p($_['urls']['home'] ?? '#'); ?>"><?php p($l->t('Go to your dashboard')); ?></a></p>
</section>
