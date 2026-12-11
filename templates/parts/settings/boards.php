<?php /** @var array $_ @var \OCP\IL10N $l */ ?>
<div class="plc-card plc-section">
 <form id="plc-boards-form" novalidate>
  <div class="plc-form-row">
   <label class="plc-switch-label"><input type="hidden" name="evidenceChainDefault" value="0"><input type="checkbox" name="evidenceChainDefault" id="plc-chain-default" value="1"> <?php p($l->t('Evidence chain default for new boards')); ?></label>
   <p class="plc-hint"><?php p($l->t('New boards start with the hash-chained evidence log on.')); ?></p>
  </div>
  <div class="plc-form-row">
   <label for="plc-attach-mb"><?php p($l->t('Attachment max size (MB)')); ?></label>
   <input type="number" name="attachmentMaxMb" id="plc-attach-mb" min="1" max="500">
   <p class="plc-hint"><?php p($l->t('Largest single file a card attachment may have, between 1 and 500 MB.')); ?></p>
  </div>
  <div class="plc-actions">
   <button type="submit" class="plc-btn plc-btn--primary" id="plc-save-boards"><?php p($l->t('Save board defaults')); ?></button>
  </div>
 </form>
</div>
