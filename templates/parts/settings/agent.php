<?php
/** Synced from _shared/agent-auth — do not edit app-side. */

declare(strict_types=1);

/**
 * "AI access (MCP)" settings section — pack partial.
 *
 * Expects $agentAccess from AgentSettingsPayload::payload(). Renders
 * nothing when the user may neither mint nor see tokens (nav-gate, not a
 * disabled state). All IDs/classes use the app prefix (plc).
 *
 * @var \OCP\IL10N $l
 * @var array $agentAccess
 */

$agentAccess = is_array($agentAccess ?? null) ? $agentAccess : [];
if (($agentAccess['visible'] ?? false) !== true) {
	return;
}

$plc_state = [
	'appId' => (string)($agentAccess['appId'] ?? ''),
	'agentHeader' => (string)($agentAccess['agentHeader'] ?? ''),
	'ncUrl' => (string)($agentAccess['ncUrl'] ?? ''),
	'isAdmin' => (bool)($agentAccess['isAdmin'] ?? false),
	'canMint' => (bool)($agentAccess['canMint'] ?? false),
	'selfMintEnabled' => (bool)($agentAccess['selfMintEnabled'] ?? false),
	'tokens' => $agentAccess['tokens'] ?? [],
	'presets' => $agentAccess['presets'] ?? ['read' => [], 'act' => []],
	'allScopes' => $agentAccess['allScopes'] ?? [],
	'scopeLabels' => $agentAccess['scopeLabels'] ?? [],
];
$plc_tokens = is_array($plc_state['tokens']) ? $plc_state['tokens'] : [];
?>
<section class="plc-section plc-agent" id="plc-agent-access" aria-labelledby="plc-agent-h">
	<h2 class="plc-section-title" id="plc-agent-h"><?php p($l->t('AI access (MCP)')); ?></h2>
	<p class="plc-section-intro">
		<?php p($l->t('Connect an AI assistant to this app with a scoped token. The token works only for this app — never for your files, mail, or other apps.')); ?>
	</p>
	<div id="plc-agent-live" class="plc-visually-hidden" aria-live="polite"></div>

	<?php if ($plc_tokens === []): ?>
	<div class="plc-agent-empty" id="plc-agent-empty">
		<p class="plc-agent-empty__text"><?php p($l->t('No AI access yet.')); ?></p>
		<?php if ($plc_state['canMint']): ?>
		<button type="button" class="plc-btn plc-btn--primary" id="plc-agent-connect"><?php p($l->t('Connect your AI')); ?></button>
		<?php endif; ?>
	</div>
	<?php else: ?>
	<div class="plc-table-wrap plc-agent-tablewrap" tabindex="0" role="region" aria-labelledby="plc-agent-h">
		<table class="plc-agent-table plc-table--cards" id="plc-agent-table">
			<thead>
				<tr>
					<th scope="col"><?php p($l->t('Label')); ?></th>
					<th scope="col"><?php p($l->t('Scopes')); ?></th>
					<th scope="col"><?php p($l->t('Created')); ?></th>
					<th scope="col"><?php p($l->t('Expires')); ?></th>
					<th scope="col"><?php p($l->t('Last used')); ?></th>
					<th scope="col"><span class="plc-visually-hidden"><?php p($l->t('Actions')); ?></span></th>
				</tr>
			</thead>
			<tbody id="plc-agent-tbody">
				<?php foreach ($plc_tokens as $plc_tok): ?>
				<tr data-token-id="<?php p((string)($plc_tok['id'] ?? '')); ?>" data-token-label="<?php p((string)($plc_tok['label'] ?? '')); ?>"<?php if (($plc_tok['state'] ?? '') !== 'active'): ?> class="plc-agent-row--inactive"<?php endif; ?>>
					<td data-cell="<?php p($l->t('Label')); ?>" class="plc-agent-label-cell"><span class="plc-agent-labelcell"><span class="plc-agent-label" title="<?php p((string)($plc_tok['label'] ?? '')); ?>"><?php p((string)($plc_tok['label'] ?? '')); ?></span>
						<?php if (($plc_tok['state'] ?? '') === 'revoked'): ?>
							<span class="plc-badge plc-badge--neutral"><?php p($l->t('Revoked')); ?></span>
						<?php elseif (($plc_tok['state'] ?? '') === 'expired'): ?>
							<span class="plc-badge plc-badge--neutral"><?php p($l->t('Expired')); ?></span>
						<?php else: ?>
							<span class="plc-badge plc-badge--info"><?php p($l->t('Active')); ?></span>
						<?php endif; ?>
						<?php if ($plc_state['isAdmin'] && ($plc_tok['userId'] ?? '') !== ''): ?>
							<span class="plc-agent-owner"><?php p((string)$plc_tok['userId']); ?></span>
						<?php endif; ?></span></td>
					<td data-cell="<?php p($l->t('Scopes')); ?>" class="plc-agent-scopes-cell">
						<span class="plc-agent-scopes">
						<?php foreach (($plc_tok['scopes'] ?? []) as $plc_scope): ?>
							<span class="plc-badge plc-badge--neutral plc-agent-scope" title="<?php p((string)$plc_scope); ?>"><?php p((string)($plc_state['scopeLabels'][$plc_scope] ?? $plc_scope)); ?></span>
						<?php endforeach; ?>
						</span>
					</td>
					<td data-cell="<?php p($l->t('Created')); ?>" data-ts="<?php p((string)($plc_tok['createdAt'] ?? '')); ?>"></td>
					<td data-cell="<?php p($l->t('Expires')); ?>" data-ts="<?php p((string)($plc_tok['expiresAt'] ?? '')); ?>"></td>
					<td data-cell="<?php p($l->t('Last used')); ?>"<?php if (($plc_tok['lastUsedAt'] ?? null) === null): ?> class="plc-agent-never"<?php endif; ?> data-ts="<?php p((string)($plc_tok['lastUsedAt'] ?? '')); ?>"><?php if (($plc_tok['lastUsedAt'] ?? null) === null): ?><?php p($l->t('never')); ?><?php endif; ?></td>
					<td class="plc-row-actions">
						<?php if (($plc_tok['state'] ?? '') === 'active'): ?>
						<button type="button" class="plc-btn plc-btn--ghost plc-agent-rotate" data-token-id="<?php p((string)$plc_tok['id']); ?>"><?php p($l->t('Rotate')); ?></button>
						<button type="button" class="plc-btn plc-btn--danger plc-agent-revoke" data-token-id="<?php p((string)$plc_tok['id']); ?>" data-token-label="<?php p((string)($plc_tok['label'] ?? '')); ?>"><?php p($l->t('Revoke')); ?></button>
						<?php endif; ?>
					</td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ($plc_state['canMint']): ?>
		<div class="plc-agent-actions">
			<button type="button" class="plc-btn plc-btn--primary" id="plc-agent-connect"><?php p($l->t('Connect your AI')); ?></button>
		</div>
		<?php endif; ?>
	</div>
	<?php endif; ?>

	<div class="plc-agent-webhooks" id="plc-agent-webhooks">
		<h3 class="plc-agent-sub-h" id="plc-agent-webhooks-h"><?php p($l->t('Webhook endpoints')); ?></h3>
		<p class="plc-form-row__hint"><?php p($l->t('Your AI assistant can register endpoints that receive a signed notification whenever it changes something here. They belong to you — test or revoke them any time.')); ?></p>
		<div class="plc-table-wrap plc-agent-tablewrap" tabindex="0" role="region" aria-labelledby="plc-agent-webhooks-h">
			<table class="plc-agent-table plc-table--cards" id="plc-agent-webhook-table"><!-- tablecards:ok — tbody rows are JS-rendered by agent-access.js cell(), which stamps data-cell on every td -->
				<thead>
					<tr>
						<th scope="col"><?php p($l->t('Endpoint')); ?></th>
						<th scope="col"><?php p($l->t('Events')); ?></th>
						<th scope="col"><?php p($l->t('State')); ?></th>
						<th scope="col"><?php p($l->t('Last delivery')); ?></th>
						<th scope="col"><span class="plc-visually-hidden"><?php p($l->t('Actions')); ?></span></th>
					</tr>
				</thead>
				<tbody id="plc-agent-webhook-tbody"></tbody>
			</table>
		</div>
	</div>

	<?php if ($plc_state['isAdmin']): ?>
	<div class="plc-form-row plc-agent-selfmint">
		<input type="hidden" name="agent_self_mint" value="0">
		<label class="plc-checkbox-label" for="plc-agent-selfmint-cb">
			<input type="checkbox" id="plc-agent-selfmint-cb" <?php if ($plc_state['selfMintEnabled']): ?>checked<?php endif; ?>>
			<?php p($l->t('Let app users create their own AI tokens')); ?>
		</label>
		<p class="plc-form-row__hint" id="plc-agent-selfmint-hint"><?php p($l->t('When off, only app administrators can connect AI assistants.')); ?></p>
	</div>
	<?php endif; ?>

	<dialog id="plc-agent-mint-dialog" class="plc-dialog plc-agent-mint-dialog" aria-labelledby="plc-agent-mint-h">
		<div class="plc-dialog__body">
			<h3 id="plc-agent-mint-h"><?php p($l->t('Connect your AI')); ?></h3>
			<form id="plc-agent-mint-form" class="plc-form-stack" novalidate>
				<div class="plc-form-row">
					<label for="plc-agent-label"><?php p($l->t('Label')); ?></label>
					<input type="text" id="plc-agent-label" name="label" maxlength="190" required autocomplete="off" placeholder="<?php p($l->t('Claude on my laptop')); ?>">
					<p class="plc-field-error" id="plc-agent-label-error" hidden></p>
				</div>
				<fieldset class="plc-form-row plc-fieldset">
					<legend><?php p($l->t('What may the AI do?')); ?></legend>
					<div class="plc-choice-cards">
						<label class="plc-choice-card">
							<input type="radio" name="preset" value="read" checked>
							<span class="plc-choice-card__copy">
								<span class="plc-choice-card__title"><?php p($l->t('Read only')); ?></span>
								<span class="plc-choice-card__hint"><?php p($l->t('see your data, never change it')); ?></span>
							</span>
						</label>
						<label class="plc-choice-card">
							<input type="radio" name="preset" value="act">
							<span class="plc-choice-card__copy">
								<span class="plc-choice-card__title"><?php p($l->t('Read + act on my behalf')); ?></span>
								<span class="plc-choice-card__hint"><?php p($l->t('read and make changes — payments and legal stays with you')); ?></span>
							</span>
						</label>
						<label class="plc-choice-card">
							<input type="radio" name="preset" value="custom">
							<span class="plc-choice-card__copy">
								<span class="plc-choice-card__title"><?php p($l->t('Choose exactly')); ?></span>
								<span class="plc-choice-card__hint"><?php p($l->t('pick each permission yourself')); ?></span>
							</span>
						</label>
					</div>
				</fieldset>
				<fieldset class="plc-form-row plc-fieldset" id="plc-agent-custom-wrap" hidden>
					<legend><?php p($l->t('Permissions')); ?></legend>
					<div class="plc-agent-chips" id="plc-agent-chips"></div>
					<p class="plc-field-error" id="plc-agent-scopes-error" hidden></p>
				</fieldset>
				<p class="plc-form-row__hint"><?php p($l->t('Valid for 1 year. The token only reaches this app.')); ?></p>
			</form>
		</div>
		<footer class="plc-dialog__footer">
			<div class="plc-actions">
				<button type="button" class="plc-btn plc-btn--secondary" id="plc-agent-mint-cancel"><?php p($l->t('Cancel')); ?></button>
				<button type="submit" form="plc-agent-mint-form" class="plc-btn plc-btn--primary" id="plc-agent-mint-submit"><?php p($l->t('Create token')); ?></button>
			</div>
		</footer>
	</dialog>

	<dialog id="plc-agent-secret-dialog" class="plc-dialog plc-agent-secret-dialog" aria-labelledby="plc-agent-secret-h">
		<div class="plc-dialog__body">
			<h3 id="plc-agent-secret-h"><?php p($l->t('Your AI is connected')); ?></h3>
			<p class="plc-form-row__hint"><?php p($l->t('Copy this config into your AI client now — the token is shown only once.')); ?></p>
			<div class="plc-form-row">
				<label for="plc-agent-secret"><?php p($l->t('Token')); ?></label>
				<div class="plc-input-group">
					<input type="password" id="plc-agent-secret" readonly autocomplete="off" spellcheck="false">
					<button type="button" class="plc-btn plc-btn--ghost" id="plc-agent-secret-reveal" aria-pressed="false"><?php p($l->t('Show')); ?></button>
					<button type="button" class="plc-btn plc-btn--ghost" id="plc-agent-secret-copy"><?php p($l->t('Copy')); ?></button>
				</div>
			</div>
			<div class="plc-form-row">
				<label for="plc-agent-config"><?php p($l->t('Client config')); ?></label>
				<textarea id="plc-agent-config" class="plc-agent-config" readonly rows="10" spellcheck="false"></textarea>
			</div>
		</div>
		<footer class="plc-dialog__footer">
			<div class="plc-actions">
				<button type="button" class="plc-btn plc-btn--secondary" id="plc-agent-secret-close"><?php p($l->t('Done')); ?></button>
				<button type="button" class="plc-btn plc-btn--primary" id="plc-agent-config-copy"><?php p($l->t('Copy config')); ?></button>
			</div>
		</footer>
	</dialog>

	<dialog id="plc-agent-revoke-dialog" class="plc-dialog" aria-labelledby="plc-agent-revoke-h">
		<div class="plc-dialog__body">
			<h3 id="plc-agent-revoke-h"><?php p($l->t('Revoke token?')); ?></h3>
			<p id="plc-agent-revoke-text"></p>
		</div>
		<footer class="plc-dialog__footer">
			<div class="plc-actions">
				<button type="button" class="plc-btn plc-btn--secondary" id="plc-agent-revoke-cancel"><?php p($l->t('Cancel')); ?></button>
				<button type="button" class="plc-btn plc-btn--danger" id="plc-agent-revoke-confirm"><?php p($l->t('Revoke')); ?></button>
			</div>
		</footer>
	</dialog>

	<script type="application/json" id="plc-agent-state"><?php
		print_unescaped(json_encode($plc_state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
	?></script>
</section>
