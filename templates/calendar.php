<?php /** @var array $_ @var \OCP\IL10N $l */ ?>
<section class="plc-calendar-wrap" aria-labelledby="plc-calendar-heading">
 <h2 id="plc-calendar-heading" class="plc-sr-only"><?php p($l->t('Calendar')); ?></h2>
 <nav class="plc-segmented" aria-label="<?php p($l->t('Board views')); ?>">
  <a class="plc-segmented__item" href="<?php p($_['urls']['boardView'] ?? '#'); ?>"><?php p($l->t('Board')); ?></a>
  <a class="plc-segmented__item" href="<?php p($_['urls']['boardTimeline'] ?? '#'); ?>"><?php p($l->t('Timeline')); ?></a>
  <a class="plc-segmented__item" id="plc-calendar-link" href="<?php p($_['urls']['boardCalendar'] ?? '#'); ?>" aria-current="page"><?php p($l->t('Calendar')); ?></a>
 </nav>
 <div class="plc-calendar__controls" role="group" aria-label="<?php p($l->t('Calendar navigation')); ?>">
  <button type="button" class="plc-btn plc-btn--secondary" id="plc-cal-prev"><?php p($l->t('Previous month')); ?></button>
  <button type="button" class="plc-btn plc-btn--secondary" id="plc-cal-today"><?php p($l->t('Today')); ?></button>
  <button type="button" class="plc-btn plc-btn--secondary" id="plc-cal-next"><?php p($l->t('Next month')); ?></button>
  <p id="plc-calendar-caption" class="plc-list-head__count" aria-live="polite"></p>
 </div>
 <div id="plc-calendar-loading" aria-busy="true"><p class="plc-loading" role="status"><?php p($l->t('Loading…')); ?></p></div>
 <div id="plc-calendar-error" hidden></div>
 <div id="plc-calendar"></div>
 <section id="plc-calendar-undated-section" class="plc-calendar__undated" aria-labelledby="plc-calendar-undated-heading" hidden>
  <h3 id="plc-calendar-undated-heading" class="plc-list-head__title"><?php p($l->t('No due date')); ?></h3>
  <ul id="plc-calendar-undated" class="plc-attention-list plc-list--plain"></ul>
 </section>
</section>
