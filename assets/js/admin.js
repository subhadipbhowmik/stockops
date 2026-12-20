/* StockOps Admin Progressive Enhancement JS */
(function () {
	'use strict';

	document.addEventListener('DOMContentLoaded', function () {
		initSelectAllCheckboxes();
		initPoolModeToggle();
		initFeedTypeToggle();
		initColumnPreview();
		initSnapshotToggles();
	});

	function initSelectAllCheckboxes() {
		var master = document.getElementById('stockops-select-all');
		if (!master) {
			return;
		}
		master.addEventListener('change', function () {
			var boxes = document.querySelectorAll('.stockops-row-check');
			boxes.forEach(function (box) {
				box.checked = master.checked;
			});
		});
	}

	function initPoolModeToggle() {
		var radios = document.querySelectorAll('input[name="pool_mode"]');
		var existingWrap = document.getElementById('stockops-pool-existing-wrap');
		var newWrap = document.getElementById('stockops-pool-new-wrap');
		if (!radios.length || !existingWrap || !newWrap) {
			return;
		}
		function update() {
			var checked = document.querySelector('input[name="pool_mode"]:checked');
			var isNew = checked && checked.value === 'new';
			existingWrap.style.display = isNew ? 'none' : 'block';
			newWrap.style.display = isNew ? 'block' : 'none';
		}
		radios.forEach(function (r) {
			r.addEventListener('change', update);
		});
		update();
	}

	function initFeedTypeToggle() {
		var select = document.getElementById('stockops-feed-type');
		var urlWrap = document.getElementById('stockops-feed-url-wrap');
		var schedWrap = document.getElementById('stockops-schedule-wrap');
		if (!select || !urlWrap) {
			return;
		}
		function update() {
			var isHttps = select.value.indexOf('https_') === 0;
			urlWrap.style.display = isHttps ? 'block' : 'none';
			if (schedWrap) {
				schedWrap.style.display = isHttps ? 'block' : 'none';
			}
		}
		select.addEventListener('change', update);
		update();
	}

	function initColumnPreview() {
		var btn = document.getElementById('stockops-preview-columns-btn');
		var statusEl = document.getElementById('stockops-preview-status');
		var tableWrap = document.getElementById('stockops-preview-table-wrap');
		if (!btn || !window.stockopsAdmin) {
			return;
		}

		btn.addEventListener('click', function () {
			var formData = new FormData();
			var fileInput = document.getElementById('stockops-sample-file');
			var urlInput = document.getElementById('stockops-feed-url');
			var typeSelect = document.getElementById('stockops-feed-type');
			var delimSelect = document.getElementById('stockops-delimiter');

			formData.append('feed_type', typeSelect ? typeSelect.value : 'upload_csv');
			formData.append('delimiter', delimSelect ? delimSelect.value : '');

			if (fileInput && fileInput.files && fileInput.files.length > 0) {
				formData.append('sample_file', fileInput.files[0]);
			} else if (urlInput && urlInput.value.trim() !== '') {
				formData.append('feed_url', urlInput.value.trim());
			} else {
				statusEl.textContent = window.stockopsAdmin.i18n.previewError;
				return;
			}

			statusEl.textContent = window.stockopsAdmin.i18n.loadingPreview;
			btn.disabled = true;

			fetch(window.stockopsAdmin.restBase + '/preview-feed', {
				method: 'POST',
				headers: {
					'X-WP-Nonce': window.stockopsAdmin.nonce
				},
				body: formData
			})
				.then(function (resp) {
					return resp.json().then(function (json) {
						return { ok: resp.ok, json: json };
					});
				})
				.then(function (res) {
					btn.disabled = false;
					if (!res.ok || !res.json || !res.json.headers) {
						statusEl.textContent = (res.json && res.json.message) ? res.json.message : window.stockopsAdmin.i18n.previewError;
						return;
					}

					statusEl.textContent = '';
					renderPreviewTable(tableWrap, res.json.headers, res.json.rows || []);
					populateColumnSelects(res.json.headers);
				})
				.catch(function () {
					btn.disabled = false;
					statusEl.textContent = window.stockopsAdmin.i18n.previewError;
				});
		});
	}

	function renderPreviewTable(container, headers, rows) {
		if (!container) {
			return;
		}
		container.innerHTML = '';
		var table = document.createElement('table');
		table.className = 'stockops-table';

		var thead = document.createElement('thead');
		var headTr = document.createElement('tr');
		headers.forEach(function (h) {
			var th = document.createElement('th');
			th.textContent = h;
			headTr.appendChild(th);
		});
		thead.appendChild(headTr);
		table.appendChild(thead);

		var tbody = document.createElement('tbody');
		rows.forEach(function (r) {
			var tr = document.createElement('tr');
			headers.forEach(function (_, idx) {
				var td = document.createElement('td');
				td.textContent = typeof r[idx] !== 'undefined' ? r[idx] : '';
				tr.appendChild(td);
			});
			tbody.appendChild(tr);
		});
		table.appendChild(tbody);
		container.appendChild(table);
	}

	function populateColumnSelects(headers) {
		var targetIds = [
			'stockops-col-identifier',
			'stockops-col-qty',
			'stockops-col-timestamp',
			'stockops-col-order-ref',
			'stockops-col-pool'
		];

		targetIds.forEach(function (id) {
			var input = document.getElementById(id);
			if (!input) {
				return;
			}
			var datalistId = id + '-list';
			var list = document.getElementById(datalistId);
			if (!list) {
				list = document.createElement('datalist');
				list.id = datalistId;
				input.parentNode.appendChild(list);
				input.setAttribute('list', datalistId);
			}
			list.innerHTML = '';
			headers.forEach(function (h) {
				var opt = document.createElement('option');
				opt.value = h;
				list.appendChild(opt);
			});
		});
	}

	function initSnapshotToggles() {
		var buttons = document.querySelectorAll('.stockops-toggle-snapshot');
		buttons.forEach(function (btn) {
			btn.addEventListener('click', function () {
				var targetId = btn.getAttribute('data-target');
				var target = targetId ? document.getElementById(targetId) : null;
				if (!target) {
					return;
				}
				target.style.display = target.style.display === 'none' ? 'block' : 'none';
			});
		});
	}
})();
