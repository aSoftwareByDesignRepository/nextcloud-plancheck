<?php /** @var array $_ @var \OCP\IL10N $l */ ?>
<div class="plc-card plc-section">
 <form id="plc-personal-form" novalidate>
  <div class="plc-form-row">
   <label class="plc-switch-label"><input type="hidden" name="notifOptout" value="0"><input type="checkbox" name="notifOptout" id="plc-notif-optout" value="1"> <?php p($l->t('Pause notifications for me')); ?></label>
   <p class="plc-hint"><?php p($l->t('You will not receive PlanCheck notifications while this is on.')); ?></p>
  </div>
  <div class="plc-form-row">
   <label class="plc-switch-label"><input type="checkbox" name="shortcutsEnabled" id="plc-shortcuts-enabled" value="1"> <?php p($l->t('Enable keyboard shortcuts')); ?></label>
   <p class="plc-hint"><?php p($l->t('Single-key shortcuts work on boards. Press ? to see the list.')); ?></p>
  </div>
  <div class="plc-form-row">
   <h3 class="plc-card-detail__title"><?php p($l->t('History')); ?></h3>
   <p class="plc-hint"><?php p($l->t("Choose which changes appear in a card's History.")); ?></p>
   <div id="plc-history-verbs" class="plc-form"></div>
   <button type="button" class="plc-btn plc-btn--tertiary" id="plc-history-verbs-show-all"><?php p($l->t('Show all')); ?></button>
  </div>
  <div class="plc-actions">
   <button type="submit" class="plc-btn plc-btn--primary" id="plc-save-personal"><?php p($l->t('Save personal settings')); ?></button>
  </div>
 </form>
 <div class="plc-form-row">
  <p id="plc-teacher-state" role="status" aria-live="polite"></p>
  <button type="button" class="plc-btn plc-btn--secondary" id="plc-teacher-show"><?php p($l->t('Show board tip again')); ?></button>
 </div>
</div>
