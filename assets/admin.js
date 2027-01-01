/* WP Pro Migration admin */
(function () {
	'use strict';
	var C = window.WPPM, T = C.i18n;
	var $ = function (s, r) { return (r || document).querySelector(s); };
	var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

	/* ---------- tabs ---------- */
	function showTab(name) {
		$$('.wppm-tab').forEach(function (t) { t.classList.toggle('is-active', t.dataset.tab === name); });
		$$('.wppm-panel').forEach(function (p) { p.classList.toggle('is-active', p.dataset.panel === name); });
	}
	$$('.wppm-tab').forEach(function (t) {
		t.addEventListener('click', function (e) { e.preventDefault(); showTab(t.dataset.tab); history.replaceState(null, '', '#' + t.dataset.tab); });
	});
	if (/^#(export|import|backups|schedule|maintenance)$/.test(location.hash)) { showTab(location.hash.slice(1)); }

	/* ---------- ajax ---------- */
	function post(action, data, file) {
		var fd = new FormData();
		fd.append('action', 'wppm_' + action);
		fd.append('nonce', C.nonce);
		Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
		if (file) { fd.append('chunk', file, 'chunk.bin'); }
		return fetch(C.ajax, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) {
			return r.text().then(function (txt) {
				var json = null;
				try { json = JSON.parse(txt); } catch (e) { /* not json */ }
				if (!json) { var nerr = new Error(T.network.replace('%s', r.status) + (txt ? ' ' + txt.replace(/<[^>]+>/g, ' ').trim().slice(0, 300) : '')); nerr.status = r.status; nerr.raw = true; throw nerr; }
				if (!json.success) { var err = new Error((json.data && json.data.message) || 'Error'); err.job = json.data && json.data.job; err.code = json.data && json.data.code; err.status = r.status; throw err; }
				return json.data;
			});
		});
	}

	/* ---------- modal ---------- */
	var modal = $('#wppm-modal');
	function open(title) {
		$('#wppm-modal-title').textContent = title;
		$('#wppm-result').innerHTML = '';
		$('#wppm-actions').innerHTML = '';
		modal.classList.remove('is-error', 'is-done');
		progress(0, '');
		modal.hidden = false;
	}
	function progress(p, msg) {
		$('#wppm-bar-fill').style.width = Math.max(0, Math.min(100, p)) + '%';
		if (msg !== undefined) { $('#wppm-msg').textContent = msg; }
	}
	function actions(list) {
		var box = $('#wppm-actions');
		box.innerHTML = '';
		list.forEach(function (a) {
			var el = document.createElement(a.href ? 'a' : 'button');
			el.className = 'button' + (a.primary ? ' button-primary' : '');
			el.textContent = a.label;
			if (a.href) { el.href = a.href; } else { el.type = 'button'; el.addEventListener('click', a.click); }
			box.appendChild(el);
		});
	}
	function close() { modal.hidden = true; }
	window.addEventListener('beforeunload', function (e) {
		if (running) { e.preventDefault(); e.returnValue = ''; }
	});

	var running = false;

	/* ---------- job loop ---------- */
	function run(state, onDone) {
		running = true;
		progress(state.progress, state.message);
		if (state.done) { running = false; return onDone(state); }
		post('step', { job: state.job }).then(function (s) { run(s, onDone); }).catch(function (err) { fail(err, state, onDone); });
	}

	function fail(err, state, onDone) {
		running = false;
		modal.classList.add('is-error');
		$('#wppm-msg').textContent = T.error + ' ' + err.message;
		var btns = [];
		if (state && state.job) {
			btns.push({ label: T.retry, primary: true, click: function () { modal.classList.remove('is-error'); run(state, onDone); } });
			btns.push({ label: T.cancel, click: function () { post('cancel', { job: state.job }).finally(close); } });
		} else {
			btns.push({ label: T.close, click: close });
		}
		actions(btns);
	}

	function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }

	function showBackupResult(r, title) {
		var html = '<p>' + esc(title || T.exportDone) + '<br><code>' + esc(r.name) + '</code> <strong>(' + esc(r.size) + ')</strong></p>';
		var ok = [], bad = [];
		Object.keys(r.uploads || {}).forEach(function (k) { (r.uploads[k].ok ? ok : bad).push(r.uploads[k]); });
		if (ok.length) { html += '<p class="wppm-ok">✓ ' + esc(T.uploadedTo) + ' ' + ok.map(function (u) { return esc(u.label); }).join(', ') + '</p>'; }
		if (bad.length) { html += '<p class="wppm-bad">' + esc(T.uploadFailed) + '<br>' + bad.map(function (u) { return esc(u.label + ': ' + u.error); }).join('<br>') + '</p>'; }
		$('#wppm-result').innerHTML = html;
		var btns = [];
		if (r.download) { btns.push({ label: T.download, primary: true, href: r.download }); }
		btns.push({ label: T.close, click: close });
		actions(btns);
	}

	function refreshBackups() {
		return post('backups', {}).then(function (d) { $('#wppm-backups').innerHTML = d.html; });
	}

	/* ---------- export ---------- */
	$('#wppm-export-form').addEventListener('submit', function (e) {
		e.preventDefault();
		var f = e.target, data = {};
		$$('input[type=checkbox]', f).forEach(function (c) { data[c.name] = c.checked ? '1' : ''; });
		data.exclude = f.exclude.value;
		data.dests = $$('input[name="dests[]"]:checked', f).map(function (c) { return c.value; }).join(',');
		delete data['dests[]'];
		open($('#wppm-export-form button[type=submit]').textContent);
		actions([]);
		post('export_start', data).then(function (s) {
			var cancelBtn = function () { actions([{ label: T.cancel, click: function () { if (confirm(T.confirmCancel)) { post('cancel', { job: s.job }).finally(function () { running = false; location.reload(); }); } } }]); };
			cancelBtn();
			run(s, function (done) {
				modal.classList.add('is-done');
				var r = done.result;
				showBackupResult(r);
				refreshBackups();
			});
		}).catch(function (err) { fail(err, null); });
	});

	/* ---------- import (upload) ---------- */
	var fileInput = $('#wppm-file'), drop = $('#wppm-drop'), btn = $('#wppm-import-btn'), chosen = null;
	function choose(file) {
		if (!file) { return; }
		if (!/\.zip$/i.test(file.name)) { alert(T.notZip); return; }
		chosen = file;
		$('#wppm-file-name').textContent = file.name + ' — ' + (file.size / 1048576).toFixed(1) + ' MB';
		btn.disabled = false;
	}
	fileInput.addEventListener('change', function () { choose(fileInput.files[0]); });
	['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
	['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
	drop.addEventListener('drop', function (e) { choose(e.dataTransfer.files[0]); });

	function importDone(done) {
		modal.classList.add('is-done');
		var r = done.result || {};
		$('#wppm-result').innerHTML = '<p></p>';
		$('#wppm-result p').textContent = r.has_db ? T.importDone : T.importDoneFiles;
		actions(r.has_db ? [{ label: T.login, primary: true, href: r.login }] : [{ label: T.close, click: function () { location.reload(); } }]);
	}

	btn.addEventListener('click', function () {
		if (!chosen || !confirm(T.confirmImport)) { return; }
		open(btn.textContent + ': ' + chosen.name);
		post('import_start', { source: 'upload', size: chosen.size, replace: $('#wppm-replace').value }).then(function (s) {
			actions([{ label: T.cancel, click: function () { if (confirm(T.confirmCancel)) { stop = true; post('cancel', { job: s.job }).finally(function () { running = false; close(); }); } } }]);
			running = true;
			var stop = false;
			var offset = 0, tries = 0, chunk = C.chunk, MIN_CHUNK = 262144;
			function next() {
				if (stop) { return; }
				if (offset >= chosen.size) { return; }
				var blob = chosen.slice(offset, Math.min(offset + chunk, chosen.size));
				post('upload_chunk', { job: s.job, offset: offset }, blob).then(function (st) {
					tries = 0;
					offset = st.resume;
					progress(st.progress, st.message);
					if (st.step !== 'upload') {
						run(st, importDone);
					} else {
						next();
					}
				}).catch(function (err) {
					// The server (PHP, nginx, a firewall) refused a piece this big: halve it and go on.
					var tooBig = err.code === 'chunk_rejected' || err.status === 413 || (err.raw && (err.status === 400 || err.status === 403));
					if (tooBig && chunk > MIN_CHUNK) {
						chunk = Math.max(MIN_CHUNK, Math.floor(chunk / 2));
						next();
						return;
					}
					if (++tries <= 5) { setTimeout(next, 2000 * tries); return; }
					post('cancel', { job: s.job }).catch(function () {}); fail(err, null);
				});
			}
			next();
		}).catch(function (err) { fail(err, null); });
	});

	/* ---------- backups list ---------- */
	$('#wppm-backups').addEventListener('click', function (e) {
		var del = e.target.closest('.wppm-delete'), res = e.target.closest('.wppm-restore'), up = e.target.closest('.wppm-upload');
		if (up) {
			open(up.getAttribute('title') + ': ' + up.dataset.name);
			post('upload_start', { name: up.dataset.name, dest: up.dataset.dest }).then(function (s) {
				run(s, function (done) { modal.classList.add('is-done'); showBackupResult(done.result, done.message); });
			}).catch(function (err) { fail(err, null); });
		}
		if (del) {
			if (!confirm(T.confirmDelete)) { return; }
			post('delete_backup', { name: del.dataset.name }).then(function (d) { $('#wppm-backups').innerHTML = d.html; }).catch(function (err) { alert(err.message); });
		}
		if (res) {
			if (!confirm(T.confirmImport)) { return; }
			open(res.textContent + ': ' + res.dataset.name);
			post('import_start', { source: 'backup', name: res.dataset.name }).then(function (s) { run(s, importDone); }).catch(function (err) { fail(err, null); });
		}
	});
	/* ---------- schedule & cloud ---------- */
	var freq = $('#wppm-frequency');
	function syncFreq() {
		if (!freq) { return; }
		$$('.wppm-when-weekly').forEach(function (el) { el.hidden = freq.value !== 'weekly'; });
		$$('.wppm-when-monthly').forEach(function (el) { el.hidden = freq.value !== 'monthly'; });
	}
	if (freq) { freq.addEventListener('change', syncFreq); syncFreq(); }

	$$('.wppm-copy-btn').forEach(function (b) {
		b.addEventListener('click', function () {
			var input = b.previousElementSibling;
			input.select();
			(navigator.clipboard ? navigator.clipboard.writeText(input.value) : Promise.resolve(document.execCommand('copy'))).then(function () {
				var t = b.textContent; b.textContent = T.copied; setTimeout(function () { b.textContent = t; }, 1500);
			});
		});
	});

	var bgTimer = null, bgJob = null;
	function pollBg() {
		post('bg_status', {}).then(function (st) {
			var box = $('#wppm-bg');
			if (st.running) {
				bgJob = st.running.job;
				box.hidden = false;
				$('#wppm-bg-fill').style.width = st.running.progress + '%';
				$('#wppm-bg-msg').textContent = T.running + ': ' + st.running.message;
				bgTimer = setTimeout(pollBg, 3000);
			} else if (bgJob) {
				location.reload(); // finished: show the new status and backup list.
			}
		}).catch(function () { bgTimer = setTimeout(pollBg, 6000); });
	}
	var runNow = $('#wppm-run-now');
	if (runNow) {
		runNow.addEventListener('click', function () {
			runNow.disabled = true;
			post('run_now', {}).then(function (s) { bgJob = s.job; pollBg(); }).catch(function (err) { runNow.disabled = false; alert(err.message); });
		});
	}
	if (C.bgRunning) { pollBg(); }
	var bgCancel = $('#wppm-bg-cancel');
	if (bgCancel) {
		bgCancel.addEventListener('click', function () {
			if (bgJob && confirm(T.confirmCancel)) { clearTimeout(bgTimer); post('cancel', { job: bgJob }).finally(function () { location.reload(); }); }
		});
	}

	$$('.wppm-cloud-list').forEach(function (b) {
		b.addEventListener('click', function () { listCloud(b.dataset.provider); });
	});
	function listCloud(provider) {
		var box = $('#wppm-cloud-files-' + provider);
		box.innerHTML = '<p>' + esc(T.loading) + '</p>';
		post('cloud_list', { provider: provider }).then(function (d) {
			if (!d.files.length) { box.innerHTML = '<p class="wppm-empty">' + esc(T.noCloudFiles) + '</p>'; return; }
			var html = '<table class="widefat striped wppm-table"><tbody>';
			d.files.forEach(function (f, i) {
				html += '<tr><td><code>' + esc(f.name) + '</code></td><td>' + esc(f.date) + '</td><td>' + esc(f.size) + '</td><td class="wppm-row-actions">' +
					'<button type="button" class="button wppm-fetch" data-i="' + i + '">' + esc(T.copyToServer) + '</button> ' +
					'<button type="button" class="button-link button-link-delete wppm-cdel" data-i="' + i + '">' + esc(T.delete) + '</button></td></tr>';
			});
			box.innerHTML = html + '</tbody></table>';
			$$('.wppm-fetch', box).forEach(function (btn) {
				btn.addEventListener('click', function () {
					var f = d.files[btn.dataset.i];
					open(T.copyToServer + ': ' + f.name);
					post('fetch_start', { provider: provider, id: f.id, name: f.name, size: f.bytes }).then(function (s) {
						run(s, function (done) { modal.classList.add('is-done'); showBackupResult(done.result, T.fetchDone); refreshBackups(); });
					}).catch(function (err) { fail(err, null); });
				});
			});
			$$('.wppm-cdel', box).forEach(function (btn) {
				btn.addEventListener('click', function () {
					var f = d.files[btn.dataset.i];
					if (!confirm(T.confirmCloudDelete + '\n\n' + f.name)) { return; }
					post('cloud_delete', { provider: provider, id: f.id }).then(function () { listCloud(provider); }).catch(function (err) { alert(err.message); });
				});
			});
		}).catch(function (err) { box.innerHTML = '<p class="wppm-bad">' + esc(err.message) + '</p>'; });
	}
	/* ---------- maintenance page: media picker ---------- */
	$$('.wppm-media').forEach(function (b) {
		b.addEventListener('click', function () {
			if (!window.wp || !wp.media) { return; }
			var input = document.querySelector('[name="' + b.dataset.target + '"]');
			var frame = wp.media({ title: b.textContent, library: { type: 'image' }, multiple: false });
			frame.on('select', function () {
				var a = frame.state().get('selection').first().toJSON();
				input.value = a.url;
				var prev = input.parentNode.querySelector('.wppm-img-prev');
				if (prev) { prev.style.backgroundImage = 'url(' + a.url + ')'; }
			});
			frame.open();
		});
	});
})();
