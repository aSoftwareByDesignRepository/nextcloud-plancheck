<?php
/** @var array $_ @var \OCP\IL10N $l */
use OCA\PlanCheck\Service\IconCatalog;
?>
<section class="plc-board-wrap" aria-labelledby="plc-board-heading">
 <h2 id="plc-board-heading" class="plc-sr-only"><?php p($l->t('Board')); ?></h2>

 <div class="plc-board-toolbar" role="toolbar" aria-label="<?php p($l->t('Board tools')); ?>">
  <nav class="plc-segmented" aria-label="<?php p($l->t('Board views')); ?>">
   <a class="plc-segmented__item" href="<?php p($_['urls']['boardView'] ?? '#'); ?>" aria-current="page"><?php p($l->t('Board')); ?></a>
   <a class="plc-segmented__item" id="plc-timeline-link" href="<?php p($_['urls']['boardTimeline'] ?? '#'); ?>"><?php p($l->t('Timeline')); ?></a>
  </nav>

  <div class="plc-board-filters-row">
   <div id="plc-board-filters" class="plc-board-filters"></div>
   <span id="plc-filter-count" class="plc-list-head__count" aria-live="polite"></span>
   <button type="button" class="plc-btn plc-btn--tertiary" id="plc-clear-filters" hidden><?php p($l->t('Clear filters')); ?></button>
  </div>

  <span class="plc-board-toolbar__spacer"></span>
  <button type="button" class="plc-btn plc-btn--secondary" id="plc-share-btn" hidden><?php p($l->t('Share')); ?></button>
  <button type="button" class="plc-btn plc-btn--secondary" id="plc-board-actions-btn" hidden><?php p($l->t('Board actions')); ?></button>
  <button type="button" class="plc-btn plc-btn--secondary" id="plc-add-column-btn" hidden><?php p($l->t('Add column')); ?></button>
 </div>

 <p class="plc-hint" id="plc-teacher"<?php if(!empty($_['teacherDismissed'])): ?> hidden<?php endif; ?>><?php p($l->t('Drag cards between columns — or open a card to move it.')); ?> <button type="button" id="plc-teacher-dismiss" class="plc-btn plc-btn--tertiary"><?php p($l->t('Dismiss')); ?></button></p>

 <div id="plc-column-switcher" class="plc-column-switcher" role="group" aria-label="<?php p($l->t('Columns')); ?>" hidden></div>

 <div id="plc-board-loading" aria-busy="true"><p class="plc-loading" role="status"><?php p($l->t('Loading…')); ?></p></div>
 <div id="plc-board-error" hidden></div>

 <div id="plc-board" class="plc-board" role="region" aria-labelledby="plc-board-heading"></div>

 <section id="plc-chain-panel" hidden>
  <div id="plc-chain-body"></div>
 </section>

 <section class="plc-card plc-activity-panel" id="plc-activity-panel" hidden>
  <details id="plc-activity">
   <summary id="plc-activity-heading"><?php p($l->t('Activity')); ?></summary>
   <ol id="plc-activity-list" class="plc-activity-list"></ol>
  </details>
 </section>

 <section class="plc-card plc-guest-panel" id="plc-guest-panel" aria-labelledby="plc-guest-heading" hidden>
  <details id="plc-guest-details">
   <summary id="plc-guest-heading"><?php p($l->t('Guest access')); ?></summary>
   <div id="plc-guest-body"></div>
  </details>
 </section>

  <!-- §3.3.1: JS-rendered icons come from PHP templates via IconCatalog,
       never forked SVG paths in JS. Cloned into icon-only buttons. -->
  <template data-plc-icon="menu"><?php print_unescaped(IconCatalog::render('menu')); ?></template>
  <template data-plc-icon="calendar"><?php print_unescaped(IconCatalog::render('calendar')); ?></template>
  <template data-plc-icon="check-circle"><?php print_unescaped(IconCatalog::render('check-circle')); ?></template>
  <template data-plc-icon="calendar-clock"><?php print_unescaped(IconCatalog::render('calendar-clock')); ?></template>
  <template data-plc-icon="file-text"><?php print_unescaped(IconCatalog::render('file-text')); ?></template>
  <template data-plc-icon="paperclip"><?php print_unescaped(IconCatalog::render('paperclip')); ?></template>
</section>
