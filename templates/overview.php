<?php /** @var array $_ @var \OCP\IL10N $l */ ?>
<section class="plc-overview" aria-labelledby="plc-overview-heading">
	<h2 id="plc-overview-heading" class="plc-sr-only"><?php p($l->t('My tasks')); ?></h2>

	<nav class="plc-segmented plc-overview-lenses" aria-label="<?php p($l->t('Overview lenses')); ?>">
		<a class="plc-segmented__item" id="plc-lens-my" href="?view=my"><?php p($l->t('My tasks')); ?></a>
		<a class="plc-segmented__item" id="plc-lens-person" href="?view=person"><?php p($l->t('By person')); ?></a>
		<a class="plc-segmented__item" id="plc-lens-boards" href="?view=boards"><?php p($l->t('Boards')); ?></a>
	</nav>

	<div id="plc-overview-loading" aria-busy="true">
		<p class="plc-loading" role="status"><?php p($l->t('Loading…')); ?></p>
		<div class="plc-stat-strip" aria-hidden="true">
			<div class="plc-skeleton-tile"></div><div class="plc-skeleton-tile"></div><div class="plc-skeleton-tile"></div><div class="plc-skeleton-tile"></div>
		</div>
	</div>

	<div id="plc-overview-error" hidden></div>

	<div id="plc-overview-zero" class="plc-empty-state" hidden>
		<h3 class="plc-empty-state__title"><?php p($l->t('You have no boards yet')); ?></h3>
		<p class="plc-empty-state__text"><?php p($l->t('Create a board to organise cards, assign work and track what is due.')); ?></p>
		<p><a class="plc-btn plc-btn--primary plc-btn--large" href="<?php p($_['urls']['home'] ?? '#'); ?>"><?php p($l->t('Create your first board')); ?></a></p>
	</div>

	<div id="plc-overview-empty" class="plc-empty-state" hidden>
		<h3 class="plc-empty-state__title"><?php p($l->t('Nothing is assigned to you right now.')); ?></h3>
		<p><a class="plc-btn plc-btn--secondary" href="<?php p($_['urls']['home'] ?? '#'); ?>"><?php p($l->t('Browse your boards')); ?></a></p>
	</div>

	<div id="plc-overview-main" hidden>
		<div id="plc-overview-stats" class="plc-stat-strip"></div>

		<div id="plc-overview-controls" class="plc-overview-controls">
			<div id="plc-overview-filters" class="plc-quick-filters">
				<span class="plc-quick-filters__label" id="plc-overview-filter-label"><?php p($l->t('Show')); ?></span>
				<div id="plc-overview-filter-pills" class="plc-filter-bar" role="group" aria-labelledby="plc-overview-filter-label"></div>
				<span id="plc-overview-filter-count" class="plc-list-head__count" aria-live="polite"></span>
			</div>
			<div id="plc-overview-mode-row" class="plc-overview-mode-row">
				<div class="plc-filter-bar" role="group" aria-label="<?php p($l->t('Display mode')); ?>">
					<button type="button" class="plc-filter" id="plc-mode-list" aria-pressed="true"><?php p($l->t('List')); ?></button>
					<button type="button" class="plc-filter" id="plc-mode-horizon" aria-pressed="false"><?php p($l->t('Horizon')); ?></button>
				</div>
				<div id="plc-overview-window-pills" class="plc-filter-bar" role="group" aria-label="<?php p($l->t('Horizon window')); ?>" hidden>
					<button type="button" class="plc-filter" data-window="7" aria-pressed="false">7 <?php p($l->t('days')); ?></button>
					<button type="button" class="plc-filter" data-window="14" aria-pressed="true">14 <?php p($l->t('days')); ?></button>
					<button type="button" class="plc-filter" data-window="30" aria-pressed="false">30 <?php p($l->t('days')); ?></button>
				</div>
			</div>
		</div>

		<div id="plc-overview-person-head" hidden></div>

		<div id="plc-overview-groups"></div>
		<div id="plc-overview-horizon" hidden></div>

		<section id="plc-overview-people-section" aria-labelledby="plc-overview-people-heading" hidden>
			<div class="plc-list-head">
				<h3 id="plc-overview-people-heading" class="plc-list-head__title"><?php p($l->t('Workload by person')); ?></h3>
				<span id="plc-overview-people-count" class="plc-list-head__count" aria-live="polite"></span>
			</div>
			<ul id="plc-overview-people" class="plc-attention-list plc-list--plain"></ul>
			<p id="plc-overview-people-more" class="plc-hint" hidden></p>
		</section>

		<section id="plc-overview-boards-section" aria-labelledby="plc-overview-boards-heading" hidden>
			<div class="plc-list-head">
				<h3 id="plc-overview-boards-heading" class="plc-list-head__title"><?php p($l->t('Boards')); ?></h3>
				<span id="plc-overview-boards-count" class="plc-list-head__count" aria-live="polite"></span>
			</div>
			<ul id="plc-overview-boards" class="plc-attention-list plc-list--plain"></ul>
			<p id="plc-overview-archived" class="plc-hint" hidden></p>
		</section>

		<p id="plc-overview-truncated" class="plc-hint" role="status" hidden></p>
		<p id="plc-overview-updated" class="plc-hint"></p>
	</div>
</section>
