/*
 * strategy.js — the live strategy sheet page.
 *
 * Data flow:
 *   server laps  ─┐
 *                 ├─ merged ─→ RWStrategy.compute() ─→ read-out + table
 *   outbox laps  ─┘
 *
 * "server" holds laps the server has confirmed. "outbox" holds laps typed
 * here but not confirmed yet; it's mirrored to localStorage so a dropped
 * connection, a closed tab or a dead phone battery doesn't lose them. Every
 * few seconds the outbox is sent and the server is polled for changes from
 * whoever is in control.
 *
 * Everything user-typed is written with textContent, never innerHTML, so a
 * note like "<b>" shows as text.
 */
(function () {
	'use strict';

	var S = window.RWStrategy;
	var RW = window.RW;
	var boot = JSON.parse(document.getElementById('strategy-boot').textContent);
	var planId = boot.planId;
	var U = boot.units;
	var OUTBOX_KEY = 'rw-strategy-outbox-' + planId;
	var POLL_VIEW_MS = 4000;
	var POLL_EDIT_MS = 10000;
	var HEARTBEAT_MS = 20000;

	var state = {
		plan: boot.plan,
		server: {},
		outbox: loadOutbox(),
		revision: boot.revision,
		editor: boot.editor,
		telemetry: boot.telemetry || null,
		editingId: null,
		editSeen: null,
		flag: 'G',
		syncing: false,
		problem: null,
		offline: false,
		runs: boot.runs || [],
		// Server clock minus this device's clock, so every screen's lap clock agrees.
		clockOffset: boot.nowMs ? boot.nowMs - Date.now() : 0,
		collapsedRuns: {},
		selectedRun: null
	};
	function serverNow() { return Date.now() + state.clockOffset; }

	// A save answers with the plan's new revision. If it is exactly one past
	// ours, only this save happened; anything more means another change
	// (telemetry filling a lap, someone's fuel plan) slipped in between, so
	// fetch everything instead of skipping past it.
	function adoptRevision(rev, forcePoll) {
		if (!forcePoll && rev === state.revision + 1) {
			state.revision = rev;
		} else if (rev > state.revision) {
			setTimeout(poll, 0);
		}
	}
	boot.laps.forEach(function (l) { state.server[l.id] = l; });

	// practice | qualifying | race (older run sheets have no mode: race).
	function mode() { return state.plan.mode || 'race'; }

	var driverNames = {};
	boot.drivers.forEach(function (d) { driverNames[d.id] = d.name; });

	var $ = function (id) { return document.getElementById(id); };
	var form = $('lap-entry');
	var f = {
		driver: $('f-driver'), lap: $('f-lap'), pit: $('f-pit'), full: $('f-full'), incar: $('f-incar'), added: $('f-added'),
		plugged: $('f-plugged'), dash: $('f-dash'), notes: $('f-notes'), submit: $('f-submit'), fs: $('f-fs'),
		del: $('f-delete'), cancel: $('f-cancel'), error: $('f-error'),
		tireset: $('f-tireset'), corners: $('f-corners')
	};

	// ── Tires: inventory from the garage ────────────────────────────────────
	var TI = boot.tires || { positions: ['FL', 'FR', 'RL', 'RR'], sets: [], tires: [] };
	var tireLabel = {};
	TI.tires.forEach(function (t) { tireLabel[t.id] = t.label; });
	var setById = {};
	TI.sets.forEach(function (st) { setById[st.id] = st; });
	function serialOf(id) { return id ? (tireLabel[id] || '?').replace(/ \(.*\)$/, '') : '—'; }
	// "Set 3", "Set 3*" (a tire swapped from another set) or "Mixed".
	function setLabel(setId, tires) {
		if (!tires || !Object.keys(tires).length) { return ''; }
		var st = setId ? setById[setId] : null;
		if (!st) { return 'Mixed'; }
		var same = TI.positions.every(function (pos) { return !st.tires[pos] || tires[pos] === st.tires[pos]; });
		return st.name + (same ? '' : '*');
	}
	function tiresTitle(tires) {
		return TI.positions.map(function (pos) { return pos + ' ' + serialOf(tires && tires[pos]); }).join(' · ');
	}
	function tireSelect(value, cls) {
		var sel = document.createElement('select');
		if (cls) { sel.className = cls; }
		sel.appendChild(cell('option', '—'));
		sel.lastChild.value = '';
		TI.tires.forEach(function (t) {
			var o = cell('option', t.label);
			o.value = t.id;
			sel.appendChild(o);
		});
		sel.value = value || '';
		return sel;
	}

	// Pressure and temperature: stored as kPa and °C, shown in the team's units.
	// Pressures to the gauge's resolution: psi 0.01 (the baseline method works in hundredths), bar 0.001, kPa 0.1.
	var P_DECIMALS = { psi: 2, bar: 3, kPa: 1 };
	function pOut(kpa) { return kpa === undefined || kpa === null ? '' : (kpa / U.kpaPerUnit).toFixed(P_DECIMALS[U.pressure] === undefined ? 2 : P_DECIMALS[U.pressure]); }
	function pIn(text) { var v = numOrNull(text); return v === null || Number.isNaN(v) ? v : Math.round(v * U.kpaPerUnit * 100) / 100; }
	function tOut(c) { return c === undefined || c === null ? '' : (U.temp === 'F' ? c * 9 / 5 + 32 : c).toFixed(0); }
	function tIn(text) { var v = numOrNull(text); return v === null || Number.isNaN(v) ? v : Math.round((U.temp === 'F' ? (v - 32) * 5 / 9 : v) * 100) / 100; }

	// ── Storage ─────────────────────────────────────────────────────────────

	function loadOutbox() {
		try {
			return JSON.parse(localStorage.getItem(OUTBOX_KEY) || '{}') || {};
		} catch (e) {
			return {};
		}
	}

	function saveOutbox() {
		try {
			localStorage.setItem(OUTBOX_KEY, JSON.stringify(state.outbox));
		} catch (e) { /* private mode: the outbox still works until the tab closes */ }
	}

	function merged() {
		var all = Object.assign({}, state.server, state.outbox);
		return Object.keys(all).map(function (k) { return all[k]; }).filter(function (l) { return !l.deleted; });
	}

	function find(id) {
		return state.outbox[id] || state.server[id] || null;
	}

	// ── Formatting ──────────────────────────────────────────────────────────

	function fmt(ms) { return ms === null || ms === undefined ? '' : S.fmtMs(ms, false, 3); }
	function fmtClock(ms) { return ms === null || ms === undefined ? '' : S.fmtMs(ms, true, 0); }
	function n1(v) { return v === null || v === undefined || !isFinite(v) ? '' : v.toFixed(1); }
	function fuel(litres) { return litres === null || litres === undefined ? '' : (litres / U.litresPerUnit).toFixed(1); }
	function toLitres(text) {
		var t = String(text || '').trim().replace(',', '.');
		if (t === '') { return null; }
		var v = Number(t);
		return isFinite(v) ? Math.round(v * U.litresPerUnit * 100) / 100 : NaN;
	}
	function numOrNull(text) {
		var t = String(text || '').trim().replace(',', '.');
		if (t === '') { return null; }
		var v = Number(t);
		return isFinite(v) ? v : NaN;
	}

	// ── Columns of the lap table ────────────────────────────────────────────
	// [heading, value(row), class(row)]. Mirrors the spreadsheet's columns;
	// see docs/strategy-formulas.md for each formula. Jug events swap
	// "Secs to full" for "Jugs to full" and add "Jugs to end".
	// Green above "warn", yellow down to "danger", then shading to red at 0.
	// Returns the fill and a text colour that stays readable on it: white on
	// the deep green and red, near-black on yellow (picked by brightness).
	var BAND_GREEN = [46, 125, 50], BAND_YELLOW = [242, 196, 24], BAND_RED = [198, 40, 40];
	function band(value, warn, danger) {
		if (value === null || value === undefined || !isFinite(value)) {
			return null;
		}
		var c;
		if (value > warn) {
			c = BAND_GREEN;
		} else if (value > danger) {
			c = BAND_YELLOW;
		} else {
			var t = danger > 0 ? Math.max(0, Math.min(1, value / danger)) : 0;
			c = BAND_RED.map(function (to, i) { return Math.round(to + (BAND_YELLOW[i] - to) * t); });
		}
		// Perceived brightness (Rec. 601 weights), 0–255.
		var bright = 0.299 * c[0] + 0.587 * c[1] + 0.114 * c[2];
		return { bg: 'rgb(' + c.join(', ') + ')', fg: bright > 140 ? '#111' : '#fff' };
	}
	function th() { return (lastSummary && lastSummary.thresholds) || { fuelWarn: 20, fuelDanger: 10, lapsWarn: 10, lapsDanger: 5 }; }
	function fuelBand(litres) { return band(litres, th().fuelWarn, th().fuelDanger); }
	function lapsBand(laps) { return band(laps, th().lapsWarn, th().lapsDanger); }

	var SOURCE_MARK = { full: ' F', jugs: ' J', typed: '', reading: '', plugged: ' s', assumed: ' ?' };
	function jugs(x) { return x === null || x === undefined ? '' : Math.ceil(x - 1e-9) + ' (' + x.toFixed(1) + ')'; }
	function delta(ms) { return ms === null || ms === undefined ? '' : (ms > 0 ? '+' : ms < 0 ? '−' : '±') + (Math.abs(ms) / 1000).toFixed(3); }
	function stopSummary(r) {
		var st = r.stop_data;
		if (!r.isPit || !st) { return ''; }
		var bits = [];
		if (st.tires) { bits.push('tires'); }
		if (st.readings) { bits.push('readings'); }
		if (st.setup) { bits.push('setup'); }
		return bits.join(', ');
	}
	function stopTitle(r) {
		var st = r.stop_data;
		if (!r.isPit || !st) { return ''; }
		var lines = [];
		if (st.tires) { lines.push('Fitted: ' + setLabel(st.tire_set_id, st.tires) + ' (' + tiresTitle(Object.assign({}, r.tires, st.tires)) + ')'); }
		if (st.readings) {
			TI.positions.forEach(function (pos) {
				var x = st.readings[pos];
				if (x) { lines.push(pos + ': ' + pOut(x.kpa) + ' ' + U.pressure + ', ' + [tOut(x.in_c), tOut(x.mid_c), tOut(x.out_c)].join('/') + ' °' + U.temp); }
			});
		}
		if (st.setup) { lines.push('Setup: ' + st.setup.replace(/\n/g, '; ')); }
		return lines.join('\n');
	}
	var COL = {
		lap: ['Lap', function (r) { return r.label; }, function () { return 'l lapno'; }],
		incl: ['Incl.', function () { return ''; }, function (r) { return 'incl' + (r.excluded ? ' is-excluded' : ''); }],
		driver: ['Driver', function (r) { return driverNames[r.driver_person_id] || ''; }, function () { return 'l'; }],
		flag: ['Flag', function (r) { return r.flag + (r.fuelSave ? '·FS' : ''); }, function (r) { return 'flag flag-' + r.flag + (Number(r.telemetry_flag) ? ' race-control' : ''); }],
		// Where the time came from: official timing (solid underline), telemetry (dotted), typed (none).
		lapTime: ['Lap time', function (r) { return fmt(r.lap_ms); }, function (r) {
			return (r.isBest ? 'best-lap' : '') + (r.lap_source === 'official' ? ' official' : r.lap_source === 'telemetry' || (!r.lap_source && r.telemetry_lap_id) ? ' tele' : '');
		}],
		// Blank on pit laps: an in-lap's gap to the best says nothing.
		deltaBest: ['Δ best', function (r) { return r.isPit ? '' : (r.isBest && r.deltaBestMs !== null ? 'best' : delta(r.deltaBestMs)); }, function (r) { return r.isBest ? 'calc best-lap' : 'calc'; }],
		// A predicted stop is the plan's, not a pit lap: "stop?", and its fuel marked as planned.
		sinceStop: ['Since stop', function (r) { return { pit: 'PIT', planned: 'stop?' }[S.stopKind(r)] || r.sinceStop; }],
		added: ['Added ' + U.fuel, function (r) {
			var kind = S.stopKind(r);
			return kind === 'planned' ? '~' + fuel(r.fuelAdded) : kind === 'pit' ? fuel(r.fuelAdded) + (SOURCE_MARK[r.fuelSource] || '') + (r.fuelOver > 1 ? ' !' : '') : '';
		},
			function (r) { return r.fuelOver > 1 ? 'calc over' : (r.fuelSource === 'assumed' ? 'calc assumed' : (r.fuelSource === 'jugs' ? 'calc jugs' : 'calc')); }],
		fuelLeft: ['Fuel left ' + U.fuel, function (r) { return fuel(r.fuelLeft); }, function () { return 'calc banded'; }, function (r) { return fuelBand(r.fuelLeft); }],
		usedEst: ['Used est', function (r) { return fuel(r.usedEst); }, function () { return 'calc'; }],
		usedDash: ['Used dash', function (r) { return r.usedDash === null || r.usedDash === undefined ? '' : fuel(r.usedDash); },
			function (r) { return 'dash' + (r.dashRestart || (r.dashDelta !== null && Math.abs(r.dashDelta) >= 1) ? ' dash-off' : ''); }, null,
			function (r) {
				if (r.dashRestart) {
					return 'Dash went down from ' + fuel(r.dashRestart.litres) + ' ' + U.fuel + ' (lap ' + r.dashRestart.label + '): stop not ticked? The count restarts here.';
				}
				if (r.dashAfterFill) {
					return 'Read after the fill: the first lap of the new stint.';
				}
				if (!r.dashRate) { return ''; }
				var rate = function (v) { return (v / U.litresPerUnit).toFixed(2); };
				if (!r.dashRecent) {
					return rate(r.dashRate) + ' ' + U.fuel + '/lap average over ' + r.dashLaps + ' laps since the fill (stint: too few readings for recent)';
				}
				return rate(r.dashRecent.rate) + ' ' + U.fuel + '/lap since lap ' + r.dashRecent.fromLabel + ' (' + r.dashRecent.laps + ' laps) \u00b7 stint ' + rate(r.dashRate) + ' over ' + r.dashLaps + ' laps';
			}],
		lapsToRes: ['Laps to res.', function (r) { return n1(r.lapsToReserve); }, function () { return 'calc banded'; }, function (r) { return lapsBand(r.lapsToReserve); }],
		timeToRes: ['Time to res.', function (r) { return fmtClock(r.timeToReserveMs); }, function () { return 'calc'; }],
		jugsToFull: ['Jugs to full', function (r) { return jugs(r.jugsToFull); }, function () { return 'calc jugs'; }],
		secsToFull: ['Secs to full', function (r) { return n1(r.secsToFull); }, function () { return 'calc'; }],
		avgGreen: ['Avg green', function (r) { return fmt(r.avgGreenMs); }, function () { return 'calc'; }],
		elapsed: ['Elapsed', function (r) { return fmtClock(r.elapsedMs); }, function () { return 'calc'; }],
		timeLeft: ['Time left', function (r) { return fmtClock(r.timeLeftMs); }, function () { return 'calc'; }],
		lapsToGo: ['Laps to go', function (r) { return n1(r.lapsLeftAvg); }, function () { return 'calc'; }],
		maxLaps: ['Max laps', function (r) { return n1(r.lapsLeftGreen); }, function () { return 'calc'; }],
		stopsLeft: ['Stops left', function (r) { return r.tanksLeft === null ? '' : r.stopsLeft + ' (' + r.tanksLeft.toFixed(1) + ')'; }, function () { return 'calc'; }],
		jugsToEnd: ['Jugs to end', function (r) { return n1(r.jugsToEnd); }, function () { return 'calc'; }],
		stint: ['Stint', function (r) { return fmtClock(r.stintMs); }, function (r) { return 'stint-' + r.stintState; }],
		tires: ['Tires', function (r) { return setLabel(r.tireSetId, r.tires); }, function (r) { return 'calc tires' + (r.tireChange ? ' tire-change' : ''); }, null,
			function (r) { return r.tires && Object.keys(r.tires).length ? tiresTitle(r.tires) + ' · lap ' + r.lapsOnTires + ' on these' : ''; }],
		stop: ['Stop', function (r) { return stopSummary(r); }, function () { return 'calc stop-cell'; }, null, function (r) { return stopTitle(r); }],
		notes: ['Notes', function (r) { return r.notes || ''; }, function () { return 'notes'; }]
	};
	function buildCols(jugMode) {
		var names;
		if (mode() === 'qualifying') {
			names = ['lap', 'incl', 'driver', 'flag', 'lapTime', 'deltaBest', 'fuelLeft', 'lapsToRes', 'elapsed', 'timeLeft', 'tires', 'notes'];
		} else if (mode() === 'practice') {
			names = ['lap', 'incl', 'driver', 'flag', 'lapTime', 'deltaBest', 'sinceStop', 'added', 'fuelLeft', 'usedEst', 'usedDash', 'lapsToRes',
				'elapsed', 'timeLeft', 'stint', 'tires', 'stop', 'notes'];
		} else {
			names = ['lap', 'incl', 'driver', 'flag', 'lapTime', 'sinceStop', 'added', 'fuelLeft', 'usedEst', 'usedDash', 'lapsToRes', 'timeToRes',
				jugMode ? 'jugsToFull' : 'secsToFull', 'avgGreen', 'elapsed', 'timeLeft', 'lapsToGo', 'maxLaps', 'stopsLeft']
				.concat(jugMode ? ['jugsToEnd'] : []).concat(['stint', 'tires', 'notes']);
		}
		var cols = names.map(function (n) { return COL[n]; });
		// Logger channels chosen on the Logger data page, before Notes.
		var lg = state.plan.logger;
		var extra = (state.plan.data_columns || []).filter(function () { return lg; }).map(function (name) {
			return [name, function (r) {
				var v;
				if (lg.live) {
					// Live: by the telemetry lap the row was filled from.
					v = r.telemetry_lap_id && lg.byTelemetry[r.telemetry_lap_id] ? lg.byTelemetry[r.telemetry_lap_id][name] : undefined;
				} else {
					v = !r.isPace && !r.predicted && lg.laps[String(r.raceLap)] ? lg.laps[String(r.raceLap)][name] : undefined;
				}
				return v === undefined || v === null ? '' : (Math.abs(v) >= 100 ? v.toFixed(0) : v.toFixed(2));
			}, function () { return 'calc logger'; }];
		});
		if (extra.length) { Array.prototype.splice.apply(cols, [cols.length - 1, 0].concat(extra)); }
		return cols;
	}
	var COLS = buildCols(state.plan.fueling === 'jugs');

	function cell(tag, text, cls) {
		var el = document.createElement(tag);
		el.textContent = text === null || text === undefined ? '' : String(text);
		if (cls) { el.className = cls; }
		return el;
	}

	// ── Rendering ───────────────────────────────────────────────────────────

	var lastSummary = null;
	// The summary the read-out drew: the rows' figures with live fuel in place, when there is a reading.
	var readoutSummary = null;
	// The run sheet as last drawn, for the stop estimate (the stops panel keeps its own lastRows).
	var sheetRows = [];
	var lastResult = null;

	// Each part of the page draws on its own: if one hits a problem (odd data,
	// a stale cached file), the others, and above all the lap entry form,
	// still work, and the problem is shown instead of failing silently.
	var failed = {};
	function safely(name, fn) {
		try {
			fn();
			delete failed[name];
		} catch (e) {
			failed[name] = e && e.message ? e.message : String(e);
			if (window.console) { console.error('Run sheet: ' + name, e); }
		}
		var box = $('sheet-error');
		if (box) {
			var keys = Object.keys(failed);
			box.hidden = !keys.length;
			box.textContent = keys.length ? 'Part of this page could not be drawn (' + keys.map(function (k) { return k + ': ' + failed[k]; }).join('; ') + '). Laps can still be entered; try reloading.' : '';
		}
	}

	function render() {
		safely('control', renderControl);
		safely('telemetry', renderTelemetry);
		safely('lights', paintLights);
		safely('problems', renderProblems);
		safely('flags', renderFlags);
		safely('lap entry', labelSubmit);
		var result = null;
		safely('sheet', function () {
			// Race mode fills in the rest of the race; the others show laps run only.
			result = mode() === 'race' ? S.forecast(state.plan, merged()) : S.compute(state.plan, merged());
			lastSummary = result.summary;
			sheetRows = result.rows;
			lastResult = result;
		});
		if (!result) { return null; }
		safely('progress bar', function () { renderBar(result.summary, result.rows); });
		safely('read-out', function () { renderReadout(result.summary, liveFuelNow()); pinVisibility(); });
		safely('table', function () { renderTable(result.rows); });
		safely('stats', function () { renderStats(S.stats(state.plan, merged())); });
		safely('summary', checkSummary);
		safely('tires', function () { renderTires(result.summary); });
		safely('stops', function () { renderStops(result.rows); });
		safely('runs', function () { renderRunPanel(result.rows); });
		safely('tire pressures', function () { renderPressures(result.rows); });
		safely('fuel plan', function () { renderFuelPlan(result.summary); });
		safely('lap clock', function () { renderLapClock(result.rows); });
		safely('plan', function () { renderPlan(result.summary.plan); });
		return result;
	}

	function renderTable(rows) {
		COLS = buildCols(state.plan.fueling === 'jugs');
		var head = $('sheet-head');
		if (head.childElementCount !== COLS.length) {
			head.textContent = '';
			COLS.forEach(function (c) { head.appendChild(cell('th', c[0], c === COL.notes ? 'l' : '')); });
		}
		var body = $('sheet-body');
		var frag = document.createDocumentFragment();
		var editable = state.editor.is_me;
		var lastReal = null;
		var runsByNo = {};
		if (mode() === 'practice' && lastSummary && lastSummary.runs) {
			lastSummary.runs.forEach(function (run) { runsByNo[run.no] = run; });
		}
		var shownRun = null;
		rows.forEach(function (r) {
			if (runsByNo[r.runNo] && r.runNo !== shownRun) {
				shownRun = r.runNo;
				frag.appendChild(runHeadRow(runsByNo[r.runNo]));
			}
			var tr = document.createElement('tr');
			var classes = [];
			if (r.runNo && state.collapsedRuns[runKey(runsByNo[r.runNo])]) { classes.push('run-collapsed'); }
			if (r.excluded) { classes.push('excluded'); }
			var stopClass = { pit: 'pit', planned: 'planned-stop' }[S.stopKind(r)];
			if (stopClass) { classes.push(stopClass); }
			var band = S.flagBand(r.flag);
			if (band) { classes.push('lap-' + band); }
			if (r.predicted) { classes.push('predicted'); }
			if (state.outbox[r.id]) { classes.push('pending'); }
			tr.className = classes.join(' ');
			COLS.forEach(function (c) {
				var td = cell('td', c[1](r), c[2] ? c[2](r) : '');
				var tip = c[4] ? c[4](r) : '';
				if (tip) { td.title = tip; }
				var b = c[3] ? c[3](r) : null;
				if (b) {
					// Data-driven colour, so it can't live in rw.css.
					td.style.background = b.bg;
					td.style.color = b.fg;
				}
				if (c === COL.incl && !r.predicted) {
					// Include tick: the one thing that changes straight from the table.
					var box = document.createElement('input');
					box.type = 'checkbox';
					box.checked = !r.excluded;
					box.disabled = !editable;
					box.title = 'Include in best and average lap times';
					box.addEventListener('click', function (e) { e.stopPropagation(); });
					box.addEventListener('change', function () {
						var lap = find(r.id);
						if (lap) { queue(Object.assign({}, lap, { excluded: box.checked ? 0 : 1 })); }
					});
					td.appendChild(box);
				}
				if (editable && !r.predicted) { td.className += ' edit-cell'; }
				tr.appendChild(td);
			});
			if (editable && !r.predicted) {
				tr.addEventListener('click', function () { startEdit(r.id); });
				tr.title = 'Click to edit';
			}
			if (!r.predicted) { lastReal = tr; }
			frag.appendChild(tr);
		});
		// Redrawing empties the table for a moment, which would snap the list
		// (or, on a phone, the page) back to the top: keep where the reader is.
		var wrap = body.closest('.sheet-wrap');
		var keepTop = wrap ? wrap.scrollTop : 0;
		var keepY = window.pageYOffset;
		var shownReal = body.querySelectorAll('tr:not(.predicted):not(.run-head)');
		var following = isOnScreen(shownReal.length ? shownReal[shownReal.length - 1] : null, wrap);
		body.textContent = '';
		body.appendChild(frag);
		if (wrap) { wrap.scrollTop = keepTop; }
		if (window.pageYOffset !== keepY) { window.scrollTo(window.pageXOffset, keepY); }
		// New laps go at the bottom of the real laps; keep that point in view
		// when a lap is added and the reader was watching the latest lap, so
		// someone scrolled back through the stint stays where they are.
		var realCount = rows.filter(function (r) { return !r.predicted; }).length;
		if (realCount !== state.shownRealCount) {
			var first = state.shownRealCount === undefined;
			state.shownRealCount = realCount;
			if (wrap && (following || first)) {
				if (lastReal) {
					var rowBox = lastReal.getBoundingClientRect();
					var wrapBox = wrap.getBoundingClientRect();
					wrap.scrollTop += rowBox.top - wrapBox.top - wrap.clientHeight * 0.6;
				} else {
					wrap.scrollTop = 0;
				}
			}
		}
		rows = rows.filter(function (r) { return !r.predicted; });
		if ($('sheet-count')) { $('sheet-count').textContent = rows.length ? rows.length + ' rows.' : 'No laps yet.'; }
	}

	function readoutCell(container, label, value, cls, bg) {
		var div = document.createElement('div');
		if (cls) { div.className = cls; }
		if (bg) { div.style.background = bg.bg; div.style.color = bg.fg; }
		div.appendChild(cell('span', value === '' || value === null || value === undefined ? '—' : value, 'val'));
		div.appendChild(cell('span', label, 'lbl'));
		container.appendChild(div);
	}

	// ── Official time to go (Race Monitor, via field-timing.js) ────────────
	// Shown beside the sheet's own time left while Race Monitor has a live
	// session. They should agree: more than a minute apart usually means the
	// sheet's green time or session length is off (or a red flag stopped the
	// official clock), so the box turns amber and says by how much.
	state.official = { live: false };
	function hmsToMs(text) {
		var m = /^\s*(\d+):(\d{1,2}):(\d{1,2})(?:\.\d+)?\s*$/.exec(text || '');
		return m ? ((+m[1] * 60 + +m[2]) * 60 + +m[3]) * 1000 : null;
	}
	function officialParts(s) {
		var o = state.official;
		var ms = o.live ? hmsToMs(o.timeToGo) : null;
		if (ms === null) { return null; }
		var diff = s && s.timeLeftMs !== null && s.timeLeftMs !== undefined ? s.timeLeftMs - ms : null;
		var off = diff !== null && Math.abs(diff) > 60000;
		return {
			text: fmtClock(ms),
			cls: 'official-clock' + (o.stale ? ' stale' : '') + (off ? ' warn' : ''),
			title: 'Race Monitor\'s time to go' + (o.session ? ' (' + o.session + ')' : '') + (o.stale ? ', not updated lately' : '')
				+ (off ? '. The sheet\'s time left is ' + fmtClock(Math.abs(diff)) + (diff > 0 ? ' more' : ' less') + ': check the green time and session length in Settings.' : '')
		};
	}
	function officialCell(box, s, extra) {
		var x = officialParts(s);
		if (!x) { return; }
		readoutCell(box, 'Official time to go', x.text, x.cls + (extra ? ' ' + extra : ''));
		var div = box.lastChild;
		div.id = 'ro-official';
		div.title = x.title;
	}
	document.addEventListener('rw:timing', function (e) {
		var was = state.official.live && hmsToMs(state.official.timeToGo) !== null;
		state.official = e.detail || { live: false };
		safely('stop time', tickStopTime);
		var o = state.official;
		var liveBand = mode() === 'race' && o.live && !o.stale ? S.liveFlagBand(o.flag) : null;
		if (lastSummary && liveBand !== (state.barLiveBand || null)) {
			safely('progress bar', function () { renderBar(lastSummary, sheetRows); });
		}
		var now = state.official.live && hmsToMs(state.official.timeToGo) !== null;
		if (mode() === 'race') {
			// The Race panel's clock is in place whichever source it shows: just repaint it.
			if (lastSummary) { safely('race clock', function () { paintRaceClock(readoutSummary || lastSummary); paintPinned(); }); }
			return;
		}
		var div = $('ro-official');
		if (was !== now || (now && !div)) {
			// The box comes or goes: draw the read-out again.
			if (lastSummary) { safely('read-out', function () { renderReadout(lastSummary, liveFuelNow()); }); }
			return;
		}
		if (!now || !div) { return; }
		// Same box, new time: just change its text (this comes twice a second).
		var x = officialParts(lastSummary);
		div.querySelector('.val').textContent = x.text;
		var big = div.classList.contains('big');
		div.className = x.cls + (big ? ' big' : '');
		div.title = x.title;
	});

	function tiresReadout(box, s) {
		if (s.tires && Object.keys(s.tires).length) {
			readoutCell(box, 'Tires · laps on them', setLabel(s.tireSetId, s.tires) + ' · ' + s.lapsOnTires, 'tires-cell');
		}
	}

	// ── Time until the next stop ──────────────────────────────────────────
	// The estimate itself is RWStrategy.stopTime (laps of the stop window at
	// the expected lap time for the flag). The box is redrawn with every read-out
	// and its text changes every second between laps.
	// Clock times are the track's ("14:55 CST"); the browser's zone when the track has none.
	function clockOfDay(ms) { return S.clockText(ms, boot.zone, serverNow()).text; }
	function stopEstimate(s) {
		if (!s || mode() !== 'race' || !s.windows || !s.windows.length) { return null; }
		var o = state.official || { live: false };
		var official = o.live ? hmsToMs(o.timeToGo) : null;
		var p = S.normalisePlan(state.plan);
		var driverCaution = Object.keys(p.driverRates).some(function (k) { return pnum(p.driverRates[k].caution_l) !== null; });
		var now = serverNow();
		return S.stopTime({
			rows: sheetRows, windows: s.windows, lap: s.lap, fuelLeft: s.fuelLeft, reserve: p.reserve, burnRate: s.burnRate,
			avgGreenMs: s.avgGreenMs, targetMs: p.targetMs, timeLeftMs: official !== null ? official : s.timeLeftMs,
			nowMs: now, lastCrossingMs: lastCrossingMs(sheetRows),
			liveFlag: o.live ? { live: true, stale: !!o.stale, flag: o.flag } : null,
			cautionRateKnown: p.cautionExplicit !== null || driverCaution, cautionRateL: p.cautionExplicit,
			lapFactor: p.cautionLapFactor, fuelFactor: p.cautionFuelFactor, cautionLaps: p.cautionLaps
		});
	}
	function stopTimeParts(est) {
		if (!est || est.status === 'none') { return null; }
		var count = function (ms) { return S.fmtMs(ms, false, 0); };
		var tag = est.caution ? ' (under caution)' : '';
		var parts = {
			cls: est.caution ? 'warn' : '', closes: '', label: 'Pit by time' + tag,
			title: 'Expecting ' + fmt(est.lapMs) + ' laps' + (est.caution ? ' under caution' : ' at green pace') + ', pit by lap ' + est.latestLap
				+ (est.earliestLap !== est.latestLap ? ' (window from lap ' + est.earliestLap + ')' : '')
				+ (est.caution ? '. Assumes ' + est.cautionLeft + ' more caution lap' + (est.cautionLeft === 1 ? '' : 's') + ', then green' : '')
		};
		if (est.status === 'finish') {
			return Object.assign(parts, { text: 'No stop needed', sub: 'fuel lasts to the flag', cls: 'good' });
		}
		if (est.status === 'now') {
			return Object.assign(parts, { text: 'Stop now', sub: 'last lap to pit', cls: 'bad' });
		}
		// The window's two ends come from the same lap clock as the by time.
		var wc = S.windowClock(est, boot.zone, serverNow());
		parts.text = '~' + wc.text;
		parts.closes = wc.countdown.kind + ' in ' + count(wc.countdown.ms);
		parts.title += '. The window runs from ' + (wc.open ? 'now' : wc.from) + ' to ' + wc.to + ' ' + wc.zone + (est.caution ? ' if the caution lasts as assumed' : '');
		if (est.status !== 'wait') { parts.cls = est.caution ? 'warn' : 'good'; }
		return parts;
	}
	// The Stops panel's clock line changes every second between laps.
	function tickStopTime() {
		var div = $('ro-stop');
		var s = readoutSummary || lastSummary;
		if (!div || !s) { return; }
		var x = stopTimeParts(stopEstimate(s));
		if (!x) { return; }
		div.className = 'stop-time ' + x.cls;
		div.title = x.title;
		div.textContent = x.text;
		var closes = $('ro-stop-closes');
		if (closes) { closes.textContent = x.closes; }
		var note = $('ro-stops-note');
		if (note) { note.textContent = stopsNote(stopEstimate(s)); }
	}
	function stopsNote(est) { return est && est.caution ? 'under caution' : 'next window'; }

	// ── Stint and driver time ─────────────────────────────────────────────
	// Two different clocks: the stint restarts at every stop (and on a driver
	// change), the driver time only when another driver gets in.
	function stintCell(box, s, cls) {
		readoutCell(box, 'Fuel stint', fmtClock(s.stintMs), cls);
		box.lastChild.title = 'Time since the last pit stop or driver change. Restarts at every stop, even when the same driver stays in. Driver time counts from when the driver got in.';
	}
	function hoursMinutes(ms) {
		var m = Math.round(ms / 60000);
		return Math.floor(m / 60) + ':' + (m % 60 < 10 ? '0' : '') + (m % 60);
	}
	// Under a caution the lap estimate (at green pace) comes too early in the race but too late on the clock: say so.
	function underCaution() {
		var flag = liveFlagLetter();
		if (flag === null) {
			var real = sheetRows.filter(function (r) { return !r.predicted; });
			flag = real.length ? real[real.length - 1].flag : null;
		}
		return flag === 'Y' || flag === 'R' || flag === 'YG';
	}
	function driveParts(s) {
		var d = s.drive;
		if (!d || !d.laps) { return null; }
		if (d.changeAtPit) {
			// Each row is the car at the line, so a pit row holds the driver who got in: until the crew names them, whose time it is isn't known.
			// The worst case stays in view, coloured by it: the driver before stayed in.
			var stayed = d.stayedDriverId ? driverNames[d.stayedDriverId] || 'Driver' : null;
			return {
				text: 'driver change?',
				name: 'driver change?', time: d.stayedMs !== null && d.stayedMs !== undefined ? fmtClock(d.stayedMs) : '—', max: d.maxMs ? hoursMinutes(d.maxMs) : '',
				cls: { over: 'bad' }[d.stayedState] || 'warn', sub: stayed ? 'if ' + stayed + ' stayed in (pit at lap ' + d.changeAtPit + ')' : '(pit at lap ' + d.changeAtPit + ')', note: 'name who got in on that row',
				title: 'Lap ' + d.changeAtPit + ' is a pit stop with no driver. A pit row holds the driver getting in; enter them there and the drive time picks up from that stop.'
					+ (stayed ? ' Until then the time shown is ' + stayed + '’s if they stayed in.' : '')
			};
		}
		var name = d.driverId ? (driverNames[d.driverId] || 'Driver') : 'Driver?';
		var notes = [];
		if (d.unknown) {
			notes.push(d.blankLaps ? 'no driver on the last ' + d.blankLaps + ' lap' + (d.blankLaps === 1 ? '' : 's') + ': counted as ' + name : 'no driver entered');
		}
		if (d.estimatedLaps) {
			notes.push(d.estimatedLaps + ' lap' + (d.estimatedLaps === 1 ? '' : 's') + ' with no time counted at the average lap');
		}
		var parts = {
			text: name + ' ' + (d.estimatedLaps ? '~' : '') + fmtClock(d.ms) + (d.maxMs ? ' / ' + hoursMinutes(d.maxMs) : ''),
			cls: { near: 'warn', over: 'bad' }[d.state] || '',
			name: name,
			time: (d.estimatedLaps ? '~' : '') + fmtClock(d.ms),
			max: d.maxMs ? hoursMinutes(d.maxMs) : '',
			sub: '',
			note: notes.join('; '),
			title: 'Time since ' + name + ' got in (from lap ' + d.firstLabel + '). Fuel stops with the same driver don’t restart it; pace laps and time in the pits count.'
		};
		if (!d.maxMs) { return parts; }
		if (d.state === 'over') {
			parts.sub = 'over max: change now';
		} else if (d.afterFlag) {
			parts.sub = 'max not reached before the flag';
		} else if (d.changeNow) {
			parts.sub = 'change this lap';
		} else {
			// The deadline is by the clock (last crossing + time left to max), whatever the pace; the lap is an estimate.
			var crossing = lastCrossingMs(sheetRows) || serverNow();
			var lap = d.changeLap !== null ? ' (~lap ' + d.changeLap + (underCaution() ? ' if green' : '') + ')' : '';
			parts.sub = 'change by ~' + clockOfDay(crossing + d.leftMs) + lap;
			parts.title += ' Max is reached at about ' + clockOfDay(crossing + d.leftMs) + ' by the clock.'
				+ (d.changeLap !== null ? ' Lap ' + d.changeLap + ' is the last lap inside it at the average green lap, with the forecast’s fuel stops; under a caution the laps are slower, so it comes after the clock time.' : '');
		}
		return parts;
	}
	function driveCell(box, s) {
		var x = driveParts(s);
		if (!x) { return; }
		readoutCell(box, 'Driver time (in car)', x.text, 'drive-time ' + x.cls);
		var div = box.lastChild;
		div.title = x.title;
		div.insertBefore(cell('span', x.sub, 'sub'), div.lastChild);
		div.insertBefore(cell('span', x.note, 'sub opens'), div.lastChild);
	}
	// The stop the driver can't reach inside max: "driver over max before stop 2".
	// w is a forecast window: w.stop matches the drive check (1 = next stop), w.no is the race's stop number shown.
	function driveStopNote(s, w) {
		return s.drive && s.drive.overBeforeStop === w.stop ? 'driver over max before stop ' + w.no : '';
	}

	// The car's live fuel between lap crossings, or null to show the rows' figures.
	function liveFuelNow() {
		var t = state.telemetry;
		return lastResult && t && t.live_fuel ? S.liveFuel(state.plan, lastResult, t.live_fuel, serverNow()) : null;
	}

	var LIVE_LABELS = /^(Fuel left|Laps to reserve|Laps of fuel|Pit by lap|Next stop window|Stops left)/;

	// The readout with the live fuel figures in place of the rows', each marked "live".
	function renderReadout(rowSummary, live) {
		var box = $('readout');
		var s = live ? Object.assign({}, rowSummary, {
			fuelLeft: live.fuelLeft, lapsToReserve: live.lapsToReserve, pitByLap: live.pitByLap,
			windows: live.windows, stopsLeft: live.stopsLeft
		}) : rowSummary;
		readoutSummary = s;
		readoutLive = !!live;
		readoutCells(box, s);
		var note = $('live-fuel-note');
		if (note) {
			note.hidden = !(live && live.refuelSeen);
			if (live && live.refuelSeen) {
				var at = new Date(Date.parse(String(live.refuelUtc).replace(' ', 'T') + 'Z'));
				note.textContent = 'Refuel seen ' + at.toLocaleTimeString([], { hour12: false }) + ', waiting for the lap';
			}
		}
		if (!live || mode() === 'race') { return; }
		Array.prototype.forEach.call(box.children, function (div) {
			var lbl = div.querySelector('.lbl');
			if (lbl && LIVE_LABELS.test(lbl.textContent)) {
				lbl.appendChild(cell('span', 'live', 'live-tag'));
			}
		});
	}

	function readoutCells(box, s) {
		box.textContent = '';
		var p = s.plan;
		if (mode() === 'qualifying') {
			// Best lap first and biggest; then the two things that end a run: fuel and the clock.
			readoutCell(box, 'Best lap', fmt(s.bestMs), 'hero');
			readoutCell(box, 'Time left', fmtClock(Math.max(s.timeLeftMs, 0)), 'big');
			officialCell(box, s, 'big');
			readoutCell(box, 'Fuel left ' + U.fuel, fuel(s.fuelLeft), 'banded big', fuelBand(s.fuelLeft));
			readoutCell(box, 'Laps of fuel', n1(s.lapsToReserve), 'banded big', lapsBand(s.lapsToReserve));
			readoutCell(box, 'Last lap', fmt(s.lastMs));
			var lastRow = s.lastMs !== null && s.bestMs !== null ? s.lastMs - s.bestMs : null;
			readoutCell(box, 'Last vs best', lastRow === null ? '' : (lastRow === 0 ? 'best' : delta(lastRow)), lastRow === 0 ? 'good' : '');
			readoutCell(box, 'Laps', s.lap);
			tiresReadout(box, s);
			return;
		}
		if (mode() === 'practice') {
			readoutCell(box, 'Laps', s.lap);
			readoutCell(box, 'Time left', fmtClock(Math.max(s.timeLeftMs, 0)));
			officialCell(box, s);
			readoutCell(box, 'Last lap', fmt(s.lastMs));
			readoutCell(box, 'Best lap', fmt(s.bestMs));
			readoutCell(box, 'Avg green', fmt(s.avgGreenMs));
			readoutCell(box, 'Fuel left ' + U.fuel, fuel(s.fuelLeft), 'banded', fuelBand(s.fuelLeft));
			readoutCell(box, 'Laps to reserve', n1(s.lapsToReserve), 'banded', lapsBand(s.lapsToReserve));
			stintCell(box, s, '');
			if (s.measuredRate !== null) { readoutCell(box, 'Measured ' + U.fuel + '/lap', (s.measuredRate / U.litresPerUnit).toFixed(2)); }
			if (s.dashRate !== null) { readoutCell(box, 'Dash ' + U.fuel + '/lap', (s.dashRate / U.litresPerUnit).toFixed(2)); }
			tiresReadout(box, s);
			return;
		}
		racePanels(box, s);
	}

	// ── Race mode: the five panels ─────────────────────────────────────────
	// Race (the clock), Stops (when to pit), Fuel, Driver (drive time, when the
	// engine reports it) and Pace. Each is a small block: a label, a headline
	// and a few figures.
	var readoutLive = false;
	function panel(cls, label, note) {
		var pn = document.createElement('div');
		pn.className = 'pn ' + cls;
		var l = cell('div', label, 'lbl');
		if (note !== undefined) { l.appendChild(cell('i', note)); }
		pn.appendChild(l);
		return pn;
	}
	function bigLine(pn, text, small, cls) {
		var d = cell('div', text, 'big' + (cls ? ' ' + cls : ''));
		if (small) { d.appendChild(cell('small', small)); }
		pn.appendChild(d);
		return d;
	}
	/** A span of plain text and key words: seg('lap ', ['117', 'k']) — a pair is [text, class]. */
	function seg() {
		var sp = document.createElement('span');
		Array.prototype.forEach.call(arguments, function (a) {
			if (typeof a === 'string') { sp.appendChild(document.createTextNode(a)); } else if (a.nodeType) { sp.appendChild(a); } else { sp.appendChild(cell('span', a[0], a[1] || 'k')); }
		});
		return sp;
	}
	/** Lines of figures, a dot between those on one line. */
	function subLines(pn, lines) {
		var d = document.createElement('div');
		d.className = 'subs';
		lines.forEach(function (line) {
			var ln = document.createElement('div');
			ln.className = 'ln';
			line.forEach(function (sp) { ln.appendChild(sp); });
			d.appendChild(ln);
		});
		pn.appendChild(d);
		return d;
	}
	function liveTag(pn) { if (readoutLive) { pn.querySelector('.lbl').appendChild(cell('span', 'live', 'live-tag')); } }

	// The Race panel's clock: Race Monitor's official time to go, or our own
	// clock only while live timing is off.
	function raceClockParts(s) {
		var x = officialParts(s);
		var own = s ? fmtClock(Math.max(s.timeLeftMs, 0)) : '';
		if (!x) { return { text: own, note: 'our clock', cls: '', title: '' }; }
		var o = state.official;
		return {
			text: x.text,
			note: 'official · ' + (!o.stale && S.isCautionFlagText(o.flag) ? 'under caution' : 'Race Monitor') + (o.stale ? ' (no update)' : ''),
			cls: x.cls.replace('official-clock', '').trim(),
			title: x.title + '. Our own clock: ' + own
		};
	}
	function paintRaceClock(s) {
		var big = $('ro-race-big');
		if (!big || !s) { return; }
		var x = raceClockParts(s);
		big.firstChild.nodeValue = x.text;
		big.className = 'big ' + x.cls;
		$('ro-race-note').textContent = x.note;
		big.parentNode.title = x.title;
	}

	function racePanels(box, s) {
		var p = s.plan;
		var ofLaps = s.lap > 0 && s.finishLap ? s.finishLap : (p.totalLaps ? Math.round(p.totalLaps) : null);
		box.classList.add('panels');
		box.textContent = '';

		var race = panel('race', 'Race', '');
		race.querySelector('i').id = 'ro-race-note';
		var rb = bigLine(race, '', 'to go');
		rb.id = 'ro-race-big';
		rb.insertBefore(document.createTextNode(''), rb.firstChild);
		var raceLines = [[seg('lap ', [String(s.lap)], ' ', ['/ ~' + (ofLaps || '?')]), seg([n1(s.lapsLeftAvg)], ' ', ['laps left'])]];
		if (s.minDriveLeftMs !== null) {
			raceLines.push([seg(['min drive left'], ' ', [s.minDriveLeftMs > 0 ? fmtClock(s.minDriveLeftMs) : 'met'])]);
		}
		subLines(race, raceLines);
		box.appendChild(race);
		paintRaceClock(s);

		// Stops
		var pi = S.pitIn(s);
		var est = stopEstimate(s);
		var sx = stopTimeParts(est);
		var stops = panel('stops' + (pi.kind === 'now' ? ' now' : (pi.soon && pi.kind === 'in' ? ' soon' : '')), 'Stops', stopsNote(est));
		stops.querySelector('i').id = 'ro-stops-note';
		var stopsLeft = s.stopsLeft === null ? '' : String(s.stopsLeft) + (s.requiredStopsLeft > (s.stopsLeft || 0) ? ' (rules ' + s.requiredStopsLeft + ')' : '');
		if (pi.kind === 'none') {
			bigLine(stops, !s.burnRate ? '—' : (s.timeLeftMs > 0 ? 'NO STOP' : 'RACE OVER'));
			subLines(stops, [[seg(!s.burnRate ? 'no fuel rate yet' : (s.timeLeftMs > 0 ? 'fuel lasts to the flag' : ''))], [seg([stopsLeft], ' ', ['stops left'])]]);
		} else {
			bigLine(stops, pi.kind === 'now' ? 'PIT NOW' : 'PIT IN ' + pi.laps, pi.kind === 'now' ? '' : (pi.laps === 1 ? 'lap' : 'laps'));
			var w = s.windows[0];
			var lines = [[seg(['window ' + (w.earliest === w.latest ? 'lap' : 'laps')], ' ', [w.earliest === w.latest ? String(w.latest) : w.earliest + '–' + w.latest])]];
			if (sx) {
				var clockSp = cell('span', sx.text, 'stop-time ' + sx.cls);
				clockSp.id = 'ro-stop';
				clockSp.title = sx.title;
				lines.push([clockSp]);
			}
			var closesSp = cell('span', sx ? sx.closes : '', 'stop-closes');
			closesSp.id = 'ro-stop-closes';
			lines.push([closesSp, seg([stopsLeft], ' ', ['stops left'])]);
			subLines(stops, lines);
		}
		liveTag(stops);
		box.appendChild(stops);

		// Fuel: the two bands keep their colours.
		var fuelPn = panel('fuel', 'Fuel', 'laps to reserve');
		var fb = bigLine(fuelPn, '');
		var fuelChip = cell('span', fuel(s.fuelLeft) + ' ' + U.fuel, 'band');
		var fbg = fuelBand(s.fuelLeft);
		if (fbg) { fuelChip.style.background = fbg.bg; fuelChip.style.color = fbg.fg; }
		var lapsChip = cell('span', n1(s.lapsToReserve) + ' laps', 'band res');
		var lbg = lapsBand(s.lapsToReserve);
		if (lbg) { lapsChip.style.background = lbg.bg; lapsChip.style.color = lbg.fg; }
		fb.appendChild(fuelChip);
		fb.appendChild(lapsChip);
		var rate = function (v) { return (v / U.litresPerUnit).toFixed(2); };
		var fuelLines = [[]];
		if (s.measuredRate !== null) { fuelLines[0].push(seg([rate(s.measuredRate)], ' ', [U.fuel + '/lap measured'])); }
		if (s.dashRate !== null) { fuelLines[0].push(seg([rate(s.dashRate)], ' ', [U.fuel + '/lap dash'])); }
		var jugMode = s.fueling === 'jugs';
		if (jugMode) { fuelLines.push([seg([jugs(s.jugsToFull)], ' ', ['jugs to full']), seg([n1(s.jugsToEnd)], ' ', ['jugs to end'])]); }
		if (s.stopsLeft !== null && s.stopsLeft <= 1 && s.fuelToAddToFinish !== null) {
			var finish = [seg(['add now to finish'], ' ', [fuel(s.fuelToAddToFinish) + ' ' + U.fuel])];
			if (jugMode && s.jugsToFinish !== null) { finish.push(seg([jugs(s.jugsToFinish)], ' ', ['jugs to finish'])); }
			else if (s.secondsToAddToFinish !== null) { finish.push(seg([n1(s.secondsToAddToFinish) + ' s'], ' ', ['fill time'])); }
			fuelLines.push(finish);
		}
		subLines(fuelPn, fuelLines.filter(function (l) { return l.length; }));
		liveTag(fuelPn);
		box.appendChild(fuelPn);

		// Driver: only when the engine reports drive time (summary.drive).
		var dv = S.driverView(s.drive);
		if (dv) {
			var drv = panel('drv ' + dv.state, 'Driver', 'consecutive');
			// The wording (clock deadline, "if green", "~", no-driver notes) is driveParts': one place decides.
			var dp = driveParts(s);
			bigLine(drv, dp.time, dp.max ? '/ ' + dp.max : '');
			drv.title = dp.title;
			if (dv.pct !== null) {
				var bar = document.createElement('div');
				bar.className = 'bar';
				var fill = document.createElement('i');
				fill.style.width = dv.pct + '%';
				bar.appendChild(fill);
				drv.appendChild(bar);
			}
			var dlines = [[seg([dp.name, 'who'], dp.sub ? ' · ' + dp.sub : '')]];
			if (dp.note) { dlines.push([seg([dp.note])]); }
			subLines(drv, dlines);
			box.appendChild(drv);
		}
		box.classList.toggle('n4', !dv);

		// Pace: a collapsible block on a phone.
		var pace = document.createElement('div');
		pace.className = 'pn pace';
		var det = document.createElement('details');
		var sum = document.createElement('summary');
		sum.appendChild(document.createTextNode('Pace '));
		sum.appendChild(cell('b', 'last ' + (fmt(s.lastMs) || '—')));
		det.appendChild(sum);
		var inner = document.createElement('div');
		inner.className = 'inner';
		inner.appendChild(cell('div', 'Pace', 'lbl'));
		inner.lastChild.appendChild(cell('i', 'last lap'));
		inner.appendChild(cell('div', fmt(s.lastMs) || '—', 'big'));
		var stintCls = { ok: 'good', near: 'warn', over: 'bad' }[s.stintState] || '';
		var tiresSp = null;
		if (s.tires && Object.keys(s.tires).length) {
			var tn = cell('span', setLabel(s.tireSetId, s.tires), 'tires');
			tn.title = tiresTitle(s.tires);
			tiresSp = seg(tn, ' ', ['·'], ' ' + s.lapsOnTires + ' ', ['laps']);
		}
		var paceLines = [
			[seg(['avg green'], ' ' + fmt(s.avgGreenMs)), seg(['best'], ' ' + fmt(s.bestMs))],
			[seg(['stint'], ' ', [fmtClock(s.stintMs), stintCls])]
		];
		paceLines[0][1].className = 'best';
		if (tiresSp) { paceLines[1].push(tiresSp); }
		subLines(inner, paceLines);
		if (s.tires && Object.keys(s.tires).length) {
			inner.appendChild(cell('div', tiresTitle(s.tires), 'corners'));
		}
		det.appendChild(inner);
		if (state.paceOpen === undefined) { state.paceOpen = !(window.matchMedia && window.matchMedia('(max-width: 760px)').matches); }
		det.open = state.paceOpen;
		det.addEventListener('toggle', function () { state.paceOpen = det.open; });
		pace.appendChild(det);
		box.appendChild(pace);

		pinData = { s: s, pi: pi, dv: dv, dp: dv ? driveParts(s) : null };
		paintPinned();
	}

	// ── The pinned line ────────────────────────────────────────────────────
	// One slim line at the top of the screen once the header has scrolled
	// away: flag, when to pit, fuel, driver time, the clock, the lap, and the
	// feed dots so a problem is never hidden.
	var pinData = null;
	function paintPinned() {
		var box = $('pinned');
		if (!box || box.hidden || document.body.classList.contains('hdr-pinned') || !pinData || mode() !== 'race') { return; }
		var s = pinData.s;
		var rc = raceClockParts(s);
		box.textContent = '';
		var rmFlag = $('rm-flag');
		if (rmFlag && !rmFlag.hidden && rmFlag.textContent) {
			var chip = cell('span', rmFlag.textContent, rmFlag.className.replace('rm-flag ', 'rm-flag ') + ' pin-flag');
			box.appendChild(chip);
		}
		var pi = pinData.pi;
		var pit = cell('span', '', 'pit' + (pi.kind === 'now' ? ' now' : (pi.soon && pi.kind === 'in' ? ' soon' : '')));
		if (pi.kind === 'in') {
			pit.appendChild(cell('b', 'PIT IN ' + pi.laps));
			pit.appendChild(document.createTextNode(' '));
			var wcp = S.windowClock(stopEstimate(s), boot.zone, serverNow());
			pit.appendChild(cell('span', '(' + (s.windows[0].earliest === s.windows[0].latest ? 'lap ' : 'laps ') + (s.windows[0].earliest === s.windows[0].latest ? s.windows[0].latest : s.windows[0].earliest + '–' + s.windows[0].latest) + (wcp ? ' · ' + wcp.text : '') + ')', 'lv'));
		}
		else { pit.appendChild(cell('b', pi.kind === 'now' ? 'PIT NOW' : (s.burnRate ? 'NO STOP' : '—'))); }
		box.appendChild(pit);
		var fuelSp = cell('span', '', '');
		fuelSp.appendChild(cell('b', fuel(s.fuelLeft) + ' ' + U.fuel));
		fuelSp.appendChild(document.createTextNode(' / '));
		var res = cell('span', n1(s.lapsToReserve), 'res');
		var lbg = lapsBand(s.lapsToReserve);
		if (lbg) { res.style.background = lbg.bg; res.style.color = lbg.fg; }
		fuelSp.appendChild(res);
		fuelSp.appendChild(cell('span', ' to res', 'u'));
		box.appendChild(fuelSp);
		if (pinData.dv) {
			var dp = pinData.dp;
			box.appendChild(cell('b', dp.name + ' ' + dp.time.replace(/:\d\d$/, '') + (dp.max ? ' / ' + dp.max : ''), 'dv drv-' + pinData.dv.state));
		}
		var go = cell('span', '', '');
		go.appendChild(cell('b', rc.text));
		go.appendChild(document.createTextNode(' to go'));
		box.appendChild(go);
		var lap = cell('span', '', 'opt');
		lap.appendChild(document.createTextNode('lap '));
		lap.appendChild(cell('b', String(s.lap)));
		box.appendChild(lap);
		box.appendChild(cell('span', '', 'sp'));
		var dots = cell('span', '', 'dots opt');
		[['light-telemetry', 'Telem'], ['light-timing', 'Timing']].forEach(function (pair) {
			var light = $(pair[0]);
			var dot = cell('i', '', 'dot');
			dot.setAttribute('data-state', light ? light.getAttribute('data-state') : 'idle');
			dot.setAttribute('data-on', light ? light.getAttribute('data-on') : '0');
			dots.appendChild(dot);
			dots.appendChild(document.createTextNode(' ' + pair[1] + ' '));
		});
		box.appendChild(dots);
	}
	// Shown once the timeline has scrolled off the top.
	function pinVisibility() {
		var box = $('pinned');
		var bar = $('race-bar');
		if (!box || !bar || mode() !== 'race') { return; }
		var wasHidden = box.hidden;
		box.hidden = !(bar.getBoundingClientRect().bottom < 0);
		if (wasHidden && !box.hidden) { paintPinned(); }
		document.body.classList.toggle('pin-on', !box.hidden);
	}
	window.addEventListener('scroll', pinVisibility, { passive: true });
	window.addEventListener('resize', pinVisibility);

	// Tires panel: what's on the car now; starting tires can be set here.
	function renderTires(s) {
		var box = $('tires-panel');
		if (!box || box.contains(document.activeElement)) { return; }   // don't redraw under someone choosing
		box.textContent = '';
		var head = document.createElement('div');
		head.className = 'tires-now';
		head.appendChild(cell('span', 'Tires', 'lbl'));
		if (s.tires && Object.keys(s.tires).length) {
			head.appendChild(cell('strong', setLabel(s.tireSetId, s.tires)));
			TI.positions.forEach(function (pos) { head.appendChild(cell('span', pos + ' ' + serialOf(s.tires[pos]), 'tire-serial')); });
			head.appendChild(cell('span', s.lapsOnTires + (s.lapsOnTires === 1 ? ' lap' : ' laps') + ' on these', 'muted'));
		} else {
			head.appendChild(cell('span', TI.tires.length ? 'None chosen: set the starting tires to count laps against them.' : 'No tires in the garage yet. Add tires (Garage) to record laps against them.', 'muted'));
		}
		box.appendChild(head);
		if (!boot.canEdit || !TI.tires.length) { return; }

		var start = state.plan.start_tires || { set_id: null, tires: {} };
		var det = document.createElement('details');
		det.className = 'tires-start';
		if (state.tiresOpen) { det.open = true; }
		det.addEventListener('toggle', function () { state.tiresOpen = det.open; });
		det.appendChild(cell('summary', 'Starting tires'));
		var row = document.createElement('div');
		row.className = 'tire-pick';
		var setSel = document.createElement('select');
		setSel.appendChild(cell('option', 'Choose a set…'));
		setSel.lastChild.value = '';
		TI.sets.forEach(function (st) { var o = cell('option', st.name); o.value = st.id; setSel.appendChild(o); });
		setSel.value = start.set_id || '';
		row.appendChild(labelled('Set', setSel));
		var corners = {};
		TI.positions.forEach(function (pos) {
			corners[pos] = tireSelect(start.tires[pos]);
			row.appendChild(labelled(pos, corners[pos]));
		});
		// Choosing a set fills the four corners; any corner can then be changed.
		setSel.addEventListener('change', function () {
			var st = setById[setSel.value];
			if (st) { TI.positions.forEach(function (pos) { corners[pos].value = st.tires[pos] || ''; }); }
		});
		var save = cell('button', 'Save starting tires', 'btn btn-small');
		save.type = 'button';
		save.addEventListener('click', function () {
			var tires = {};
			TI.positions.forEach(function (pos) { if (corners[pos].value) { tires[pos] = corners[pos].value; } });
			save.disabled = true;
			RW.postJSON('/strategy/' + planId + '/tires', { set_id: setSel.value || null, tires: tires })
				.then(function (res) {
					state.plan = res.plan;
					adoptRevision(res.revision);
					state.tiresOpen = false;
					save.blur();
					render();
				})
				.catch(function () { save.disabled = false; window.alert('Could not save the tires. Check the connection.'); });
		});
		row.appendChild(save);
		det.appendChild(row);
		box.appendChild(det);
	}
	function labelled(text, control) {
		var wrap = document.createElement('label');
		wrap.className = 'tire-corner';
		wrap.appendChild(cell('span', text));
		wrap.appendChild(control);
		return wrap;
	}

	// Stops log: every stop with something recorded, and the end of the
	// session once it has readings. A stop shows what was done on the pit lap
	// (tires fitted, setup changes, and readings from before runs had their
	// own records) and the end-of-run readings of the run that stop ended:
	// hot pressure, bled to, tire and brake temperatures, as typed in the
	// Tire pressures panel or the run panel. Those live on the run's record
	// (state.runs), not on the lap, so they're looked up by the run.
	function renderStops(rows) {
		var box = $('stops-list');
		if (!box) { return; }
		box.textContent = '';
		var runs = (lastSummary && lastSummary.runs) || [];
		var runEndingAt = {};
		var openRun = null;
		runs.forEach(function (run) { if (run.endLapId) { runEndingAt[run.endLapId] = run; } else { openRun = run; } });
		rows.forEach(function (r) {
			if (!r.isPit || r.predicted) { return; }
			var run = runEndingAt[r.id];
			var end = run ? ((runRecord(run) || {}).end || {}) : {};
			var item = stopItem('Stop ' + r.stopNo + ' · lap ' + r.label + (driverNames[r.driver_person_id] ? ' · ' + driverNames[r.driver_person_id] : ''), r.stop_data, end, r.tires);
			if (item) { box.appendChild(item); }
		});
		if (openRun) {
			var end = (runRecord(openRun) || {}).end || {};
			var item = stopItem('End of session' + (openRun.lastLabel ? ' · lap ' + openRun.lastLabel + ' so far' : ''), null, end, null);
			if (item) { box.appendChild(item); }
		}
		$('stops-log').hidden = !box.childElementCount;
	}

	/** One entry of the stops log, or null when nothing was recorded. */
	function stopItem(title, st, end, tiresBefore) {
		st = st || {};
		var hasEnd = ['hot', 'bled', 'brakes'].some(function (k) { return end[k] && Object.keys(end[k]).length; });
		if (!st.tires && !st.readings && !st.setup && !hasEnd) { return null; }
		var item = document.createElement('div');
		item.className = 'stop-item';
		item.appendChild(cell('h3', title));
		if (st.tires) {
			item.appendChild(cell('p', 'Fitted ' + setLabel(st.tire_set_id, Object.assign({}, tiresBefore, st.tires)) + ': ' + tiresTitle(Object.assign({}, tiresBefore, st.tires))));
		}
		if (hasEnd) { item.appendChild(endReadingsTable(end)); }
		if (st.readings) {
			// Readings kept on the pit lap by older sheets.
			var t = document.createElement('table');
			t.className = 'grid readings-view';
			var h = document.createElement('tr');
			['', U.pressure, 'In °' + U.temp, 'Mid °' + U.temp, 'Out °' + U.temp].forEach(function (x) { h.appendChild(cell('th', x)); });
			t.appendChild(h);
			TI.positions.forEach(function (pos) {
				var x = st.readings[pos];
				if (!x) { return; }
				var tr = document.createElement('tr');
				[pos, pOut(x.kpa), tOut(x.in_c), tOut(x.mid_c), tOut(x.out_c)].forEach(function (v, i) { tr.appendChild(cell('td', v, i ? 'num' : '')); });
				t.appendChild(tr);
			});
			item.appendChild(t);
		}
		if (st.setup) {
			var ul = document.createElement('ul');
			ul.className = 'setup-changes';
			st.setup.split('\n').forEach(function (line) { if (line.trim()) { ul.appendChild(cell('li', line.trim())); } });
			item.appendChild(ul);
		}
		return item;
	}

	/** End-of-run readings per corner: only the columns something was typed in. */
	function endReadingsTable(end) {
		var hot = end.hot || {}, bled = end.bled || {}, br = end.brakes || {};
		var avg = function (x) {
			if (x.avg_c !== undefined && x.avg_c !== null) { return x.avg_c; }
			var v = [x.in_c, x.mid_c, x.out_c].filter(function (y) { return y !== undefined && y !== null; });
			return v.length ? v.reduce(function (a, b) { return a + b; }, 0) / v.length : null;
		};
		var cols = [
			['Hot ' + U.pressure, function (pos) { return hot[pos] && hot[pos].kpa !== undefined ? pOut(hot[pos].kpa) : ''; }],
			['Bled to', function (pos) { return bled[pos] !== undefined ? pOut(bled[pos]) : ''; }],
			['In / Mid / Out °' + U.temp, function (pos) { var x = hot[pos] || {}; return [x.in_c, x.mid_c, x.out_c].some(function (y) { return y !== undefined && y !== null; }) ? [x.in_c, x.mid_c, x.out_c].map(function (y) { return y === undefined || y === null ? '–' : tOut(y); }).join(' / ') : ''; }],
			['Avg °' + U.temp, function (pos) { var a = hot[pos] ? avg(hot[pos]) : null; return a === null ? '' : tOut(a); }],
			['Disc / Caliper °' + U.temp, function (pos) { var b = br[pos] || {}; return b.disc_c !== undefined || b.caliper_c !== undefined ? [b.disc_c, b.caliper_c].map(function (y) { return y === undefined || y === null ? '–' : tOut(y); }).join(' / ') : ''; }]
		].filter(function (c) { return TI.positions.some(function (pos) { return c[1](pos) !== ''; }); });
		var t = document.createElement('table');
		t.className = 'grid readings-view';
		var h = document.createElement('tr');
		h.appendChild(cell('th', ''));
		cols.forEach(function (c) { h.appendChild(cell('th', c[0], 'num')); });
		t.appendChild(h);
		TI.positions.forEach(function (pos) {
			var vals = cols.map(function (c) { return c[1](pos); });
			if (vals.every(function (v) { return v === ''; })) { return; }
			var tr = document.createElement('tr');
			tr.appendChild(cell('td', pos));
			vals.forEach(function (v) { tr.appendChild(cell('td', v, 'num')); });
			t.appendChild(tr);
		});
		var wrap = document.createElement('div');
		wrap.className = 'table-scroll';
		wrap.appendChild(t);
		return wrap;
	}

	// Progress on a time axis: race time from the start to the projected flag,
	// where we are, a thin line on every hour of the race clock, the flag over
	// the laps run, stops already made and (race mode) the window for each stop
	// still to make. Laps are placed at their race time (the laps run, then the
	// forecast's), so a long lap, such as one with a red-flag stop, is as wide
	// as the time it took.
	function renderBar(s, rows) {
		var box = $('race-bar');
		if (!box) { return; }
		box.textContent = '';
		var total = Math.max(s.finishLap || 0, s.lap, 1);
		var avgMs = s.avgGreenMs || (s.plan && s.plan.targetMs) || 0;
		var ends = S.lapEndsMs(rows, avgMs);
		var lapMs = function (lap) { return S.lapToMs(ends, lap, avgMs); };
		var axisMs = Math.max(s.elapsedMs + Math.max(s.timeLeftMs, 0), lapMs(total), 1);
		var frac = function (lap) { return Math.max(0, Math.min(1, lapMs(lap) / axisMs)); };
		var pct = function (lap) { return frac(lap) * 100 + '%'; };
		var widthPct = function (from, to) { return (frac(to) - frac(from)) * 100 + '%'; };
		var track = document.createElement('div');
		track.className = 'race-track';
		box.appendChild(track);   // in the page first, so its width can be measured

		var fill = document.createElement('div');
		fill.className = 'race-fill';
		fill.style.width = pct(s.lap);
		track.appendChild(fill);
		// The flag over the laps run (yellow, red), from the same classifier as the table's rows.
		var flagSpan = function (from, to, band, title) {
			var span = document.createElement('div');
			span.className = 'race-flag ' + band;
			span.style.left = pct(from);
			span.style.width = 'calc(' + widthPct(from, to) + ' + 1px)';
			span.title = title;
			track.appendChild(span);
		};
		// A red flag whose time is known (the flags log) is drawn at that time and as long as it lasted,
		// in place of the red laps it falls in; otherwise a red lap is red from crossing to crossing.
		var crossing = s.lap > 0 ? lastCrossingMs(rows) : null;
		var greenAt = S.raceClockStart(crossing, ends[s.lap] || 0, greenFlagMs());
		var reds = S.redPeriods((state.telemetry && state.telemetry.incidents) || [], ends, greenAt, flagsUntil(), avgMs);
		S.flagSpans(rows).forEach(function (f) {
			if (f.band === 'red' && reds.some(function (r) { return r.from < f.to && r.to > f.from; })) { return; }
			var first = Math.floor(f.from) + 1;
			var last = Math.ceil(f.to);
			flagSpan(f.from, Math.min(f.to, s.lap), f.band, (f.band === 'red' ? 'Red flag' : 'Caution') + ', lap ' + first + (last > first ? '–' + last : ''));
		});
		reds.forEach(function (r) {
			flagSpan(r.from, r.to, 'red', 'Red flag, ' + fmtClock(r.ms) + (r.open ? ' (in progress)' : '') + ', lap ' + (Math.floor(r.from) + 1));
		});
		// The lap in progress takes live timing's flag, so a caution shows before the lap completes.
		var o = state.official || {};
		state.barLiveBand = mode() === 'race' && o.live && !o.stale ? S.liveFlagBand(o.flag) : null;
		if (state.barLiveBand && s.lap < total) {
			flagSpan(s.lap, s.lap + 1, state.barLiveBand + ' live', 'Now: ' + o.flag);
		}

		// Not an hour line in the last 2% of the bar, where it would sit on the finish.
		for (var h = 1; h * 3600000 < axisMs * 0.98; h++) {
			var line = document.createElement('div');
			line.className = 'race-hour';
			line.style.left = h * 3600000 / axisMs * 100 + '%';
			line.title = h + 'h of race time';
			line.appendChild(cell('span', h + 'h', 'race-hour-lbl'));
			track.appendChild(line);
		}

		// The stop windows sit on the bar in one lane, labelled "stop·from–to"
		// when the window is wide enough to hold it (the title always has it).
		var windows = mode() === 'race' ? (s.windows || []) : [];
		windows.forEach(function (w) {
			var range = w.earliest === w.latest ? String(w.latest) : w.earliest + '–' + w.latest;
			var win = document.createElement('div');
			win.className = 'race-window lane-one' + (w.stop === 1 ? ' next' : '');
			win.style.left = pct(w.earliest - 1);
			win.style.width = 'calc(' + widthPct(w.earliest - 1, w.latest) + ' + 2px)';
			win.title = 'Stop ' + w.no + ': any lap from ' + w.earliest + ' to ' + w.latest;
			if (driveStopNote(s, w)) {
				win.className += ' over-max';
				win.title += ' (' + driveStopNote(s, w) + (s.drive.changeLap !== null && s.drive.changeLap !== undefined ? ', by lap ' + s.drive.changeLap : '') + ')';
			}
			if ((frac(w.latest) - frac(w.earliest - 1)) * track.clientWidth >= range.length * 6 + 8) {
				win.appendChild(cell('span', w.no + '·', 'race-window-no'));
				win.appendChild(document.createTextNode(range));
			}
			track.appendChild(win);
		});
		s.pitLaps.forEach(function (lap, i) {
			var mark = document.createElement('div');
			mark.className = 'race-pit';
			mark.style.left = pct(lap - 0.5);
			mark.title = 'Stop ' + (i + 1) + ', lap ' + lap;
			track.appendChild(mark);
		});
		var now = document.createElement('div');
		now.className = 'race-now';
		now.style.left = pct(s.lap);
		track.appendChild(now);
		// The next-lap marker rides on the now line: "L118 70s" (the lap and its countdown).
		var nowLbl = cell('span', '', 'race-now-lbl');
		nowLbl.style.left = pct(s.lap);
		track.appendChild(nowLbl);

		var legend = document.createElement('div');
		legend.className = 'race-legend';
		legend.appendChild(cell('span', 'Lap ' + s.lap + ' of ~' + total + ' · ' + fmtClock(s.elapsedMs) + ' run · ' + fmtClock(Math.max(s.timeLeftMs, 0)) + ' left'));
		var right = cell('span', '', 'race-windows');
		right.appendChild(cell('span', '', 'race-expect'));
		right.appendChild(document.createTextNode(
			(mode() === 'race' && !windows.length ? (s.timeLeftMs > 0 ? ' · enough fuel to the flag' : ' · race over') : '')
			+ (mode() === 'race' && s.burnRate ? ' · ' + (s.burnRate / U.litresPerUnit).toFixed(2) + ' ' + U.fuel + '/lap' : '')));
		var overStops = windows.map(function (w) { return driveStopNote(s, w); }).filter(Boolean);
		if (overStops.length) { right.appendChild(cell('span', ' · ' + overStops.join(' · '), 'drv-over-note')); }
		legend.appendChild(right);
		box.appendChild(legend);
		tickLapClock();
	}

	// ── Practice runs ───────────────────────────────────────────────────────
	// A run is worked out from the pit stops (see runsOf in the engine); what's
	// recorded about it lives in state.runs, keyed by the pit lap before it.
	function runKey(run) { return run ? (run.afterLapId || 'first') : ''; }
	function runRecord(run) {
		var key = run.afterLapId || null;
		for (var i = 0; i < state.runs.length; i++) {
			if ((state.runs[i].after_lap_id || null) === key) { return state.runs[i].data || {}; }
		}
		return null;
	}
	function runHeadRow(run) {
		var tr = document.createElement('tr');
		tr.className = 'run-head' + (state.selectedRun === runKey(run) ? ' selected' : '');
		var td = document.createElement('td');
		td.colSpan = COLS.length;
		var collapsed = !!state.collapsedRuns[runKey(run)];
		td.appendChild(cell('span', (collapsed ? '▸ ' : '▾ ') + 'Run ' + run.no, 'run-no'));
		var bits = ['laps ' + run.firstLabel + '–' + run.lastLabel + (run.open ? ' (out now)' : '')];
		if (driverNames[run.driverId]) { bits.push(driverNames[run.driverId]); }
		if (run.tires && Object.keys(run.tires).length) { bits.push(setLabel(run.tireSetId, run.tires)); }
		if (run.bestMs !== null) { bits.push('best ' + fmt(run.bestMs)); }
		if (run.avgGreenMs !== null) { bits.push('avg ' + fmt(run.avgGreenMs)); }
		if (run.fuelUsed !== null) { bits.push(fuel(run.fuelUsed) + ' ' + U.fuel + ' used'); }
		var rec = runRecord(run);
		if (rec && ((rec.start && Object.keys(rec.start).length) || (rec.end && Object.keys(rec.end).length))) { bits.push('notes ✓'); }
		td.appendChild(cell('span', bits.join(' · '), 'run-info'));
		var btn = cell('button', state.selectedRun === runKey(run) ? 'Showing' : 'Details', 'btn btn-small');
		btn.type = 'button';
		btn.addEventListener('click', function (e) {
			e.stopPropagation();
			state.selectedRun = runKey(run);
			render();
			var panel = $('run-panel');
			if (panel) { panel.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
		});
		td.appendChild(btn);
		tr.appendChild(td);
		tr.addEventListener('click', function () {
			state.collapsedRuns[runKey(run)] = !state.collapsedRuns[runKey(run)];
			render();
		});
		return tr;
	}

	// Older practice sheets kept hot readings and setup changes on the pit lap;
	// show those until the run gets its own record.
	function legacyRun(run, rows) {
		var out = { start: {}, end: {} };
		rows.forEach(function (r) {
			var st = r.stop_data;
			if (!st) { return; }
			if (r.id === run.endLapId && st.readings) { out.end.hot = st.readings; }
			if (r.id === run.afterLapId && st.setup) { out.start.setup = st.setup; }
		});
		return out;
	}

	// After a save the panel is drawn afresh, so "Saved" is kept here and
	// shown again by the new panel: proof the readings went in, and that the
	// Stops log below now has them.
	var savedAt = {};
	function markSaved(key) { savedAt[key] = new Date(serverNow()); }
	function savedNote(key) {
		var at = savedAt[key];
		return cell('span', at ? 'Saved at ' + at.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }) + '. Shown under Stops.' : '', at ? 'saved-note' : 'muted');
	}

	// ── Saving run records ──────────────────────────────────────────────────
	// The run panel and the tire pressure panel each edit some fields of the
	// same records, so a save starts from the record as it is and changes
	// only the fields that form shows: an emptied field is removed, the rest
	// are kept.
	function readInput(el) {
		if (el.dataset.kind === 'text') { return el.value.trim() || null; }
		if (el.dataset.kind === 'p') { return pIn(el.value); }
		if (el.dataset.kind === 't') { return tIn(el.value); }
		return numOrNull(el.value);
	}
	function setPath(obj, path, v) {
		var parts = path.split('.');
		var node = obj;
		// An empty PHP map arrives as [] — named keys set on an array are lost
		// by JSON.stringify, so anything that isn't a plain object is replaced.
		for (var i = 0; i < parts.length - 1; i++) {
			var next = node[parts[i]];
			node = node[parts[i]] = next && typeof next === 'object' && !Array.isArray(next) ? next : {};
		}
		if (v === null) { delete node[parts[parts.length - 1]]; } else { node[parts[parts.length - 1]] = v; }
	}
	// inputs: elements with data-run (pit lap id, or '' for run 1) and data-path.
	// Returns a promise; rejects with 'numbers' when a reading isn't a number.
	function saveRunInputs(inputs, withSummary) {
		var byRun = {};
		var bad = false;
		inputs.forEach(function (el) {
			var v = readInput(el);
			if (Number.isNaN(v)) { bad = true; el.setAttribute('aria-invalid', 'true'); return; }
			el.removeAttribute('aria-invalid');
			var key = el.dataset.run || '';
			if (!byRun[key]) {
				var existing = null;
				state.runs.forEach(function (r) { if ((r.after_lap_id || '') === key) { existing = r.data; } });
				byRun[key] = JSON.parse(JSON.stringify(existing || { start: {}, end: {} }));
			}
			setPath(byRun[key], el.dataset.path, v);
		});
		if (bad) { return Promise.reject('numbers'); }
		var keys = Object.keys(byRun);
		// Put the edited records in place first, so the results below use them.
		keys.forEach(function (k) {
			state.runs = state.runs.filter(function (r) { return (r.after_lap_id || '') !== k; })
				.concat([{ after_lap_id: k || null, data: byRun[k] }]);
		});
		var summary = withSummary ? pressureSnapshot() : null;
		var chain = Promise.resolve(null);
		keys.forEach(function (key, i) {
			chain = chain.then(function () {
				var payload = { after_lap_id: key || null, data: byRun[key] };
				if (summary && i === keys.length - 1) { payload.summary = summary; }
				return RW.postJSON('/strategy/' + planId + '/runs', payload);
			}).then(function (res) {
				state.runs = res.runs;
				adoptRevision(res.revision);
				return res;
			});
		});
		return chain;
	}

	function renderRunPanel(rows) {
		var box = $('run-panel');
		if (!box) { return; }
		var runs = (lastSummary && lastSummary.runs) || [];
		if (!runs.length) { box.hidden = true; return; }
		box.hidden = false;
		var run = null;
		runs.forEach(function (x) { if (runKey(x) === state.selectedRun) { run = x; } });
		run = run || runs[runs.length - 1];
		var rec = runRecord(run) || legacyRun(run, rows);
		// Don't redraw under someone typing, or when nothing it shows has changed.
		var sig = JSON.stringify([runKey(run), run.lastLabel, run.open, rec, run.tires]);
		if (box.contains(document.activeElement) || box.dataset.sig === sig) { return; }
		box.dataset.sig = sig;
		box.textContent = '';
		var canEdit = !!boot.canRuns;
		var start = rec.start || {};
		var end = rec.end || {};

		var head = document.createElement('div');
		head.className = 'run-panel-head';
		head.appendChild(cell('h2', 'Run ' + run.no + ' · laps ' + run.firstLabel + '–' + run.lastLabel));
		head.appendChild(cell('span', [driverNames[run.driverId] || '', run.tires && Object.keys(run.tires).length ? setLabel(run.tireSetId, run.tires) + ' (' + tiresTitle(run.tires) + ')' : ''].filter(Boolean).join(' · '), 'muted'));
		box.appendChild(head);

		var cols = document.createElement('div');
		cols.className = 'run-cols';
		var inputs = [];
		function input(path, value, kind, label) {
			var el = document.createElement('input');
			el.inputMode = kind === 'text' ? 'text' : 'decimal';
			el.value = value === undefined || value === null ? '' : (kind === 'p' ? pOut(value) : kind === 't' ? tOut(value) : value);
			el.disabled = !canEdit;
			el.dataset.path = path;
			el.dataset.run = run.afterLapId || '';
			el.dataset.kind = kind;
			if (label) { el.setAttribute('aria-label', label); }
			inputs.push(el);
			return el;
		}
		function area(path, value, label, rowsN) {
			var wrap = document.createElement('label');
			wrap.className = 'run-text';
			wrap.appendChild(cell('span', label));
			var ta = document.createElement('textarea');
			ta.rows = rowsN || 3;
			ta.value = value || '';
			ta.disabled = !canEdit;
			ta.dataset.path = path;
			ta.dataset.run = run.afterLapId || '';
			ta.dataset.kind = 'text';
			inputs.push(ta);
			wrap.appendChild(ta);
			return wrap;
		}

		// Three columns: start conditions, one end-of-run table (pressures,
		// tire temps, brake temps on one row per corner), then comments.
		cols.className = 'run-cols run-cols-practice';

		// Start of run
		var startCol = document.createElement('section');
		startCol.appendChild(cell('h3', 'Start of run', 'run-col-head'));
		var w = start.weather || {};
		var wx = document.createElement('div');
		wx.className = 'run-weather';
		[['Air °' + U.temp, 'start.weather.air_c', w.air_c, 't'], ['Track °' + U.temp, 'start.weather.track_c', w.track_c, 't'], ['Tires °' + U.temp, 'start.weather.tire_c', w.tire_c, 't'],
			['Humidity %', 'start.weather.humidity', w.humidity, 'n'], ['Sky', 'start.weather.sky', w.sky, 'text']].forEach(function (x) {
			var l = document.createElement('label');
			l.appendChild(cell('span', x[0]));
			l.appendChild(input(x[1], x[2], x[3]));
			wx.appendChild(l);
		});
		startCol.appendChild(wx);
		startCol.appendChild(area('start.setup', start.setup, 'Setup changes before this run (one per line)', 4));
		startCol.appendChild(cell('p', 'Cold pressures and the baseline method are in Tire pressures below.', 'muted small'));
		cols.appendChild(startCol);

		// End of run: everything read off the car, corner by corner. Hot and
		// bled-to are the same fields as in Tire pressures below.
		var endCol = document.createElement('section');
		endCol.appendChild(cell('h3', 'End of run' + (run.open ? ' (still out)' : ''), 'run-col-head'));
		var hot = end.hot || {};
		var bled = end.bled || {};
		var br = end.brakes || {};
		var t = document.createElement('table');
		t.className = 'readings-grid run-end-grid';
		var groups = document.createElement('tr');
		[['', 1], ['Pressure (' + U.pressure + ')', 2], ['Tire °' + U.temp, 3], ['Brake °' + U.temp, 2]].forEach(function (g) {
			var th = cell('th', g[0], g[0] ? 'grp' : '');
			th.colSpan = g[1];
			groups.appendChild(th);
		});
		t.appendChild(groups);
		var heads = document.createElement('tr');
		['', 'Hot', 'Bled to', 'In', 'Mid', 'Out', 'Disc', 'Caliper'].forEach(function (x, i) {
			heads.appendChild(cell('th', x, i === 1 || i === 3 || i === 6 ? 'grp-start' : ''));
		});
		t.appendChild(heads);
		TI.positions.forEach(function (pos) {
			var x = hot[pos] || {};
			var b = br[pos] || {};
			var tr = document.createElement('tr');
			tr.appendChild(cell('th', pos));
			[input('end.hot.' + pos + '.kpa', x.kpa, 'p', pos + ' hot pressure'), input('end.bled.' + pos, bled[pos], 'p', pos + ' bled to'),
				input('end.hot.' + pos + '.in_c', x.in_c, 't', pos + ' tire inside'), input('end.hot.' + pos + '.mid_c', x.mid_c, 't', pos + ' tire middle'),
				input('end.hot.' + pos + '.out_c', x.out_c, 't', pos + ' tire outside'),
				input('end.brakes.' + pos + '.disc_c', b.disc_c, 't', pos + ' disc'), input('end.brakes.' + pos + '.caliper_c', b.caliper_c, 't', pos + ' caliper')
			].forEach(function (el, i) {
				var td = document.createElement('td');
				if (i === 0 || i === 2 || i === 5) { td.className = 'grp-start'; }
				td.appendChild(el);
				tr.appendChild(td);
			});
			t.appendChild(tr);
		});
		var scroll = document.createElement('div');
		scroll.className = 'table-scroll';
		scroll.appendChild(t);
		endCol.appendChild(scroll);
		cols.appendChild(endCol);

		// Comments
		var notesCol = document.createElement('section');
		notesCol.appendChild(cell('h3', 'Comments', 'run-col-head'));
		notesCol.appendChild(area('end.driver', end.driver, 'Driver', 3));
		notesCol.appendChild(area('end.engineer', end.engineer, 'Engineer', 3));
		cols.appendChild(notesCol);
		box.appendChild(cols);

		if (!canEdit) { return; }
		var actions = document.createElement('div');
		actions.className = 'form-actions';
		var save = cell('button', 'Save run ' + run.no, 'btn btn-primary');
		save.type = 'button';
		var msg = savedNote('run:' + runKey(run));
		save.addEventListener('click', function () {
			save.disabled = true;
			msg.textContent = 'Saving…';
			saveRunInputs(inputs, true)
				.then(function () { markSaved('run:' + runKey(run)); save.blur(); box.dataset.sig = ''; render(); })
				.catch(function (err) {
					save.disabled = false;
					msg.textContent = err === 'numbers' ? 'Readings must be numbers.' : 'Could not save. Check the connection.';
				});
		});
		actions.appendChild(save);
		actions.appendChild(msg);
		box.appendChild(actions);
	}

	// ── Fuel plan (no fuel stops: sprint, practice, qualifying) ─────────────
	// Formulas in the engine (fuelPlan). Litres are stored; the page shows the
	// team's fuel unit and, by weight, the team's weight unit at the event's
	// fuel density, since fuel is often filled and pumped out by weight.
	function renderFuelPlan(s) {
		var box = $('fuel-plan');
		if (!box) { return; }
		var p = state.plan;
		var sig = JSON.stringify([p.logger ? Object.keys(p.logger.laps || p.logger.byTelemetry || {}).length : 0, p.race_length_ms, p.target_lap_ms, p.fuel_per_lap_l, p.reserve_l, p.transit_fuel_l, p.intended_laps, p.tank_capacity_l,
			p.start_fuel_l, p.pumpout_l, p.dash_start_l, p.dash_end_l, p.density, s.lap, s.dashRate, p.previous_fuel, p.odometer, state.fuelPlanNote]);
		if (box.contains(document.activeElement) || box.dataset.sig === sig) { return; }
		box.dataset.sig = sig;
		box.textContent = '';
		var canEdit = !!boot.canEdit;
		var density = pnum(p.density) || 0.725;
		function toUnit(l) { return l === null || l === undefined || !isFinite(l) ? '' : (l / U.litresPerUnit).toFixed(2); }
		function toWeight(l) { return l === null || l === undefined || !isFinite(l) ? '' : (l * density / U.kgPerUnit).toFixed(2); }
		var fields = {};
		function field(key, label, value, kind) {
			var wrap = document.createElement('label');
			wrap.className = 'fp-field';
			wrap.appendChild(cell('span', label));
			var el = document.createElement('input');
			el.inputMode = 'decimal';
			el.disabled = !canEdit;
			// int and odo (odometer, in the car's own unit) are shown as typed; fuel is converted.
			el.value = kind === 'int' || kind === 'odo' ? (value === null || value === undefined ? '' : value) : toUnit(pnum(value));
			el.addEventListener('input', refresh);
			fields[key] = { el: el, kind: kind || 'fuel' };
			wrap.appendChild(el);
			return wrap;
		}
		// Fuel and weight side by side: typing either one fills the other.
		function pair(key, label, value) {
			var row = document.createElement('div');
			row.className = 'fp-pair';
			var l = field(key, label + ' ' + U.fuel, value);
			var w = document.createElement('label');
			w.className = 'fp-field';
			w.appendChild(cell('span', U.weight));
			var we = document.createElement('input');
			we.inputMode = 'decimal';
			we.disabled = !canEdit;
			we.value = toWeight(pnum(value));
			we.addEventListener('input', function () {
				var kg = numOrNull(we.value);
				fields[key].el.value = kg === null || Number.isNaN(kg) ? '' : toUnit(kg * U.kgPerUnit / density);
				refresh();
			});
			fields[key].el.addEventListener('input', function () {
				var v = numOrNull(fields[key].el.value);
				we.value = v === null || Number.isNaN(v) ? '' : toWeight(v * U.litresPerUnit);
			});
			w.appendChild(we);
			row.appendChild(l);
			row.appendChild(w);
			return row;
		}
		function value(key) {
			var f = fields[key];
			var v = numOrNull(f.el.value);
			if (v === null || Number.isNaN(v)) { return null; }
			return f.kind === 'int' ? Math.round(v) : f.kind === 'odo' ? v : v * U.litresPerUnit;
		}
		var outs = {};
		function result(key, label) {
			var d = document.createElement('div');
			d.className = 'fp-out';
			d.appendChild(cell('span', label, 'lbl'));
			outs[key] = cell('span', '', 'val');
			d.appendChild(outs[key]);
			return d;
		}
		function refresh() {
			var r = S.fuelPlan({
				sessionMs: pnum(p.race_length_ms), lapMs: pnum(p.target_lap_ms), rate: value('fuel_per_lap_l'),
				reserve: pnum(p.reserve_l), transit: value('transit_fuel_l'), intendedLaps: value('intended_laps'),
				capacity: pnum(p.tank_capacity_l), installed: value('start_fuel_l'), pumpout: value('pumpout_l'),
				dashStart: value('dash_start_l'), dashEnd: value('dash_end_l'), lapsRun: s.lap
			});
			var both = function (l) { return l === null ? '—' : toUnit(l) + ' ' + U.fuel + ' · ' + toWeight(l) + ' ' + U.weight; };
			outs.maxLaps.textContent = r.maxLaps === null ? '—' : r.maxLaps.toFixed(1);
			outs.maxReq.textContent = both(r.maxReq);
			outs.req.textContent = both(r.req);
			outs.req.parentNode.classList.toggle('bad', r.overCapacity);
			outs.maxReq.parentNode.classList.toggle('bad', !!r.maxOverCapacity);
			outs.maxReq.parentNode.title = r.maxOverCapacity ? 'A full session needs more than the tank holds: plan a stop or fewer laps' : '';
			outs.req.parentNode.title = r.overCapacity ? 'More than the tank holds (' + toUnit(pnum(p.tank_capacity_l)) + ' ' + U.fuel + ')' : '';
			outs.intended.textContent = r.intendedOver ? 'More laps than fit in the session' : '';
			// Blank intended laps: the session maximum, shown as the field's placeholder.
			fields.intended_laps.el.placeholder = r.intendedDefault ? String(r.intended) + ' (max)' : '';
			outs.req.parentNode.firstChild.textContent = r.intendedDefault ? 'Required for ' + r.intended + ' laps (session max)' : 'Required for intended laps';
			var est = value('fuel_per_lap_l');
			var vs = function (rate) { return rate === null ? '—' : toUnit(rate) + ' ' + U.fuel + '/lap' + (est ? ' (' + (rate >= est ? '+' : '') + ((rate / est - 1) * 100).toFixed(0) + '% vs est.)' : ''); };
			outs.pumpUsed.textContent = both(r.pumpUsed);
			outs.pumpRate.textContent = vs(r.pumpRate);
			outs.dashUsed.textContent = r.dashUsed === null ? '—' : toUnit(r.dashUsed) + ' ' + U.fuel;
			outs.dashRate.textContent = vs(r.dashRate);
			if (outs.odoDriven) {
				var a = value('odo_start');
				var b = value('odo_end');
				outs.odoDriven.textContent = a !== null && b !== null ? (b - a).toFixed(1) + ' ' + odo.unit + (s.lap ? ' · ' + ((b - a) / s.lap).toFixed(2) + ' ' + odo.unit + '/lap run' : '') : '—';
			}
		}

		var head = document.createElement('div');
		head.className = 'run-panel-head';
		head.appendChild(cell('h2', mode() === 'race' ? 'Fuel plan (start fill)' : 'Fuel plan'));
		head.appendChild(cell('span', fmtClock(pnum(p.race_length_ms)) + ' session · regular lap ' + fmt(pnum(p.target_lap_ms)) + ' · reserve ' + toUnit(pnum(p.reserve_l)) + ' ' + U.fuel
			+ ' · tank ' + toUnit(pnum(p.tank_capacity_l)) + ' ' + U.fuel + ' · ' + (density / U.kgPerUnit * U.litresPerUnit).toFixed(4) + ' ' + U.weight + '/' + U.fuel
			+ (pnum(p.fuel_per_lap_caution_l) !== null ? ' · FCY ' + toUnit(pnum(p.fuel_per_lap_caution_l)) + ' ' + U.fuel + '/lap' : ''), 'muted'));
		box.appendChild(head);
		var prev = p.previous_fuel;
		if (prev && canEdit) {
			var note = document.createElement('p');
			note.className = 'carry';
			note.appendChild(document.createTextNode(prev.plan + ' measured ' + toUnit(prev.rate) + ' ' + U.fuel + '/lap (' + (prev.how === 'pump' ? 'pumped out' : 'dash') + ') '));
			var use = cell('button', 'Use as est. ' + U.fuel + '/lap', 'btn btn-small');
			use.type = 'button';
			use.addEventListener('click', function () { fields.fuel_per_lap_l.el.value = toUnit(prev.rate); refresh(); });
			note.appendChild(use);
			box.appendChild(note);
		}

		var cols = document.createElement('div');
		cols.className = 'run-cols';
		var before = document.createElement('section');
		before.appendChild(cell('h3', 'Before', 'run-col-head'));
		var inRow = document.createElement('div');
		inRow.className = 'fp-row';
		inRow.appendChild(field('fuel_per_lap_l', 'Est. ' + U.fuel + '/lap', p.fuel_per_lap_l));
		inRow.appendChild(field('transit_fuel_l', 'Transit + warm-up ' + U.fuel, p.transit_fuel_l));
		inRow.appendChild(field('intended_laps', 'Intended laps', p.intended_laps, 'int'));
		before.appendChild(inRow);
		before.appendChild(result('maxLaps', 'Est. max laps'));
		before.appendChild(result('maxReq', 'Max required'));
		before.appendChild(result('req', 'Required for intended laps'));
		outs.intended = cell('p', '', 'warn-text');
		before.appendChild(outs.intended);
		before.appendChild(pair('start_fuel_l', 'Installed', p.start_fuel_l));
		// Readings taken before the session, mirrored by the end readings in After:
		// dash fuel level and odometer (the truth for distance, src/Odometer.php).
		var odo = p.odometer;
		var startRow = document.createElement('div');
		startRow.className = 'fp-row';
		startRow.appendChild(field('dash_start_l', 'Dash level start ' + U.fuel, p.dash_start_l));
		if (odo) { startRow.appendChild(field('odo_start', 'Odometer start ' + odo.unit, odo.start, 'odo')); }
		before.appendChild(startRow);
		cols.appendChild(before);

		var after = document.createElement('section');
		after.appendChild(cell('h3', 'After · ' + s.lap + ' laps run', 'run-col-head'));
		after.appendChild(pair('pumpout_l', 'Pumped out', p.pumpout_l));
		after.appendChild(result('pumpUsed', 'Pump used'));
		after.appendChild(result('pumpRate', 'Pump ' + U.fuel + '/lap'));
		var endRow = document.createElement('div');
		endRow.className = 'fp-row';
		endRow.appendChild(field('dash_end_l', 'Dash level end ' + U.fuel, p.dash_end_l));
		if (odo) { endRow.appendChild(field('odo_end', 'Odometer end ' + odo.unit, odo.end, 'odo')); }
		after.appendChild(endRow);
		after.appendChild(result('dashUsed', 'Dash used'));
		after.appendChild(result('dashRate', 'Dash ' + U.fuel + '/lap'));
		if (odo) { after.appendChild(result('odoDriven', 'Driven')); }
		// From the logger, when its export has a fuel-per-lap channel.
		var lgr = state.plan.logger;
		var fuelCol = lgr && !lgr.live ? lgr.columns.filter(function (c) { return /fuel.?lap|fuellap|fuel.?per.?lap/i.test(c); })[0] : null;
		if (fuelCol) {
			var vals = Object.keys(lgr.laps).map(function (k) { return lgr.laps[k][fuelCol]; }).filter(function (v) { return typeof v === 'number' && v > 0; });
			if (vals.length) {
				var lr = result('loggerRate', 'Logger ' + U.fuel + '/lap (' + fuelCol + ')');
				outs.loggerRate.textContent = toUnit(vals.reduce(function (a, b) { return a + b; }, 0) / vals.length) + ' avg of ' + vals.length + ' laps';
				after.appendChild(lr);
			}
		}
		if (s.dashRate !== null) {
			var lg = result('logDash', 'Lap log dash ' + U.fuel + '/lap');
			outs.logDash.textContent = toUnit(s.dashRate);
			after.appendChild(lg);
		}
		cols.appendChild(after);
		box.appendChild(cols);
		refresh();

		if (!canEdit) { return; }
		var actions = document.createElement('div');
		actions.className = 'form-actions';
		var save = cell('button', 'Save fuel plan', 'btn btn-primary');
		save.type = 'button';
		var msg = cell('span', '', 'muted');
		save.addEventListener('click', function () {
			var body = {};
			var bad = false;
			Object.keys(fields).forEach(function (k) {
				var raw = numOrNull(fields[k].el.value);
				if (Number.isNaN(raw)) { bad = true; return; }
				body[k] = value(k);
			});
			if (bad) { msg.textContent = 'Numbers only.'; return; }
			save.disabled = true;
			msg.textContent = 'Saving…';
			RW.postJSON('/strategy/' + planId + '/fuel-plan', body)
				.then(function (res) {
					state.plan = res.plan;
					state.fuelPlanNote = res.warning || null;
					adoptRevision(res.revision);
					save.blur();
					box.dataset.sig = '';
					render();
				})
				.catch(function () { save.disabled = false; msg.textContent = 'Could not save. Check the connection.'; });
		});
		actions.appendChild(save);
		if (state.fuelPlanNote) { actions.appendChild(cell('span', state.fuelPlanNote, 'warn-text')); }
		actions.appendChild(msg);
		box.appendChild(actions);
	}

	// ── Tire pressures (the baseline method; formulas in the engine) ────────
	var lastRows = [];
	function pnum(v) { return v === null || v === undefined || v === '' ? null : Number(v); }
	// The runs to show: from the sheet, or a first run waiting for its first lap.
	function pressureRuns() {
		var runs = (lastSummary && lastSummary.runs) || [];
		return runs.length ? runs : [{ no: 1, afterLapId: null, open: true, lastLabel: '' }];
	}
	// recOf(run) → that run's record ({start, end}); the saved ones by default.
	function pressureOpts(recOf) {
		recOf = recOf || function (run) { return runRecord(run) || {}; };
		var runs = pressureRuns();
		var first = recOf(runs[0]) || {};
		var st = first.start || {};
		var w = st.weather || {};
		var changedAt = {};
		lastRows.forEach(function (r) { if (r.isPit && r.stop_data && r.stop_data.tires) { changedAt[r.id] = r.stop_data.tires; } });
		var p = state.plan;
		return {
			positions: TI.positions,
			baseTireC: pnum(p.tire_base_tire_c), baseTrackC: pnum(p.tire_base_track_c),
			coldMinFront: pnum(p.cold_min_front_kpa), coldMinRear: pnum(p.cold_min_rear_kpa), hotMin: pnum(p.hot_min_kpa),
			start: { baseline: st.baseline || {}, target: st.target || {}, actual: st.cold || {}, tire_c: w.tire_c, track_c: w.track_c },
			stops: runs.map(function (run) {
				var end = (recOf(run) || {}).end || {};
				var hot = {};
				Object.keys(end.hot || {}).forEach(function (pos) { if (end.hot[pos].kpa !== undefined) { hot[pos] = end.hot[pos].kpa; } });
				var changed = {};
				Object.keys((run.endLapId && changedAt[run.endLapId]) || {}).forEach(function (pos) { changed[pos] = true; });
				return { hot: hot, bled: end.bled || {}, changed: changed };
			})
		};
	}
	// What gets saved on the plan: the next run sheet starts from "suggested",
	// and the tire set page lists these.
	function pressureSnapshot() {
		var opts = pressureOpts();
		var res = S.pressureMethod(opts);
		var corners = {};
		TI.positions.forEach(function (pos) {
			var c = res[pos];
			corners[pos] = { baseline: c.baseline, corrected: c.corrected, actual: c.actual, target: c.target,
				last_hot: c.lastHot, hot_eq: c.hotEq, bleed: c.bleed, growth: c.growth, suggested: c.suggested };
		});
		return { at: new Date(serverNow()).toISOString(), tires: (lastSummary && lastSummary.tires) || state.plan.start_tires && state.plan.start_tires.tires || {},
			conditions: { tire_c: opts.start.tire_c, track_c: opts.start.track_c }, corners: corners };
	}

	function renderPressures(rows) {
		var box = $('tire-pressures');
		if (!box) { return; }
		lastRows = rows.filter(function (r) { return !r.predicted; });
		var runs = pressureRuns();
		var sig = JSON.stringify([runs.map(function (r) { return [runKey(r), r.endLapId, r.lastLabel]; }), state.runs, state.plan.tire_base_tire_c,
			state.plan.tire_base_track_c, state.plan.cold_min_front_kpa, state.plan.cold_min_rear_kpa, state.plan.hot_min_kpa]);
		if (box.contains(document.activeElement) || box.dataset.sig === sig) { return; }
		box.dataset.sig = sig;
		box.textContent = '';
		var canEdit = !!boot.canRuns;
		var inputs = [];
		var calc = [];   // functions that refresh calculated cells from the inputs
		function input(run, path, value, kind, label) {
			var el = document.createElement('input');
			el.inputMode = 'decimal';
			el.value = value === undefined || value === null ? '' : (kind === 'p' ? pOut(value) : tOut(value));
			el.disabled = !canEdit;
			el.dataset.run = run.afterLapId || '';
			el.dataset.path = path;
			el.dataset.kind = kind;
			if (label) { el.setAttribute('aria-label', label); }
			el.addEventListener('input', refresh);
			inputs.push(el);
			return el;
		}
		function out(fn) {
			var span = cell('span', '', 'calc-val');
			calc.push(function (res) { fn(span, res); });
			return span;
		}
		function table(heads, rowFn) {
			var t = document.createElement('table');
			t.className = 'readings-grid pressure-grid';
			var h = document.createElement('tr');
			[''].concat(heads).forEach(function (x) { h.appendChild(cell('th', x)); });
			t.appendChild(h);
			TI.positions.forEach(function (pos) {
				var tr = document.createElement('tr');
				tr.appendChild(cell('th', pos));
				rowFn(pos).forEach(function (el) { var td = document.createElement('td'); td.appendChild(el); tr.appendChild(td); });
				t.appendChild(tr);
			});
			return t;
		}
		// Current inputs as records, for live results before saving.
		function liveRecOf() {
			var byRun = {};
			inputs.forEach(function (el) {
				var key = el.dataset.run || '';
				if (!byRun[key]) {
					var existing = null;
					state.runs.forEach(function (r) { if ((r.after_lap_id || '') === key) { existing = r.data; } });
					byRun[key] = JSON.parse(JSON.stringify(existing || { start: {}, end: {} }));
				}
				var v = readInput(el);
				setPath(byRun[key], el.dataset.path, Number.isNaN(v) ? null : v);
			});
			return function (run) { return byRun[run.afterLapId || ''] || runRecord(run) || {}; };
		}
		function refresh() {
			var res = S.pressureMethod(pressureOpts(liveRecOf()));
			calc.forEach(function (fn) { fn(res); });
		}

		var first = runs[0];
		var rec1 = runRecord(first) || {};
		var st = rec1.start || {};
		var w = st.weather || {};
		var p = state.plan;

		var head = document.createElement('div');
		head.className = 'run-panel-head';
		head.appendChild(cell('h2', 'Tire pressures'));
		var basis = [];
		if (pnum(p.tire_base_tire_c) !== null) { basis.push('baseline at ' + tOut(pnum(p.tire_base_tire_c)) + '°' + U.temp + ' tires / ' + (pnum(p.tire_base_track_c) !== null ? tOut(pnum(p.tire_base_track_c)) + '°' + U.temp : '—') + ' track'); }
		var mins = [];
		if (pnum(p.cold_min_front_kpa) !== null) { mins.push('cold F ' + pOut(pnum(p.cold_min_front_kpa))); }
		if (pnum(p.cold_min_rear_kpa) !== null) { mins.push('R ' + pOut(pnum(p.cold_min_rear_kpa))); }
		if (pnum(p.hot_min_kpa) !== null) { mins.push('hot ' + pOut(pnum(p.hot_min_kpa))); }
		if (mins.length) { basis.push('legal min ' + mins.join(' · ')); }
		head.appendChild(cell('span', basis.length ? basis.join(' · ') + ' (' + U.pressure + ')' : 'Set the baseline temperatures and legal minimums in Settings.', 'muted'));
		box.appendChild(head);
		if (p.tire_rules) { box.appendChild(cell('p', p.tire_rules, 'muted small pre-line')); }

		// Carry-forward from the previous session for this car.
		var from = boot.baselineFrom;
		if (from && canEdit) {
			var note = document.createElement('p');
			note.className = 'carry';
			note.appendChild(document.createTextNode(from.plan + ' suggested a new baseline: ' + TI.positions.map(function (pos) { return pos + ' ' + pOut(from.baseline[pos]); }).join(' · ') + ' '));
			var use = cell('button', 'Use it', 'btn btn-small');
			use.type = 'button';
			use.addEventListener('click', function () {
				inputs.forEach(function (el) {
					var m = el.dataset.run === '' && el.dataset.path.match(/^start\.(baseline|target)\.(\w+)$/);
					if (!m) { return; }
					var v = m[1] === 'baseline' ? from.baseline[m[2]] : from.target[m[2]];
					if (v !== undefined && (m[1] === 'baseline' || el.value === '')) { el.value = pOut(v); }
				});
				refresh();
			});
			note.appendChild(use);
			box.appendChild(note);
		}

		var cols = document.createElement('div');
		cols.className = 'run-cols';

		// Start of session
		var startCol = document.createElement('section');
		startCol.appendChild(cell('h3', 'Start', 'run-col-head'));
		var cond = document.createElement('div');
		cond.className = 'run-weather';
		[['Tires °' + U.temp, 'start.weather.tire_c', w.tire_c], ['Track °' + U.temp, 'start.weather.track_c', w.track_c], ['Air °' + U.temp, 'start.weather.air_c', w.air_c]].forEach(function (x) {
			var l = document.createElement('label');
			l.appendChild(cell('span', x[0]));
			l.appendChild(input(first, x[1], x[2], 't'));
			cond.appendChild(l);
		});
		startCol.appendChild(cond);
		startCol.appendChild(table(['Baseline', 'Corrected start', 'Actual start', 'Hot target'], function (pos) {
			var corrected = out(function (span, res) {
				var c = res[pos];
				span.textContent = c.corrected === null ? '—' : pOut(c.corrected);
				span.title = 'Baseline corrected for the tire and track temperature';
			});
			var actual = input(first, 'start.cold.' + pos, st.cold && st.cold[pos], 'p', pos + ' actual start');
			calc.push(function (res) { actual.classList.toggle('under-min', res[pos].warnings.indexOf('cold') >= 0); });
			return [input(first, 'start.baseline.' + pos, st.baseline && st.baseline[pos], 'p', pos + ' baseline'), corrected, actual,
				input(first, 'start.target.' + pos, st.target && st.target[pos], 'p', pos + ' hot target')];
		}));
		cols.appendChild(startCol);

		// Stops, then end of session
		var stopsCol = document.createElement('section');
		stopsCol.appendChild(cell('h3', 'Stops', 'run-col-head'));
		runs.forEach(function (run, i) {
			var end = (runRecord(run) || {}).end || {};
			var ew = end.weather || {};
			var block = document.createElement('div');
			block.className = 'pressure-stop';
			var title = run.endLapId ? 'Stop ' + run.no + ' · lap ' + run.lastLabel : (run.lastLabel ? 'End of session (lap ' + run.lastLabel + ' so far)' : 'End of session');
			var changedRow = lastRows.filter(function (r) { return r.id === run.endLapId; })[0];
			if (changedRow && changedRow.stop_data && changedRow.stop_data.tires) { title += ' · tires changed: ' + Object.keys(changedRow.stop_data.tires).join(', '); }
			block.appendChild(cell('h4', title));
			var wx = document.createElement('div');
			wx.className = 'run-weather';
			[['Air °' + U.temp, 'end.weather.air_c', ew.air_c], ['Track °' + U.temp, 'end.weather.track_c', ew.track_c]].forEach(function (x) {
				var l = document.createElement('label');
				l.appendChild(cell('span', x[0]));
				l.appendChild(input(run, x[1], x[2], 't'));
				wx.appendChild(l);
			});
			block.appendChild(wx);
			block.appendChild(table(['Hot', 'Bled to', 'Δ', 'Avg °' + U.temp], function (pos) {
				var h = (end.hot && end.hot[pos]) || {};
				var hotIn = input(run, 'end.hot.' + pos + '.kpa', h.kpa, 'p', pos + ' hot');
				calc.push(function (res) {
					var x = res[pos].stops[i];
					hotIn.classList.toggle('under-min', !!(x && x.hot !== null && pnum(p.hot_min_kpa) !== null && x.hot < pnum(p.hot_min_kpa)));
				});
				var delta = out(function (span, res) {
					var x = res[pos].stops[i];
					span.textContent = x && x.delta !== null ? (x.delta > 0 ? '+' : '') + pOut(x.delta) : '';
				});
				var avg = input(run, 'end.hot.' + pos + '.avg_c', h.avg_c, 't', pos + ' average temperature');
				// From inside / middle / outside, when those were entered in the run panel.
				var imo = [h.in_c, h.mid_c, h.out_c].filter(function (v) { return v !== undefined && v !== null; });
				if (imo.length === 3) { avg.placeholder = tOut((imo[0] + imo[1] + imo[2]) / 3); }
				return [hotIn, input(run, 'end.bled.' + pos, end.bled && end.bled[pos], 'p', pos + ' bled to'), delta, avg];
			}));
			stopsCol.appendChild(block);
		});
		cols.appendChild(stopsCol);
		box.appendChild(cols);

		// Results
		var resBox = document.createElement('section');
		resBox.className = 'pressure-results';
		resBox.appendChild(cell('h3', 'Results', 'run-col-head'));
		resBox.appendChild(table(['Hot (bleeds added back)', 'Growth', 'Total bleed', 'Suggested new baseline', ''], function (pos) {
			return [
				out(function (span, res) { span.textContent = res[pos].hotEq === null ? '—' : pOut(res[pos].hotEq); }),
				out(function (span, res) { span.textContent = res[pos].growth === null ? '—' : '+' + pOut(res[pos].growth); }),
				out(function (span, res) { span.textContent = res[pos].bleed ? pOut(res[pos].bleed) : '—'; }),
				out(function (span, res) {
					var c = res[pos];
					span.textContent = c.suggested === null ? '—' : pOut(c.suggested);
					span.className = 'calc-val suggested' + (c.warnings.indexOf('suggested') >= 0 ? ' under-min' : '');
				}),
				out(function (span, res) {
					var wv = res[pos].warnings;
					span.textContent = wv.map(function (x) { return { cold: 'start under legal min', hot: 'hot under legal min', suggested: 'suggestion under legal min' }[x]; }).join(', ');
					span.className = 'calc-val warn-text';
				})
			];
		}));
		box.appendChild(resBox);
		refresh();

		if (!canEdit) {
			inputs.forEach(function (el) { el.disabled = true; });
			return;
		}
		var actions = document.createElement('div');
		actions.className = 'form-actions';
		var save = cell('button', 'Save tire pressures', 'btn btn-primary');
		save.type = 'button';
		var msg = savedNote('pressures');
		save.addEventListener('click', function () {
			save.disabled = true;
			msg.textContent = 'Saving…';
			saveRunInputs(inputs, true)
				.then(function () { markSaved('pressures'); save.blur(); box.dataset.sig = ''; render(); })
				.catch(function (err) {
					save.disabled = false;
					msg.textContent = err === 'numbers' ? 'Pressures and temperatures must be numbers.' : 'Could not save. Check the connection.';
				});
		});
		actions.appendChild(save);
		actions.appendChild(msg);
		box.appendChild(actions);
	}

	// Whether any of el is visible on screen and inside the scrolling box
	// (the box may not scroll, as on a phone, where the page does). True when
	// there is nothing to look at yet.
	function isOnScreen(el, box) {
		if (!el) { return true; }
		var r = el.getBoundingClientRect();
		var top = 0, bottom = window.innerHeight;
		if (box) {
			var b = box.getBoundingClientRect();
			top = Math.max(top, b.top);
			bottom = Math.min(bottom, b.bottom);
		}
		return r.bottom > top && r.top < bottom;
	}

	// ── Lap clock ───────────────────────────────────────────────────────────
	// A dot running along a thin line: where the car should be on the lap it's
	// on now, from when the last lap ended and the expected lap time for the
	// current flag (weighted toward the latest laps).
	var FLAG_GROUP = { G: 'green', Y: 'yellow', GY: 'yellow', YG: 'yellow', R: 'red', B: 'black', P: 'pace' };
	function expectedLapMs(rows, flag) {
		var group = FLAG_GROUP[flag] || 'green';
		var picks = [];
		for (var i = rows.length - 1; i >= 0 && picks.length < 3; i--) {
			var r = rows[i];
			var outLap = i > 0 && rows[i - 1].isPit;
			if (r.predicted || r.isPit || outLap || r.excluded || !r.lap_ms) { continue; }
			if ((FLAG_GROUP[r.flag] || 'green') === group) { picks.push(Number(r.lap_ms)); }
		}
		if (!picks.length) {
			var s = lastSummary;
			return s && s.avgGreenMs ? s.avgGreenMs : (s && s.plan && s.plan.targetMs) || null;
		}
		// Newest counts most: weights 3, 2, 1.
		var weights = [3, 2, 1];
		var sum = 0, wsum = 0;
		picks.forEach(function (ms, k) { sum += ms * weights[k]; wsum += weights[k]; });
		return sum / wsum;
	}
	// The green flag by the clock (the sheet's green time), or null when not set.
	function greenFlagMs() {
		return state.plan.race_start_at ? Date.parse(String(state.plan.race_start_at).replace(' ', 'T') + 'Z') : null;
	}
	// When the last lap ended. If the green flag time is set and the lap times
	// add up to within a minute of when the last lap was typed, that's exact;
	// otherwise use when it was typed (a few seconds late, but always there).
	function lastCrossingMs(rows) {
		var real = rows.filter(function (r) { return !r.predicted; });
		if (!real.length) { return null; }
		var last = real[real.length - 1];
		var typed = last.entered_ms ? Number(last.entered_ms) : null;
		var start = greenFlagMs();
		if (start && !last.isPace) {
			var byTimes = start + last.elapsedMs;
			if (!typed || Math.abs(byTimes - typed) < 60000) { return byTimes; }
		}
		return typed;
	}
	// The flag the car is running under right now, as a sheet flag letter:
	// Race Monitor's live flag first, else the flag receiver's track flag.
	// Null when neither is known, so the sheet's own flag decides.
	function liveFlagLetter() {
		var o = state.official;
		var name = o && o.live && !o.stale ? String(o.flag || '').toLowerCase() : '';
		if (name) {
			if (/red/.test(name)) { return 'R'; }
			if (/yellow|fcy|caution|full course|code ?-?35|purple/.test(name)) { return 'Y'; }
			if (/green/.test(name)) { return 'G'; }
		}
		var t = state.telemetry;
		var seen = t && t.last_seen_at ? ago(t.last_seen_at) : null;
		var tr = t && t.flags && t.flags.track;
		if (tr && seen !== null && seen <= FLAG_STALE_S) {
			if (tr.level === 'red') { return 'R'; }
			if (tr.level === 'yellow' || tr.level === 'purple') { return 'Y'; }
			if (tr.level === 'green') { return 'G'; }
		}
		return null;
	}
	var clockRows = [];
	function renderLapClock(rows) { clockRows = rows; tickLapClock(); }
	function tickLapClock() {
		// The next-lap marker lives on the timeline: a label on the now line
		// ("L118 70s") and the expected lap time in the caption.
		var box = $('race-bar');
		var lbl = box && box.querySelector('.race-now-lbl');
		var expectEl = box && box.querySelector('.race-expect');
		if (!lbl) { return; }
		var real = clockRows.filter(function (r) { return !r.predicted; });
		var flag = liveFlagLetter() || (state.editor.is_me ? state.flag : (real.length ? real[real.length - 1].flag : 'G'));
		var expected = expectedLapMs(clockRows, flag);
		var from = lastCrossingMs(clockRows);
		var over = lastSummary && lastSummary.timeLeftMs <= 0 && real.length;
		if (!expected || !from || over) {
			box.classList.remove('due');
			lbl.textContent = '';
			lbl.title = over ? 'Session over' : 'The lap clock starts when the next lap is entered';
			if (expectEl) { expectEl.textContent = over ? 'session over' : ''; }
			return;
		}
		var since = serverNow() - from;
		box.classList.toggle('due', since >= expected);
		var lapNo = (lastSummary ? lastSummary.lap : 0) + (flag === 'P' ? 0 : 1);
		var left = expected - since;
		lbl.textContent = (flag === 'P' ? 'P' : 'L' + lapNo) + ' ' + (left >= 0 ? Math.ceil(left / 1000) + 's' : '+' + Math.floor(-left / 1000) + 's');
		lbl.title = (flag === 'P' ? 'Pace lap' : 'Lap ' + lapNo) + (left >= 0 ? ' due in ' + Math.ceil(left / 1000) + 's' : ' overdue +' + Math.floor(-left / 1000) + 's')
			+ ' · expecting ' + fmt(expected) + ' (' + (FLAG_GROUP[flag] || 'green') + ')';
		if (expectEl) { expectEl.textContent = 'next ' + fmt(expected) + ' ' + (FLAG_GROUP[flag] || 'green'); }
	}

	// Stats at the bottom: per driver and overall, from laps actually run.
	function renderStats(st) {
		var body = $('stats-body');
		if (!body) { return; }
		body.textContent = '';
		var line = function (name, d, cls) {
			var tr = document.createElement('tr');
			if (cls) { tr.className = cls; }
			[
				[name, ''],
				[d.laps, 'num'],
				[fmtClock(d.driveMs), 'num'],
				[fmtClock(d.longestMs), 'num'],
				[fmtClock(d.currentMs), 'num'],
				[fmt(d.bestMs), 'num'],
				[fmt(d.avgGreenMs), 'num'],
				[d.fuelPerLap === null ? '' : (d.fuelPerLap / U.litresPerUnit).toFixed(2), 'num'],
				[d.fuelLaps || '', 'num']
			].forEach(function (c) { tr.appendChild(cell('td', c[0], c[1])); });
			body.appendChild(tr);
		};
		st.drivers.forEach(function (d) { line(d.driverId ? (driverNames[d.driverId] || 'Driver') : 'No driver', d); });
		if (st.drivers.length) {
			line('All drivers', st.overall, 'total');
		}
		$('stats-empty').hidden = st.drivers.length > 0;
	}

	function renderPlan(p) {
		var box = $('plan-summary');
		if (!box) { return; }
		box.textContent = '';
		readoutCell(box, 'Laps per tank', n1(p.lapsPerTank));
		readoutCell(box, 'Time per tank', fmtClock(p.timePerTankMs));
		readoutCell(box, 'Est. total laps', n1(p.totalLaps));
		readoutCell(box, 'Est. total fuel ' + U.fuel, fuel(p.totalFuel));
		readoutCell(box, 'Est. distance ' + U.distance, p.totalKm === null ? '' : (p.totalKm / U.kmPerUnit).toFixed(1));
		readoutCell(box, 'Refuel ' + U.fuel + '/s', p.refuelRate === null ? '' : (p.refuelRate / U.litresPerUnit).toFixed(3));
		readoutCell(box, 'Fuel stops', p.fuelStops === null ? '' : p.fuelStops + ' (' + n1(p.extraTanks) + ' tanks)');
		readoutCell(box, 'Planned stops', p.plannedStops);
		readoutCell(box, 'Full fill', p.fullFillMs === null ? '' : n1(p.fullFillMs / 1000) + 's');
		if (state.plan.fueling === 'jugs' && lastSummary) {
			var src = { plan: 'plan setting', measured: 'measured at the latest stop', 'default': 'default, until a stop is weighed' }[lastSummary.jugFillSource];
			readoutCell(box, 'Fuel per jug ' + U.fuel + ' · ' + src, fuel(lastSummary.jugFill));
		}
	}

	function ago(utc) {
		var t = Date.parse(String(utc).replace(' ', 'T') + 'Z');
		if (!isFinite(t)) { return null; }
		return Math.max(0, Math.round((serverNow() - t) / 1000));
	}

	// One line: is the car's telemetry arriving, its last lap, and whether laps fill the log.
	function renderTelemetry() {
		var box = $('telemetry-status');
		var t = state.telemetry;
		if (!box || !t || t.hidden) { return; }
		var text;
		var stale = false;
		if (!t.car) {
			text = 'Telemetry: choose the car for this run sheet to use it.';
		} else if (!t.linked) {
			text = 'Telemetry: set the Podium device on ' + t.car + ' to use it.';
		} else if (!t.last_seen_at) {
			text = 'Telemetry: nothing received from ' + t.car + ' yet.';
		} else {
			var s = ago(t.last_seen_at);
			stale = s !== null && s > 60;
			text = 'Telemetry: ' + t.car;
			if (t.last_lap) {
				text += ', last lap ' + t.last_lap.lap_no + (t.last_lap.lap_ms ? ' ' + fmt(Number(t.last_lap.lap_ms)) : '');
			}
			text += s === null ? '.' : ', data ' + (s < 90 ? s + ' s' : (s < 5400 ? Math.round(s / 60) + ' min' : Math.round(s / 3600) + ' h')) + ' ago.';
		}
		if (t.fill) { text += ' Filling the lap log.'; }
		if (t.no_official_lap !== null && t.no_official_lap !== undefined) { text += ' No official lap for #' + t.no_official_lap + ' yet: filling from telemetry.'; }
		if (t.held) { text += ' Waiting for official lap 1: ' + t.held + (t.held === 1 ? ' lap' : ' laps') + ' held.'; }
		if (t.pre_start) { text += ' Lap ' + t.pre_start.lap + ' is a pre-start lap (before the start at ' + flagTimeFmt.format(new Date(t.pre_start.start_ms)) + '): a pace row.'; }
		if (t.fuel_untrusted) {
			text += ' Fuel count not trusted (an outage or a data bridge restart): Dash used waits for the next refuel.';
			stale = true;
		}
		// The bridge's own alarm (e.g. the car is moving but no lap counted) outranks samples arriving.
		if (t.alarm) { text += ' Bridge: ' + t.alarm + '.'; stale = true; }
		if (t.second_bridge) { text += ' A second data bridge is sending for this car: ignored for fuel.'; }
		if (t.logger_import) { text += ' Logger data holds an import (' + t.logger_import + '), so it shows instead of live channels.'; }
		box.textContent = text;
		box.className = stale ? 'stale' : '';
		renderFuelCommands(t);
		// The light: green while data arrives, amber when it's quiet or not trusted.
		var light = $('light-telemetry');
		if (light) {
			var lit = !t.car || !t.linked || !t.last_seen_at ? (t.fill ? 'wait' : 'idle') : (stale ? 'wait' : 'ok');
			light.setAttribute('data-state', lit);
			light.setAttribute('data-detail', text.replace(/^Telemetry: /, ''));
		}
	}

	// ── Refuelled now / Undo last refuel ────────────────────────────────────
	// A press stores a command for the podium-tap bridge, which applies it to the
	// car's fuel counters and says so in its next report (about 30 s at most).
	// The sheet shows the latest one: waiting, applied, or why it failed.

	var FUEL_COMMAND_NAMES = { refuel: 'Refuelled now', undo: 'Undo last refuel' };

	function renderFuelCommands(t) {
		var box = $('fuel-command-status');
		if (!box) { return; }
		var c = t && t.fuel_commands && t.fuel_commands[0];
		if (!c) { box.textContent = ''; box.className = ''; box.hidden = true; return; }
		var s = ago(c.created_at);
		// Only a command still waiting, one that failed, or one applied in the last two minutes is news.
		box.hidden = c.status === 'applied' && s !== null && s > 120;
		var when = s === null ? '' : ' ' + (s < 90 ? s + ' s' : Math.round(s / 60) + ' min') + ' ago';
		var what = FUEL_COMMAND_NAMES[c.kind] || c.kind;
		box.textContent = c.status === 'pending' ? what + when + ': waiting for the bridge to apply it.'
			: c.status === 'applied' ? what + when + ': ' + (c.message || 'applied') + '.'
			: what + when + ' failed: ' + (c.message || 'not applied') + '.';
		box.className = 'fuel-cmd-status ' + (c.status === 'applied' ? '' : (c.status === 'failed' ? 'fuel-cmd-failed' : 'stale'));
	}

	Array.prototype.forEach.call(document.querySelectorAll('.fuel-cmd[data-url]'), function (button) {
		button.addEventListener('click', function () {
			var kind = button.getAttribute('data-kind');
			var sure = kind === 'undo'
				? 'Undo the last refuel? Dash used goes back to what it was before that refuel, and the stop it ticked is unticked.'
				: 'Mark the car as refuelled now? Dash used restarts at 0 on the car\u2019s next lap.';
			if (!window.confirm(sure) || button.disabled) { return; }
			button.disabled = true;
			RW.postJSON(button.getAttribute('data-url'), { kind: kind })
				.then(function (res) {
					button.disabled = false;
					if (res.telemetry) { state.telemetry = res.telemetry; }
					render();
				})
				.catch(function (err) {
					button.disabled = false;
					window.alert((err && err.data && err.data.error) || 'Couldn\u2019t send that. Check the connection.');
				});
		});
	});

	// ── Feed lights (telemetry, live timing) ────────────────────────────────
	// Each light is the sheet's switch for one source of lap times: filled dot
	// = on, hollow = off; the colour (data-state) is the connection. Pressing
	// it asks the server to switch; the reply carries the plan, so this screen
	// redraws at once and the others see it on their next poll.

	function paintLights() {
		var t = state.telemetry || {};
		[['light-telemetry', !!t.fill], ['light-timing', !!Number(state.plan && state.plan.timing_fill)]].forEach(function (pair) {
			var light = $(pair[0]);
			if (!light || light.getAttribute('data-busy') || light.getAttribute('data-unset')) { return; }
			light.setAttribute('data-on', pair[1] ? '1' : '0');
			// Telemetry shows how long ago its last data came; the other feed says on or off.
			var age = pair[0] === 'light-telemetry' && pair[1] && t.last_seen_at ? S.shortAge(ago(t.last_seen_at)) : '';
			var word = light.querySelector('.feed-word');
			if (word) { word.textContent = age || (pair[1] ? 'on' : 'off'); }
			var pop = $('pop-' + pair[0]);
			if (pop) {
				var onoff = pop.querySelector('.feed-onoff');
				if (onoff) { onoff.textContent = pair[1] ? 'ON' : 'OFF'; }
				var sw = pop.querySelector('.feed-switch');
				if (sw) { sw.textContent = pair[1] ? 'Turn off' : 'Turn on'; }
				pop.setAttribute('data-on', pair[1] ? '1' : '0');
			}
			feedLightTitle(light);
		});
	}

	/** Hover text: the source, on or off, its connection, and what a click does. */
	function feedLightTitle(light) {
		var on = light.getAttribute('data-on') === '1';
		var detail = light.getAttribute('data-detail') || '';
		light.title = light.getAttribute('data-label') + ' ' + (on ? 'on' : 'off') + (detail ? ': ' + detail : '') + ' (click for detail' + (boot.canEdit ? ' and the switch' : '') + ')';
	}
	window.RW = window.RW || {};
	RW.feedLightTitle = feedLightTitle;

	/** Tell the other scripts on the page (field-timing.js) the sheet's settings changed. */
	function announcePlan() {
		if (state.plan) { document.dispatchEvent(new CustomEvent('rw:plan', { detail: state.plan })); }
	}

	function toggleFeed(sw) {
		var light = $(sw.getAttribute('data-light'));
		if (!light || light.getAttribute('data-busy')) { return; }
		var turnOn = light.getAttribute('data-on') !== '1';
		if (state.editor && state.editor.active && !state.editor.is_me) {
			window.alert((state.editor.name || 'Someone') + ' is in control of the lap log. Take control to switch ' + light.getAttribute('data-label').toLowerCase() + ' ' + (turnOn ? 'on' : 'off') + '.');
			return;
		}
		light.setAttribute('data-busy', '1');
		RW.postJSON(sw.getAttribute('data-url'), { fill: turnOn ? 1 : 0 })
			.then(function (res) {
				light.removeAttribute('data-busy');
				if (res.telemetry) { state.telemetry = res.telemetry; }
				if (res.plan) { state.plan = res.plan; }
				adoptRevision(res.revision);
				var ts = $('timing-status');
				if (ts && light.id === 'light-timing') { ts.textContent = res.message; ts.className = ''; }
				announcePlan();
				render();
			})
			.catch(function (err) {
				light.removeAttribute('data-busy');
				window.alert((err && err.data && err.data.error) || 'Couldn\u2019t switch ' + light.getAttribute('data-label').toLowerCase() + '. Check the connection.');
			});
	}
	Array.prototype.forEach.call(document.querySelectorAll('.feed-switch[data-url]'), function (sw) {
		sw.addEventListener('click', function () { toggleFeed(sw); });
	});

	// ── Popovers, the ⋯ menu and the problem chips ─────────────────────────
	// One popover open at a time. A feed dot or a problem chip opens its
	// source's popover under itself; a click anywhere else, or Escape, closes it.
	function closePops() {
		Array.prototype.forEach.call(document.querySelectorAll('.feed-pop'), function (p) { p.hidden = true; });
		Array.prototype.forEach.call(document.querySelectorAll('.feed-light, #menubtn'), function (b) { b.setAttribute('aria-expanded', 'false'); });
		var menu = $('menu');
		if (menu) { menu.classList.remove('open'); }
	}
	function openPop(id, anchor) {
		var pop = $(id);
		var wasOpen = pop && !pop.hidden;
		closePops();
		if (!pop || wasOpen) { return; }
		pop.hidden = false;
		var hdr = $('hdr').getBoundingClientRect();
		var a = anchor.getBoundingClientRect();
		pop.style.left = Math.max(0, Math.min(a.left - hdr.left, hdr.width - pop.offsetWidth)) + 'px';
		pop.style.top = (a.bottom - hdr.top + 6) + 'px';
		if (anchor.hasAttribute('aria-expanded')) { anchor.setAttribute('aria-expanded', 'true'); }
	}
	Array.prototype.forEach.call(document.querySelectorAll('.feed-light'), function (light) {
		light.addEventListener('click', function (e) { e.stopPropagation(); openPop(light.getAttribute('data-pop'), light); });
	});
	if ($('menubtn')) {
		$('menubtn').addEventListener('click', function (e) {
			e.stopPropagation();
			var menu = $('menu');
			var wasOpen = menu.classList.contains('open');
			closePops();
			menu.classList.toggle('open', !wasOpen);
			$('menubtn').setAttribute('aria-expanded', wasOpen ? 'false' : 'true');
		});
	}
	document.addEventListener('click', function (e) {
		if (!e.target.closest('.feed-pop, .menu-pop')) { closePops(); }
	});
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closePops(); } });
	// Starting tires: opens the tires panel under the header.
	if ($('menu-tires')) {
		$('menu-tires').addEventListener('click', function () {
			var panelBox = $('tires-panel');
			panelBox.hidden = !panelBox.hidden;
			state.tiresOpen = !panelBox.hidden;
			if (lastSummary) { renderTires(lastSummary); }
			closePops();
			if (!panelBox.hidden) { panelBox.scrollIntoView({ block: 'nearest' }); }
		});
	}

	// ── Pin the header ─────────────────────────────────────────────────────
	// ON keeps the whole header (strip, chips, panels, timeline) at the top of
	// the window while the laps scroll under it. The choice is kept per browser;
	// a phone has no room for it, so it is off there whatever was chosen.
	var PIN_KEY = 'rw-header-pinned';
	var phoneQuery = window.matchMedia ? window.matchMedia('(max-width: 760px)') : { matches: false };
	function pinWanted() { try { return localStorage.getItem(PIN_KEY) === '1'; } catch (e) { return false; } }
	function applyPin() {
		var on = pinWanted() && !phoneQuery.matches;
		document.body.classList.toggle('hdr-pinned', on);
		if ($('pinbtn')) { $('pinbtn').setAttribute('aria-pressed', on ? 'true' : 'false'); }
		var item = $('menu-pin');
		if (item) {
			item.textContent = phoneQuery.matches ? item.getAttribute('data-phone-note') : (on ? 'Unpin header' : 'Pin header');
			item.disabled = phoneQuery.matches;
		}
		var hdr = $('hdr');
		document.documentElement.style.setProperty('--hdr-h', on && hdr ? hdr.offsetHeight + 'px' : '0px');
		// A flag banner sticks above the pinned header; the header and the lap box sit below it.
		var ban = $('flag-banner');
		document.documentElement.style.setProperty('--ban-h', on && ban && !ban.hidden ? ban.offsetHeight + 'px' : '0px');
		pinVisibility();
	}
	function togglePin() {
		try { localStorage.setItem(PIN_KEY, pinWanted() ? '0' : '1'); } catch (e) { /* private mode: lasts until reload */ }
		applyPin();
		closePops();
	}
	if ($('pinbtn')) { $('pinbtn').addEventListener('click', togglePin); }
	if ($('menu-pin')) { $('menu-pin').addEventListener('click', togglePin); }
	if (phoneQuery.addEventListener) { phoneQuery.addEventListener('change', applyPin); }
	if (window.ResizeObserver && $('hdr')) {
		var pinWatch = new ResizeObserver(function () { if (document.body.classList.contains('hdr-pinned')) { applyPin(); } });
		pinWatch.observe($('hdr'));
		if ($('flag-banner')) { pinWatch.observe($('flag-banner')); }
	}
	applyPin();

	// A live session is expected while this sheet's race is on (from half an hour before the green flag to half an hour after the flag).
	function sessionExpected() {
		var start = state.plan.race_start_at ? Date.parse(String(state.plan.race_start_at).replace(' ', 'T') + 'Z') : null;
		if (!start) { return false; }
		var now = serverNow();
		return now >= start - 1800000 && now <= start + Number(state.plan.race_length_ms || 0) + 1800000;
	}

	// A chip per problem (src/strategy-engine.js problemChips), under the strip.
	var chipSig = '';
	function renderProblems() {
		var row = $('problems');
		if (!row) { return; }
		var t = state.telemetry || {};
		var tel = $('light-telemetry');
		var tim = $('light-timing');
		var chips = S.problemChips({
			telemetry: {
				set: !!tel && !tel.hasAttribute('data-unset') && !t.hidden,
				on: !!t.fill,
				seenAgoS: t.last_seen_at ? ago(t.last_seen_at) : null,
				fuelUntrusted: !!t.fuel_untrusted,
				alarm: t.alarm || null,
				secondBridge: !!t.second_bridge,
				held: Number(t.held) || 0
			},
			timing: {
				set: !!tim && !tim.hasAttribute('data-unset'),
				on: !!tim && tim.getAttribute('data-on') === '1',
				state: tim ? tim.getAttribute('data-state') : 'idle',
				kind: tim ? tim.getAttribute('data-kind') : '',
				ageS: tim && tim.getAttribute('data-age') !== '' ? Number(tim.getAttribute('data-age')) : null,
				rejected: !!tim && tim.hasAttribute('data-reject'),
				note: tim ? (tim.getAttribute('data-note') || '') : '',
				expected: sessionExpected()
			}
		});
		var cmd = $('fuel-command-status');
		if (cmd && cmd.parentNode !== row) { row.appendChild(cmd); }
		var sig = chips.map(function (c) { return c.id + c.level + c.label; }).join('|');
		if (sig !== chipSig) {
			chipSig = sig;
			Array.prototype.forEach.call(row.querySelectorAll('.pchip'), function (n) { row.removeChild(n); });
			chips.forEach(function (c) {
				var wrap = document.createElement('span');
				wrap.className = 'pchip';
				var b = cell('button', '⚠ ' + c.label, c.level);
				b.type = 'button';
				b.addEventListener('click', function (e) { e.stopPropagation(); openPop(c.source === 'timing' ? 'pop-light-timing' : 'pop-light-telemetry', b); });
				wrap.appendChild(b);
				row.insertBefore(wrap, cmd || null);
			});
		}
		row.hidden = !chips.length && !(cmd && !cmd.hidden);
	}
	// Live timing's own script recolours its light; follow it.
	if ($('light-timing') && window.MutationObserver) {
		new MutationObserver(function () { safely('problems', renderProblems); paintPinned(); })
			.observe($('light-timing'), { attributes: true, attributeFilter: ['data-state', 'data-kind', 'data-age', 'data-reject', 'data-note'] });
	}

	// ── Race-control flags (Flagtronics via telemetry) ──────────────────────

	var FLAG_STALE_S = 60;
	// After a caution, the banner shows green this long.
	var GREEN_SHOWN_MS = 30000;
	var flagTimeFmt = (function () {
		var opts = { hour: 'numeric', minute: '2-digit', second: '2-digit' };
		try {
			return new Intl.DateTimeFormat('en-US', Object.assign({ timeZone: boot.zone || undefined }, opts));
		} catch (e) {
			return new Intl.DateTimeFormat('en-US', opts);   // a zone this browser doesn't know: its own
		}
	})();

	function clockLen(ms) {
		var s = Math.max(0, Math.floor(ms / 1000));
		var h = Math.floor(s / 3600);
		var m = Math.floor(s / 60) % 60;
		var sec = s % 60;
		return (h ? h + ':' + (m < 10 ? '0' : '') : '') + m + ':' + (sec < 10 ? '0' : '') + sec;
	}

	// What the banner shows: one entry per flag worth shouting about. A
	// caution or a flag for our car while it lasts; green for a short while
	// after a caution ends; the receiver's own warnings (no signal, speeding).
	function flagBannerItems(t, nowMs) {
		var f = t && t.flags;
		if (!f) { return []; }
		var items = [];
		var tr = f.track;
		if (tr && ['yellow', 'purple', 'red', 'black', 'checkered', 'white'].indexOf(tr.level) >= 0) {
			items.push({ kind: 'track', level: tr.level, label: tr.label, since: tr.start_ms });
		} else if (tr && tr.level === 'green' && nowMs - tr.start_ms < GREEN_SHOWN_MS &&
			(t.incidents || []).some(function (i) { return i.scope === 'track' && i.end_ms === tr.start_ms; })) {
			items.push({ kind: 'track', level: 'green', label: 'Green', since: tr.start_ms });
		}
		if (f.car && f.car.level !== 'none' && f.car.level !== 'info') {
			items.push({ kind: 'car', level: f.car.level, label: f.car.label + (t.car ? ' · ' + t.car : ''), since: f.car.start_ms, state: f.car.state });
		}
		// The flag station the car is passing: shown while it's a caution, never counted as a caution lap.
		if (f.local && ['yellow', 'purple', 'red', 'black'].indexOf(f.local.level) >= 0) {
			items.push({ kind: 'local', level: f.local.level, label: f.local.label + ' · flag station', since: f.local.start_ms });
		}
		if (f.device && f.device.level === 'warn') {
			items.push({ kind: 'device', level: 'warn', label: f.device.label, since: f.device.start_ms });
		}
		return items;
	}

	function renderFlags() {
		renderFlagBanner();
		renderFlagLog();
	}

	function renderFlagBanner() {
		var box = $('flag-banner');
		if (!box) { return; }
		var t = state.telemetry;
		var items = flagBannerItems(t, serverNow());
		var seen = t && t.last_seen_at ? ago(t.last_seen_at) : null;
		var stale = seen !== null && seen > FLAG_STALE_S;
		box.textContent = '';
		items.forEach(function (it) {
			var el = cell('div', null, 'fb fb-' + it.level + ' fb-' + it.kind + (it.state ? ' fb-' + it.state : ''));
			el.appendChild(cell('span', null, 'fb-cloth'));
			el.appendChild(cell('span', it.label, 'fb-label'));
			var time = cell('span', clockLen(serverNow() - it.since), 'fb-time');
			time.setAttribute('data-since', it.since);
			el.appendChild(time);
			box.appendChild(el);
		});
		if (items.length && stale) {
			box.appendChild(cell('div', 'No telemetry for ' + (seen < 5400 ? Math.round(seen / 60) + ' min' : Math.round(seen / 3600) + ' h') + ': flags as last seen.', 'fb-stale-note'));
		}
		box.classList.toggle('stale', stale);
		box.hidden = !items.length;
	}

	// Lengths count up between polls; ongoing ones stop counting once the data is stale.
	function flagsUntil() {
		var t = state.telemetry;
		var seen = t && t.last_seen_at ? Date.parse(String(t.last_seen_at).replace(' ', 'T') + 'Z') : null;
		return S.liveUntil(serverNow(), isFinite(seen) ? seen : null, FLAG_STALE_S);
	}
	function tickFlags() {
		var until = flagsUntil();
		document.querySelectorAll('[data-since]').forEach(function (el) {
			el.textContent = clockLen(until - Number(el.getAttribute('data-since')));
		});
	}

	function renderFlagLog() {
		var box = $('flag-log');
		if (!box) { return; }
		var incidents = (state.telemetry && state.telemetry.incidents) || [];
		box.hidden = !incidents.length;
		if (!incidents.length) { return; }
		var now = serverNow();
		// Totals per kind of caution, for the line above the table.
		var totals = {};
		var order = [];
		incidents.forEach(function (i) {
			if (i.scope !== 'track') { return; }
			var key = i.label;
			if (!totals[key]) { totals[key] = { n: 0, ms: 0, level: i.level }; order.push(key); }
			totals[key].n += 1;
			totals[key].ms += (i.end_ms || now) - i.start_ms;
		});
		var sum = $('flag-summary');
		sum.textContent = '';
		order.forEach(function (k) {
			var chip = cell('span', null, 'fchip fchip-' + totals[k].level);
			chip.appendChild(cell('b', totals[k].n + '×'));
			chip.appendChild(document.createTextNode(' ' + k + ' · ' + clockLen(totals[k].ms)));
			sum.appendChild(chip);
		});
		var body = $('flag-rows');
		body.textContent = '';
		incidents.forEach(function (i) {
			var tr = document.createElement('tr');
			if (i.end_ms === null) { tr.className = 'ongoing'; }
			tr.appendChild(cell('td', flagTimeFmt.format(new Date(i.start_ms)), 'num'));
			var what = cell('td');
			what.appendChild(cell('span', i.label, 'fchip fchip-' + i.level));
			if (i.scope !== 'track') { what.appendChild(cell('span', i.scope === 'car' || /speeding/.test(i.state) ? ' our car' : (i.scope === 'local' ? ' flag station' : ' flag receiver'), 'muted')); }
			tr.appendChild(what);
			var len = cell('td', clockLen((i.end_ms || now) - i.start_ms), 'num');
			if (i.end_ms === null) { len.setAttribute('data-since', i.start_ms); }
			tr.appendChild(len);
			tr.appendChild(cell('td', i.laps ? (i.laps[0] === i.laps[1] ? 'lap ' + i.laps[0] : 'laps ' + i.laps[0] + '–' + i.laps[1]) : '', 'num'));
			body.appendChild(tr);
		});
	}

	// The submit button says when "Add lap" will complete a telemetry row.
	function labelSubmit() {
		if (state.editingId || !f.submit) { return; }
		var w = waitingTelemetryRow();
		f.submit.textContent = !w ? 'Add lap'
			: (Number(w.telemetry_placeholder) || w.lap_ms === null ? 'Fill in missed lap'
				: 'Complete lap (' + fmt(Number(w.lap_ms)) + (w.lap_source === 'official' ? ' official' : ' from telemetry') + ')');
	}

	function renderControl() {
		var box = $('control');
		box.textContent = '';
		var e = state.editor;
		var line = document.createElement('span');
		line.className = 'edit';
		if (e.is_me) {
			line.appendChild(cell('span', 'You', 'who'));
			line.appendChild(document.createTextNode(' in control'));
			line.title = 'You are in control: everyone else sees your laps within a few seconds.';
		} else if (e.active) {
			line.appendChild(cell('span', e.name, 'who'));
			line.appendChild(document.createTextNode(' editing'));
			line.title = e.name + ' is entering laps. You are viewing.';
		} else {
			line.appendChild(document.createTextNode('Nobody editing'));
			line.title = 'Nobody is entering laps.';
		}
		box.appendChild(line);

		if (boot.canEdit) {
			var btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'btn btn-small' + (e.is_me ? '' : ' btn-primary');
			btn.textContent = e.is_me ? 'Hand off' : (e.active ? 'Take over' : 'Take control');
			btn.addEventListener('click', e.is_me ? release : take);
			box.appendChild(btn);
		}

		var pending = Object.keys(state.outbox).length;
		var sync = cell('span', '', 'sync-state');
		if (state.problem) {
			sync.textContent = state.problem;
			sync.className += ' pending';
		} else if (pending) {
			sync.textContent = pending + ' waiting to send';
			sync.className += ' pending';
		} else if (state.offline) {
			sync.textContent = 'Connection lost — retrying';
			sync.className += ' pending';
		} else {
			sync.textContent = e.is_me ? 'All laps saved' : 'Live';
			sync.className += ' ok';
		}
		box.appendChild(sync);

		form.hidden = !e.is_me;
	}

	// ── Lap entry ───────────────────────────────────────────────────────────

	function fillDrivers() {
		f.driver.textContent = '';
		f.driver.appendChild(cell('option', '—'));
		f.driver.lastChild.value = '';
		boot.drivers.forEach(function (d) {
			var o = cell('option', d.name + (d.roster ? '' : ' (not on roster)'));
			o.value = d.id;
			f.driver.appendChild(o);
		});
		prefillDriver();
	}

	// The add-lap form's driver. A row holds the data as the car crosses the
	// line, so a pit stop row is the incoming driver's: left blank for the crew
	// to name. Any other row takes the row before it, a pit stop row included.
	// What the form fills in itself is marked (driverPrefilled) so the server
	// stores it as a carried copy, not as the crew's choice.
	var driverPrefilled = null;
	function defaultDriver() {
		var waiting = waitingTelemetryRow();
		if (waiting && waiting.driver_person_id) { return waiting.driver_person_id; }
		if (f.pit.checked || (waiting && Number(waiting.is_pit))) { return ''; }
		var before = waiting ? waiting.seq : nextSeq();
		var prev = merged().filter(function (r) { return r.seq < before; })
			.sort(function (a, b) { return b.seq - a.seq; })[0];
		return prev && prev.driver_person_id ? prev.driver_person_id : '';
	}
	function prefillDriver() {
		f.driver.value = defaultDriver();
		driverPrefilled = f.driver.value || null;
	}

	function setFlag(flag) {
		state.flag = flag;
		form.querySelectorAll('[data-flag]').forEach(function (b) {
			b.setAttribute('aria-pressed', b.getAttribute('data-flag') === flag ? 'true' : 'false');
		});
	}

	// Pit stop tires: "No change", "Change single tires…" or a set. A set
	// fills all four corners; any corner can then be swapped for any tire.
	function fillTireSet() {
		if (!f.tireset) { return; }
		f.tireset.textContent = '';
		[['', 'No change'], ['_each', 'Change single tires…']].concat(TI.sets.map(function (st) { return [st.id, st.name]; }))
			.forEach(function (o) { var opt = cell('option', o[1]); opt.value = o[0]; f.tireset.appendChild(opt); });
		f.tireset.closest('.field').dataset.empty = TI.tires.length ? '' : '1';
	}
	function currentTires() { return (lastSummary && lastSummary.tires) || {}; }
	function showCorners(tires) {
		f.corners.textContent = '';
		TI.positions.forEach(function (pos) {
			var sel = tireSelect(tires[pos], 'corner-' + pos);
			sel.dataset.pos = pos;
			f.corners.appendChild(labelled(pos, sel));
		});
	}
	function cornersVisible() { return f.pit.checked && f.tireset && f.tireset.value !== ''; }
	function readStop(existing) {
		var stop = Object.assign({}, existing || {});
		delete stop.tires;
		delete stop.tire_set_id;
		if (cornersVisible()) {
			var tires = {};
			f.corners.querySelectorAll('select').forEach(function (sel) { if (sel.value) { tires[sel.dataset.pos] = sel.value; } });
			// Only the corners that actually change are a change.
			var now = currentTiresAt(state.editingId);
			var changed = {};
			Object.keys(tires).forEach(function (pos) { if (tires[pos] !== now[pos]) { changed[pos] = tires[pos]; } });
			if (Object.keys(changed).length) {
				stop.tires = f.tireset.value === '_each' ? changed : tires;
				stop.tire_set_id = f.tireset.value === '_each' ? (lastSummary && lastSummary.tireSetId) || null : f.tireset.value;
			}
		}
		return Object.keys(stop).length ? stop : null;
	}
	// Tires on the car going into a given lap (the latest, for a new lap).
	function currentTiresAt(lapId) {
		if (!lapId) { return currentTires(); }
		var rows = S.compute(state.plan, merged()).rows;
		for (var i = 0; i < rows.length; i++) { if (rows[i].id === lapId) { return rows[i].tires || {}; } }
		return currentTires();
	}
	function fillStop(lap) {
		var st = lap && lap.stop_data;
		if (f.tireset) {
			if (st && st.tires) {
				var set = st.tire_set_id && setById[st.tire_set_id];
				var full = TI.positions.every(function (pos) { return st.tires[pos]; });
				f.tireset.value = set && full ? st.tire_set_id : '_each';
				showCorners(Object.assign({}, currentTiresAt(lap.id), st.tires));
			} else {
				f.tireset.value = '';
				f.corners.textContent = '';
			}
		}
	}

	function showPitFields(on) {
		form.querySelectorAll('.pit-only').forEach(function (el) { el.hidden = !on; });
		if (f.tireset) {
			f.tireset.closest('.field').hidden = !on || !TI.tires.length;
			f.corners.hidden = !cornersVisible();
		}
		// With a full tank the fuel in the car is known, so there's nothing to type.
		if (f.incar && f.full) { f.incar.closest('.field').hidden = !on || f.full.checked; }
	}

	function error(message) {
		f.error.textContent = message || '';
		f.error.hidden = !message;
	}

	// While the sheet fills from official timing or telemetry, "Add lap"
	// completes the earliest row they added that nobody has saved yet,
	// instead of adding another row for the same lap.
	function waitingTelemetryRow() {
		if (!(state.telemetry && state.telemetry.fill) && !Number(state.plan.timing_fill)) { return null; }
		// Pace rows (the grid and formation laps) are never the lap being entered.
		return merged().filter(function (l) { return Number(l.telemetry_unclaimed) && l.flag !== 'P' && !state.outbox[l.id]; })
			.sort(function (a, b) { return a.seq - b.seq; })[0] || null;
	}

	function nextSeq() {
		var all = Object.assign({}, state.server, state.outbox);
		var max = 0;
		Object.keys(all).forEach(function (k) { if (all[k].seq > max) { max = all[k].seq; } });
		return max + 1;
	}

	function readForm() {
		var lapText = f.lap.value.trim();
		var lapMs = S.parseMs(lapText);
		if (lapText !== '' && lapMs === null) {
			error('Lap time should look like 1:35.500 or 95.5');
			return null;
		}
		var waiting = state.editingId ? null : waitingTelemetryRow();
		// Official timing's or the logger's lap time wins over a typed one on their row.
		if (waiting && waiting.lap_ms !== null && waiting.lap_ms !== undefined) {
			lapMs = Number(waiting.lap_ms);
		}
		if (lapMs === null && state.flag !== 'P') {
			error('Enter the lap time (only pace laps can be left blank).');
			return null;
		}
		var values = {
			fuel_in_car_l: f.pit.checked && !f.full.checked ? toLitres(f.incar.value) : null,
			fuel_added_l: f.pit.checked ? toLitres(f.added.value) : null,
			seconds_plugged: f.pit.checked ? numOrNull(f.plugged.value) : null,
			dash_fuel_used_l: toLitres(f.dash.value)
		};
		var editingLap = state.editingId ? find(state.editingId) : null;
		var stop = f.pit.checked ? readStop(editingLap && editingLap.stop_data) : null;
		values.stop_data = stop;
		for (var k in values) {
			if (Number.isNaN(values[k])) {
				error('Fuel and seconds must be numbers.');
				return null;
			}
		}
		var editing = state.editingId ? find(state.editingId) : waiting;
		// What the form was opened with (an edit) or the waiting row as this
		// browser has it: the server tells a real change from a copy that
		// predates telemetry's from these.
		var seen = state.editingId ? state.editSeen : (waiting ? { flag: waiting.flag, is_pit: Number(waiting.is_pit) || 0 } : null);
		// Completing telemetry's row keeps what it filled: Dash used, the stop it
		// ticked for a refuel, its note.
		var pit = f.pit.checked || !!(waiting && Number(waiting.is_pit));
		if (waiting && values.dash_fuel_used_l === null) { values.dash_fuel_used_l = waiting.dash_fuel_used_l; }
		return Object.assign({
			id: editing ? editing.id : RW.uuid(),
			seq: editing ? editing.seq : nextSeq(),
			// Completing a waiting row keeps the flag race control showed over
			// that lap, not the one the flag buttons were left on.
			flag: !state.editingId && waiting && Number(waiting.telemetry_flag) && state.flag !== 'P' ? waiting.flag : state.flag,
			driver_person_id: f.driver.value || null,
			driver_prefilled: !state.editingId && driverPrefilled !== null && f.driver.value === driverPrefilled ? 1 : 0,
			lap_ms: lapMs,
			is_pit: pit ? 1 : 0,
			// The pit tick this browser had for the row: the server tells a real
			// change from a copy that predates telemetry ticking or unticking it.
			is_pit_seen: seen ? seen.is_pit : null,
			// Likewise the flag, which telemetry may have set from race control's flags.
			flag_seen: seen ? seen.flag || null : null,
			full_tank: f.pit.checked ? (f.full.checked ? 1 : 0) : (pit ? Number(waiting.full_tank) || 0 : 0),
			fuel_save: f.fs.getAttribute('aria-pressed') === 'true' ? 1 : 0,
			excluded: editing ? (editing.excluded || 0) : 0,
			// When it was typed, on the server's clock: the lap clock starts here.
			entered_ms: editing && editing.entered_ms ? editing.entered_ms : serverNow(),
			notes: f.notes.value.trim() || (waiting ? waiting.notes : null) || null
		}, values);
	}

	function queue(lap) {
		lap._v = Date.now() + Math.random();
		state.outbox[lap.id] = lap;
		saveOutbox();
		render();
		sync();
	}

	function resetForm() {
		state.editingId = null;
		state.editSeen = null;
		prefillDriver();
		f.lap.value = '';
		f.pit.checked = false;
		f.full.checked = true;
		f.incar.value = f.added.value = f.plugged.value = f.dash.value = f.notes.value = '';
		fillStop(null);
		showPitFields(false);
		f.submit.textContent = 'Add lap';
		f.del.hidden = f.cancel.hidden = true;
		labelSubmit();
		error('');
		f.lap.focus();
	}

	function startEdit(id) {
		var lap = find(id);
		if (!lap) { return; }
		state.editingId = id;
		state.editSeen = { flag: lap.flag || null, is_pit: Number(lap.is_pit) || 0 };
		setFlag(lap.flag || 'G');
		f.driver.value = lap.driver_person_id || '';
		driverPrefilled = null;
		f.lap.value = lap.lap_ms === null || lap.lap_ms === undefined ? '' : S.fmtMs(lap.lap_ms, false, 3);
		f.pit.checked = !!Number(lap.is_pit);
		f.full.checked = !Number(lap.is_pit) || !!Number(lap.full_tank);
		f.fs.setAttribute('aria-pressed', Number(lap.fuel_save) ? 'true' : 'false');
		showPitFields(f.pit.checked);
		f.incar.value = lap.fuel_in_car_l === null || lap.fuel_in_car_l === undefined ? '' : fuel(Number(lap.fuel_in_car_l));
		f.added.value = lap.fuel_added_l === null || lap.fuel_added_l === undefined ? '' : fuel(Number(lap.fuel_added_l));
		f.plugged.value = lap.seconds_plugged === null || lap.seconds_plugged === undefined ? '' : lap.seconds_plugged;
		f.dash.value = lap.dash_fuel_used_l === null || lap.dash_fuel_used_l === undefined ? '' : fuel(Number(lap.dash_fuel_used_l));
		f.notes.value = lap.notes || '';
		fillStop(lap);
		showPitFields(f.pit.checked);
		f.submit.textContent = 'Update lap';
		f.del.hidden = f.cancel.hidden = false;
		form.scrollIntoView({ block: 'nearest' });
		f.lap.focus();
	}

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		var lap = readForm();
		if (!lap) { return; }
		queue(lap);
		resetForm();
	});

	f.del.addEventListener('click', function () {
		var lap = state.editingId ? find(state.editingId) : null;
		if (lap && window.confirm('Delete this lap?')) {
			queue(Object.assign({}, lap, { deleted: true }));
			resetForm();
		}
	});

	f.cancel.addEventListener('click', resetForm);
	// Fuel save stays on lap after lap until it's switched off, like the flag.
	f.fs.addEventListener('click', function () {
		f.fs.setAttribute('aria-pressed', f.fs.getAttribute('aria-pressed') === 'true' ? 'false' : 'true');
		f.lap.focus();
	});
	f.driver.addEventListener('change', function () { driverPrefilled = null; });
	f.pit.addEventListener('change', function () {
		showPitFields(f.pit.checked);
		if (!state.editingId && driverPrefilled === (f.driver.value || null)) { prefillDriver(); }
	});
	if (f.full) { f.full.addEventListener('change', function () { showPitFields(f.pit.checked); }); }
	if (f.tireset) {
		f.tireset.addEventListener('change', function () {
			var st = setById[f.tireset.value];
			showCorners(st ? Object.assign({}, currentTiresAt(state.editingId), st.tires) : currentTiresAt(state.editingId));
			showPitFields(f.pit.checked);
		});
	}
	form.querySelectorAll('[data-flag]').forEach(function (b) {
		b.addEventListener('click', function () { setFlag(b.getAttribute('data-flag')); f.lap.focus(); });
	});

	// Speed keys while typing a lap time: g / y / r / b / p switch the flag, f toggles fuel save.
	f.lap.addEventListener('keydown', function (e) {
		var key = (e.key || '').toLowerCase();
		if (e.ctrlKey || e.metaKey) {
			return;
		}
		var map = { g: 'G', y: 'Y', r: 'R', b: 'B', p: 'P' };
		if (map[key]) {
			e.preventDefault();
			setFlag(map[key]);
		} else if (key === 'f') {
			e.preventDefault();
			f.fs.click();
		}
	});

	// ── Server: sync, poll, control ─────────────────────────────────────────

	function strip(lap) {
		var copy = Object.assign({}, lap);
		delete copy._v;
		return copy;
	}

	// Best lap and measured fuel per lap, as in the Stats table, sent with each
	// lap save so the car's history can show them.
	function summary() {
		try {
			var o = S.stats(state.plan, merged()).overall;
			return { best_ms: o.bestMs, fuel_per_lap_l: o.fuelPerLap, fuel_laps: o.fuelLaps };
		} catch (e) {
			return null;
		}
	}

	// Stored summary out of date (sheet made before it was kept, or settings
	// changed the fuel sums)? Send it once; lap saves keep it current after that.
	var summarySent = null;
	function checkSummary() {
		if (!boot.canEdit || Object.keys(state.outbox).length) { return; }
		var now = summary();
		if (!now) { return; }
		var p = state.plan;
		var same = function (a, b, tol) { return (a === null || a === undefined) ? (b === null || b === undefined) : (b !== null && b !== undefined && Math.abs(a - b) <= tol); };
		var stored = function (v) { return v === null || v === undefined || v === '' ? null : Number(v); };
		if (same(now.best_ms, stored(p.summary_best_ms), 0.5) && same(now.fuel_per_lap_l, stored(p.summary_fuel_per_lap_l), 0.0001)) { return; }
		var key = JSON.stringify(now);
		if (summarySent === key) { return; }
		summarySent = key;
		RW.postJSON('/strategy/' + planId + '/summary', { summary: now }).then(function () {
			p.summary_best_ms = now.best_ms;
			p.summary_fuel_per_lap_l = now.fuel_per_lap_l;
		}).catch(function () { summarySent = null; });
	}

	function sync() {
		var ids = Object.keys(state.outbox);
		if (!ids.length || state.syncing || !state.editor.is_me) {
			renderControl();
			return;
		}
		state.syncing = true;
		var sent = {};
		ids.forEach(function (id) { sent[id] = state.outbox[id]._v; });
		RW.postJSON('/strategy/' + planId + '/laps', { laps: ids.map(function (id) { return strip(state.outbox[id]); }), summary: summary() })
			.then(function (res) {
				var stored = {};
				(res.laps || []).forEach(function (l) { stored[l.id] = l; });
				(res.saved || []).forEach(function (id) {
					var lap = state.outbox[id];
					// Only clear it if it wasn't edited again while the request was out.
					if (lap && lap._v === sent[id]) {
						if (lap.deleted) {
							delete state.server[id];
						} else {
							// The row as the server has it, with anything telemetry filled.
							state.server[id] = stored[id] || strip(lap);
						}
						delete state.outbox[id];
					}
				});
				(res.rejected || []).forEach(function (id) { delete state.outbox[id]; });
				// Rows telemetry had added for laps just sent: the sent laps replaced them.
				(res.absorbed || []).forEach(function (id) { delete state.server[id]; });
				adoptRevision(res.revision, (res.absorbed || []).length > 0);
				state.problem = null;
				state.offline = false;
			})
			.catch(function (err) {
				if (err.status === 409 && err.data && err.data.editor) {
					state.editor = err.data.editor;
					state.problem = 'You are no longer in control. Unsent laps are kept on this device.';
				} else if (err.status === 401) {
					state.problem = 'Signed out. Sign in again (in another tab) to send laps.';
				} else if (err.status === 419) {
					state.problem = 'Page expired. Reload to keep sending (unsent laps are kept).';
				} else {
					state.offline = true;
					state.problem = 'Offline. Laps are saved on this device and will send automatically.';
				}
			})
			.then(function () {
				state.syncing = false;
				saveOutbox();
				render();
			});
	}

	function poll() {
		var asked = Date.now();
		// Live logger values: ask only for laps after the newest we have, for the columns we show.
		var lg = state.plan && state.plan.logger;
		var loggerQs = lg && lg.live ? '&logger_after=' + (lg.cursor || 0) + '&logger_cols=' + encodeURIComponent((state.plan.data_columns || []).join('\n')) : '';
		RW.getJSON('/strategy/' + planId + '/state?rev=' + state.revision + loggerQs)
			.then(function (res) {
				if (res.nowMs) {
					// Assume the server read its clock halfway through the round trip.
					state.clockOffset = res.nowMs - (asked + Date.now()) / 2;
				}
				if (res.runs) { state.runs = res.runs; }
				var wasMe = state.editor.is_me;
				state.editor = res.editor;
				if (res.telemetry) { state.telemetry = res.telemetry; }
				if (res.laps && res.revision >= state.revision) {
					state.server = {};
					res.laps.forEach(function (l) { state.server[l.id] = l; });
					var had = state.plan && state.plan.logger;
					var got = res.plan.logger;
					if (got && got.live && got.since > 0 && had && had.live) {
						got.byTelemetry = Object.assign({}, had.byTelemetry, got.byTelemetry);
					}
					var wasTiming = state.plan && state.plan.timing_fill;
					state.plan = res.plan;
					state.revision = res.revision;
					if (Number(wasTiming) !== Number(res.plan.timing_fill)) { announcePlan(); }
				}
				state.offline = false;
				if (!wasMe && state.editor.is_me) { fillDrivers(); }
				if (state.problem && state.problem.indexOf('Offline') === 0) { state.problem = null; }
				render();
				sync();
			})
			.catch(function () {
				state.offline = true;
				renderControl();
			});
	}

	function take() {
		RW.postJSON('/strategy/' + planId + '/control', { action: 'take' })
			.catch(function (err) {
				if (err.status === 409 && err.data && err.data.editor) {
					if (!window.confirm(err.data.editor.name + ' is entering laps. Take over? They will switch to viewing.')) {
						return null;
					}
					return RW.postJSON('/strategy/' + planId + '/control', { action: 'take', force: true });
				}
				throw err;
			})
			.then(function (res) {
				if (res && res.editor) {
					state.editor = res.editor;
					state.problem = null;
					fillDrivers();
					render();
					sync();
					f.lap.focus();
				}
			})
			.catch(function () { state.problem = 'Could not take control. Check the connection.'; renderControl(); });
	}

	function release() {
		var pending = Object.keys(state.outbox).length;
		if (pending && !window.confirm(pending + ' laps have not been sent yet. Hand off anyway? They stay on this device.')) {
			return;
		}
		RW.postJSON('/strategy/' + planId + '/control', { action: 'release' })
			.then(function (res) { state.editor = res.editor; render(); })
			.catch(function () { state.problem = 'Could not hand off. Check the connection.'; renderControl(); });
	}

	function heartbeat() {
		if (!state.editor.is_me) { return; }
		RW.postJSON('/strategy/' + planId + '/control', { action: 'heartbeat' })
			.catch(function (err) {
				if (err.status === 409 && err.data && err.data.editor) {
					state.editor = err.data.editor;
					state.problem = 'Someone else took control.';
					render();
				}
			});
	}

	// ── CSV of the calculated sheet ─────────────────────────────────────────

	$('download-csv').addEventListener('click', function () {
		var rows = S.compute(state.plan, merged()).rows;
		var quote = function (v) {
			var s = String(v === null || v === undefined ? '' : v);
			return /[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
		};
		var lines = [COLS.map(function (c) { return quote(c[0]); }).join(',')];
		rows.forEach(function (r) { lines.push(COLS.map(function (c) { return quote(c[1](r)); }).join(',')); });
		var blob = new Blob([lines.join('\n')], { type: 'text/csv' });
		var a = document.createElement('a');
		a.href = URL.createObjectURL(blob);
		a.download = (state.plan.name || 'strategy') + '.csv';
		document.body.appendChild(a);
		a.click();
		a.remove();
	});

	// ── Start ───────────────────────────────────────────────────────────────

	fillDrivers();
	fillTireSet();
	render();
	sync();
	(function loop() {
		poll();
		setTimeout(loop, state.editor.is_me ? POLL_EDIT_MS : POLL_VIEW_MS);
	})();
	setInterval(heartbeat, HEARTBEAT_MS);
	setInterval(function () { safely('lap clock', tickLapClock); }, 250);
	setInterval(function () { safely('flags', tickFlags); }, 1000);
	setInterval(function () { safely('stop time', tickStopTime); }, 1000);
	setInterval(function () { safely('pinned line', paintPinned); }, 1000);
	setInterval(sync, 5000);
	window.addEventListener('online', sync);
})();
