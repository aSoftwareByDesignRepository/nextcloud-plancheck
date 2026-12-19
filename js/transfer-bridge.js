/**
 * Bridge for the shared transfer page (apps/_shared/config-transfer):
 * exposes the window.PlanCheckApi / PlanCheckMessaging contract the synced
 * js/transfer.js expects, backed by PlanCheck's own kernel and API envelope
 * ({success:true,data} / {success:false,error,...}).
 *
 * App-specific — not synced. Registered by AssetRegistrar only when present,
 * which is why a missing bridge silently disabled the whole transfer UI.
 */
(function () {
	'use strict';
	if (!window.PLC) return;
	var PLC = window.PLC;
	function apiBase() { return (PLC.appBase ? PLC.appBase() : '') + '/api'; }

	function upload(path, file, extra) {
		var fd = new FormData();
		fd.append('file', file);
		if (extra) {
			Object.keys(extra).forEach(function (k) { fd.append(k, extra[k]); });
		}
		return PLC.api(path.replace(/^\/api/, ''), { method: 'POST', formData: fd });
	}

	window.PlanCheckApi = {
		url: function (path) { return apiBase() + String(path).replace(/^\/api/, ''); },
		get: function (path) { return PLC.api(String(path).replace(/^\/api/, '')); },
		post: function (path, body) { return PLC.api(String(path).replace(/^\/api/, ''), { method: 'POST', json: body || {} }); },
		upload: upload
	};

	function live(id, text) {
		var el = document.getElementById(id);
		if (el) el.textContent = text;
	}
	window.PlanCheckMessaging = {
		alert: function (text) {
			PLC.toast('error', text);
			live('plc-transfer-result-live', text);
		},
		polite: function (text) {
			PLC.toast('success', text);
			live('plc-transfer-result-live', text);
		}
	};
})();
