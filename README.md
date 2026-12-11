# Check-app skeleton

Copy these files into a new app, substitute `plancheck` / `PlanCheck` / `PlanCheck` /
`plc` / `PLC`, then run the shell sync:

```bash
python3 nextcloud/apps/_shared/check-shell/sync_check_shell.py \
    --app <appid> --prefix <p> --global <P> --ns <App> --title <AppTitle>
```

Also sync the standalone layers (they have their own sync scripts):

```bash
python3 nextcloud/apps/_shared/field-errors/sync_field_errors.py
python3 nextcloud/apps/_shared/app-feedback/sync_app_feedback.py
```

## Rules the skeleton encodes

- **Server-rendered pages**, never a client SPA: one `page#*` route per screen,
  `PageController::page()` builds nav + boot state, `templates/main.php`
  composes `common/page-start` + page template + `common/page-end`.
- One `js/pages/<name>.js` controller per page, hydrated from `window.PLC`.
- List pages use `templates` with the canonical `plc-filter-panel` (§3.6b) —
  never a bare search input or `*-toolbar` strip.
- Status columns render `plc-badge` — never bare text.
- Every list ships: `plc-loading`, `plc-empty` (guidance + CTA), error retry.
- Tests: `tests/e2e/shell-patterns.spec.js` wires the shared pattern contract
  (`_shared/check-shell/e2e/check-shell-patterns.js`) — new list pages add an
  assertion there, not bespoke visual checks.
