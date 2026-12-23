<?php /** @var array $_ @var \OCP\IL10N $l */ ?>
<section class="plc-dashboard" aria-labelledby="plc-dashboard-heading">
	<h2 id="plc-dashboard-heading" class="plc-sr-only"><?php p($l->t('Dashboard')); ?></h2>

	<div id="plc-dashboard-loading" aria-busy="true">
		<p class="plc-loading" role="status"><?php p($l->t('Loading…')); ?></p>
		<div class="plc-stat-strip" aria-hidden="true">
			<div class="plc-skeleton-tile"></div><div class="plc-skeleton-tile"></div><div class="plc-skeleton-tile"></div>
		</div>
	</div>

	<div id="plc-dashboard-error" hidden></div>

	<div id="plc-dashboard-stats" class="plc-stat-strip" hidden></div>

	<section id="plc-my-cards" class="plc-dashboard-section" aria-labelledby="plc-attention-heading" hidden>
		<div class="plc-list-head">
			<h3 id="plc-attention-heading" class="plc-list-head__title"><?php p($l->t('Needs attention')); ?></h3>
		</div>
		<ul id="plc-attention-list" class="plc-attention-list plc-list--plain"></ul>
		<p id="plc-attention-empty" class="plc-hint" hidden><?php p($l->t('Nothing assigned to you right now.')); ?></p>
		<p id="plc-attention-more" class="plc-hint" hidden></p>
		<p id="plc-attention-footer" class="plc-hint" hidden><a id="plc-attention-open-overview" href="<?php p($_['urls']['overview'] ?? '#'); ?>"><?php p($l->t('Open My tasks')); ?></a></p>
	</section>

	<section id="plc-boards" class="plc-dashboard-section" aria-labelledby="plc-boards-heading" hidden>
		<div class="plc-list-head">
			<h3 id="plc-boards-heading" class="plc-list-head__title"><?php p($l->t('My boards')); ?></h3>
			<span id="plc-boards-count" class="plc-list-head__count" aria-live="polite"></span>
		</div>
		<div class="plc-quick-filters">
			<span class="plc-quick-filters__label" id="plc-board-filter-label"><?php p($l->t('Boards')); ?></span>
			<div id="plc-board-pills" class="plc-filter-bar" role="radiogroup" aria-labelledby="plc-board-filter-label"></div>
			<span id="plc-board-filter-count" class="plc-list-head__count" aria-live="polite"></span>
		</div>
		<div id="plc-board-grid" class="plc-card-grid"></div>
		<p id="plc-boards-empty-filter" class="plc-hint" hidden><?php p($l->t('No boards match this filter.')); ?></p>
		<p class="plc-dashboard-new-board"><button type="button" class="plc-btn plc-btn--primary" id="plc-new-board-btn"><?php p($l->t('New board')); ?></button> <button type="button" class="plc-btn plc-btn--secondary" id="plc-new-from-template-btn"><?php p($l->t('New from template')); ?></button></p>
	</section>

	<div id="plc-dashboard-empty" class="plc-empty-state" hidden>
		<h3 class="plc-empty-state__title"><?php p($l->t('You have no boards yet')); ?></h3>
		<p class="plc-empty-state__text"><?php p($l->t('Create a board to organise cards, assign work and track what is due.')); ?></p>
		<p><button type="button" class="plc-btn plc-btn--primary plc-btn--large" id="plc-create-first-board"><?php p($l->t('Create your first board')); ?></button></p>
	</div>
</section>
