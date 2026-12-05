/*
 * The field, live from Race Monitor, on the run sheet.
 *
 * Connects the way Race Monitor's own live page does (no key): ask which
 * session of the race is live (Info/WebRaceList, every 30 s), open its
 * WebSocket, send $JOIN, and keep it open, reading the RMonitor lines as
 * cars cross the line (public/js/rmonitor.js). Each screen connects only
 * while its run sheet is open and live timing is on for the sheet, like one
 * more spectator. A race can limit its live timing to named sites; then
 * this says so and doesn't connect.
 *
 * NOTE: Race Monitor's API usage policy requires authorization for third
 * parties. The team is requesting API access.
 *
 * On / off: the Live timing light on the run sheet (boot.on, then the
 * "rw:plan" event strategy.js sends when the sheet's settings change, on any
 * screen). Off: no screen of this sheet talks to Race Monitor at all, and
 * the lap log doesn't fill from it. The light's colour is the connection:
 * green while lines arrive, amber while waiting or quiet, red when Race
 * Monitor can't be reached or won't let us in.
 *
 * Shows: where our car is in its class and overall, the cars just ahead and
 * behind with the gap and which way it's moving, where a stop now would put
 * us (pit loss = pit lane + the longer of the minimum stop and a full fill),
 * and the class order.
 *
 * Official laps: each lap our car completes (lap, lap time, race time at the
 * line, and when it crossed) is sent to the server (boot.post, only for
 * people who can edit). The server keeps it for the car, pairs it with the
 * telemetry lap for the same crossing, and fills the lap log
 * (src/Timing.php).
 */
(function () {
	'use strict';
	var box = document.getElementById('field-timing');
	var bootEl = document.getElementById('field-timing-boot');
	if (!box || !bootEl || !window.RMonitor) { return; }
	var boot = JSON.parse(bootEl.textContent);
	var R = window.RMonitor;
	var API = 'https://api.race-monitor.com';
	var status = document.getElementById('ft-status');
	var usBox = document.getElementById('ft-us');
	var table = document.getElementById('ft-table');
	var rows = document.getElementById('ft-rows');
	var light = document.getElementById('light-timing');
	var flagChip = document.getElementById('rm-flag');

	var STALE_S = 30;         // no line for this long: say so (a live session sends its clock every second)
	var RETRY_MS = 5000;      // reconnect after a dropped socket

	var on = !!boot.on;
	var session = new R.Session();
	var ws = null;
	var live = null;          // the live race from WebRaceList
	var lastData = 0;
	var sent = {};            // session key → { lap number: true } the server has
	var sending = false;
	var lastSend = 0;
	var renderQueued = false;
	var timingStatus = document.getElementById('timing-status');

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (text !== undefined && text !== null) { e.textContent = text; }
		return e;
	}
	function lapTime(ms) {
		if (ms === null || ms === undefined) { return ''; }
		var m = Math.floor(ms / 60000);
		var s = (ms % 60000) / 1000;
		return (m ? m + ':' + (s < 10 ? '0' : '') : '') + s.toFixed(3);
	}
	function secs(ms) { return ms === null || ms === undefined ? '' : (Math.abs(ms) / 1000).toFixed(1) + ' s'; }
	function carLabel(c) { return '#' + c.number + (c.name ? ' ' + c.name : ''); }

	/**
	 * The status line under "Field", and the light's colour with it:
	 * ok (green), wait (amber), bad (red), idle (grey: off or nothing to read).
	 */
	function setStatus(text, cls, lightState, kind, ageS) {
		status.textContent = text;
		status.className = 'ft-status small ' + (cls || 'muted');
		if (light) {
			light.setAttribute('data-state', lightState || 'wait');
			light.setAttribute('data-detail', text);
			// What kind of wait (strategy.js words the problem chip from it): 'nosession' or 'stale'.
			light.setAttribute('data-kind', kind || '');
			light.setAttribute('data-age', ageS === undefined || ageS === null ? '' : String(ageS));
			if (window.RW && RW.feedLightTitle) { RW.feedLightTitle(light); }
		}
	}

	// ── Connection ──────────────────────────────────────────────────────────

	function checkLive() {
		if (!on) { return; }
		fetch(API + '/Info/WebRaceList?accountID=&seriesID=&raceID=' + encodeURIComponent(boot.race) + '&t=' + Date.now())
			.then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); })
			.then(function (d) {
				if (!on) { return; }   // switched off while asking
				if (d.Restrictions) {
					var allowed = d.Restrictions.split(';').some(function (h) { return h && boot.host && h.toLowerCase() === boot.host.toLowerCase(); });
					if (!allowed) {
						disconnect();
						setStatus('This race limits its live timing to approved sites, so RaceWorks can\u2019t show it.', 'warn-text', 'bad');
						return;
					}
				}
				var race = (d.CurrentRaces || []).filter(function (x) { return x.ReceivingData; })[0] || null;
				if (!race) {
					disconnect();
					live = null;
					lastData = 0;
					announceTiming(false);
					setStatus('No live session on Race Monitor right now (checking every 30 s).', 'muted', 'wait', 'nosession');
					return;
				}
				var target = { instance: race.Instance, host: d.LiveTimingHost || 'cluster1.race-monitor.com', token: d.LiveTimingToken, id: race.ID };
				if (!ws || !live || live.instance !== target.instance) {
					// A new session (or first): start afresh.
					if (!live || live.instance !== target.instance) { session = new R.Session(); }
					live = target;
					connect();
				}
			})
			.catch(function () { if (on) { setStatus('Can\u2019t reach Race Monitor (checking again in 30 s).', 'warn-text', 'bad'); } });
	}

	/** One socket, kept open while the session is live and live timing is on. */
	function connect() {
		disconnect();
		var target = live;
		if (!lastData) { setStatus('Connecting to Race Monitor\u2026', 'muted', 'wait'); }
		var sock;
		try {
			sock = ws = new WebSocket('wss://' + target.host + '/instance/' + target.instance + '/' + target.token);
		} catch (e) {
			ws = null;
			setStatus('Couldn\u2019t open Race Monitor\u2019s live feed.', 'warn-text', 'bad');
			return;
		}
		// Each handler uses its own socket: a reconnect may have replaced ws by then.
		sock.onopen = function () { sock.send('$JOIN,' + target.instance + ',' + target.token); };
		sock.onmessage = function (e) {
			if (ws === sock && live === target && session.feed(e.data)) { lastData = Date.now(); queueRender(); sendLaps(); }
		};
		sock.onclose = function () {
			if (ws !== sock) { return; }   // replaced, or closed on purpose
			ws = null;
			if (!on) { return; }
			setStatus('Race Monitor connection dropped: reconnecting\u2026', 'warn-text', 'wait');
			// Still live? Reconnect shortly; the 30 s check decides otherwise.
			setTimeout(function () { if (on && live === target && !ws) { connect(); } }, RETRY_MS);
		};
		sock.onerror = function () { /* onclose follows */ };
	}

	function disconnect() {
		if (ws) { var w = ws; ws = null; try { w.close(); } catch (e) { /* already closed */ } }
	}

	/** Live timing switched on or off for this sheet (here or on another screen). */
	function setOn(value) {
		if (value === on) { return; }
		on = value;
		if (on) {
			setStatus('Looking for a live session on Race Monitor\u2026', 'muted', 'wait', 'nosession');
			checkLive();
			return;
		}
		disconnect();
		live = null;
		lastData = 0;
		session = new R.Session();
		usBox.textContent = '';
		table.hidden = true;
		announceTiming(false);
		setStatus('Live timing is off for this run sheet: no screen reads Race Monitor until it\u2019s turned back on.', 'muted', 'idle');
	}
	document.addEventListener('rw:plan', function (e) {
		if (e.detail) { setOn(!!Number(e.detail.timing_fill)); }
	});

	// ── The official flag and clock, for the top of the sheet ──────────────
	// The flag goes in a chip beside the Live timing light; the flag and time
	// to go go to strategy.js too (event "rw:timing"), which shows the time to
	// go in the read-out beside the sheet's own time left. Sent with each
	// redraw, so about twice a second while lines arrive; {live: false} when
	// there's nothing current to show.
	var FLAG_CLASS = { green: 'green', yellow: 'yellow', red: 'red', finish: 'checkered', checkered: 'checkered', white: 'white', black: 'black' };
	function announceTiming(live, stale) {
		var flag = live ? String(session.flag || '').trim() : '';
		if (flagChip) {
			flagChip.hidden = !flag;
			flagChip.textContent = flag ? (flag.toLowerCase() === 'finish' ? 'Checkered' : flag) + (stale ? ' (no update)' : '') : '';
			flagChip.className = 'rm-flag rm-flag-' + (FLAG_CLASS[flag.toLowerCase()] || 'none') + (stale ? ' stale' : '');
			flagChip.title = flag ? 'Race Monitor: ' + flag + ' flag' + (session.name ? ' · ' + session.name : '') : '';
		}
		document.dispatchEvent(new CustomEvent('rw:timing', { detail: live ? {
			live: true, stale: !!stale, flag: flag, timeToGo: session.timeToGo || '', session: session.name || ''
		} : { live: false } }));
	}

	function queueRender() {
		if (renderQueued) { return; }
		renderQueued = true;
		setTimeout(function () { renderQueued = false; render(); }, 500);
	}

	// ── Official laps to the server ─────────────────────────────────────────

	function sessionKey() { return live ? 'rm:' + live.id + ':' + (session.sessionId || '') : null; }

	/** The best lap in our car's class this session, and who set it. */
	function classBest() {
		var us = boot.car ? session.byNumber(boot.car) : null;
		if (!us) { return null; }
		var best = null;
		session.order(us.classId).forEach(function (c) { if (c.bestMs && (!best || c.bestMs < best.bestMs)) { best = c; } });
		return best ? { 'class': session.classes[us.classId] || '', ms: best.bestMs, car: String(best.number), name: best.name } : null;
	}

	var sentBest = {};        // session key → the class best last sent (as text)

	function sendLaps() {
		if (!boot.post || !boot.car || sending || !window.RW) { return; }
		var key = sessionKey();
		if (!key) { return; }
		var have = sent[key] || (sent[key] = {});
		var laps = session.crossings(boot.car).filter(function (x) { return x.crossedMs !== null && !have[x.lap]; });
		var best = classBest();
		var bestText = best ? JSON.stringify(best) : '';
		if (!laps.length && bestText === (sentBest[key] || '')) { return; }
		// At most every 2 s: laps that come together go together.
		var wait = lastSend + 2000 - Date.now();
		if (wait > 0) { setTimeout(sendLaps, wait); return; }
		sending = true;
		lastSend = Date.now();
		RW.postJSON(boot.post, {
			session: { key: key, name: session.name },
			car: boot.car,
			sent_ms: Date.now(),
			class_best: best,
			laps: laps.map(function (x) { return { lap: x.lap, lap_ms: x.lapMs, total_ms: x.totalMs, crossed_ms: x.crossedMs }; })
		}).then(function (res) {
			laps.forEach(function (x) { have[x.lap] = true; });
			sentBest[key] = bestText;
			if (light) { light.setAttribute('data-note', res && res.note ? String(res.note) : ''); }
			if (timingStatus && res && res.note) { timingStatus.textContent = 'Official timing: ' + res.note; timingStatus.className = 'stale'; }
		}).catch(function (err) {
			// A car-number mismatch won't fix itself: stop sending.
			if (err && err.status === 422) {
				boot.post = null;
				if (light) { light.setAttribute('data-reject', '1'); }
			}
			if (timingStatus && err && err.data && err.data.error) { timingStatus.textContent = 'Official timing: ' + err.data.error; timingStatus.className = 'stale'; }
		}).then(function () {
			sending = false;
		});
	}

	// ── Drawing ─────────────────────────────────────────────────────────────

	function render() {
		var quali = session.sortMode === 'qualifying';
		var age = lastData ? Math.round((Date.now() - lastData) / 1000) : null;
		announceTiming(true, age !== null && age > STALE_S);
		setStatus([session.name, session.flag ? session.flag + ' flag' : '', session.timeToGo ? session.timeToGo + ' to go' : '',
			quali ? 'ordered by best lap' : '', age !== null && age > STALE_S ? 'no update for ' + age + ' s' : 'updated ' + (age || 0) + ' s ago'].filter(Boolean).join(' · '),
			age !== null && age > STALE_S ? 'warn-text' : 'ft-live', age !== null && age > STALE_S ? 'wait' : 'ok',
			age !== null && age > STALE_S ? 'stale' : '', age);
		var us = boot.car ? session.byNumber(boot.car) : null;
		usBox.textContent = '';
		if (boot.car && !us) {
			usBox.appendChild(el('p', 'muted', 'Car #' + boot.car + ' isn’t in this session (yet).'));
		}
		if (us) { drawUs(us, quali); }
		drawTable(us, quali);
	}

	function drawUs(us, quali) {
		var className = session.classes[us.classId] || '';
		var overall = quali ? us.bestPosition : us.position;
		var a = R.around(session, us.number);
		var head = el('div', 'ft-pos');
		head.appendChild(el('strong', 'ft-big', 'P' + a.classPosition));
		head.appendChild(el('span', '', (className ? ' in ' + className : ' in class') + ' of ' + a.classSize + (overall ? ' · P' + overall + ' overall' : '') +
			(us.laps !== null ? ' · lap ' + us.laps : '') + (us.lastMs ? ' · last ' + lapTime(us.lastMs) : '') + (us.bestMs ? ' · best ' + lapTime(us.bestMs) : '')));
		usBox.appendChild(head);
		if (quali) {
			var best = session.order(us.classId)[0];
			if (best && best !== us && best.bestMs && us.bestMs) {
				usBox.appendChild(el('div', 'ft-line', 'Fastest in class: ' + carLabel(best) + ' ' + lapTime(best.bestMs) + ' (we’re ' + secs(us.bestMs - best.bestMs) + ' off)'));
			}
			return;
		}
		[['ahead', 'Ahead'], ['behind', 'Behind']].forEach(function (s) {
			var x = a[s[0]];
			if (!x) { return; }
			var line = el('div', 'ft-line');
			line.appendChild(el('span', 'ft-side', s[1]));
			line.appendChild(el('span', 'ft-car', carLabel(x.car)));
			line.appendChild(el('span', 'ft-gap', x.lapsApart ? Math.abs(x.lapsApart) + (Math.abs(x.lapsApart) === 1 ? ' lap' : ' laps') : secs(x.gapMs)));
			if (x.closing !== null && Math.abs(x.closing) >= 50) {
				var who = s[0] === 'ahead' ? (x.closing > 0 ? 'we’re closing' : 'pulling away') : (x.closing > 0 ? 'closing on us' : 'dropping back');
				var t = el('span', 'ft-trend ' + (x.closing > 0 ? (s[0] === 'ahead' ? 'good' : 'bad') : (s[0] === 'ahead' ? 'bad' : 'good')),
					who + ' ' + secs(x.closing) + '/lap' + (x.catchLaps ? ' → ~' + Math.ceil(x.catchLaps) + ' laps' : ''));
				line.appendChild(t);
			}
			usBox.appendChild(line);
		});
		if (boot.pitLossMs > 0) {
			var g = R.pitGhost(session, us.number, boot.pitLossMs);
			if (g) {
				var p = el('div', 'ft-line ft-ghost');
				p.appendChild(el('span', 'ft-side', 'Pit now'));
				p.appendChild(el('span', '', '≈ ' + secs(boot.pitLossMs) + ' stop → rejoin P' + g.position + ' in class' +
					(g.ahead ? ', ' + secs(g.ahead.gapMs) + ' behind ' + carLabel(g.ahead.car) : '') +
					(g.behind ? ', ' + secs(g.behind.gapMs) + ' ahead of ' + carLabel(g.behind.car) : '')));
				usBox.appendChild(p);
			}
		}
	}

	function drawTable(us, quali) {
		var list = us ? session.order(us.classId) : session.order().slice(0, 30);
		rows.textContent = '';
		table.hidden = list.length === 0;
		var lead = list[0];
		list.forEach(function (c, i) {
			var ours = boot.ours.indexOf(String(c.number)) >= 0;
			var tr = el('tr', (c === us ? 'ft-us-row' : '') + (ours && c !== us ? ' ft-ours' : ''));
			tr.appendChild(el('td', 'num', String(i + 1)));
			tr.appendChild(el('td', 'mono', '#' + c.number + (us ? '' : (session.classes[c.classId] ? ' ' + session.classes[c.classId] : ''))));
			tr.appendChild(el('td', 'hide-sm', c.name));
			tr.appendChild(el('td', 'num', c.laps === null ? '' : String(c.laps)));
			var gapText = '';
			if (i > 0) {
				if (quali) {
					gapText = c.bestMs && lead.bestMs ? '+' + ((c.bestMs - lead.bestMs) / 1000).toFixed(3) : '';
				} else {
					var gp = R.gap(list[i - 1], c);
					gapText = gp ? (gp.laps ? '+' + gp.laps + 'L' : '+' + (gp.ms / 1000).toFixed(1)) : '';
				}
			}
			tr.appendChild(el('td', 'num mono', gapText));
			tr.appendChild(el('td', 'num mono', lapTime(c.lastMs)));
			tr.appendChild(el('td', 'num mono', lapTime(c.bestMs)));
			rows.appendChild(tr);
		});
	}

	if (on) {
		checkLive();
	} else {
		setStatus('Live timing is off for this run sheet. Open the Live timing light to turn it on.', 'muted', 'idle');
	}
	setInterval(checkLive, 30000);
	setInterval(function () { if (on && lastData) { render(); } }, 5000);   // keeps the age honest
	window.addEventListener('beforeunload', disconnect);
})();
