<?php
/**
 * Settings sub-page: Transfer configuration (test → production).
 * Two cards — Export (passphrase → .nctransfer download) and Import
 * (mode → file → passphrase → mandatory dry-run → confirm) — plus the
 * "Last transfer" receipt line. The report dialog is a native <dialog>.
 *
 * Synced from apps/_shared/config-transfer — do not edit app-side.
 *
 * @var array $_
 * @var \OCP\IL10N $l
 */
$isSystemAdmin = !empty($_['isSystemAdmin']);
$lastReceipt = is_array($_['transferLastReceipt'] ?? null) ? $_['transferLastReceipt'] : null;
?>
<div class="plc-page-stack">
<section class="plc-card plc-section" aria-labelledby="plc-xfer-export-h" id="plc-transfer-export-card">
	<header class="plc-section__header">
		<div>
			<h2 id="plc-xfer-export-h"><?php p($l->t('Export configuration')); ?></h2>
			<p class="plc-section__sub"><?php p(!empty($_['transferExportBlurb']) ? (string)$_['transferExportBlurb'] : $l->t('Download all settings, catalogues and business data as one encrypted file — then import it on your production instance.')); ?></p>
		</div>
	</header>
	<div class="plc-callout plc-callout--info" role="note">
		<p><strong><?php p($l->t('Secrets are never included.')); ?></strong>
		<?php p($l->t('Passwords, tokens and salts stay on this instance — the file is encrypted and still does not carry them. It does contain user and group names: handle it like personal data.')); ?></p>
	</div>
	<form id="plc-transfer-export-form" class="plc-form" novalidate>
		<div class="plc-form-row">
			<label for="plc-transfer-passphrase"><?php p($l->t('Encryption passphrase')); ?></label>
			<div class="plc-input-group">
				<input type="password" id="plc-transfer-passphrase" name="passphrase" autocomplete="new-password" required minlength="12" aria-describedby="plc-transfer-passphrase-hint plc-transfer-passphrase-strength">
				<button type="button" class="plc-btn plc-btn--ghost" id="plc-transfer-passphrase-toggle" aria-pressed="false"><?php p($l->t('Show')); ?></button>
				<button type="button" class="plc-btn plc-btn--secondary" id="plc-transfer-passphrase-generate"><?php p($l->t('Generate')); ?></button>
			</div>
			<p class="plc-form-row__hint" id="plc-transfer-passphrase-hint"><?php p($l->t('At least 12 characters. Without this passphrase the file cannot be restored — store it safely.')); ?></p>
			<p class="plc-form-row__hint plc-transfer-strength" id="plc-transfer-passphrase-strength" role="status" aria-live="polite"></p>
		</div>
		<div class="plc-actions">
			<button type="submit" class="plc-btn plc-btn--primary" id="plc-transfer-export-btn">
				<?php p($l->t('Download encrypted transfer file')); ?>
			</button>
		</div>
	</form>
</section>

<section class="plc-card plc-section" aria-labelledby="plc-xfer-import-h" id="plc-transfer-import-card">
	<header class="plc-section__header">
		<div>
			<h2 id="plc-xfer-import-h"><?php p($l->t('Import configuration')); ?></h2>
			<p class="plc-section__sub"><?php p($l->t('Pick a transfer file, enter its passphrase, review the preview — then confirm. Nothing is written before you confirm.')); ?></p>
		</div>
	</header>
	<?php if ($lastReceipt !== null): ?>
	<p class="plc-transfer-last" id="plc-transfer-last">
		<?php p($l->t('Last transfer')); ?>:
		<strong><?php p((string)($lastReceipt['at'] ?? '—')); ?></strong>
		· <?php
			$transferMode = (string)($lastReceipt['mode'] ?? '');
			if ($transferMode === 'merge') {
				p($l->t('Merge'));
			} elseif ($transferMode === 'replace') {
				p($l->t('Replace'));
			} else {
				p($transferMode !== '' ? $transferMode : '—');
			}
		?>
		· <?php p(($lastReceipt['result'] ?? '') === 'applied' ? $l->t('applied') : $l->t('failed')); ?>
		<?php if (($lastReceipt['snapshotId'] ?? null) !== null): ?>
			· <?php p($l->t('undo via snapshot')); ?> <code><?php p((string)$lastReceipt['snapshotId']); ?></code>
		<?php endif; ?>
	</p>
	<?php endif; ?>
	<form id="plc-transfer-import-form" class="plc-form" novalidate>
		<fieldset class="plc-form-row plc-fieldset" aria-describedby="plc-transfer-replace-hint">
			<legend><?php p($l->t('Mode')); ?></legend>
			<div class="plc-choice-cards">
				<label class="plc-choice-card">
					<input type="radio" name="mode" value="merge" checked>
					<span class="plc-choice-card__copy">
						<span class="plc-choice-card__title"><?php p($l->t('Merge')); ?></span>
						<span class="plc-choice-card__hint"><?php p($l->t('add and update; nothing is deleted')); ?></span>
					</span>
				</label>
				<label class="plc-choice-card plc-choice-card--danger">
					<input type="radio" name="mode" value="replace" <?php if (!$isSystemAdmin): ?>disabled<?php endif; ?>>
					<span class="plc-choice-card__copy">
						<span class="plc-choice-card__title"><?php p($l->t('Replace')); ?></span>
						<span class="plc-choice-card__hint"><?php p($l->t('make identical to the file; prod-only rows are deleted')); ?></span>
					</span>
				</label>
			</div>
			<p class="plc-form-row__hint" id="plc-transfer-replace-hint">
				<?php if ($isSystemAdmin): ?>
					<?php p($l->t('Replace needs maintenance mode ON (occ maintenance:mode --on) — you will type REPLACE in the preview to confirm.')); ?>
				<?php else: ?>
					<?php p($l->t('Replace is available to Nextcloud system administrators only.')); ?>
				<?php endif; ?>
			</p>
		</fieldset>
		<div class="plc-form-row">
			<label id="plc-transfer-file-label" for="plc-transfer-file"><?php p($l->t('Transfer file')); ?></label>
			<div class="plc-transfer-dropzone" id="plc-transfer-dropzone"
				role="button" tabindex="0"
				aria-labelledby="plc-transfer-file-label"
				aria-describedby="plc-transfer-file-name">
				<?php /* IconCatalog 'upload' is not synced into every consumer — inline the same Lucide stroke. */ ?>
				<svg class="plc-transfer-dropzone__icon" aria-hidden="true" focusable="false" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" x2="12" y1="3" y2="15"/></svg>
				<span class="plc-transfer-dropzone__title"><?php p($l->t('Transfer file')); ?></span>
				<span class="plc-transfer-dropzone__subtitle" id="plc-transfer-file-name" role="status" aria-live="polite"><?php p($l->t('Pick a transfer file, enter its passphrase, review the preview — then confirm. Nothing is written before you confirm.')); ?></span>
			</div>
			<input type="file" id="plc-transfer-file" name="file" accept=".nctransfer,application/json" class="plc-visually-hidden" tabindex="-1">
		</div>
		<div class="plc-form-row">
			<label for="plc-transfer-import-passphrase"><?php p($l->t('File passphrase')); ?></label>
			<div class="plc-input-group">
				<input type="password" id="plc-transfer-import-passphrase" name="import_passphrase" autocomplete="off">
				<button type="button" class="plc-btn plc-btn--ghost" id="plc-transfer-import-passphrase-toggle" aria-pressed="false"><?php p($l->t('Show')); ?></button>
			</div>
		</div>
		<div id="plc-transfer-import-status" class="plc-form-row__hint" role="status" aria-live="polite"></div>
	</form>
</section>
</div>

<dialog id="plc-transfer-report" class="plc-dialog plc-transfer-report" aria-labelledby="plc-transfer-report-h">
	<div class="plc-dialog__body">
		<h3 id="plc-transfer-report-h"><?php p($l->t('Import preview')); ?></h3>
		<p id="plc-transfer-report-verdict" class="plc-transfer-report__verdict"></p>
		<p id="plc-transfer-report-file" class="plc-form-row__hint"></p>
		<div id="plc-transfer-report-groups"></div>
	</div>
	<footer class="plc-dialog__footer">
		<div id="plc-transfer-replace-confirm" class="plc-form-row" hidden>
			<label for="plc-transfer-replace-token"><?php p($l->t('Type REPLACE to confirm')); ?></label>
			<input type="text" id="plc-transfer-replace-token" autocomplete="off" spellcheck="false" placeholder="REPLACE">
		</div>
		<div class="plc-actions">
			<button type="button" class="plc-btn plc-btn--secondary" id="plc-transfer-cancel" value="cancel"><?php p($l->t('Cancel')); ?></button>
			<button type="button" class="plc-btn plc-btn--primary" id="plc-transfer-confirm"><?php p($l->t('Apply import')); ?></button>
		</div>
	</footer>
</dialog>

<dialog id="plc-transfer-progress" class="plc-dialog" aria-labelledby="plc-transfer-progress-h" aria-live="polite">
	<div class="plc-dialog__body">
		<h3 id="plc-transfer-progress-h"><?php p($l->t('Applying import')); ?></h3>
		<progress id="plc-transfer-progress-bar" max="100" value="0"></progress>
		<p id="plc-transfer-progress-text"><?php p($l->t('Starting…')); ?></p>
		<p class="plc-form-row__hint"><?php p($l->t('You can close this — the result is saved and shown under “Last transfer”.')); ?></p>
	</div>
</dialog>

<div id="plc-transfer-result-live" class="plc-visually-hidden" role="status" aria-live="polite"></div>
