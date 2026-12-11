<?php /** @var array $_ @var \OCP\IL10N $l */ ?>
<div class="plc-card plc-section">
 <form id="plc-access-form" novalidate>
  <fieldset class="plc-form-row">
   <legend><?php p($l->t('Mode')); ?></legend>
   <div class="plc-choice-cards">
    <label class="plc-choice-card">
     <input type="radio" name="accessMode" id="plc-access-open" value="open">
     <span class="plc-choice-card__copy"><span class="plc-choice-card__title"><?php p($l->t('Open')); ?></span><span class="plc-choice-card__hint"><?php p($l->t('Every logged-in user can open PlanCheck.')); ?></span></span>
    </label>
    <label class="plc-choice-card">
     <input type="radio" name="accessMode" id="plc-access-restricted" value="restricted">
     <span class="plc-choice-card__copy"><span class="plc-choice-card__title"><?php p($l->t('Restricted')); ?></span><span class="plc-choice-card__hint"><?php p($l->t('Only the lists below can open PlanCheck.')); ?></span></span>
    </label>
   </div>
   <p class="plc-hint" id="plc-access-restricted-warning" hidden><?php p($l->t('With Restricted and empty lists, only app admins can open PlanCheck.')); ?></p>
  </fieldset>

  <div class="plc-form-row plc-picker-field" id="plc-allowed-users-field">
   <label for="plc-allowed-users-input"><?php p($l->t('Allowed users')); ?></label>
   <p class="plc-hint"><?php p($l->t('Start typing a name, then pick the person. Type at least 2 characters.')); ?></p>
   <input type="text" id="plc-allowed-users-input" name="allowedUsers" role="combobox" aria-expanded="false" aria-controls="plc-allowed-users-results" aria-autocomplete="list" autocomplete="off">
   <ul id="plc-allowed-users-results" class="plc-picker__results" role="listbox" aria-label="<?php p($l->t('User search results')); ?>" hidden></ul>
   <ul id="plc-allowed-users-chips" class="plc-chip-list" aria-label="<?php p($l->t('Allowed users selected')); ?>"></ul>
  </div>

  <div class="plc-form-row plc-picker-field" id="plc-allowed-groups-field">
   <label for="plc-allowed-groups-input"><?php p($l->t('Allowed groups')); ?></label>
   <p class="plc-hint"><?php p($l->t('Start typing a group name, then pick the group. Type at least 2 characters.')); ?></p>
   <input type="text" id="plc-allowed-groups-input" name="allowedGroups" role="combobox" aria-expanded="false" aria-controls="plc-allowed-groups-results" aria-autocomplete="list" autocomplete="off">
   <ul id="plc-allowed-groups-results" class="plc-picker__results" role="listbox" aria-label="<?php p($l->t('Group search results')); ?>" hidden></ul>
   <ul id="plc-allowed-groups-chips" class="plc-chip-list" aria-label="<?php p($l->t('Allowed groups selected')); ?>"></ul>
  </div>

  <div class="plc-form-row plc-picker-field">
   <label for="plc-app-admins-input"><?php p($l->t('App admins')); ?></label>
   <p class="plc-hint"><?php p($l->t('People who can administer PlanCheck (in addition to Nextcloud admins).')); ?></p>
   <input type="text" id="plc-app-admins-input" name="appAdminUsers" role="combobox" aria-expanded="false" aria-controls="plc-app-admins-results" aria-autocomplete="list" autocomplete="off">
   <ul id="plc-app-admins-results" class="plc-picker__results" role="listbox" aria-label="<?php p($l->t('App admin search results')); ?>" hidden></ul>
   <ul id="plc-app-admins-chips" class="plc-chip-list" aria-label="<?php p($l->t('App admins selected')); ?>"></ul>
  </div>

  <div class="plc-form-row plc-picker-field">
   <label for="plc-app-admin-group-input"><?php p($l->t('App admin group')); ?></label>
   <p class="plc-hint"><?php p($l->t('One group whose members administer PlanCheck. Optional.')); ?></p>
   <input type="text" id="plc-app-admin-group-input" name="appAdminGroup" role="combobox" aria-expanded="false" aria-controls="plc-app-admin-group-results" aria-autocomplete="list" autocomplete="off">
   <ul id="plc-app-admin-group-results" class="plc-picker__results" role="listbox" aria-label="<?php p($l->t('Group search results')); ?>" hidden></ul>
   <p class="plc-hint" id="plc-app-admin-group-selected" hidden></p>
   <button type="button" class="plc-btn plc-btn--tertiary" id="plc-app-admin-group-clear" hidden><?php p($l->t('Clear group')); ?></button>
  </div>

  <div class="plc-form-row">
   <label class="plc-switch-label"><input type="hidden" name="guestPortalEnabled" value="0"><input type="checkbox" name="guestPortalEnabled" id="plc-guest-enabled" value="1"> <?php p($l->t('Guest portal enabled')); ?></label>
   <p class="plc-hint"><?php p($l->t('Guests can open a shared board with a token link.')); ?></p>
  </div>

  <div class="plc-actions">
   <button type="submit" class="plc-btn plc-btn--primary" id="plc-save-access"><?php p($l->t('Save access')); ?></button>
  </div>
 </form>
</div>
