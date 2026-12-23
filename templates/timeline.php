<?php /** @var array $_ @var \OCP\IL10N $l */ ?>
<section class="plc-timeline-wrap" aria-labelledby="plc-timeline-heading">
 <h2 id="plc-timeline-heading" class="plc-sr-only"><?php p($l->t('Timeline')); ?></h2>
 <nav class="plc-segmented" aria-label="<?php p($l->t('Board views')); ?>">
  <a class="plc-segmented__item" href="<?php p($_['urls']['boardView'] ?? '#'); ?>"><?php p($l->t('Board')); ?></a>
  <a class="plc-segmented__item" id="plc-timeline-link" href="<?php p($_['urls']['boardTimeline'] ?? '#'); ?>" aria-current="page"><?php p($l->t('Timeline')); ?></a>
  <a class="plc-segmented__item" href="<?php p($_['urls']['boardCalendar'] ?? '#'); ?>"><?php p($l->t('Calendar')); ?></a>
 </nav>
 <div id="plc-timeline-loading" aria-busy="true"><p class="plc-loading" role="status"><?php p($l->t('Loading…')); ?></p></div>
 <div id="plc-timeline-error" hidden></div>
 <div id="plc-timeline"></div>
</section>
