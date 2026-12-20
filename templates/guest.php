<?php /** @var array $_ @var \OCP\IL10N $l */ ?>
<main><section class="plc-guest-wrap"><h1><?php p($l->t('PlanCheck guest board')); ?></h1>
<form id="plc-guest-exchange"><label><?php p($l->t('Access token')); ?> <input type="password" id="plc-guest-token" class="plc-input" autocomplete="off" required></label><button type="submit" class="plc-btn plc-btn--primary"><?php p($l->t('Open board')); ?></button></form>
<div id="plc-guest-board"
 data-l-comment="<?php p($l->t('Comment')); ?>"
 data-l-notfound="<?php p($l->t('Not found.')); ?>"
 data-l-activity="<?php p($l->t('Activity')); ?>"
 data-l-noactivity="<?php p($l->t('No activity yet.')); ?>"
 data-l-moved="<?php p($l->t('Card moved')); ?>"
 data-l-checkdone="<?php p($l->t('Checklist item completed')); ?>"
 data-l-checkreopen="<?php p($l->t('Checklist item reopened')); ?>"></div></section></main>
