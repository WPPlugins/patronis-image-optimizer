/* Patronis Image Optimizer – admin */
(function ($) {
	'use strict';

	var W = window.PATRONIS_IO || {};
	var T = W.i18n || {};

	function post(data) {
		data.nonce = W.nonce;
		return $.post(W.ajax, data);
	}

	// HTML-escape for text AND attribute context (quotes included).
	function esc(s) {
		return String(s == null ? '' : s)
			.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}

	// Only same-site http(s) URLs are used in links / images built here.
	function safeUrl(u) {
		try {
			var x = new URL(String(u || ''), window.location.href);
			return (x.protocol === 'https:' || x.protocol === 'http:') && x.origin === window.location.origin ? x.href : '';
		} catch (e) { return ''; }
	}

	function intval(n) { return parseInt(n, 10) || 0; }

	function num(n) {
		return (Number(n) || 0).toLocaleString('el-GR');
	}

	function updateStats(st) {
		if (!st) { return; }
		$('[data-stat="pending"]').text(num(st.pending));
		if (st.by_type) {
			var parts = [], names = { 'image/jpeg': 'JPG', 'image/png': 'PNG', 'image/webp': 'WebP' };
			$.each(names, function (mt, label) {
				var t = st.by_type[mt] || { count: 0, selected: false };
				if (!intval(t.count) && !t.selected) { return; }
				parts.push('<span class="patronis-io-type' + (t.selected ? '' : ' is-off') + '" title="' + esc(t.selected ? '' : T.notSelectedType) + '">' + esc(label) + ' ' + num(t.count) + '</span>');
			});
			$('[data-stat="types"]').html(parts.join(' · '));
			$('[data-stat="types-note"]').text(intval(st.pending_restored) ? String(T.inclRestored).replace('%s', num(st.pending_restored)) : '');
		}
		$('[data-stat="done"]').text(num(st.done));
		$('[data-stat="skipped"]').text(num(st.skipped));
		$('[data-stat="error"]').text(num(st.error));
		// Tools are active only when there is something for them to do.
		$('[data-count="error"]').text(num(st.error));
		$('[data-count="skipped"]').text(num(st.skipped));
		$('.patronis-io-reset[data-status="error"]').prop('disabled', !intval(st.error));
		$('.patronis-io-reset[data-status="skipped"]').prop('disabled', !intval(st.skipped));
		if (st.done !== undefined) { $('#patronis-io-clear').prop('disabled', !intval(st.done) && !st.cache_pending); }
		if (st.saved_fmt) { $('[data-stat="saved"]').text(st.saved_fmt); }
	}

	function setMsg(msg, cls) {
		$('.patronis-io-state').attr('class', 'patronis-io-state ' + (cls || '')).text(msg || '');
	}

	function duration(sec) {
		sec = Math.max(0, Math.round(sec));
		var h = Math.floor(sec / 3600), m = Math.ceil((sec % 3600) / 60);
		if (m === 60) { h++; m = 0; }
		return (h ? h + ' ' + T.h + ' ' : '') + m + ' ' + T.m;
	}

	/* ================= Background progress ================= */
	var $bg = $('#patronis-io-bg');
	var pollTimer = null, lastProcessed = -1, lastDoneReload = 0, bgHideTimer = null, lastBgStatus = null, lastPct = null, lastStarted = '';

	function renderBg(s, stats) {
		if (!s) { return; }
		updateStats(stats);

		var status = s.status || 'idle';
		var badge = { running: 'ok', finished: 'ok', paused: 'warn', error: 'err', idle: 'skip' }[status] || 'skip';
		var restoreJob = s.job === 'restore';
		var label = (T.bgStatus && T.bgStatus[status]) || status;
		if (restoreJob && status === 'running') { label = T.restoreRunning; }
		if (restoreJob && status === 'finished') { label = T.restoreFinished; }
		$('#patronis-io-bg-status').attr('class', 'patronis-io-badge ' + badge).text(label);
		$bg.toggleClass('is-restore', restoreJob);

		// A finished restore does not need the bar: it leaves 3 s after reaching 100%
		// (at once when the page is opened after the restore had already finished).
		if (restoreJob && status === 'finished') {
			if (lastBgStatus === 'running' || lastBgStatus === 'paused') {
				if (!bgHideTimer) {
					bgHideTimer = setTimeout(function () { bgHideTimer = null; $bg.slideUp(250); }, 3000);
				}
			} else if (!bgHideTimer) {
				$bg.hide();
			}
		} else {
			clearTimeout(bgHideTimer);
			bgHideTimer = null;
			$bg.stop(true, true).show();
		}
		lastBgStatus = status;
		$('#patronis-io-bg-processed').text(num(s.processed));
		$('#patronis-io-bg-total').text(num(s.total));
		$('#patronis-io-bg-pct').text(String(s.pct).replace('.', ',') + '%');
		// The bar only animates forward within the same run. A new run (or a bar that was
		// hidden) starts at its real value at once, never sliding down from 100%.
		var $bar = $bg.find('.patronis-io-bar'), pct = parseFloat(s.pct) || 0;
		var jump = lastPct === null || pct < lastPct || String(s.started || '') !== lastStarted || !$bg.is(':visible');
		if (jump) {
			$bar.addClass('no-anim').css('width', pct + '%');
			if ($bar[0]) { void $bar[0].offsetWidth; } // apply the width before transitions return
			$bar.removeClass('no-anim');
		} else {
			$bar.css('width', pct + '%');
		}
		$bar.toggleClass('is-running', status === 'running');
		lastPct = pct;
		lastStarted = String(s.started || '');
		$bg.find('.patronis-io-progress').attr('aria-valuenow', s.pct);

		var meta = [];
		if (s.total) {
			meta.push(restoreJob
				? esc(T.restoreRun) + ': ✔ ' + num(s.done) + ' · ✖ ' + num(s.error)
				: esc(T.thisRun) + ': ✔ ' + num(s.done) + ' · ⤼ ' + num(s.skipped) + ' · ✖ ' + num(s.error) + ' · −' + esc(s.saved_fmt));
		}
		if (status === 'running' && s.eta !== null && s.eta !== undefined) {
			meta.push(esc(T.eta) + ': ~' + duration(s.eta));
		}
		if (s.idle !== null && s.idle !== undefined && (status === 'running' || status === 'paused')) {
			meta.push(esc(T.lastActivity) + ': ' + intval(s.idle) + ' ' + esc(T.secondsAgo));
		}
		if (s.uploads_queue) { meta.push(esc(T.uploadsWaiting) + ': ' + num(s.uploads_queue)); }
		if (s.delete_queue) { meta.push(esc(T.deleteWaiting) + ': ' + num(s.delete_queue)); }
		$('#patronis-io-bg-meta').html(meta.join(' &nbsp;|&nbsp; '));

		if (status === 'error' && s.message) {
			setMsg(s.message, 'err');
		} else if (status === 'running' && s.idle > 120 && !s.locked) {
			setMsg(T.stalledHint, 'err');
		} else if (status === 'running' && s.cron_disabled) {
			setMsg(T.cronOff, '');
		} else {
			setMsg('');
		}

		// Buttons.
		var pending = stats ? stats.pending : 0;
		$('#patronis-io-bg-start').toggle(status !== 'running' && status !== 'paused').prop('disabled', !pending);
		bgActive = status === 'running' || status === 'paused';
		bgJob = s.job || 'convert';
		updateSelection();
		$('#patronis-io-bg-pause').toggle(status === 'running');
		$('#patronis-io-bg-resume').toggle(status === 'paused' || status === 'error');
		$('#patronis-io-bg-cancel').toggle(status === 'running' || status === 'paused' || status === 'error');
		// Info icons follow the visibility of their button.
		$('.patronis-io-actions .patronis-io-info-icon').each(function () {
			var $prev = $(this).prev('button');
			if ($prev.length) { $(this).toggle($prev.css('display') !== 'none'); }
		});

		// Latest activity.
		var rows = '';
		$.each(s.recent || [], function (i, r) {
			var label = (T.status && T.status[r.status]) || r.status;
			var cls = r.status === 'done' ? 'ok' : (r.status === 'error' ? 'err' : 'skip');
			var result = r.status === 'done' ? '−' + intval(r.pct) + '% (' + esc(r.saved) + ')' : esc(r.message);
			rows += '<tr><td>' + intval(r.id) + '</td><td>' + esc(r.title) + (r.upload ? ' <span class="patronis-io-fmt">' + esc(T.uploadTag) + '</span>' : '') + '</td><td><span class="patronis-io-badge ' + cls + '">' + esc(label) + '</span></td><td>' + result + '</td></tr>';
		});
		$('#patronis-io-recent-body').html(rows);

		// Refresh the completed list when progress moves (max every 8s).
		if (s.processed !== lastProcessed) {
			var now = Date.now();
			// While browsing other pages or searching, the list is not reloaded under the user.
			var browsing = donePage > 1 || ($('#patronis-io-done-search').val() || '') !== '';
			if (lastProcessed === -1 || (!browsing && (now - lastDoneReload > 8000 || status !== 'running'))) {
				lastDoneReload = now;
				loadDone(lastProcessed === -1 ? 1 : donePage);
			}
			lastProcessed = s.processed;
		}

		schedulePoll(status === 'running' || s.uploads_queue ? 'running' : status);
	}

	function schedulePoll(status) {
		clearTimeout(pollTimer);
		if (status === 'running') {
			pollTimer = setTimeout(function () { bg('status'); }, 2000);
		} else if (status === 'paused') {
			pollTimer = setTimeout(function () { bg('status'); }, 15000);
		}
	}

	// Keeps a stalled background run moving (inline set when loopbacks are blocked).
	// Separate from the status poll so the progress bar and the lists never wait for it.
	var tickBusy = false;
	function tick() {
		if (tickBusy) { return; }
		tickBusy = true;
		post({ action: 'patronis_io_bg', act: 'tick' }).always(function () { tickBusy = false; });
	}

	var bgBusy = false;
	function bg(act) {
		if (act === 'status') {
			if (bgBusy) { return $.Deferred().resolve().promise(); }
			bgBusy = true;
			tick();
		}
		return post({ action: 'patronis_io_bg', act: act }).always(function () { if (act === 'status') { bgBusy = false; } }).done(function (res) {
			if (res && res.success) {
				renderBg(res.data.bg, res.data.stats);
			} else {
				setMsg((res && res.data && res.data.message) || 'Error', 'err');
				schedulePoll('running');
			}
		}).fail(function () {
			schedulePoll('running'); // keep trying while the page is open
		});
	}

	$(document).on('click', '#patronis-io-bg-start, #patronis-io-bg-pause, #patronis-io-bg-resume, #patronis-io-bg-cancel', function () {
		var act = $(this).data('act');
		if (act === 'start' && W.mode === 'replace' && !window.confirm(T.confirmReplace)) { return; }
		if (act === 'cancel' && !window.confirm(bgJob === 'restore' ? T.confirmCancelRestore : T.confirmCancel)) { return; }
		var $b = $(this).prop('disabled', true);
		bg(act).always(function () { $b.prop('disabled', false); });
	});


	/* ================= Completed conversions ================= */
	var donePage = 1, searchTimer = null, doneXhr = null;

	// One page (20 rows) per request; the previous request is cancelled when another page is asked for.
	function loadDone(page) {
		if (!$('#patronis-io-done-body').length) { return; }
		donePage = page || 1;
		if (doneXhr && doneXhr.abort) { doneXhr.abort(); }
		$('.patronis-io-done-table').addClass('is-loading');
		doneXhr = post({ action: 'patronis_io_done_list', page: donePage, search: $('#patronis-io-done-search').val() || '', run: $('#patronis-io-run-filter').val() || '' });
		doneXhr.always(function () { $('.patronis-io-done-table').removeClass('is-loading'); }).done(function (res) {
			if (!res || !res.success) { return; }
			if (res.data.page !== donePage) { return; }
			var d = res.data, html = '';
			if (!d.rows.length) {
				html = '<tr><td colspan="7">' + esc(T.noDone) + '</td></tr>';
			}
			$.each(d.rows, function (i, r) {
				var thumbUrl = safeUrl(r.thumb), editUrl = safeUrl(r.edit);
				var thumb = thumbUrl ? '<img src="' + esc(thumbUrl) + '" alt="" loading="lazy">' : '';
				var title = editUrl ? '<a href="' + esc(editUrl) + '" target="_blank" rel="noopener">' + esc(r.title || ('#' + intval(r.id))) + '</a>' : esc(r.title);
				if (r.restore_error) {
					title += ' <span class="patronis-io-badge err patronis-io-restore-failed" title="' + esc(r.restore_error) + '">' + esc(T.restoreFailed) + '</span>' +
						'<div class="patronis-io-meta patronis-io-err-text">' + esc(r.restore_error) + '</div>';
				}
				var action = r.can_restore
					? '<button type="button" class="button patronis-io-undo" data-id="' + intval(r.id) + '">' + esc(T.undo) + '</button>'
					: '<span class="patronis-io-meta" title="' + esc(T.noUndo) + '">' + esc(T.noUndo) + '</span>';
				var cb = r.can_restore
					? '<input type="checkbox" class="patronis-io-sel" value="' + intval(r.id) + '"' + (selected[intval(r.id)] || runMode ? ' checked' : '') + (runMode ? ' disabled' : '') + ' aria-label="' + esc(T.restoreSelected) + ' #' + intval(r.id) + '">'
					: '';
				html += '<tr data-id="' + intval(r.id) + '">' +
					'<th scope="row" class="check-column">' + cb + '</th>' +
					'<td class="col-thumb">' + thumb + '</td>' +
					'<td>' + title + '<div class="patronis-io-meta">#' + intval(r.id) + '</div></td>' +
					'<td><span class="patronis-io-fmt">' + esc(r.from) + '</span> → <span class="patronis-io-fmt to">' + esc(r.to) + '</span></td>' +
					'<td>' + esc(r.before) + ' → ' + esc(r.after) + ' <span class="patronis-io-badge ok">−' + intval(r.pct) + '%</span></td>' +
					'<td>' + esc(r.date) + '</td>' +
					'<td class="col-act">' + action + '</td></tr>';
			});
			$('#patronis-io-done-body').html(html);
			$('#patronis-io-done-total').text('(' + num(d.total) + ')');

			var pager = '';
			if (d.pages > 1) {
				pager = '<span class="displaying-num">' + num(d.total) + ' ' + esc(T.items) + '</span> ' +
					'<button type="button" class="button patronis-io-pg" data-page="' + intval(d.page - 1) + '"' + (d.page <= 1 ? ' disabled' : '') + '>‹</button> ' +
					'<span class="paging-input">' + esc(T.page) + ' ' + intval(d.page) + ' ' + esc(T.of) + ' ' + intval(d.pages) + '</span> ' +
					'<button type="button" class="button patronis-io-pg" data-page="' + intval(d.page + 1) + '"' + (d.page >= d.pages ? ' disabled' : '') + '>›</button>';
			}
			$('#patronis-io-done-pages').html(pager);
			renderRuns(d.runs || [], d.run || '', d.failed || 0);
			updateSelection();
		});
	}

	/* ---------- Conversion runs: filter + "Select all of this conversion" ---------- */
	var runMode = false, runCount = 0;

	function renderRuns(runs, current, failed) {
		var $f = $('#patronis-io-run-filter');
		if (!$f.length) { return; }
		var html = '<option value="">' + esc(T.allRuns) + '</option>', found = false;
		failed = intval(failed);
		if (failed) {
			html += '<option value="_failed"' + (current === '_failed' ? ' selected' : '') + '>⚠ ' + esc(T.failedView) + ' (' + num(failed) + ')</option>';
			if (current === '_failed') { found = true; runCount = failed; }
		}
		$('#patronis-io-sel-run-label').text(current === '_failed' ? T.selectAllView : T.selectAllRun);
		$.each(runs, function (i, r) {
			if (r.id === current) { found = true; runCount = intval(r.count); }
			html += '<option value="' + esc(r.id) + '"' + (r.id === current ? ' selected' : '') + '>' + esc(r.label) + ' (' + num(r.count) + ')</option>';
		});
		$f.html(html);
		if (!found) { runCount = 0; if (current) { $f.val(''); } }
		$('.patronis-io-sel-run').prop('hidden', !current || !runCount);
		$('#patronis-io-sel-run-count').text(num(runCount));
		if (!runCount && runMode) { runMode = false; $('#patronis-io-sel-run').prop('checked', false); }
	}

	$(document).on('change', '#patronis-io-run-filter', function () {
		runMode = false;
		$('#patronis-io-sel-run').prop('checked', false);
		loadDone(1);
	});

	$(document).on('change', '#patronis-io-sel-run', function () {
		runMode = this.checked;
		if (runMode) { selected = {}; }
		$('#patronis-io-done-body .patronis-io-sel').prop('checked', runMode).prop('disabled', runMode);
		updateSelection();
	});

	/* ---------- Selection for "Undo selected" (kept across pages) ---------- */
	var selected = {}, bgActive = false, bgJob = 'convert';

	function selectedIds() {
		return Object.keys(selected).map(function (k) { return intval(k); }).filter(function (n) { return n > 0; });
	}

	function updateSelection() {
		var n = runMode ? runCount : selectedIds().length;
		$('#patronis-io-sel-count').text(num(n));
		$('#patronis-io-restore-selected').prop('disabled', !n || (n > 1 && bgActive));
		$('#patronis-io-sel-clear').prop('hidden', !n);
		var $boxes = $('#patronis-io-done-body .patronis-io-sel');
		$('#patronis-io-sel-page').prop('checked', $boxes.length > 0 && $boxes.filter(':checked').length === $boxes.length)
			.prop('disabled', !$boxes.length || runMode);
	}

	$(document).on('change', '.patronis-io-sel', function () {
		var id = intval($(this).val());
		if (this.checked) { selected[id] = true; } else { delete selected[id]; }
		updateSelection();
	});

	$(document).on('change', '#patronis-io-sel-page', function () {
		var on = this.checked;
		$('#patronis-io-done-body .patronis-io-sel').each(function () {
			this.checked = on;
			var id = intval($(this).val());
			if (on) { selected[id] = true; } else { delete selected[id]; }
		});
		updateSelection();
	});

	$(document).on('click', '#patronis-io-sel-clear', function () {
		selected = {};
		runMode = false;
		$('#patronis-io-sel-run').prop('checked', false);
		$('#patronis-io-done-body .patronis-io-sel').prop('disabled', false);
		$('#patronis-io-done-body .patronis-io-sel').prop('checked', false);
		updateSelection();
	});

	$(document).on('click', '#patronis-io-restore-selected', function () {
		if (runMode && runCount > 1) {
			// The whole run: the server reads the images itself, in sets, in the background.
			if (!window.confirm(String(T.confirmRestoreMany).replace('%d', num(runCount)))) { return; }
			var $rb = $(this).prop('disabled', true);
			post({ action: 'patronis_io_bg', act: 'restore_run', run: $('#patronis-io-run-filter').val() }).done(function (res) {
				if (res && res.success) {
					selected = {}; runMode = false;
					$('#patronis-io-sel-run').prop('checked', false);
					lastProcessed = -1;
					renderBg(res.data.bg, res.data.stats);
					setMsg(T.restoreStarted, 'ok');
					if ($bg.length && $bg[0].scrollIntoView) { $bg[0].scrollIntoView({ behavior: 'smooth', block: 'center' }); }
				} else {
					setMsg((res && res.data && res.data.message) || T.status.error, 'err');
				}
			}).fail(function () { setMsg(T.status.error, 'err'); })
				.always(function () { updateSelection(); });
			return;
		}
		var ids = runMode ? $('#patronis-io-done-body .patronis-io-sel').map(function () { return intval(this.value); }).get() : selectedIds();
		if (!ids.length) { return; }
		if (ids.length === 1) {
			// One image: the same immediate Undo as the button of its row.
			var $row = $('#patronis-io-done-body .patronis-io-undo[data-id="' + ids[0] + '"]');
			if ($row.length) { $row.trigger('click'); return; }
			if (!window.confirm(T.confirmRestore)) { return; }
			post({ action: 'patronis_io_single', id: ids[0], act: 'restore' }).done(function (res) {
				if (res && res.success) {
					delete selected[ids[0]];
					setMsg(T.undone + ' (#' + ids[0] + ')', 'ok');
					loadDone(donePage); bg('status');
				} else {
					setMsg((res && res.data && res.data.message) || T.status.error, 'err');
				}
			});
			return;
		}
		// More images: background restore in sets, with the progress bar.
		if (!window.confirm(String(T.confirmRestoreMany).replace('%d', ids.length))) { return; }
		var $b = $(this).prop('disabled', true);
		post({ action: 'patronis_io_bg', act: 'restore', ids: ids }).done(function (res) {
			if (res && res.success) {
				selected = {};
				lastProcessed = -1;
				renderBg(res.data.bg, res.data.stats);
				setMsg(T.restoreStarted, 'ok');
				if ($bg.length && $bg[0].scrollIntoView) { $bg[0].scrollIntoView({ behavior: 'smooth', block: 'center' }); }
			} else {
				setMsg((res && res.data && res.data.message) || T.status.error, 'err');
			}
		}).fail(function () {
			setMsg(T.status.error, 'err');
		}).always(function () { updateSelection(); $b.prop('disabled', !selectedIds().length); });
	});

	$(document).on('click', '.patronis-io-pg', function () { loadDone(parseInt($(this).data('page'), 10)); });

	$(document).on('input', '#patronis-io-done-search', function () {
		clearTimeout(searchTimer);
		searchTimer = setTimeout(function () { loadDone(1); }, 400);
	});

	$(document).on('click', '.patronis-io-undo', function () {
		if (!window.confirm(T.confirmRestore)) { return; }
		var $b = $(this), id = $b.data('id');
		$b.prop('disabled', true).text(T.working);
		post({ action: 'patronis_io_single', id: id, act: 'restore' }).done(function (res) {
			if (res && res.success) {
				$b.closest('tr').addClass('patronis-io-undone');
				delete selected[intval(id)];
				updateSelection();
				setMsg(T.undone + ' (#' + id + ')', 'ok');
				setTimeout(function () { loadDone(donePage); }, 600);
				bg('status');
			} else {
				$b.prop('disabled', false).text(T.undo);
				setMsg((res && res.data && res.data.message) || T.status.error, 'err');
			}
		}).fail(function () {
			$b.prop('disabled', false).text(T.undo);
			setMsg(T.status.error, 'err');
		});
	});


	/* ================= Tools ================= */
	$(document).on('click', '.patronis-io-reset', function () {
		var $b = $(this).prop('disabled', true);
		post({ action: 'patronis_io_reset', status: $b.data('status') }).always(function (res) {
			if (!res || !res.success) { $b.prop('disabled', false); }
			if (res && res.success) {
				updateStats(res.data.stats);
				$('#patronis-io-bg-start').prop('disabled', !res.data.stats.pending);
			}
		});
	});

	$(document).on('click', '#patronis-io-clear', function () {
		var $b = $(this).prop('disabled', true);
		post({ action: 'patronis_io_clear_caches' }).always(function () {
			$b.prop('disabled', false); // a manual clear can be repeated while optimized images exist
			setMsg(T.cachesCleared, 'ok');
		});
	});

	/* ================= Dashboard ================= */
	$(document).on('click', '.patronis-io-promo-close', function () {
		var $b = $(this).closest('.patronis-io-promo');
		post({ action: 'patronis_io_promo_hide' });
		$b.fadeOut(200, function () { $b.remove(); });
	});

	$(document).on('click', '.patronis-io-dismiss', function () {
		var $item = $(this).closest('.patronis-io-news-item');
		post({ action: 'patronis_io_dismiss', id: String($(this).data('id') || '') });
		$item.slideUp(150);
	});

	$(document).on('click', '.patronis-io-feed-refresh', function () {
		var $b = $(this).prop('disabled', true).text(T.working);
		post({ action: 'patronis_io_feed_refresh' }).always(function (res) {
			if (res && res.success && !res.data.ok && res.data.error) {
				window.alert(res.data.error);
			}
			window.location.reload();
		});
	});

	$(document).on('click', '#patronis-io-optin', function () {
		$(this).prop('disabled', true).text(T.working);
		post({ action: 'patronis_io_feed_optin' }).always(function () { window.location.reload(); });
	});

	/* ================= Admin language: dropdown with flags ================= */
	// The native <select> stays in the form (and works without JS); this is only its look.
	$('.patronis-io-lang').each(function () {
		var $wrap = $(this), $sel = $wrap.find('select'), uid = 'patronis-io-lang-list';
		var $btn = $('<button type="button" class="patronis-io-lang-btn" aria-haspopup="listbox"></button>').attr('aria-controls', uid);
		var $list = $('<ul class="patronis-io-lang-list" role="listbox" tabindex="-1" hidden></ul>').attr('id', uid);

		function flagUrl(u) {
			try { var x = new URL(String(u || ''), window.location.href); return /^https?:$/.test(x.protocol) ? x.href : ''; } catch (e) { return ''; }
		}
		function item(opt) {
			return '<img src="' + esc(flagUrl(opt.getAttribute('data-flag'))) + '" alt="" width="20" height="15"> <span>' + esc(opt.textContent) + '</span>';
		}
		function paint() {
			var opt = $sel[0].options[$sel[0].selectedIndex];
			$btn.html(item(opt) + '<span class="patronis-io-lang-caret" aria-hidden="true">▾</span>');
			$list.children().attr('aria-selected', 'false').eq($sel[0].selectedIndex).attr('aria-selected', 'true');
		}
		$sel.find('option').each(function (i) {
			$('<li role="option" tabindex="-1"></li>').attr('data-i', i).html(item(this)).appendTo($list);
		});
		function open() { $list.prop('hidden', false); $btn.attr('aria-expanded', 'true'); $list.children().eq($sel[0].selectedIndex).focus(); }
		function close(focusBtn) { $list.prop('hidden', true); $btn.attr('aria-expanded', 'false'); if (focusBtn) { $btn.focus(); } }
		function choose(i) { $sel[0].selectedIndex = i; $sel.trigger('change'); paint(); close(true); }

		$btn.on('click', function () { if ($list.prop('hidden')) { open(); } else { close(); } });
		$btn.on('keydown', function (e) { if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); open(); } });
		$list.on('click', 'li', function () { choose(intval($(this).attr('data-i'))); });
		$list.on('keydown', 'li', function (e) {
			var i = intval($(this).attr('data-i')), n = $list.children().length;
			if (e.key === 'ArrowDown') { e.preventDefault(); $list.children().eq(Math.min(n - 1, i + 1)).focus(); }
			else if (e.key === 'ArrowUp') { e.preventDefault(); $list.children().eq(Math.max(0, i - 1)).focus(); }
			else if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); choose(i); }
			else if (e.key === 'Escape' || e.key === 'Tab') { close(e.key === 'Escape'); }
		});
		$(document).on('click', function (e) { if (!$wrap[0].contains(e.target)) { close(); } });

		$sel.addClass('screen-reader-text').attr('tabindex', '-1').attr('aria-hidden', 'true');
		$wrap.append($btn).append($list).addClass('is-enhanced');
		paint();
	});

	// Custom quality fields only for the "Custom" level.
	function toggleCustomQuality() {
		var custom = $('input[name="patronis_io_settings[level]"]:checked').val() === 'custom';
		$('.patronis-io-q-custom').toggle(custom);
	}
	$(document).on('change', 'input[name="patronis_io_settings[level]"]', toggleCustomQuality);
	toggleCustomQuality();

	// "Keep only the main original" applies only to "Keep originals".
	$(document).on('change', 'input[name="patronis_io_settings[mode]"]', function () {
		var $km = $('input[name="patronis_io_settings[keep_main]"][type=checkbox]'), keep = $(this).val() === 'keep';
		if (!keep) {
			// Replace mode keeps no originals at all: the option is unticked, not just greyed out.
			$km.data('wasChecked', $km.prop('checked')).prop('checked', false);
		} else if ($km.data('wasChecked') !== undefined) {
			$km.prop('checked', !!$km.data('wasChecked')); // back to Keep: the previous choice returns
		}
		$km.prop('disabled', !keep).closest('.patronis-io-sub-option').toggleClass('is-disabled', !keep);
	});

	/* ================= Diagnostics ================= */
	$(document).on('click', '#patronis-io-diag-copy', function () {
		var $b = $(this).prop('disabled', true);
		post({ action: 'patronis_io_diag_json' }).done(function (res) {
			if (!res || !res.success) { setMsg(T.copyFailed, 'err'); return; }
			var text = res.data.json;
			var ok = function () { setMsg(T.copied, 'ok'); };
			var fallback = function () {
				var ta = document.createElement('textarea');
				ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
				document.body.appendChild(ta); ta.select();
				try { document.execCommand('copy') ? ok() : setMsg(T.copyFailed, 'err'); } catch (e) { setMsg(T.copyFailed, 'err'); }
				document.body.removeChild(ta);
			};
			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(text).then(ok, fallback);
			} else {
				fallback();
			}
		}).fail(function () { setMsg(T.copyFailed, 'err'); })
		  .always(function () { $b.prop('disabled', false); });
	});

	$(document).on('submit', '#patronis-io-diag-clear-form', function (e) {
		if (!window.confirm(T.confirmClear)) { e.preventDefault(); }
	});

	/* ================= Media Library (list & modal) ================= */
	$(document).on('click', '.patronis-io-btn', function (e) {
		e.preventDefault();
		var $b = $(this), act = $b.data('act'), id = $b.data('id');
		if (act === 'restore' && !window.confirm(T.confirmRestore)) { return; }
		if (act === 'optimize' && W.mode === 'replace' && !window.confirm(T.confirmReplace)) { return; }
		var $box = $b.closest('.patronis-io-status');
		$b.prop('disabled', true).text(T.working);
		post({ action: 'patronis_io_single', id: id, act: act }).always(function (res) {
			if (res && res.data && res.data.html) {
				$box.replaceWith(res.data.html);
				if (window.wp && wp.media && wp.media.attachment) {
					var m = wp.media.attachment(id);
					if (m) { m.fetch(); }
				}
			} else {
				$b.prop('disabled', false).text(T.status.error);
			}
		});
	});
	/* ================= Info icons & tooltips ================= */
	(function () {
		var tips = W.tips || {};
		if (!document.querySelector('.patronis-io-wrap') || document.getElementById('patronis-io-tooltip')) { return; }

		var bubble = document.createElement('div');
		bubble.id = 'patronis-io-tooltip';
		bubble.setAttribute('role', 'tooltip');
		bubble.hidden = true;
		document.body.appendChild(bubble);
		var active = null, timer;

		function close() { clearTimeout(timer); if (active) { active.removeAttribute('aria-describedby'); } active = null; bubble.hidden = true; }
		function position() {
			if (!active) { return; }
			var r = active.getBoundingClientRect(), b = bubble.getBoundingClientRect();
			bubble.style.left = Math.max(8, Math.min(r.left, window.innerWidth - b.width - 8)) + 'px';
			bubble.style.top = Math.max(8, r.bottom + b.height + 16 <= window.innerHeight ? r.bottom + 8 : r.top - b.height - 8) + 'px';
		}
		function show(btn, text) { clearTimeout(timer); if (active && active !== btn) { close(); } active = btn; bubble.textContent = text; bubble.hidden = false; btn.setAttribute('aria-describedby', bubble.id); position(); }
		function later() { clearTimeout(timer); timer = setTimeout(close, 180); }

		function icon(text) {
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'patronis-io-info-icon';
			b.textContent = 'i';
			b.setAttribute('aria-label', (T.info || 'Info') + ': ' + text);
			b.addEventListener('mouseenter', function () { show(b, text); });
			b.addEventListener('mouseleave', later);
			b.addEventListener('focus', function () { show(b, text); });
			b.addEventListener('blur', close);
			b.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); show(b, text); });
			return b;
		}

		function selectorFor(key) {
			if (key.indexOf('n:') !== 0) { return key; }
			var parts = key.slice(2).split('='), name = parts[0], value = parts[1];
			var full = /\[\]$/.test(name) ? 'patronis_io_settings[' + name.slice(0, -2) + '][]' : 'patronis_io_settings[' + name + ']';
			return '[name="' + full + '"]' + (value !== undefined ? '[value="' + value + '"]' : '');
		}

		// The icon always goes immediately to the right of its field / button / label.
		function place(el, text) {
			var b = icon(text), tag = el.tagName;
			if (el.hasAttribute('data-stat')) {
				if (el.getAttribute('data-stat') === 'types') { el.parentNode.insertBefore(b, el.nextSibling); return; } // after the list, survives updates
				var label = el.nextElementSibling; // the caption under the number ("Pending")
				if (label) { label.appendChild(b); return; }
			}
			if (tag === 'LABEL' || tag === 'SPAN') { el.appendChild(b); return; }
			if (tag === 'INPUT' && (el.type === 'search' || el.type === 'text' || el.type === 'number' || el.type === 'url') && !el.closest('label')
				|| tag === 'SELECT' && !el.closest('label')) {
				// Keep field + icon together (also inside flex rows that push items apart).
				var wrap = document.createElement('span');
				wrap.className = 'patronis-io-with-tip';
				el.parentNode.insertBefore(wrap, el);
				wrap.appendChild(el);
				wrap.appendChild(b);
				return;
			}
			if (tag === 'INPUT' && el.type === 'radio' && el.closest('.patronis-io-level')) {
				// Compression level cards: icon next to the level's title.
				var st = el.closest('.patronis-io-level').querySelector('strong');
				if (st) { st.parentNode.insertBefore(b, st.nextSibling); return; }
			}
			if (/^(INPUT|SELECT|TEXTAREA)$/.test(tag)) {
				var lbl = el.closest('label');
				if (lbl) { lbl.parentNode.insertBefore(b, lbl.nextSibling); return; }
				if (tag === 'TEXTAREA') {
					var th = el.closest('tr') ? el.closest('tr').querySelector('th') : null;
					if (th) { th.appendChild(b); return; }
				}
			}
			if (/^H[1-6]$/.test(tag)) { el.appendChild(b); return; }
			el.parentNode.insertBefore(b, el.nextSibling);
		}

		Object.keys(tips).forEach(function (key) {
			var nodes;
			try { nodes = document.querySelectorAll('.patronis-io-wrap ' + selectorFor(key)); } catch (e) { return; }
			Array.prototype.forEach.call(nodes, function (el) {
				if (el.getAttribute('data-patronis-io-tip')) { return; }
				el.setAttribute('data-patronis-io-tip', '1');
				place(el, String(tips[key]));
			});
		});

		bubble.addEventListener('mouseenter', function () { clearTimeout(timer); });
		bubble.addEventListener('mouseleave', later);
		document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });
		document.addEventListener('click', function (e) { if (active && !active.contains(e.target) && !bubble.contains(e.target)) { close(); } });
		window.addEventListener('resize', position);
		document.addEventListener('scroll', position, true);
	})();

	/* ================= Init ================= */
	if ($bg.length && W.bg) {
		renderBg(W.bg, null); // also loads the completed list
		bg('status');
	} else if ($('#patronis-io-done-body').length) {
		loadDone(1);
	}
})(jQuery);
