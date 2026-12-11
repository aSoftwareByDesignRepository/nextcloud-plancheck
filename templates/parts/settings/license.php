<?php /** @var array $_ @var \OCP\IL10N $l */ ?>
<div class="plc-card plc-section">
 <p id="plc-license-state" role="status" aria-live="polite"><?php p($l->t('Checking license status…')); ?></p>
 <form id="plc-license-form" novalidate>
  <div class="plc-form-row">
   <label for="plc-license-key"><?php p($l->t('PLC2 license key')); ?></label>
   <input type="password" name="licenseKey" id="plc-license-key" autocomplete="off">
   <p class="plc-hint"><?php p($l->t('Paste a new key to replace the stored one. The stored key is never shown again.')); ?></p>
  </div>
  <div class="plc-actions">
   <button type="submit" class="plc-btn plc-btn--primary" id="plc-save-license"><?php p($l->t('Save license key')); ?></button>
  </div>
 </form>
</div>
