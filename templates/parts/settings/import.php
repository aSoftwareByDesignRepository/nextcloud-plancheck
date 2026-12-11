<?php /** @var array $_ @var \OCP\IL10N $l */ ?>
<div class="plc-card plc-section">
 <p><?php p($l->t('Upload a Deck JSON export. Malformed files fail before anything is written.')); ?></p>
 <form id="plc-import-form" class="plc-form" novalidate>
  <div class="plc-form-row">
   <div class="plc-file-drop" data-file-drop data-file-drop-input="plc-import-file" role="button" tabindex="0" aria-labelledby="plc-import-file-title" aria-describedby="plc-import-file-name">
    <svg class="plc-file-drop__icon" aria-hidden="true" focusable="false" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" x2="12" y1="3" y2="15"/></svg>
    <span class="plc-file-drop__title" id="plc-import-file-title"><?php p($l->t('Deck JSON file — click to choose')); ?></span>
    <span class="plc-file-drop__subtitle" id="plc-import-file-name" data-file-drop-name role="status" aria-live="polite"><?php p($l->t('or drag and drop here')); ?></span>
   </div>
   <input type="file" id="plc-import-file" name="file" accept=".json,application/json" required class="plc-visually-hidden" tabindex="-1" aria-labelledby="plc-import-file-title">
   <p id="plc-import-inline-error" class="plc-field-error" role="alert" hidden></p>
  </div>
  <div class="plc-form-row">
   <label for="plc-import-title"><?php p($l->t('Board title')); ?></label>
   <input type="text" name="title" id="plc-import-title">
   <p class="plc-hint"><?php p($l->t('Leave empty to use the title from the file.')); ?></p>
  </div>
  <div class="plc-actions">
   <button type="submit" class="plc-btn plc-btn--primary" id="plc-import-submit"><?php p($l->t('Import')); ?></button>
   <button type="button" class="plc-btn plc-btn--secondary" id="plc-import-sample"><?php p($l->t('Show sample format')); ?></button>
  </div>
 </form>
 <div id="plc-import-result" aria-live="polite"></div>
</div>
