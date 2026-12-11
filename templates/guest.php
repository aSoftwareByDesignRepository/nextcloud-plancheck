<?php /** @var array $_ @var \OCP\IL10N $l */ ?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><title><?php p($l->t('PlanCheck guest board')); ?></title></head><body>
<main><section class="plc-guest-wrap"><h1><?php p($l->t('PlanCheck guest board')); ?></h1>
<form id="plc-guest-exchange"><label><?php p($l->t('Access token')); ?> <input type="password" id="plc-guest-token" autocomplete="off" required></label><button type="submit" class="plc-btn plc-btn--primary"><?php p($l->t('Open board')); ?></button></form>
<div id="plc-guest-board"></div></section></main></body></html>
