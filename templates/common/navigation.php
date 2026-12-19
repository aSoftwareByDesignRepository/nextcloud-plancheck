<?php
/**
 * PlanCheck sidebar — Check-family chrome (family parity).
 * Shared component: apps/_shared/check-shell (synced — do not edit in-app).
 *
 * @var array $_
 * @var \OCP\IL10N $l
 *
 * Params:
 *   navGroups  list of {label: string, items: list<{id,label,hint?,href,icon,active}>}
 *   settingsNav list of {id,label,hint,href,icon,active} — rendered as its own
 *               group at the end when non-empty
 *   roleLabel, brandIcon (IconCatalog name), brandTitle, brandSubtitle,
 *   footerPartial (optional absolute template path, e.g. app-feedback nav footer)
 */

use OCA\PlanCheck\Service\IconCatalog;

$navGroups = $_['navGroups'] ?? [];
$settingsItems = $_['settingsNav'] ?? [];
$roleLabel = (string)($_['roleLabel'] ?? $l->t('Viewer'));
$brandIcon = (string)($_['brandIcon'] ?? 'shield');
$appTitle = (string)($_['brandTitle'] ?? $l->t('PlanCheck'));
$appSubtitle = (string)($_['brandSubtitle'] ?? '');

$renderItems = static function (array $items) use ($l): void {
	?>
	<ul class="plc-nav__list">
		<?php foreach ($items as $item): ?>
			<li class="plc-nav__item<?php if (!empty($item['active'])): ?> is-active<?php endif; ?>">
				<a class="plc-nav__link<?php if (!empty($item['active'])): ?> is-active<?php endif; ?>"
					href="<?php p($item['href']); ?>"
					<?php if (!empty($item['active'])): ?>aria-current="page"<?php endif; ?>>
					<span class="plc-nav__icon" aria-hidden="true"><?php print_unescaped(IconCatalog::render((string)($item['icon'] ?? 'list'))); ?></span>
					<span class="plc-nav__label">
						<span class="plc-nav__name"><?php p($item['label']); ?></span>
						<?php if (!empty($item['hint'])): ?>
							<span class="plc-nav__hint"><?php p((string)$item['hint']); ?></span>
						<?php endif; ?>
					</span>
				</a>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php
};
?>
<nav id="app-navigation" class="plc-nav" role="navigation" aria-label="<?php p($appTitle); ?>">
	<a class="skip-link plc-skip-link--nav" href="#app-navigation"><?php p($l->t('Skip to navigation')); ?></a>
	<div class="plc-brand">
		<span class="plc-brand__icon" aria-hidden="true">
			<?php print_unescaped(IconCatalog::render($brandIcon, 'plc-brand__icon-svg')); ?>
		</span>
		<div class="plc-brand__text">
			<h2 class="plc-brand__title"><?php p($appTitle); ?></h2>
			<?php if ($appSubtitle !== ''): ?>
				<p class="plc-brand__subtitle"><?php p($appSubtitle); ?></p>
			<?php endif; ?>
			<span class="plc-badge plc-badge--neutral"><?php p($roleLabel); ?></span>
		</div>
	</div>
	<style nonce="<?php p($_['cspNonce'] ?? ''); ?>">
	html.plc-nav-scroll-pending #app-navigation .plc-nav__body { visibility: hidden; }
	</style>
	<script nonce="<?php p($_['cspNonce'] ?? ''); ?>">
	(function () {
		try {
			var saved = Number(sessionStorage.getItem('plc-nav-menu-scroll'));
			if (Number.isFinite(saved) && saved > 0) {
				document.documentElement.classList.add('plc-nav-scroll-pending');
			}
		} catch (e) {}
	})();
	</script>
	<div class="plc-nav__body">
		<?php foreach ($navGroups as $i => $group): ?>
			<?php if ($i > 0): ?><hr class="plc-nav__divider" role="separator" /><?php endif; ?>
			<section class="plc-nav__group" aria-labelledby="plc-nav-group-<?php p((string)$i); ?>">
				<h3 class="plc-nav__group-label" id="plc-nav-group-<?php p((string)$i); ?>"><?php p((string)($group['label'] ?? '')); ?></h3>
				<?php $renderItems($group['items'] ?? []); ?>
			</section>
		<?php endforeach; ?>
		<?php if ($settingsItems !== []): ?>
			<hr class="plc-nav__divider" role="separator" />
			<section class="plc-nav__group" aria-labelledby="plc-nav-settings">
				<h3 class="plc-nav__group-label" id="plc-nav-settings"><?php p($l->t('Settings')); ?></h3>
				<?php $renderItems($settingsItems); ?>
			</section>
		<?php endif; ?>
	</div>
	<script nonce="<?php p($_['cspNonce'] ?? ''); ?>">
	(function () {
		var KEY = 'plc-nav-menu-scroll';
		var root = document.getElementById('app-navigation');
		var menu = root && root.querySelector('.plc-nav__body');
		if (root && menu) {
			root.addEventListener('click', function (e) {
				var link = e.target && e.target.closest ? e.target.closest('a') : null;
				if (!link || !link.closest('.plc-nav__body')) {
					return;
				}
				try {
					sessionStorage.setItem(KEY, String(menu.scrollTop || 0));
				} catch (err) {}
			}, true);
		}
		if (!menu) {
			document.documentElement.classList.remove('plc-nav-scroll-pending');
			return;
		}
		var saved = 0;
		try {
			saved = Number(sessionStorage.getItem(KEY));
		} catch (e) {
			saved = 0;
		}
		if (Number.isFinite(saved) && saved > 0) {
			menu.scrollTop = saved;
		}
		// The list has no real height until the shell has finished layout.
		// Measuring here scrolls the highlighted entry the wrong way.
		function reveal() {
			if (menu.dataset.plcNavScrollReady === '1') {
				document.documentElement.classList.remove('plc-nav-scroll-pending');
				return;
			}
			var current = menu.querySelector('a[aria-current="page"]');
			if (current && typeof current.getBoundingClientRect === 'function') {
				var view = menu.getBoundingClientRect();
				var item = current.getBoundingClientRect();
				if (view && item && view.height > 0 && menu.clientHeight > 0) {
					if (item.top < view.top) {
						menu.scrollTop -= (view.top - item.top);
					} else if (item.bottom > view.bottom) {
						menu.scrollTop += (item.bottom - view.bottom);
					}
				}
			}
			menu.dataset.plcNavScrollReady = '1';
			document.documentElement.classList.remove('plc-nav-scroll-pending');
		}
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', reveal);
		} else {
			reveal();
		}
	})();
	</script>
	<?php if (!empty($_['footerPartial'])): ?>
		<?php include $_['footerPartial']; ?>
	<?php endif; ?>
</nav>
