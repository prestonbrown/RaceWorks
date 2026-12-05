/*
 * Tests for public/js/strategy-engine.js. Run with:
 *
 *     node tests/strategy-engine.test.js
 *
 * The plan below is the one from the IMS strategy spreadsheet (2 hour race,
 * 79.5 L usable, 2.0 L reserve, 1.95 L/lap, 1:35.500 target, 52 s fill),
 * so the "before the race" numbers can be checked against the sheet's
 * top rows directly.
 */
'use strict';

const assert = require('assert');
const S = require('../public/js/strategy-engine.js');

let passed = 0;
function test(name, fn) {
	try {
		fn();
		passed++;
	} catch (e) {
		console.error('FAIL: ' + name);
		console.error(e.message);
		process.exitCode = 1;
	}
}
const near = (actual, expected, tolerance, label) =>
	assert.ok(Math.abs(actual - expected) <= tolerance, `${label}: expected ${expected}, got ${actual}`);

const imsPlan = {
	race_length_ms: 7200000,
	track_length_km: 3.925,
	tank_capacity_l: 79.5,
	reserve_l: 2.0,
	start_fuel_l: null,
	fuel_per_lap_l: 1.95,
	fuel_per_lap_caution_l: null,
	fuel_per_lap_pace_l: 1.6,
	target_lap_ms: 95500,
	full_fill_seconds: 52,
	required_stops: 0,
	min_drive_ms: 40 * 60000,
	max_stint_ms: 60 * 60000,
};

// Build lap rows: [flag, lap time "1:35.2", options]
function laps(spec) {
	return spec.map((s, i) => Object.assign({
		id: 'lap-' + i,
		seq: i + 1,
		flag: s[0],
		lap_ms: S.parseMs(s[1]),
		driver_person_id: s[2] || 'lance',
		is_pit: 0,
	}, s[3] || {}));
}

test('plan summary matches the spreadsheet header', () => {
	const p = S.planSummary(imsPlan);
	near(p.lapsPerTank, 39.7, 0.05, 'Est. laps/tank');
	near(p.timePerTankMs / 1000, 3795.6, 0.5, 'Est. time/tank (1:03:15.6)');
	near(p.totalLaps, 75.4, 0.05, 'Est. total green laps');
	near(p.totalFuel, 147.0, 0.05, 'Est. total fuel');
	near(p.totalKm, 295.9, 0.05, 'Est. total distance');
	near(p.refuelRate, 1.53, 0.002, 'Refuel L/s (sheet shows 79.5 / 52 rounded)');
	assert.strictEqual(p.fuelStops, 1, 'one fuel stop needed for 147 L with a 79.5 L tank');
});

test('durations parse and format both ways', () => {
	assert.strictEqual(S.parseMs('1:35.5'), 95500);
	assert.strictEqual(S.parseMs('95.5'), 95500);
	assert.strictEqual(S.parseMs('2:00:00'), 7200000);
	assert.strictEqual(S.parseMs('0:40:00.000'), 2400000);
	assert.strictEqual(S.parseMs('nonsense'), null);
	assert.strictEqual(S.fmtMs(95500), '1:35.500');
	assert.strictEqual(S.fmtMs(7200000, true), '2:00:00.000');
	assert.strictEqual(S.fmtMs(65432, false, 1), '1:05.4');
});

test('fuel burns at the flag rate and pace laps are numbered separately', () => {
	const r = S.compute(imsPlan, laps([['P', '0'], ['P', '0'], ['G', '2:07.434'], ['Y', '1:44.354']]));
	assert.deepStrictEqual(r.rows.map(x => x.label), ['P1', 'P2', '1', '2']);
	near(r.rows[1].fuelLeft, 79.5 - 1.6 * 2, 1e-9, 'after two pace laps');
	near(r.rows[3].fuelLeft, 79.5 - 3.2 - 1.95 * 2, 1e-9, 'yellow uses the green rate when no caution rate is set');
	assert.strictEqual(r.summary.lap, 2);
	assert.strictEqual(r.summary.elapsedMs, 127434 + 104354, 'pace laps do not count toward race time');
});

test('red and black flag laps burn at the caution rate and are never green laps', () => {
	const plan = Object.assign({}, imsPlan, { fuel_per_lap_caution_l: 1 });
	const r = S.compute(plan, laps([['G', '2:00'], ['R', '9:00'], ['B', '3:00'], ['G', '2:02']]));
	near(r.rows[1].fuelLeft - r.rows[2].fuelLeft, 1, 1e-9, 'black flag lap at the caution rate');
	near(r.rows[0].fuelLeft - r.rows[1].fuelLeft, 1, 1e-9, 'red flag lap at the caution rate');
	assert.strictEqual(r.summary.avgGreenMs, 121000, 'the average green lap leaves out red and black laps');
	assert.deepStrictEqual(r.rows.map(x => x.flag), ['G', 'R', 'B', 'G']);
});

test('a fuel reading is the fuel at the end of that lap, as in the sheet (F = M)', () => {
	const r = S.compute(imsPlan, laps([['P', '0', 'lance', { fuel_in_car_l: 80.26 }], ['G', '1:35']]));
	near(r.rows[0].fuelLeft, 80.26, 1e-9, 'row with the reading');
	near(r.rows[1].fuelLeft, 80.26 - 1.95, 1e-9, 'continues from the reading');
});

test('replays the IMS sheet rows 6-9 with the driver table (Lance 1.95, LanceY 1.6)', () => {
	const plan = Object.assign({}, imsPlan, { fuel_per_lap_pace_l: null, driver_rates: { lance: { green_l: 1.95, caution_l: 1.6 } } });
	const r = S.compute(plan, laps([
		['P', '0:01', 'lance', { fuel_in_car_l: 80.26 }],   // F6 = M6
		['P', '0', 'lance'],                                // F7 = F6 - LanceY
		['G', '2:07.434', 'lance'],                         // F8 = F7 - Lance
		['G', '1:34.729', 'lance'],                         // F9
	]));
	near(r.rows[1].fuelLeft, 78.66, 0.005, 'F7 (sheet 78.7)');
	near(r.rows[2].fuelLeft, 76.71, 0.005, 'F8 (sheet 76.7)');
	near(r.rows[3].fuelLeft, 74.76, 0.005, 'F9 (sheet 74.8)');
	near(r.rows[3].lapsToReserve, (74.76 - 2) / 1.95, 0.01, 'I9 Fuel Laps 2go (sheet 37.3)');
	near(r.rows[3].secsToFull, (79.5 - 74.76) / (79.5 / 52), 0.01, 'H9 Secs2Full (sheet 3.1)');
});

test('pit stop refuels from fuel in car, litres added, seconds plugged or a full fill', () => {
	const base = [['G', '1:35'], ['G', '1:35']];
	const inCar = S.compute(imsPlan, laps(base.concat([['G', '3:12', 'harry', { is_pit: 1, fuel_in_car_l: 79 }]])));
	near(inCar.summary.fuelLeft, 79, 1e-9, 'fuel in car wins');
	near(inCar.rows[2].fuelBeforeStop, 79.5 - 1.95 * 3, 1e-9, 'fuel before the stop is kept for reference');

	const added = S.compute(imsPlan, laps(base.concat([['G', '3:12', 'harry', { is_pit: 1, fuel_added_l: 3 }]])));
	near(added.summary.fuelLeft, 79.5 - 1.95 * 3 + 3, 1e-9, 'litres added');

	const plugged = S.compute(imsPlan, laps(base.concat([['G', '3:12', 'harry', { is_pit: 1, seconds_plugged: 2 }]])));
	near(plugged.summary.fuelLeft, 79.5 - 1.95 * 3 + 2 * (79.5 / 52), 1e-9, 'seconds plugged x refuel rate');

	const full = S.compute(imsPlan, laps(base.concat([['G', '3:12', 'harry', { is_pit: 1 }]])));
	near(full.summary.fuelLeft, 79.5, 1e-9, 'no detail means filled up');
	assert.strictEqual(full.rows[2].sinceStop, 0, 'laps since stop resets on the pit lap');
	assert.strictEqual(full.summary.stops, 1);
});

// The pit lap's burn split at the stop: before it from the old fuel, after the fill from the new.
const pitLap = (extra) => laps([['G', '1:40'], ['G', '1:40'], ['G', '1:40'], ['G', '3:20', null, Object.assign({ is_pit: 1, full_tank: 1 }, extra)]]);

test('pit lap split: box past the line, nearly the whole long lap is after the fill', () => {
	const r = S.compute(imsPlan, pitLap({ stop_offset_ms: 5000, stop_ms: 60000 }));
	const pit = r.rows[3];
	near(pit.fuelBeforeStop, 79.5 - 3 * 1.95 - 1.95 * 5 / 140, 1e-9, 'before the stop: 5 s of 140 s moving');
	near(pit.fuelLeft, 79.5 - 1.95 * 135 / 140, 1e-9, 'at the crossing: full less the 135 s driven after the fill');
	near(r.summary.lapsToReserve, (79.5 - 1.95 * 135 / 140 - 2) / 1.95, 1e-9);
});

test('pit lap split: box before the line, nearly the whole lap is before the stop', () => {
	const pit = S.compute(imsPlan, pitLap({ stop_offset_ms: 130000, stop_ms: 60000 })).rows[3];
	near(pit.fuelBeforeStop, 79.5 - 3 * 1.95 - 1.95 * 130 / 140, 1e-9);
	near(pit.fuelLeft, 79.5 - 1.95 * 10 / 140, 1e-9, 'about full at the crossing');
});

test('pit lap split: the measured L/lap counts only the laps driven since the fill', () => {
	const rows = laps([['G', '1:40'], ['G', '3:20', null, { is_pit: 1, full_tank: 1, stop_offset_ms: 5000, stop_ms: 60000 }],
		['G', '1:40'], ['G', '1:40'], ['G', '3:20', null, { is_pit: 1, fuel_added_l: 9, stop_offset_ms: 70000, stop_ms: 60000 }]]);
	const r = S.compute(imsPlan, rows);
	near(r.rows[4].measuredRate, 9 / (135 / 140 + 2 + 70 / 140), 1e-9, 'after the first fill 135 of 140 s, two laps, then 70 of 140 s to the stop');
});

test('pit lap split: a typed fuel in car on the pit row is the fuel at the line', () => {
	const pit = S.compute(imsPlan, pitLap({ full_tank: 0, fuel_in_car_l: 60, stop_offset_ms: 5000, stop_ms: 60000 })).rows[3];
	assert.strictEqual(pit.fuelLeft, 60);
});

test('pit lap split: a dash reading after the fill on the pit row is the measurement at the line', () => {
	const rows = laps([['G', '1:40', null, { dash_fuel_used_l: 1.9 }], ['G', '1:40', null, { dash_fuel_used_l: 3.9 }], ['G', '1:40', null, { dash_fuel_used_l: 5.8 }],
		['G', '3:20', null, { is_pit: 1, full_tank: 1, stop_offset_ms: 5000, stop_ms: 60000, dash_fuel_used_l: 1.5 }]]);
	assert.strictEqual(S.compute(imsPlan, rows).rows[3].fuelLeft, 79.5 - 1.5);
});

test('pit lap split: no stop time (a crew tick only) keeps the whole lap before the fill', () => {
	const pit = S.compute(imsPlan, pitLap({})).rows[3];
	near(pit.fuelBeforeStop, 79.5 - 4 * 1.95, 1e-9);
	assert.strictEqual(pit.fuelLeft, 79.5);
	assert.strictEqual(S.pitSplit(pit), null);
	assert.deepStrictEqual(S.pitSplit({ is_pit: 1, lap_ms: 200000, stop_offset_ms: 5000, stop_ms: 60000 }), { beforeMs: 5000, stoppedMs: 60000, afterMs: 135000 });
	assert.strictEqual(S.pitSplit({ is_pit: 1, lap_ms: 200000, stop_offset_ms: 250000 }), null, 'a stop time outside the lap is not used');
	assert.strictEqual(S.pitSplit({ is_pit: 0, lap_ms: 200000, stop_offset_ms: 5000 }), null, 'only on a pit row');
});

test('average green lap skips pit laps and out laps', () => {
	const r = S.compute(imsPlan, laps([
		['G', '1:35'], ['G', '1:37'],
		['G', '3:12', 'harry', { is_pit: 1 }],   // in lap
		['G', '2:15', 'harry'],                  // out lap
		['G', '1:36', 'harry'],
	]));
	near(r.summary.avgGreenMs, (95000 + 97000 + 96000) / 3, 1e-6, 'avg green');
});

test('driver stint time resets at a driver change in the pits', () => {
	const r = S.compute(imsPlan, laps([
		['G', '20:00', 'lance'], ['G', '20:00', 'lance'],
		['G', '3:00', 'harry', { is_pit: 1 }],
		['G', '2:00', 'harry'],
	]));
	assert.strictEqual(r.rows[1].stintMs, 40 * 60000);
	assert.strictEqual(r.rows[1].stintState, 'ok', '40:00 meets the 40 min minimum');
	assert.strictEqual(r.rows[2].stintMs, 0, 'pit lap counts for nobody');
	assert.strictEqual(r.rows[3].stintMs, 2 * 60000);
	assert.strictEqual(r.rows[3].stintState, 'short');
});

test('stint warnings: near the minimum, and past the maximum', () => {
	const near35 = S.compute(imsPlan, laps([['G', '36:00']]));
	assert.strictEqual(near35.summary.stintState, 'near', 'within 5 min of the minimum');
	const over = S.compute(imsPlan, laps([['G', '61:00']]));
	assert.strictEqual(over.summary.stintState, 'over');
});

test('laps left, stops left and the pit window', () => {
	// 30 green laps at 1:36: 48 minutes gone, 72 left.
	const spec = [];
	for (let i = 0; i < 30; i++) {
		spec.push(['G', '1:36']);
	}
	const r = S.compute(imsPlan, laps(spec));
	const s = r.summary;
	near(s.timeLeftMs, 7200000 - 30 * 96000, 1e-6, 'time left');
	near(s.lapsLeftGreen, (7200000 - 30 * 96000) / 96000, 1e-6, 'laps left at green pace');
	near(s.fuelLeft, 79.5 - 30 * 1.95, 1e-9, 'fuel left');
	near(s.lapsToReserve, (79.5 - 58.5 - 2) / 1.95, 1e-9, 'laps to reserve');
	assert.strictEqual(s.pitByLap, 30 + Math.floor((79.5 - 58.5 - 2) / 1.95), 'pit by lap');
	assert.strictEqual(s.stopsLeft, 1, 'one more stop');
	// Sheet FuelLiters2End: ((max laps x L/lap + one more lap) - fuel) + reserve
	// = (45 + 1) x 1.95 - 21 + 2 = 70.7 L. The tank only has room for 58.5 L now.
	near(s.fuelToAddToFinish, 46 * 1.95 - 21 + 2, 1e-6, 'litres to add at the stop');
	near(s.secondsToAddToFinish, 70.7 / (79.5 / 52), 1e-6, 'sheet FuelS2End');
	assert.strictEqual(s.canFinishOnNextFill, false, 'stopping now is too early to finish on one fill');
	// Room grows 1.95 L a lap: (70.7 - 58.5) / 1.95 = 6.3 → window opens lap 37.
	assert.strictEqual(s.windowOpensLap, 37, 'pit window opens');
	near(s.lapsLeftAvg, 45 + 1, 1e-6, 'laps to go includes the lap in progress at the flag (sheet Lap2Go +1)');
	near(s.lapsLeftGreen, 45, 1e-6, 'max laps (sheet MaxL2Go) has no +1');

	const later = S.compute(imsPlan, laps(spec.concat(Array(7).fill(['G', '1:36']))));
	assert.strictEqual(later.summary.canFinishOnNextFill, true, 'by lap 37 one fill reaches the flag');
	near(later.summary.fuelToAddToFinish, 70.7, 1e-6, 'need stays constant at a steady pace');
});

test('after the flag, nothing is left to run', () => {
	const spec = [];
	for (let i = 0; i < 80; i++) {
		spec.push(['G', '1:36']);
	}
	const r = S.compute(imsPlan, laps(spec));
	assert.strictEqual(r.summary.lapsLeftAvg, 0);
	assert.strictEqual(r.summary.lapsLeftGreen, 0);
	assert.strictEqual(r.summary.fuelToAddToFinish, 0);
});

test('driver rates and fuel-save laps (Harry 1.95 / HarryY 1.6 / HarryFS 1.75)', () => {
	const plan = Object.assign({}, imsPlan, { driver_rates: { harry: { green_l: 1.95, caution_l: 1.6, save_l: 1.75 } }, fuel_per_lap_pace_l: null });
	const r = S.compute(plan, laps([
		['G', '1:35', 'harry'],
		['G', '1:36', 'harry', { fuel_save: 1 }],
		['Y', '2:50', 'harry'],
		['G', '1:35', 'other'],   // no own rates → the plan's 1.95
	]));
	assert.deepStrictEqual(r.rows.map(x => Math.round(x.burn * 100) / 100), [1.95, 1.75, 1.6, 1.95]);
	near(r.rows[1].lapsToReserve, r.rows[1].fuelLeft / 1.75 - 2 / 1.75, 1e-9, 'laps to reserve at the fuel-save rate while saving');
});

test('jugs: weighed fuel goes to the matching pit stop; typed litres and fuel readings still win', () => {
	const plan = Object.assign({}, imsPlan, { fueling: 'jugs', fuel_stops: [{ stop_no: 1, litres: 65.74 }, { stop_no: 2, litres: 50 }] });
	const base = [['G', '1:35'], ['G', '1:35']];
	const r = S.compute(plan, laps(base.concat([
		['G', '3:12', 'harry', { is_pit: 1 }],
		['G', '1:35'],
		['G', '3:12', 'harry', { is_pit: 1, fuel_added_l: 40 }],
	])));
	const before1 = 79.5 - 3 * 1.95;
	near(r.rows[2].fuelLeft, Math.min(79.5, before1 + 65.74), 1e-9, 'stop 1 from the jugs');
	assert.strictEqual(r.rows[2].fuelSource, 'jugs');
	near(r.rows[2].fuelAdded, 65.74, 1e-9, 'the weighed litres are shown as measured, not capped');
	near(r.rows[2].fuelOver, 65.74 - (79.5 - before1), 1e-9, 'how far the estimate under-counted');
	near(r.rows[2].measuredRate, 65.74 / 3, 1e-9, 'measured L/lap for the stint (full tank at the start)');
	assert.strictEqual(r.rows[4].fuelSource, 'typed', 'typed litres beat the weighed number');
});

test('jugs to full and jugs to end use the fuel per jug (22 L unless set or measured)', () => {
	const spec = [];
	for (let i = 0; i < 10; i++) {
		spec.push(['G', '1:36']);
	}
	const def = S.compute(Object.assign({}, imsPlan, { fueling: 'jugs' }), laps(spec));
	near(def.summary.jugsToFull, (10 * 1.95) / 22, 1e-9, 'default 22 L per jug, as the sheet');
	assert.strictEqual(def.summary.jugFillSource, 'default');
	const measured = S.compute(Object.assign({}, imsPlan, { fueling: 'jugs', measured_jug_fill_l: 22.8 }), laps(spec));
	near(measured.summary.jugsToFull, 19.5 / 22.8, 1e-9, 'measured average fill');
	const set = S.compute(Object.assign({}, imsPlan, { fueling: 'jugs', jug_fill_l: 20, measured_jug_fill_l: 22.8 }), laps(spec));
	near(set.summary.jugsToFull, 19.5 / 20, 1e-9, 'the plan\'s value wins');
	near(set.summary.jugsToEnd, set.summary.lapsLeftAvg * 1.95 / 20, 1e-9, 'sheet jugs2End = laps to go x L/lap / jug');
});

test('stint time resets at every pit stop, even without a driver change', () => {
	const r = S.compute(imsPlan, laps([
		['G', '20:00', 'lance'], ['G', '3:00', 'lance', { is_pit: 1 }], ['G', '2:00', 'lance'],
	]));
	assert.strictEqual(r.rows[1].stintMs, 0);
	assert.strictEqual(r.rows[2].stintMs, 2 * 60000);
});

test('deleted laps are ignored and rows follow seq, not array order', () => {
	const rows = laps([['G', '1:35'], ['G', '1:36'], ['G', '1:37']]);
	rows[1].deleted_at = '2026-12-05 12:00:00';
	rows.reverse();
	const r = S.compute(imsPlan, rows);
	assert.deepStrictEqual(r.rows.map(x => x.lap_ms), [95000, 97000]);
});

test('stop windows: latest forward from now, earliest backward from the flag', () => {
	const spec = [];
	for (let i = 0; i < 30; i++) {
		spec.push(['G', '1:36']);
	}
	const s = S.compute(imsPlan, laps(spec)).summary;
	// 72 min left at 1:36 = 45 laps → flag at lap 75. Fuel 21 L, reserve 2, 1.95 L/lap.
	assert.strictEqual(s.finishLap, 75);
	assert.strictEqual(s.windows.length, 1);
	assert.strictEqual(s.windows[0].latest, 30 + Math.floor(19 / 1.95), 'latest = lap + laps to reserve');
	assert.strictEqual(s.windows[0].earliest, Math.ceil(75 - 77.5 / 1.95), 'earliest = flag - one full tank');
});

test('two-stop race: windows chain one full tank apart', () => {
	const plan = Object.assign({}, imsPlan, { race_length_ms: 3 * 3600000 });
	const s = S.compute(plan, []).summary;
	// 3 h at 1:35.5 → 114 laps, less two stops' fill time (2 × 52 s) → 112 laps
	// to the flag; 39.7 laps per tank, 39.7 to reserve from the start.
	assert.strictEqual(s.finishLap, 112);
	assert.strictEqual(s.windows.length, 2);
	const perTank = 77.5 / 1.95;
	assert.strictEqual(s.windows[0].latest, Math.floor(perTank));
	assert.strictEqual(s.windows[1].latest, Math.floor(2 * perTank));
	assert.strictEqual(s.windows[1].earliest, Math.ceil(112 - perTank));
	assert.ok(s.windows[0].earliest <= s.windows[0].latest && s.windows[1].earliest <= s.windows[1].latest);
});

test('forecast fills the race with predicted laps and stops that reach the flag', () => {
	const spec = [];
	for (let i = 0; i < 30; i++) {
		spec.push(['G', '1:36']);
	}
	const f = S.forecast(imsPlan, laps(spec));
	const predicted = f.rows.filter(r => r.predicted);
	assert.strictEqual(f.rows.length - predicted.length, 30, 'real laps first');
	assert.strictEqual(predicted.length, 45, 'predicted to the flag');
	const pit = predicted.find(r => r.isPit);
	assert.strictEqual(pit.raceLap, f.summary.windows[0].latest, 'predicted stop at the latest lap of the window');
	assert.ok(f.rows[f.rows.length - 1].fuelLeft >= 2, 'still above reserve at the flag');
	assert.strictEqual(f.summary.lap, 30, 'summary is from real laps only');
	const before = S.forecast(imsPlan, []);
	assert.ok(before.rows.length >= 75 && before.rows.every(r => r.predicted), 'before the start, the whole race is predicted');
});

test('a dash reading replaces the estimate and everything after counts down from it', () => {
	const spec = [];
	for (let i = 0; i < 8; i++) {
		spec.push(['G', '1:36', null, i === 4 ? { dash_fuel_used_l: 12.0 } : {}]);
	}
	const rows = S.compute(imsPlan, laps(spec)).rows;
	near(rows[4].usedEst, 5 * 1.95, 0.001, 'Used est on the dash lap is what the rates said');
	assert.strictEqual(rows[4].usedDash, 12.0);
	near(rows[4].fuelLeft, 79.5 - 12.0, 0.001, 'fuel left comes from the dash');
	near(rows[4].lapsToReserve, (79.5 - 12.0 - 2.0) / 1.95, 0.001, 'laps to reserve follows');
	near(rows[5].fuelLeft, 79.5 - 12.0 - 1.95, 0.001, 'next lap counts down from the dash figure');
	near(rows[5].usedEst, 12.0 + 1.95, 0.001, 'and the estimate carries on from it');
	// A pit-lap dash reading sets the fuel before the fill.
	const pitSpec = spec.slice(0, 7).concat([['G', '2:10', null, { is_pit: 1, dash_fuel_used_l: 20.0, fuel_added_l: 20.0 }]]);
	const pit = S.compute(imsPlan, laps(pitSpec)).rows[7];
	near(pit.fuelBeforeStop, 79.5 - 20.0, 0.001, 'in-lap dash sets the fuel before the stop');
	near(pit.fuelLeft, 79.5, 0.001, 'and the 20 L added fills it back up');
});

test('full tank: fuel comes from capacity, litres added are information only', () => {
	const spec = [];
	for (let i = 0; i < 10; i++) {
		spec.push(['G', '1:36']);
	}
	// 10 laps at 1.95 = 19.5 used; 25 L "added" (more than fits) on a full fill.
	spec.push(['G', '2:10', null, { is_pit: 1, full_tank: 1, fuel_added_l: 25.0 }]);
	spec.push(['G', '1:36']);
	const rows = S.compute(imsPlan, laps(spec)).rows;
	near(rows[10].fuelLeft, 79.5, 0.001, 'full tank leaves with the usable capacity');
	assert.strictEqual(rows[10].fuelSource, 'full');
	assert.strictEqual(rows[10].fuelAdded, 25.0, 'added is shown as typed');
	near(rows[10].measuredRate, 25.0 / 11, 0.001, 'and still measures the stint');
	near(rows[11].fuelLeft, 79.5 - 1.95, 0.001, 'next lap counts down from full');
	// Not ticked: remaining + added (a short fill on purpose).
	spec[10] = ['G', '2:10', null, { is_pit: 1, full_tank: 0, fuel_added_l: 10.0 }];
	const short = S.compute(imsPlan, laps(spec)).rows;
	near(short[10].fuelLeft, 79.5 - 11 * 1.95 + 10.0, 0.001, 'short fill: remaining + added');
});

test('pace laps never count toward lap averages or race time, however long', () => {
	const green = [['G', '1:36'], ['G', '1:35'], ['G', '1:37']];
	const base = S.compute(imsPlan, laps(green)).summary;
	const withPace = S.compute(imsPlan, laps([['P', '5:00'], ['P', '9:59']].concat(green))).summary;
	assert.strictEqual(withPace.avgGreenMs, base.avgGreenMs, 'avg green');
	assert.strictEqual(withPace.elapsedMs, base.elapsedMs, 'race time');
	assert.strictEqual(withPace.lap, base.lap, 'race lap count');
	assert.strictEqual(withPace.finishLap, base.finishLap, 'projected finish');
});

test('pre-start pace rows from telemetry count for fuel, not as race laps', () => {
	// A 37-minute grid lap and the formation lap, then laps 1 and 2, each with Dash used as telemetry fills it.
	const r = S.compute(imsPlan, laps([['P', '37:00', null, { dash_fuel_used_l: 3.0 }], ['P', '4:10', null, { dash_fuel_used_l: 4.2 }],
		['G', '1:36', null, { dash_fuel_used_l: 6.1 }], ['G', '1:35', null, { dash_fuel_used_l: 8.0 }]]));
	assert.deepStrictEqual(r.rows.map(x => x.label), ['P1', 'P2', '1', '2']);
	near(r.rows[3].fuelLeft, 79.5 - 8.0, 1e-9, 'fuel left counts what the pace rows burned');
	assert.strictEqual(r.summary.lap, 2, 'race lap count');
	assert.strictEqual(r.summary.avgGreenMs, (S.parseMs('1:36') + S.parseMs('1:35')) / 2, 'avg green');
	assert.strictEqual(r.summary.elapsedMs, S.parseMs('1:36') + S.parseMs('1:35'), 'race time');
});

test('a predicted stop is a planned stop, not a pit lap; fuel still resets there', () => {
	const plan = Object.assign({}, imsPlan, { race_length_ms: 3 * 3600000 });
	const real = laps(Array.from({ length: 30 }, () => ['G', '1:36']));
	const rows = S.forecast(plan, real).rows;
	const planned = rows.filter(r => r.predicted && r.isPit);
	assert.ok(planned.length > 0, 'the forecast has a stop');
	assert.ok(planned.every(r => S.stopKind(r) === 'planned'), 'predicted stops are planned');
	assert.ok(rows.every(r => S.stopKind(r) !== 'pit' || !r.predicted), 'no predicted row is a pit lap');
	const at = rows.indexOf(planned[0]);
	assert.ok(rows[at].fuelLeft > rows[at - 1].fuelLeft, 'fuel resets at the planned stop for the laps after it');
	assert.strictEqual(S.stopKind({ isPit: true }), 'pit');
	assert.strictEqual(S.stopKind({ isPit: false, predicted: true }), null);
});

test('flag bands: one classifier for the table rows and the timeline', () => {
	assert.deepStrictEqual(['G', 'Y', 'GY', 'YG', 'R', 'B', 'P', null].map(S.flagBand), [null, 'yellow', 'yellow-part', 'yellow-part', 'red', null, null, null]);
	assert.deepStrictEqual(['Green', 'Yellow', 'FCY', 'Code 35', 'Red', 'Checkered', '', null].map(S.liveFlagBand), [null, 'yellow', 'yellow', 'yellow', 'red', null, null, null]);
});

test('flag spans over race laps: pace and predicted rows left out, GY/YG split at mid-lap, neighbours merged', () => {
	const rows = laps([['P', '5:00'], ['G', '1:36'], ['Y', '2:10'], ['Y', '2:10'], ['YG', '1:50'], ['G', '1:36'], ['GY', '1:40'], ['R', '9:00'], ['R', '9:00'], ['G', '1:36']])
		.concat([{ flag: 'Y', predicted: true }]);
	assert.deepStrictEqual(S.flagSpans(rows), [
		{ from: 1, to: 3.5, band: 'yellow' },
		{ from: 5.5, to: 6, band: 'yellow' },
		{ from: 6, to: 8, band: 'red' },
	]);
	assert.deepStrictEqual(S.flagSpans(laps([['G', '1:36'], ['B', '1:36']])), [], 'green and black flag laps make no span');
});

test('race laps on a time axis: a long red-flag lap takes its real time', () => {
	const rows = S.compute(imsPlan, laps([['P', '5:00'], ['G', '2:00'], ['R', '18:40'], ['Y', '4:00']])).rows;
	const ends = S.lapEndsMs(rows);
	assert.deepStrictEqual(ends, [0, 120000, 1240000, 1480000], 'pace rows add no race time');
	assert.strictEqual(S.lapToMs(ends, 1.5, 100000), 120000 + 560000, 'mid-lap is halfway through the lap\'s time');
	assert.strictEqual(S.lapToMs(ends, 5, 100000), 1480000 + 2 * 100000, 'past the last known lap, laps run at the given lap time');
	assert.strictEqual(S.lapToMs(ends, 0, 100000), 0);
});

test('a lap with no lap time takes the fallback lap time on the axis, so its flag shows', () => {
	const rows = S.compute(imsPlan, laps([['G', '2:00'], ['Y', ''], ['G', '2:00']])).rows;
	assert.deepStrictEqual(S.lapEndsMs(rows, 100000), [0, 120000, 220000, 340000]);
	assert.deepStrictEqual(S.lapEndsMs(rows), [0, 120000, 120000, 240000], 'no fallback: as the race clock adds up');
});

test('race time back to laps: the inverse of lapToMs, past the end at the given lap time', () => {
	const ends = [0, 120000, 1240000, 1480000];
	assert.strictEqual(S.msToLap(ends, 680000, 100000), 1.5);
	assert.strictEqual(S.msToLap(ends, 1480000 + 200000, 100000), 5);
	assert.strictEqual(S.msToLap(ends, 0, 100000), 0);
	assert.strictEqual(S.msToLap(ends, -5000, 100000), 0, 'before the green flag: lap 0');
});

test('red flags from the flags log: track scope only, at their race time and as long as they lasted', () => {
	const ends = [0, 120000, 1240000, 1480000];
	const start = Date.parse('2026-12-05T15:00:00Z');   // green flag by the clock
	const red = { scope: 'track', level: 'red', start_ms: start + 180000, end_ms: start + 180000 + 898000 };
	const car = { scope: 'car', level: 'red', label: 'Emergency 25 g', start_ms: start + 1300000, end_ms: null };
	const yellow = { scope: 'track', level: 'yellow', start_ms: start + 1300000, end_ms: start + 1400000 };
	const out = S.redPeriods([red, car, yellow], ends, start, start + 1500000, 100000);
	assert.strictEqual(out.length, 1, 'a car-scope red (emergency g) and a yellow are not red flags');
	near(out[0].from, 1 + 60000 / 1120000, 1e-9, 'starts a minute into lap 2');
	near(out[0].to, 1 + 958000 / 1120000, 1e-9, 'ends 14:58 later');
	assert.deepStrictEqual([out[0].ms, out[0].open], [898000, false]);
});

test('a red flag still out runs from its start to now, past the last crossing', () => {
	const ends = [0, 120000, 240000];
	const start = Date.parse('2026-12-05T15:00:00Z');
	const out = S.redPeriods([{ scope: 'track', level: 'red', start_ms: start + 300000, end_ms: null }], ends, start, start + 600000, 100000);
	assert.strictEqual(out.length, 1);
	near(out[0].from, 2.6, 1e-9, 'a minute after the lap 2 crossing');
	near(out[0].to, 5.6, 1e-9, 'to now, at the fallback lap time');
	assert.deepStrictEqual([out[0].ms, out[0].open], [300000, true]);
});

test('red flags are anchored on the last crossing; the scheduled start only before any lap', () => {
	const sched = Date.parse('2026-12-05T15:00:00Z');
	const crossing = sched + 600000 + 1480000;     // green came 10 min late; 1480 s of laps since
	assert.strictEqual(S.raceClockStart(crossing, 1480000, sched), sched + 600000);
	assert.strictEqual(S.raceClockStart(null, 0, sched), sched, 'no lap yet: the scheduled start');
	assert.strictEqual(S.raceClockStart(null, 0, null), null);
});

test('a flag still out counts to when telemetry was last seen once it is stale', () => {
	const now = Date.parse('2026-12-06T12:00:00Z');
	assert.strictEqual(S.liveUntil(now, now - 30000, 60), now, 'fresh: now');
	assert.strictEqual(S.liveUntil(now, now - 3600000, 60), now - 3600000, 'stale: last seen');
	assert.strictEqual(S.liveUntil(now, null, 60), now, 'never seen: now');
});

test('red flags: one before the green flag is cut at the start; none without a clock anchor', () => {
	const start = Date.parse('2026-12-05T15:00:00Z');
	const out = S.redPeriods([{ scope: 'track', level: 'red', start_ms: start - 60000, end_ms: start + 60000 }], [0, 120000], start, start + 200000, 100000);
	assert.deepStrictEqual([out[0].from, out[0].ms], [0, 60000]);
	assert.deepStrictEqual(S.redPeriods([{ scope: 'track', level: 'red', start_ms: start - 90000, end_ms: start - 60000 }], [0, 120000], start, start + 200000, 100000), []);
	assert.deepStrictEqual(S.redPeriods([{ scope: 'track', level: 'red', start_ms: 1, end_ms: 2 }], [0, 120000], null, 3, 100000), []);
});

test('stops are numbered once: the done stops in order, the forecast ones carrying on from them', () => {
	const plan = Object.assign({}, imsPlan, { race_length_ms: 6 * 3600000 });
	const r = S.compute(plan, laps([['G', '1:40'], ['G', '2:40', null, { is_pit: 1 }], ['G', '1:40'], ['G', '2:40', null, { is_pit: 1 }], ['G', '1:40']]));
	assert.deepStrictEqual(r.rows.filter((x) => x.isPit).map((x) => x.stopNo), [1, 2]);
	assert.strictEqual(r.summary.stops, 2);
	assert.deepStrictEqual(r.summary.windows.map((w) => [w.stop, w.no]), r.summary.windows.map((w, i) => [i + 1, i + 3]), 'the next stop is stop 3');
	const live = S.liveFuel(plan, r, { utc: '2026-12-05 20:00:00', used_l: 1, refuels: 3, trusted: 1, lap_refuels: 2 }, Date.parse('2026-12-05T20:00:10Z'));
	assert.strictEqual(live.windows[0].no, 4, 'a refuel seen live, not on a row yet, is stop 3: the next is 4');
});

// Race1: dash readings up to 69.6 L on lap 23, then 2.30 typed on the pit row (read after the fill).
const race1Dash = () => {
	const spec = [];
	for (let i = 1; i <= 23; i++) { spec.push(['G', '2:30', 'cody', i % 4 === 0 || i === 23 ? { dash_fuel_used_l: i === 23 ? 69.6 : i * 3 } : {}]); }
	spec.push(['G', '2:30', 'cody']);
	spec.push(['Y', '4:47', 'cody', { is_pit: 1, full_tank: 1, dash_fuel_used_l: 2.3 }]);
	for (let i = 0; i < 10; i++) { spec.push(['G', '2:30', 'cody', i === 9 ? { dash_fuel_used_l: 30.0 } : {}]); }
	return laps(spec);
};
const bigTank = Object.assign({}, imsPlan, { tank_capacity_l: 100, race_length_ms: 6 * 3600000 });

test('a pit row\'s reading, lower than the stint\'s, was read after the fill: it starts the new stint', () => {
	const r = S.compute(bigTank, race1Dash());
	const pitRow = r.rows[24];
	assert.strictEqual(pitRow.dashAfterFill, true);
	assert.strictEqual(pitRow.usedDash, 2.3, 'still shown');
	assert.strictEqual(pitRow.dashRestart, undefined);
	near(pitRow.fuelBeforeStop, 100 - 69.6 - 2 * 1.95, 0.001, 'fuel before the stop from lap 23\'s reading on, not from 2.3');
	near(pitRow.fuelLeft, 100 - 2.3, 0.001, 'the car leaves the line with the fill less 2.3 L');
	near(pitRow.dashRate, 2.3, 1e-9, 'the new stint\'s first lap');
	assert.ok(!r.rows.slice(0, 24).some((x) => x.dashAfterFill || x.dashRestart), 'the rising readings before it are kept');
});

test('the readings after that stop count from the new stint', () => {
	const r = S.compute(bigTank, race1Dash());
	near(r.rows[34].fuelLeft, 100 - 30, 0.001);
	near(r.rows[34].dashRate, 30 / 11, 1e-9, '30 L over the pit row\'s lap and 10 more');
});

test('stats L/lap credits the after-fill reading to the new stint', () => {
	const st = S.stats(bigTank, race1Dash());
	const c = st.drivers.find((d) => d.driverId === 'cody');
	near(c.fuelPerLap, (69.6 + 30) / 34, 0.001, 'stint 1: 69.6 L over 23 laps; stint 2: 30 L over 11');
});

test('a pit row\'s reading that continues the stint\'s rising count is the in-lap\'s, before the fill', () => {
	const spec = [['G', '2:30', null, { dash_fuel_used_l: 6 }], ['G', '2:30', null, { dash_fuel_used_l: 9, is_pit: 1 }], ['G', '2:30']];
	const r = S.compute(bigTank, laps(spec));
	assert.strictEqual(r.rows[1].dashAfterFill, undefined);
	near(r.rows[1].dashRate, 9 / 2, 1e-9);
	assert.strictEqual(S.dashReadingIsAfterFill(true, 2.3, 69.6), true);
	assert.strictEqual(S.dashReadingIsAfterFill(true, 70, 69.6), false);
	assert.strictEqual(S.dashReadingIsAfterFill(true, 2.3, null), false, 'no earlier reading: nothing to compare with');
	assert.strictEqual(S.dashReadingIsAfterFill(false, 2.3, 69.6), false, 'only pit rows');
});

test('a drop of more than 5 L on a row that is not a stop restarts the count and is flagged', () => {
	const spec = [['G', '2:30', null, { dash_fuel_used_l: 10 }], ['G', '2:30', null, { dash_fuel_used_l: 20 }], ['G', '2:30', null, { dash_fuel_used_l: 40 }],
		['G', '2:30', null, { dash_fuel_used_l: 5 }], ['G', '2:30', null, { dash_fuel_used_l: 7.5 }]];
	const r = S.compute(bigTank, laps(spec));
	assert.deepStrictEqual(r.rows[3].dashRestart, { label: '3', litres: 40 });
	near(r.rows[3].fuelLeft, 100 - 5, 0.001, 'the count starts again from the new reading on a full tank');
	near(r.rows[3].dashRate, 5, 1e-9);
	assert.strictEqual(r.rows[4].dashRestart, undefined);
	near(r.rows[4].dashRate, 3.75, 1e-9, 'laps counted since the restart');
	near(r.rows[4].fuelLeft, 100 - 7.5, 0.001);
	const c = S.stats(bigTank, laps(spec)).drivers[0];
	near(c.fuelPerLap, (40 + 7.5) / 5, 1e-9, 'each stretch credited its own litres');
});

test('a drop of 5 L or less is kept as data and does not lower the high', () => {
	const spec = [['G', '2:30', null, { dash_fuel_used_l: 40 }], ['G', '2:30', null, { dash_fuel_used_l: 37 }], ['G', '2:30', null, { dash_fuel_used_l: 36 }], ['G', '2:30', null, { dash_fuel_used_l: 34.5 }]];
	const r = S.compute(bigTank, laps(spec));
	assert.strictEqual(r.rows[1].dashRestart, undefined);
	near(r.rows[1].fuelLeft, 100 - 37, 0.001, 'used as the reading');
	assert.strictEqual(r.rows[2].dashRestart, undefined, '4 below the high of 40, not 1 below 37');
	assert.deepStrictEqual(r.rows[3].dashRestart, { label: '1', litres: 40 }, '5.5 below the high of 40');
});

test('dash rows carry the average L/lap since the fill', () => {
	const spec = [['G', '1:36'], ['G', '1:36'], ['G', '1:36', null, { dash_fuel_used_l: 6.3 }]];
	const r = S.compute(imsPlan, laps(spec)).rows[2];
	near(r.dashRate, 2.1, 0.001, 'dash L/lap');
	assert.strictEqual(r.dashLaps, 3);
});

test('recent dash rate: the last 3 laps from consecutive readings', () => {
	const spec = [['G', '1:36', null, { dash_fuel_used_l: 3 }], ['G', '1:36', null, { dash_fuel_used_l: 6 }], ['G', '1:36', null, { dash_fuel_used_l: 9 }], ['G', '1:36', null, { dash_fuel_used_l: 13 }]];
	const rows = S.compute(imsPlan, laps(spec)).rows;
	assert.strictEqual(rows[1].dashRecent, null, 'two readings are not 2 laps apart');
	near(rows[3].dashRecent.rate, 10 / 3, 1e-9, 'recent rate over 3 laps');
	assert.strictEqual(rows[3].dashRecent.laps, 3);
	assert.strictEqual(rows[3].dashRecent.fromLabel, '1');
	near(rows[3].dashRate, 13 / 4, 1e-9, 'stint average unchanged');
});

test('recent dash rate: sparse readings use the reading nearest 3 laps back, at least 2', () => {
	const spec = [['G', '1:36', null, { dash_fuel_used_l: 3 }], ['G', '1:36'], ['G', '1:36'], ['G', '1:36'], ['G', '1:36', null, { dash_fuel_used_l: 12 }], ['G', '1:36', null, { dash_fuel_used_l: 15 }], ['G', '1:36'], ['G', '1:36', null, { dash_fuel_used_l: 21 }]];
	const rows = S.compute(imsPlan, laps(spec)).rows;
	near(rows[4].dashRecent.rate, 9 / 4, 1e-9, 'the only earlier reading is 4 back');
	near(rows[5].dashRecent.rate, 12 / 5, 1e-9, 'the reading 1 lap back is too close; the next is 5 back');
	near(rows[7].dashRecent.rate, 3, 1e-9, 'of 2 and 3 laps back, the one at 3 is used');
	assert.strictEqual(rows[7].dashRecent.laps, 3);
});

test('recent dash rate: no reading 2 or more laps back in the stint means none', () => {
	const rows = S.compute(imsPlan, laps([['G', '1:36'], ['G', '1:36', null, { dash_fuel_used_l: 6 }], ['G', '1:36', null, { dash_fuel_used_l: 9 }]])).rows;
	assert.strictEqual(rows[2].dashRecent, null);
	assert.ok(rows[2].dashRate > 0);
});

test('recent dash rate: a reading lower than an earlier one is skipped as a baseline', () => {
	const spec = [['G', '1:36', null, { dash_fuel_used_l: 3 }], ['G', '1:36', null, { dash_fuel_used_l: 9 }], ['G', '1:36', null, { dash_fuel_used_l: 6 }], ['G', '1:36', null, { dash_fuel_used_l: 9 }], ['G', '1:36', null, { dash_fuel_used_l: 12 }]];
	const rows = S.compute(imsPlan, laps(spec)).rows;
	near(rows[2].dashRecent.rate, 1.5, 1e-9, 'the lower reading skips the higher one before it');
	near(rows[4].dashRecent.rate, 1, 1e-9, '3 laps back is the 9 at lap 2');
	assert.strictEqual(rows[4].dashRecent.fromLabel, '2');
});

test('recent dash rate: an earlier reading more than 5 laps back is too far', () => {
	const spec = [['G', '1:36', null, { dash_fuel_used_l: 3 }], ['G', '1:36'], ['G', '1:36'], ['G', '1:36'], ['G', '1:36'], ['G', '1:36'], ['G', '1:36', null, { dash_fuel_used_l: 21 }]];
	const rows = S.compute(imsPlan, laps(spec)).rows;
	assert.strictEqual(rows[6].dashRecent, null, '6 laps back');
});

test('recent dash rate: a pit row\'s after-fill reading is the new stint\'s first reading', () => {
	const spec = [['G', '2:30', null, { dash_fuel_used_l: 3 }], ['G', '2:30', null, { dash_fuel_used_l: 6 }], ['G', '2:30', null, { dash_fuel_used_l: 9 }],
		['G', '2:30', null, { is_pit: 1, dash_fuel_used_l: 2.3 }], ['G', '2:30', null, { dash_fuel_used_l: 5.3 }], ['G', '2:30', null, { dash_fuel_used_l: 8.3 }], ['G', '2:30', null, { dash_fuel_used_l: 11.3 }]];
	const rows = S.compute(bigTank, laps(spec)).rows;
	assert.ok(!rows[3].dashRecent, 'the pit row itself has no earlier reading');
	assert.strictEqual(rows[4].dashRecent, null, 'one lap after the pit row');
	near(rows[5].dashRecent.rate, 3, 1e-9);
	assert.strictEqual(rows[5].dashRecent.fromLabel, '4', 'the pit row is the baseline, not the old stint\'s lap 3');
	near(rows[6].dashRecent.rate, 3, 1e-9);
	assert.strictEqual(rows[6].dashRecent.laps, 3);
});

test('recent dash rate: readings do not cross a stop', () => {
	const spec = [['G', '1:36', null, { dash_fuel_used_l: 3 }], ['G', '1:36', null, { dash_fuel_used_l: 6 }], ['G', '1:36', null, { dash_fuel_used_l: 9, is_pit: 1 }], ['G', '1:36', null, { dash_fuel_used_l: 3 }], ['G', '1:36', null, { dash_fuel_used_l: 6 }]];
	const rows = S.compute(imsPlan, laps(spec)).rows;
	assert.strictEqual(rows[4].dashRecent, null, 'only one earlier reading in the new stint');
	near(rows[2].dashRecent.rate, 3, 1e-9, 'the in-lap reads against the stint before it');
});

test('your 8 h sheet: a 4-lap swing in the finish flips 10 stops to 11', () => {
	// 80 L tank, 2 L reserve, 2.5 L/lap → 31.2 laps per tank; no stop time set.
	const plan = Object.assign({}, imsPlan, { race_length_ms: 8 * 3600000, tank_capacity_l: 80, fuel_per_lap_l: 2.5, full_fill_seconds: null });
	const w = (lap, finish) => S.stopWindows(S.normalisePlan(plan), lap, 70.5, 2.5, finish);
	const green = w(4, 342);
	assert.strictEqual(green.length, 10);
	assert.ok(green[0].latest - green[0].earliest <= 1, 'needs 9.96 tanks: 1 spare lap, narrow windows');
	const pace = w(3, 346);
	assert.strictEqual(pace.length, 11);
	assert.ok(pace[0].latest - pace[0].earliest >= 25, 'needs 10.1 tanks: the 11th stop leaves ~27 spare laps');
});

test('stats: best and average green per driver, measured fuel credited to who drove', () => {
	const spec = [
		['P', '3:00', 'lance'],
		['G', '1:36', 'lance'],
		['G', '1:34', 'lance'],
		['Y', '2:10', 'lance'],
		['G', '2:20', 'lance', { is_pit: 1, full_tank: 1, fuel_added_l: 10.0 }],   // 5 laps in the stint → 2.0 L/lap
		['G', '1:50', 'pat'],                                                       // out-lap: not in avg green
		['G', '1:38', 'pat'],
		['G', '1:36', 'pat', { dash_fuel_used_l: 6.6 }],                            // 3 laps → 2.2 L/lap
		['G', '1:37', 'pat']                                                        // after the last reading: unmeasured
	];
	const st = S.stats(imsPlan, laps(spec));
	const lance = st.drivers.find(d => d.driverId === 'lance');
	const pat = st.drivers.find(d => d.driverId === 'pat');
	assert.strictEqual(lance.laps, 4, 'pace lap not counted as a lap');
	assert.strictEqual(lance.bestMs, S.parseMs('1:34'));
	assert.strictEqual(lance.avgGreenMs, (S.parseMs('1:36') + S.parseMs('1:34')) / 2, 'green, no yellow, no in-lap');
	near(lance.fuelPerLap, 2.0, 0.001, 'Lance L/lap from the full-to-full stop');
	assert.strictEqual(lance.fuelLaps, 5, 'pace lap burned fuel, so it is in the stint');
	assert.strictEqual(pat.avgGreenMs, (S.parseMs('1:38') + S.parseMs('1:36')) / 2, 'out-lap left out');
	near(pat.fuelPerLap, 2.2, 0.001, 'Pat L/lap from the dash');
	assert.strictEqual(pat.fuelLaps, 3);
	near(st.overall.fuelPerLap, (10 + 6.6) / 8, 0.001, 'overall');
	assert.strictEqual(st.overall.bestMs, S.parseMs('1:34'));
});

test('stops left in the table matches the windows on the bar', () => {
	const spec = [];
	for (let i = 0; i < 6; i++) { spec.push(['G', '1:36']); }
	const plan = Object.assign({}, imsPlan, { race_length_ms: 8 * 3600000 });
	const r = S.compute(plan, laps(spec));
	assert.strictEqual(r.summary.stopsLeft, r.summary.windows.length);
});

test('tires: start set, change at a stop from the next lap, single tire swap', () => {
	const plan = Object.assign({}, imsPlan, { start_tires: { set_id: 'set1', tires: { FL: 'a1', FR: 'a2', RL: 'a3', RR: 'a4' } } });
	const spec = [
		['G', '1:36'],
		['G', '2:10', null, { is_pit: 1, stop_data: { tire_set_id: 'set2', tires: { FL: 'b1', FR: 'b2', RL: 'b3', RR: 'b4' } } }],
		['G', '1:37'],
		['G', '2:05', null, { is_pit: 1, stop_data: { tire_set_id: 'set2', tires: { FR: 'x9' } } }],   // failed tire replaced
		['G', '1:36']
	];
	const r = S.compute(plan, laps(spec));
	assert.strictEqual(r.rows[1].tires.FL, 'a1', 'in-lap still on the old set');
	assert.strictEqual(r.rows[1].tireChange, true);
	assert.strictEqual(r.rows[2].tires.FL, 'b1', 'new set from the next lap');
	assert.strictEqual(r.rows[2].tireSetId, 'set2');
	assert.strictEqual(r.rows[4].tires.FR, 'x9', 'single swap');
	assert.strictEqual(r.rows[4].tires.FL, 'b1', 'the other three stay');
	assert.strictEqual(r.summary.lapsOnTires, 1);
});

test('qualifying helpers: delta to best and new-best flag', () => {
	const r = S.compute(imsPlan, laps([['G', '1:36'], ['G', '1:35'], ['G', '1:35.5']])).rows;
	assert.strictEqual(r[1].isBest, true);
	assert.strictEqual(r[1].deltaBestMs, -1000);
	assert.strictEqual(r[2].deltaBestMs, 500);
	assert.ok(!r[2].isBest);
});

test('include off: the lap leaves best, average and stats but still counts for fuel and time', () => {
	const spec = [['G', '1:36'], ['G', '1:30', null, { excluded: 1 }], ['G', '1:35']];
	const r = S.compute(imsPlan, laps(spec));
	assert.strictEqual(r.summary.bestMs, S.parseMs('1:35'), 'a cut lap cannot be the best');
	assert.strictEqual(r.summary.avgGreenMs, (S.parseMs('1:36') + S.parseMs('1:35')) / 2);
	assert.strictEqual(r.summary.elapsedMs, S.parseMs('1:36') + S.parseMs('1:30') + S.parseMs('1:35'), 'race time still counts it');
	near(r.summary.fuelLeft, 79.5 - 3 * 1.95, 0.001, 'fuel still counts it');
	const st = S.stats(imsPlan, laps(spec));
	assert.strictEqual(st.overall.bestMs, S.parseMs('1:35'));
	assert.strictEqual(st.overall.laps, 3, 'still a lap driven');
});

test('runs: split at pit laps, keyed by the pit lap before them', () => {
	const spec = [
		['G', '1:40'], ['G', '1:35'], ['G', '1:34'], ['G', '2:20', null, { is_pit: 1, full_tank: 1 }],
		['G', '1:50'], ['G', '1:33'], ['G', '1:36']
	];
	const r = S.compute(imsPlan, laps(spec));
	const runs = r.summary.runs;
	assert.strictEqual(runs.length, 2);
	assert.strictEqual(runs[0].afterLapId, null);
	assert.strictEqual(runs[0].laps, 4, 'run 1 includes its in-lap');
	assert.strictEqual(runs[0].endLapId, 'lap-3');
	assert.strictEqual(runs[1].afterLapId, 'lap-3', 'run 2 is keyed by the stop before it');
	assert.strictEqual(runs[1].bestMs, S.parseMs('1:33'), 'out-lap is not a run best');
	assert.strictEqual(runs[1].avgGreenMs, (S.parseMs('1:33') + S.parseMs('1:36')) / 2);
	near(runs[0].fuelUsed, 4 * 1.95, 0.001, 'run fuel used, up to the stop');
	assert.ok(runs[1].open, 'the run still going has no end lap');
	assert.strictEqual(r.rows[4].runNo, 2);
});

// The tire workbook (2024 GMG PSCNA, R02 UMC, T1 → T2), in psi and °F.
const PSI = 6.894757293;
const fToC = f => (f - 32) * 5 / 9;
const kpa = o => Object.fromEntries(Object.entries(o).map(([k, v]) => [k, v * PSI]));
const T1 = {
	positions: ['FL', 'FR', 'RL', 'RR'],
	baseTireC: fToC(87), baseTrackC: fToC(87),
	coldMinFront: 18 * PSI, coldMinRear: 17 * PSI, hotMin: 28 * PSI,
	start: { baseline: kpa({ FL: 18.18, FR: 17.9, RL: 17.11, RR: 16.55 }), target: kpa({ FL: 26, FR: 26, RL: 26, RR: 26 }),
		tire_c: fToC(56), track_c: fToC(60) },
	stops: [{ hot: kpa({ FL: 25.37, FR: 25.51, RL: 26.17, RR: 25.41 }) }]
};

test('tire method: suggested new baseline matches the workbook (T1 → T2)', () => {
	const r = S.pressureMethod(T1);
	// The workbook's T2 baselines were these suggestions.
	near(r.FL.suggested / PSI, 18.631454473787937, 1e-9, 'FL');
	near(r.FR.suggested / PSI, 18.2438259506076, 1e-9, 'FR');
	near(r.RL.suggested / PSI, 16.99885364921666, 1e-9, 'RL');
	near(r.RR.suggested / PSI, 16.934277843368754, 1e-9, 'RR');
	near(r.FL.growth / PSI, 25.37 - 18.18, 1e-9, 'growth = hot − baseline with no bleeds');
});

test('tire method: corrected start for tire and track temperature', () => {
	const r = S.pressureMethod(T1);
	// 18.18 + (56 − 87) × 0.06 − (60 − 87) / 20 = 17.67
	near(r.FL.corrected / PSI, 17.67, 1e-9, 'FL corrected start');
});

test('tire method: bleeds before the last hot reading are added back (workbook formula)', () => {
	const opts = Object.assign({}, T1, {
		start: Object.assign({}, T1.start, { baseline: kpa({ FL: 18 }) }),
		positions: ['FL'],
		stops: [
			{ hot: kpa({ FL: 27 }), bled: kpa({ FL: 26 }) },
			{ hot: kpa({ FL: 27.5 }), bled: kpa({ FL: 26.5 }) },
			{ hot: kpa({ FL: 28 }), bled: kpa({ FL: 26 }) }      // end of session: bled after the reading
		]
	});
	const r = S.pressureMethod(opts).FL;
	// Workbook: growth = (27 + 27.5 + 28) − (26 + 26.5) − 18 = 12; the EOS bleed doesn't count.
	near(r.growth / PSI, 12, 1e-9, 'growth');
	near(r.hotEq / PSI, 30, 1e-9, 'hot equivalent');
	near(r.bleed / PSI, 1 + 1 + 2, 1e-9, 'total bleed counts every stop');
	near(r.suggested / PSI, 18 + (26 - 30) * 18 / 30, 1e-9, 'suggested');
});

test('tire method: a tire change starts that corner over; legal minimums warn', () => {
	const opts = Object.assign({}, T1, {
		stops: [
			{ hot: kpa({ FL: 25.4, FR: 25.5, RL: 26.2, RR: 25.4 }), changed: { FL: true } },
			{ hot: kpa({ FL: 27.0, FR: 25.9, RL: 26.4, RR: 25.6 }) }
		]
	});
	opts.start = Object.assign({}, T1.start, { actual: kpa({ FL: 17.5, FR: 18.2, RL: 16.9, RR: 17.2 }) });
	const r = S.pressureMethod(opts);
	near(r.FL.lastHot / PSI, 27.0, 1e-9, 'FL uses the new tire only');
	near(r.FR.lastHot / PSI, 25.9, 1e-9);
	assert.ok(r.FL.warnings.includes('cold'), 'FL actual start 17.5 < 18 front minimum');
	assert.ok(r.RL.warnings.includes('cold'), 'RL 16.9 < 17 rear minimum');
	assert.ok(!r.FR.warnings.includes('cold'));
	assert.ok(r.FL.warnings.includes('hot'), 'hots under 28 warn');
});

test('sprint fuel plan: the workbook Fuel tab (P1)', () => {
	// P1: 30 min, regular lap 133 s, 3.0 L/lap, 14 laps intended, reserve 10 L, transit 4 L.
	const density = 0.7614;
	const f = S.fuelPlan({ sessionMs: 30 * 60000, lapMs: 133000, rate: 3.0, reserve: 10, transit: 4, intendedLaps: 14, capacity: 110,
		installed: 45 / density, pumpout: 10 / density, dashStart: 59, dashEnd: 15, lapsRun: 14 });
	near(f.maxLaps, 30 / (133 / 60), 1e-9, 'est max laps = session ÷ lap');
	near(f.maxReq, 3.0 * (30 / (133 / 60)) + 10 + 4, 1e-9, 'max required L');
	near(f.req, 3.0 * 14 + 10 + 4, 1e-9, 'required L for the laps intended = 56');
	near(f.req * density, 56 * density, 1e-9, 'and in kg');
	assert.strictEqual(f.overCapacity, false);
	near(f.pumpUsed * density, 35, 1e-9, 'pump used = installed − pumped out (kg)');
	near(f.pumpRate, (35 / density) / 14, 1e-9, 'pump L/lap');
	near(f.dashRate, 44 / 14, 1e-9, 'dash L/lap');
	assert.strictEqual(S.fuelPlan({ sessionMs: 3600000, lapMs: 90000, rate: 3, reserve: 10, transit: 4, capacity: 100 }).maxOverCapacity, true, '40 laps × 3 + 14 > 100 L tank');
	assert.strictEqual(S.fuelPlan({ sessionMs: 3600000, lapMs: 90000, rate: 3, reserve: 10, transit: 4, capacity: 100, intendedLaps: 20 }).overCapacity, false, '20 laps fit');
});

test('sprint fuel plan: blank intended laps use the session maximum, rounded up', () => {
	const f = S.fuelPlan({ sessionMs: 30 * 60000, lapMs: 133000, rate: 3.0, reserve: 10, transit: 4 });
	assert.strictEqual(f.intended, 14, '30:00 ÷ 2:13 = 13.5 → 14 (the lap under way at the flag is run)');
	assert.strictEqual(f.intendedDefault, true);
	near(f.req, 3.0 * 14 + 14, 1e-9, 'required for 14 laps');
	const exact = S.fuelPlan({ sessionMs: 3600000, lapMs: 90000, rate: 3 });
	assert.strictEqual(exact.intended, 40, 'an exact fit is not rounded up a lap');
	const typed = S.fuelPlan({ sessionMs: 30 * 60000, lapMs: 133000, rate: 3.0, intendedLaps: 10 });
	assert.strictEqual(typed.intended, 10);
	assert.strictEqual(typed.intendedDefault, false, 'a typed value wins');
});

test('lap times typed on a phone number pad (no colon key)', () => {
	assert.strictEqual(S.parseMs('1.35.500'), 95500, 'two dots: minutes.seconds.thousandths');
	assert.strictEqual(S.parseMs('1,35,5'), 95500, 'commas, as some phones show');
	assert.strictEqual(S.parseMs('95,5'), 95500, 'one comma is the decimal point');
	assert.strictEqual(S.parseMs('95.5'), 95500, 'one dot stays seconds');
	assert.strictEqual(S.parseMs('1:35.500'), 95500, 'colons still work');
	assert.strictEqual(S.parseMs('2.00.00.0'), 7200000, 'three dots: hours.minutes.seconds');
	assert.strictEqual(S.parseMs('1.35.5x'), null, 'still rejects junk');
});

// ── Time until the next stop (stopTime) ────────────────────────────────────

const lapRow = (flag, ms, extra) => Object.assign({ flag, lap_ms: ms, isPit: false, burn: flag === 'Y' ? 1.0 : 2.0 }, extra);
const stopIn = (over) => Object.assign({
	rows: [lapRow('G', 99000), lapRow('G', 101000), lapRow('G', 100000), lapRow('G', 100000), lapRow('G', 100000)],
	windows: [{ stop: 1, earliest: 30, latest: 34 }],
	lap: 20, fuelLeft: 30, reserve: 2, burnRate: 2.0,
	avgGreenMs: 104000, targetMs: 105000, timeLeftMs: 10000000,
	nowMs: 1000000, lastCrossingMs: 980000,
	liveFlag: null, cautionRateKnown: true, lapFactor: null, fuelFactor: null
}, over || {});

test('stop time under green: window laps at the median of the last 5 green laps', () => {
	const r = S.stopTime(stopIn());
	assert.strictEqual(r.status, 'wait');
	assert.strictEqual(r.caution, false);
	assert.strictEqual(r.lapMs, 100000);
	// 80 s left of lap 20, then whole laps: lap 30 ends 9 laps later, lap 34 13.
	assert.strictEqual(r.earliestMs, 80000 + 9 * 100000);
	assert.strictEqual(r.latestMs, 80000 + 13 * 100000);
	assert.strictEqual(r.latestAt, 1000000 + r.latestMs);
});

test('stop time counts down between laps and restarts when a lap lands', () => {
	const a = S.stopTime(stopIn({ nowMs: 1010000 }));
	assert.strictEqual(a.latestMs, 70000 + 13 * 100000);
	const b = S.stopTime(stopIn({ nowMs: 1100000, lastCrossingMs: 1100000, lap: 21 }));
	assert.strictEqual(b.latestMs, 100000 + 12 * 100000);
});

test('stop time never goes negative on an overdue lap', () => {
	const r = S.stopTime(stopIn({ nowMs: 1500000 }));
	assert.strictEqual(r.latestMs, 13 * 100000);
	assert.ok(r.earliestMs >= 0);
});

test('stop time uses the median of the last 5 green laps of the stint only', () => {
	const rows = [lapRow('G', 90000), lapRow('G', 90000), lapRow('G', 90000, { isPit: true }),
		lapRow('G', 110000), lapRow('G', 130000), lapRow('G', 120000), lapRow('Y', 200000), lapRow('G', 500000, { excluded: true })];
	const r = S.stopTime(stopIn({ rows }));
	// Stint after the pit: the out-lap (110000) is skipped; 130000 and 120000 are only 2 laps, so the sheet's average green lap is used.
	assert.strictEqual(r.lapMs, 104000);
	const more = rows.concat([lapRow('G', 125000), lapRow('G', 121000)]);
	assert.strictEqual(S.stopTime(stopIn({ rows: more })).lapMs, 123000, 'median of 130000, 120000, 125000, 121000');
});

test('stop time falls back to the plan lap time with no average green lap', () => {
	assert.strictEqual(S.stopTime(stopIn({ rows: [], avgGreenMs: null })).lapMs, 105000);
});

test('stop time under caution with caution laps on the sheet uses their medians', () => {
	const rows = stopIn().rows.concat([lapRow('Y', 150000), lapRow('Y', 170000), lapRow('Y', 160000)]);
	const r = S.stopTime(stopIn({ rows }));
	assert.strictEqual(r.caution, true);
	assert.strictEqual(r.lapMs, 160000);
	// The 3 yellow laps already run are not more than the assumed 3, so 3 more:
	// 3 laps at 1.0 L, then 25 L left at 2.0 L is 12 green laps: latest lap 35.
	assert.strictEqual(r.cautionLeft, 3);
	assert.strictEqual(r.latestLap, 35);
	assert.strictEqual(r.earliestLap, 30);
	assert.strictEqual(r.earliestMs, 140000 + 2 * 160000 + 7 * 100000);
	assert.strictEqual(r.latestMs, 140000 + 2 * 160000 + 12 * 100000);
});

test('stop time under caution with no caution laps uses the factors (1.4 lap time, 0.5 fuel by default)', () => {
	const r = S.stopTime(stopIn({ liveFlag: { live: true, stale: false, flag: 'Yellow' } }));
	assert.strictEqual(r.caution, true);
	assert.strictEqual(r.lapMs, 140000);
	assert.strictEqual(r.cautionLeft, 3);
	assert.strictEqual(r.latestLap, 35);
	assert.strictEqual(r.earliestMs, 120000 + 2 * 140000 + 7 * 100000);
	assert.strictEqual(r.latestMs, 120000 + 2 * 140000 + 12 * 100000);
	const custom = S.stopTime(stopIn({ liveFlag: { live: true, flag: 'Code 35' }, lapFactor: 2, fuelFactor: 0.8 }));
	assert.strictEqual(custom.lapMs, 200000);
	assert.strictEqual(custom.latestLap, 34, '3 laps at 1.6 L, then 23.2 L at 2.0 L is 11 green laps');
});

test('stop time under caution with no caution laps uses the plan\'s yellow fuel rate over the factor', () => {
	const r = S.stopTime(stopIn({ liveFlag: { live: true, flag: 'Yellow' }, cautionRateL: 1.6 }));
	assert.strictEqual(r.lapMs, 140000);
	assert.strictEqual(r.latestLap, 34);
});

test('stop time assumes a set number of caution laps, then 1 more once a caution has run longer', () => {
	const live = { live: true, stale: false, flag: 'Yellow' };
	assert.strictEqual(S.stopTime(stopIn({ liveFlag: live, cautionLaps: 5 })).cautionLeft, 5);
	assert.strictEqual(S.stopTime(stopIn({ liveFlag: live })).cautionLeft, 3, 'default is 3');
	const longRun = stopIn().rows.concat([lapRow('Y', 150000), lapRow('YG', 170000), lapRow('Y', 160000), lapRow('Y', 160000)]);
	const r = S.stopTime(stopIn({ rows: longRun, liveFlag: live }));
	assert.strictEqual(r.cautionLeft, 1, '4 yellow laps plus the live one is more than 3');
	// One more caution lap (160 s, 20 s of it run), then green laps.
	assert.strictEqual(r.latestMs, 140000 + (r.latestLap - 21) * 100000);
});

test('stop time with caution laps but no yellow fuel rate uses the fuel factor', () => {
	const rows = stopIn().rows.concat([lapRow('Y', 150000, { burn: 2.0 }), lapRow('Y', 170000, { burn: 2.0 })]);
	const r = S.stopTime(stopIn({ rows, cautionRateKnown: false }));
	assert.strictEqual(r.lapMs, 160000);
	assert.strictEqual(r.latestLap, 35);
});

test('stop time returns to green pace once the caution ends', () => {
	const rows = stopIn().rows.concat([lapRow('Y', 150000), lapRow('Y', 170000)]);
	const lastRowYellow = S.stopTime(stopIn({ rows }));
	assert.strictEqual(lastRowYellow.caution, true, 'no live flag: the latest lap decides');
	const live = S.stopTime(stopIn({ rows, liveFlag: { live: true, stale: false, flag: 'Green' } }));
	assert.strictEqual(live.caution, false, 'a live green wins over the yellow lap');
	assert.strictEqual(live.latestLap, 34);
	const stale = S.stopTime(stopIn({ rows, liveFlag: { live: true, stale: true, flag: 'Green' } }));
	assert.strictEqual(stale.caution, true, 'a stale live flag is ignored');
	const greenRows = rows.concat([lapRow('G', 101000)]);
	assert.strictEqual(S.stopTime(stopIn({ rows: greenRows })).caution, false);
});

test('stop time: in the window and stop now', () => {
	assert.strictEqual(S.stopTime(stopIn({ windows: [{ stop: 1, earliest: 21, latest: 25 }] })).status, 'window');
	assert.strictEqual(S.stopTime(stopIn({ windows: [{ stop: 1, earliest: 21, latest: 21 }] })).status, 'now');
});

test('stop time: the finish comes before the stop', () => {
	const r = S.stopTime(stopIn({ timeLeftMs: 1000000 }));
	assert.strictEqual(r.status, 'finish');
	const slow = S.stopTime(stopIn({ liveFlag: { live: true, flag: 'FCY' }, timeLeftMs: 1800000 }));
	assert.strictEqual(slow.status, 'wait', 'a caution assumption alone never says no stop needed');
});

test('stop time: nothing to say without a window', () => {
	assert.strictEqual(S.stopTime(stopIn({ windows: [] })).status, 'none');
	assert.strictEqual(S.stopTime(stopIn({ burnRate: 0 })).status, 'none');
});

test('caution flag wording', () => {
	['Yellow', 'FCY', 'Full Course Yellow', 'Code 35', 'caution'].forEach((t) => assert.ok(S.isCautionFlagText(t), t));
	['Green', 'Red', 'Checkered', '', null].forEach((t) => assert.ok(!S.isCautionFlagText(t), String(t)));
});

// ── Live fuel between lap crossings ─────────────────────────────────────
const NOW = Date.parse('2026-12-05T16:22:50Z');
const liveSample = (o) => Object.assign({ utc: '2026-12-05 16:22:45', used_l: 3.0, refuels: 1, trusted: 1, lap_refuels: 1 }, o || {});
function liveRun(sample, extra) {
	const spec = [['G', '1:36'], ['G', '1:36'], ['G', '1:36', null, { dash_fuel_used_l: 6.0 }]];
	const result = S.compute(imsPlan, laps(spec));
	return { result, live: S.liveFuel(imsPlan, result, sample, NOW, extra) };
}

// ── Driver time: time since the current driver got in ─────────────────
const lance = (n, t, opts) => Array.from({ length: n }, () => ['G', t || '1:40', 'lance', opts]);
const blank = { driver_person_id: null };
const pit = { is_pit: 1 };
const driveOf = (plan, spec) => S.compute(plan, laps(spec)).summary.drive;

test('driver time survives a fuel stop where the same driver stays in, and the stop lap counts', () => {
	const r = S.compute(imsPlan, laps([...lance(3), ['G', '3:00', 'lance', pit], ...lance(2)]));
	assert.strictEqual(r.summary.drive.driverId, 'lance');
	assert.strictEqual(r.summary.drive.ms, 5 * 100000 + 180000);
	assert.strictEqual(r.summary.drive.laps, 6);
	assert.strictEqual(r.summary.stintMs, 2 * 100000, 'the stint still resets at the stop');
});

test('driver time restarts when a new driver comes out of a stop', () => {
	const d = driveOf(imsPlan, [...lance(3), ['G', '3:00', 'lance', pit], ['G', '1:50', 'cody'], ['G', '1:41', 'cody']]);
	assert.strictEqual(d.driverId, 'cody');
	assert.strictEqual(d.ms, 110000 + 101000);
	assert.strictEqual(d.firstLabel, '5');
	assert.strictEqual(d.unknown, false);
});

test('driver time restarts on a driver change without a stop', () => {
	const d = driveOf(imsPlan, [...lance(3), ['G', '1:41', 'cody']]);
	assert.deepStrictEqual([d.driverId, d.ms, d.laps], ['cody', 101000, 1]);
});

test('pace laps count when that driver is in the car', () => {
	const d = driveOf(imsPlan, [['P', '2:30', 'lance'], ['P', '2:30', 'lance'], ...lance(2)]);
	assert.strictEqual(d.ms, 2 * 150000 + 2 * 100000);
	assert.strictEqual(d.firstLabel, 'P1');
});

test('a pit row with no driver and the blank rows after it belong to the next driver entered', () => {
	const d = driveOf(imsPlan, [...lance(2), ['G', '3:00', null, { is_pit: 1, driver_person_id: null }],
		['G', '1:50', null, blank], ['G', '1:40', null, blank], ['G', '1:40', 'cody']]);
	assert.deepStrictEqual([d.driverId, d.ms, d.laps, d.firstLabel], ['cody', 180000 + 110000 + 2 * 100000, 4, '3']);
});

test('blank rows after a pit row naming the same driver are that driver\'s', () => {
	const d = driveOf(imsPlan, [...lance(2), ['G', '3:00', 'lance', pit], ['G', '1:50', null, blank], ['G', '1:40', 'cody']]);
	assert.deepStrictEqual([d.driverId, d.ms, d.firstLabel], ['cody', 100000, '5']);
});

test('blank rows within one driver\'s run are that driver\'s', () => {
	const d = driveOf(imsPlan, [...lance(2), ['G', '1:40', null, blank], ...lance(1)]);
	assert.deepStrictEqual([d.driverId, d.ms, d.unknown], ['lance', 400000, false]);
});

test('rows with no driver before the first one entered are that driver\'s', () => {
	const d = driveOf(imsPlan, [['P', '2:30', null, blank], ['G', '1:40', null, blank], ...lance(1)]);
	assert.deepStrictEqual([d.driverId, d.ms, d.firstLabel], ['lance', 350000, 'P1']);
	assert.strictEqual(S.driveStretches(S.compute(imsPlan, laps([['G', '1:40', null, blank], ...lance(1)])).rows).length, 1);
});

test('no driver on the latest rows: counts from the last known change and says so', () => {
	const d = driveOf(imsPlan, [...lance(2), ['G', '3:00', 'lance', pit], ['G', '1:50', null, blank], ['G', '1:40', null, blank]]);
	assert.strictEqual(d.driverId, 'lance');
	assert.strictEqual(d.ms, 2 * 100000 + 180000 + 110000 + 100000);
	assert.strictEqual(d.unknown, true);
	assert.strictEqual(d.blankLaps, 2);
});

test('no driver anywhere: time from the first row, driver unknown', () => {
	const d = driveOf(imsPlan, [['G', '1:40', null, blank], ['G', '1:40', null, blank]]);
	assert.deepStrictEqual([d.driverId, d.ms, d.unknown], [null, 200000, true]);
});

// Cody's rule: a pit row holds the driver getting in. Until the crew names one, the change is unknown.
const maxPlan = Object.assign({}, imsPlan, { max_drive_ms: 240000, drive_warn_ms: 60000 });
const blankPit = { is_pit: 1, driver_person_id: null };
const carried = { driver_carried: 1 };

test('a blank pit row and the carried rows after it are nobody\'s yet: driver change? at that pit', () => {
	const rows = [...lance(3), ['G', '3:20', null, blankPit], ['G', '1:40', 'lance', carried]];
	const d = driveOf(maxPlan, rows);
	assert.deepStrictEqual([d.driverId, d.changeAtPit, d.state, d.ms], [null, '4', 'none', 300000], 'no "over max" for a driver who probably got out');
	const st = S.driveStretches(S.compute(maxPlan, laps(rows)).rows);
	assert.deepStrictEqual(st.map((x) => [x.driverId, x.ms, x.laps]), [['lance', 300000, 3], [null, 300000, 2]]);
	assert.strictEqual(st[1].changeAtPit, '4');
	assert.strictEqual(S.driveStretches(S.compute(maxPlan, laps([...lance(3), ['G', '3:20', null, blankPit], ['G', '1:40', 'lance']])).rows).length, 2,
		'a row with no carried flag after a blank pit row is a copy too');
});

test('a change still unnamed at the next named stop stays nobody\'s', () => {
	const st = S.driveStretches(S.compute(maxPlan, laps([...lance(2), ['G', '3:20', null, blankPit], ['G', '1:40', 'lance', carried],
		['G', '3:20', 'max', pit], ['G', '1:40', 'max']])).rows);
	assert.deepStrictEqual(st.map((x) => [x.driverId, x.ms, x.changeAtPit || null]), [['lance', 200000, null], [null, 300000, '3'], ['max', 300000, null]]);
});

test('driver change?: the worst case, the driver before having stayed in, stays visible against the max', () => {
	const d = driveOf(maxPlan, [...lance(3), ['G', '3:20', null, blankPit], ['G', '1:40', 'lance', carried]]);
	assert.deepStrictEqual([d.changeAtPit, d.stayedDriverId, d.stayedMs, d.stayedState], ['4', 'lance', 600000, 'over']);
	const near = driveOf(Object.assign({}, maxPlan, { max_drive_ms: 540000 }), [...lance(3), ['G', '3:20', null, blankPit]]);
	assert.deepStrictEqual([near.stayedMs, near.stayedState], [500000, 'near']);
	const none = driveOf(imsPlan, [...lance(3), ['G', '3:20', null, blankPit]]);
	assert.deepStrictEqual([none.stayedDriverId, none.stayedMs, none.stayedState], ['lance', 500000, 'none']);
});

test('the driver named on the pit row is the one who got in', () => {
	const st = S.driveStretches(S.compute(maxPlan, laps([...lance(3), ['G', '3:20', 'cody', pit], ['G', '1:40', 'cody']])).rows);
	assert.deepStrictEqual(st.map((x) => [x.driverId, x.ms]), [['lance', 300000], ['cody', 300000]]);
});

test('a driver the crew names after a blank pit row takes the pit row and the copies between', () => {
	const st = S.driveStretches(S.compute(maxPlan, laps([...lance(3), ['G', '3:20', null, blankPit], ['G', '1:40', 'lance', carried],
		['G', '1:40', 'cody', { driver_carried: 0 }]])).rows);
	assert.deepStrictEqual(st.map((x) => [x.driverId, x.ms, x.firstLabel]), [['lance', 300000, '1'], ['cody', 400000, '4']]);
});

test('the crew confirming the same driver after a blank pit row: they stayed in, one stretch', () => {
	const st = S.driveStretches(S.compute(maxPlan, laps([...lance(3), ['G', '3:20', null, blankPit], ['G', '1:40', 'lance', { driver_carried: 0 }]])).rows);
	assert.deepStrictEqual(st.map((x) => [x.driverId, x.ms]), [['lance', 600000]]);
});

test('with the stop time known, the pit lap is split: up to the stop for the driver getting out, the rest for the one getting in', () => {
	const stop = { is_pit: 1, stop_offset_ms: 5000, stop_ms: 60000 };
	const st = S.driveStretches(S.compute(maxPlan, laps([...lance(3), ['G', '3:20', 'cody', stop], ['G', '1:40', 'cody']])).rows);
	assert.deepStrictEqual(st.map((x) => [x.driverId, x.ms, x.laps]), [['lance', 305000, 3], ['cody', 295000, 2]]);
	const box = S.driveStretches(S.compute(maxPlan, laps([...lance(3), ['G', '3:20', 'cody', Object.assign({}, stop, { stop_offset_ms: 130000 })]])).rows);
	assert.deepStrictEqual(box.map((x) => [x.driverId, x.ms]), [['lance', 430000], ['cody', 70000]], 'box before the line: nearly the whole lap is the outgoing driver\'s');
	const open = S.driveStretches(S.compute(maxPlan, laps([...lance(3), ['G', '3:20', null, Object.assign({}, blankPit, { stop_offset_ms: 5000, stop_ms: 60000 })]])).rows);
	assert.deepStrictEqual(open.map((x) => [x.driverId, x.ms]), [['lance', 305000], [null, 195000]]);
	const stays = S.driveStretches(S.compute(maxPlan, laps([...lance(3), ['G', '3:20', 'lance', stop]])).rows);
	assert.deepStrictEqual(stays.map((x) => [x.driverId, x.ms]), [['lance', 500000]], 'the same driver staying in keeps the whole lap');
	assert.strictEqual(S.pitSplit({ is_pit: 1, lap_ms: 200000, stop_offset_ms: 5000, stop_ms: 60000 }).afterMs, 135000);
});

test('every driver\'s longest unbroken stretch', () => {
	const r = S.compute(imsPlan, laps([...lance(2), ['G', '3:00', 'lance', pit], ['G', '1:40', 'cody'], ['G', '3:00', 'cody', pit], ...lance(1)]));
	const st = S.driveStretches(r.rows);
	assert.deepStrictEqual(st.map((x) => [x.driverId, x.ms]), [['lance', 380000], ['cody', 280000], ['lance', 100000]]);
});

test('a stretch keeps its race time apart (pace laps left out) and the rows it covers', () => {
	const r = S.compute(imsPlan, laps([['P', '2:30', 'lance'], ...lance(2), ['G', '1:50', 'cody']]));
	const st = S.driveStretches(r.rows);
	assert.deepStrictEqual(st.map((x) => [x.ms, x.raceMs, x.rows]), [[350000, 200000, [0, 1, 2]], [110000, 110000, [3]]]);
});

test('stats drive time is the sum of the driver\'s stretches; longest and current stretch beside it', () => {
	const spec = [['P', '2:30', 'lance'], ...lance(2), ['G', '3:00', 'lance', pit], ['G', '1:50', 'cody'], ['G', '3:00', 'cody', pit],
		...lance(1), ['G', '1:40', null, blank]];
	const st = S.stats(imsPlan, laps(spec));
	const l = st.drivers.find((d) => d.driverId === 'lance');
	const c = st.drivers.find((d) => d.driverId === 'cody');
	assert.strictEqual(l.driveMs, 200000 + 180000 + 200000, 'race time: pace lap left out, the row with no driver is lance\'s');
	assert.strictEqual(l.laps, 5);
	assert.strictEqual(l.longestMs, 150000 + 380000, 'longest stretch in the car, pace lap in');
	assert.strictEqual(l.currentMs, 200000, 'lance is in the car now');
	assert.deepStrictEqual([c.driveMs, c.longestMs, c.currentMs], [290000, 290000, null]);
	assert.ok(!st.drivers.some((d) => d.driverId === null), 'no "No driver" line when the rows can be placed');
	assert.strictEqual(st.overall.driveMs, 200000 + 180000 + 200000 + 290000);
	assert.strictEqual(S.compute(imsPlan, laps(spec)).summary.drive.ms, l.currentMs, 'the card and the stats agree');
});

test('a lap with no lap time counts at the average lap, and the time says it is estimated', () => {
	const d = driveOf(imsPlan, [...lance(5), ...Array.from({ length: 3 }, () => ['G', '', 'lance'])]);
	assert.strictEqual(d.ms, 8 * 100000);
	assert.strictEqual(d.estimatedLaps, 3);
	assert.strictEqual(driveOf(imsPlan, lance(2)).estimatedLaps, 0);
});

test('driver time with a max but no pace yet: the deadline by the clock still stands', () => {
	const plan = Object.assign({}, imsPlan, { target_lap_ms: null, max_drive_ms: 3600000 });
	const d = driveOf(plan, [['Y', '2:30', 'lance'], ['Y', '2:30', 'lance'], ['Y', '2:30', 'lance']]);
	assert.strictEqual(d.leftMs, 3600000 - 450000);
	assert.strictEqual(d.afterFlag, false, 'not "after the flag" just because there is no pace');
	assert.strictEqual(d.changeLap, null);
});

test('driver time: the max past the flag, by the clock', () => {
	assert.strictEqual(driveOf(Object.assign({ max_drive_ms: 3 * 3600000 }, imsPlan), lance(3)).afterFlag, true);
	assert.strictEqual(driveOf(Object.assign({ max_drive_ms: 3600000 }, imsPlan), lance(3)).afterFlag, false);
});

test('driver time: when not even the next lap fits, change this lap', () => {
	const d = driveOf(Object.assign({ max_drive_ms: 10 * 100000 + 50000 }, imsPlan), lance(10));
	assert.deepStrictEqual([d.changeNow, d.changeLap, d.leftMs], [true, null, 50000]);
	assert.strictEqual(driveOf(Object.assign({ max_drive_ms: 10 * 60000 }, imsPlan), lance(3)).changeNow, false);
});

test('driver time state: off without a max, amber within the warning, red at max', () => {
	const at = (ms, extra) => driveOf(Object.assign({}, imsPlan, extra), [['G', S.fmtMs(ms, true), 'lance']]);
	assert.strictEqual(at(3600000, {}).state, 'none');
	assert.strictEqual(at(3600000, {}).maxMs, null);
	const max = { max_drive_ms: 3 * 3600000 };
	assert.strictEqual(at(2.4 * 3600000, max).state, 'ok');
	assert.strictEqual(at(2.6 * 3600000, max).state, 'near', 'default warning is 30 min');
	assert.strictEqual(at(3 * 3600000, max).state, 'over', 'at max is red');
	assert.strictEqual(at(2.6 * 3600000, Object.assign({ drive_warn_ms: 10 * 60000 }, max)).state, 'ok');
	assert.strictEqual(at(2.6 * 3600000, max).leftMs, 0.4 * 3600000);
});

test('driver time forecast: the last lap the driver finishes inside max, and how far off it is', () => {
	const d = driveOf(Object.assign({ max_drive_ms: 10 * 60000 }, imsPlan), lance(3));
	assert.strictEqual(d.changeLap, 6);
	assert.strictEqual(d.changeInMs, 300000);
});

test('driver time forecast: a stop window after max is marked, one with max inside it too', () => {
	const r = S.compute(Object.assign({ max_drive_ms: 30 * 60000 }, imsPlan), laps(lance(3)));
	const w = r.summary.windows[0];
	assert.ok(w.earliest > 18, 'window opens after lap 18');
	assert.strictEqual(r.summary.drive.changeLap, 18);
	assert.strictEqual(r.summary.drive.overBeforeStop, 1);
	assert.strictEqual(r.summary.drive.inWindowStop, null);
	const mid = Math.round((w.earliest + w.latest) / 2);
	const inside = S.compute(Object.assign({ max_drive_ms: mid * 100000 }, imsPlan), laps(lance(3))).summary.drive;
	assert.strictEqual(inside.changeLap, mid);
	assert.strictEqual(inside.overBeforeStop, null);
	assert.strictEqual(inside.inWindowStop, 1);
	const opening = S.compute(Object.assign({ max_drive_ms: w.earliest * 100000 }, imsPlan), laps(lance(3))).summary.drive;
	assert.deepStrictEqual([opening.changeLap, opening.inWindowStop, opening.overBeforeStop], [w.earliest, 1, null], 'max on the lap the window opens');
});

test('driver time forecast: a same-driver stop on the way adds its stop time', () => {
	const long = Object.assign({}, imsPlan, { race_length_ms: 6 * 3600000 });
	const w = S.compute(long, laps(lance(3))).summary.windows[0];
	assert.strictEqual(S.normalisePlan(long).stopCostMs, 52000);
	// 3 laps past the stop at 100 s a lap; the 52 s stop costs one of them.
	const d = driveOf(Object.assign({ max_drive_ms: (w.latest + 3) * 100000 }, long), lance(3));
	assert.strictEqual(d.changeLap, w.latest + 2);
});

test('driver time forecast: none past the flag, none once over', () => {
	assert.strictEqual(driveOf(Object.assign({ max_drive_ms: 3 * 3600000 }, imsPlan), lance(3)).changeLap, null);
	const over = driveOf(Object.assign({ max_drive_ms: 4 * 60000 }, imsPlan), lance(3));
	assert.deepStrictEqual([over.state, over.changeLap, over.leftMs], ['over', null, 0]);
});

test('live: a refuel newer than the last row reads capacity minus litres used since', () => {
	const { result, live } = liveRun(liveSample({ refuels: 2, lap_refuels: 1, used_l: 3.0 }));
	assert.ok(live, 'a live reading');
	assert.strictEqual(live.refuelSeen, true);
	assert.strictEqual(live.refuelUtc, '2026-12-05 16:22:45');
	near(live.fuelLeft, 79.5 - 3.0, 1e-9, 'fuel left');
	near(live.lapsToReserve, (79.5 - 3.0 - 2.0) / result.summary.burnRate, 1e-9, 'laps to reserve');
	assert.strictEqual(live.pitByLap, result.summary.lap + Math.floor(live.lapsToReserve));
	assert.ok(Array.isArray(live.windows), 'windows follow');
	assert.ok(live.fuelLeft > result.summary.fuelLeft, 'higher than the pre-stop row figure');
});

test('live: litres the crew entered for the coming stop are added to the fuel left, not capacity', () => {
	const plan = Object.assign({}, imsPlan, { start_fuel_l: 20, fuel_stops: [{ stop_no: 1, litres: 30 }] });
	const result = S.compute(plan, laps([['G', '1:36']]));
	const live = S.liveFuel(plan, result, liveSample({ refuels: 2, lap_refuels: 1, used_l: 1 }), NOW);
	near(live.fuelLeft, result.summary.fuelLeft + 30 - 1, 1e-9, 'row fuel + entered litres - used');
});

test('live: untrusted gives null', () => {
	const { live } = liveRun(liveSample({ refuels: 2, lap_refuels: 1, trusted: 0 }));
	assert.strictEqual(live, null);
});

test('live: same stint reads the stint start minus litres used', () => {
	const { result, live } = liveRun(liveSample({ refuels: 1, lap_refuels: 1, used_l: 8.5 }));
	assert.ok(live);
	assert.strictEqual(live.refuelSeen, false);
	near(live.fuelLeft, 79.5 - 8.5, 1e-9, 'start fuel (full tank) minus used');
	assert.ok(result.summary.stintStartFuel !== undefined);
});

test('live: a stale sample gives null', () => {
	const { live } = liveRun(liveSample({ utc: '2026-12-05 16:21:30' }));
	assert.strictEqual(live, null);
});

test('live: no sample, or no laps yet, gives null', () => {
	assert.strictEqual(S.liveFuel(imsPlan, S.compute(imsPlan, laps([['G', '1:36']])), null, NOW), null);
	assert.strictEqual(S.liveFuel(imsPlan, S.compute(imsPlan, []), liveSample(), NOW), null);
});

// ── Run sheet header: clock in the track's zone, PIT IN, problem chips, driver panel ──

test('clockText: the clock of day in the track zone, with its label', () => {
	const ms = Date.UTC(2026, 11, 5, 20, 55, 20);
	assert.deepStrictEqual(S.clockText(ms, 'America/Chicago'), { clock: '14:55', zone: 'CST', text: '14:55 CST' });
	assert.strictEqual(S.clockText(Date.UTC(2026, 6, 5, 20, 55, 20), 'America/Chicago').text, '15:55 CDT');
	assert.strictEqual(S.clockText(Date.UTC(2026, 11, 5, 5, 3, 0), 'America/Chicago').clock, '23:03');
});

test('clockText: midnight is 00:xx, never 24:xx', () => {
	assert.strictEqual(S.clockText(Date.UTC(2026, 11, 5, 6, 5, 0), 'America/Chicago').clock, '00:05');
});

test('clockText: an unset or unknown zone uses the browser zone and still labels it', () => {
	const ms = Date.UTC(2026, 11, 5, 20, 55, 20);
	const d = new Date(ms);
	const local = (d.getHours() < 10 ? '0' : '') + d.getHours() + ':' + (d.getMinutes() < 10 ? '0' : '') + d.getMinutes();
	[undefined, null, '', 'Not/AZone'].forEach((z) => {
		const t = S.clockText(ms, z);
		assert.strictEqual(t.clock, local, 'zone ' + z);
		assert.ok(t.zone.length > 0 && t.text === t.clock + ' ' + t.zone);
	});
});

test('pitIn: laps from the last lap done to the last lap of the next window', () => {
	const s = { lap: 117, pitByLap: 123, windows: [{ stop: 1, earliest: 118, latest: 123 }] };
	assert.deepStrictEqual(S.pitIn(s), { kind: 'in', laps: 6, soon: false, open: true });
	assert.strictEqual(S.pitIn({ lap: 120, pitByLap: 123, windows: [{ earliest: 118, latest: 123 }] }).soon, true);
	assert.strictEqual(S.pitIn({ lap: 100, pitByLap: 123, windows: [{ earliest: 118, latest: 123 }] }).open, false);
});

test('pitIn: at or past the last lap is now; no window is no stop', () => {
	assert.strictEqual(S.pitIn({ lap: 123, pitByLap: 123, windows: [{ earliest: 118, latest: 123 }] }).kind, 'now');
	assert.strictEqual(S.pitIn({ lap: 125, pitByLap: 123, windows: [{ earliest: 118, latest: 123 }] }).kind, 'now');
	assert.strictEqual(S.pitIn({ lap: 117, pitByLap: null, windows: [] }).kind, 'none');
	assert.strictEqual(S.pitIn(null).kind, 'none');
});

test('shortAge: seconds, minutes, hours', () => {
	assert.strictEqual(S.shortAge(35), '35s');
	assert.strictEqual(S.shortAge(89), '89s');
	assert.strictEqual(S.shortAge(240), '4m');
	assert.strictEqual(S.shortAge(7300), '2h');
	assert.strictEqual(S.shortAge(null), '');
});

const okFeeds = () => ({
	telemetry: { set: true, on: true, seenAgoS: 35, fuelUntrusted: false, alarm: null, secondBridge: false },
	timing: { set: true, on: true, state: 'ok' }
});

test('problemChips: nothing when every feed is fine', () => {
	assert.deepStrictEqual(S.problemChips(okFeeds()), []);
});

test('problemChips: stale telemetry is an amber chip that opens the telemetry text', () => {
	const f = okFeeds();
	f.telemetry.seenAgoS = 240;
	assert.deepStrictEqual(S.problemChips(f), [{ id: 'telemetry', level: 'amber', label: 'Telem: no data 4 min', source: 'telemetry' }]);
});

test('problemChips: fuel untrusted is red; a bridge alarm is red; both can show', () => {
	const f = okFeeds();
	f.telemetry.fuelUntrusted = true;
	f.telemetry.alarm = 'moving, no lap counted';
	const chips = S.problemChips(f);
	assert.deepStrictEqual(chips.map((c) => [c.id, c.level]), [['fuel', 'red'], ['bridge', 'red']]);
	assert.ok(chips.every((c) => c.source === 'telemetry'));
});

test('problemChips: telemetry that is off or not set up is not a problem, but fuel untrusted still is', () => {
	const f = okFeeds();
	f.telemetry.on = false;
	f.telemetry.seenAgoS = 9999;
	assert.deepStrictEqual(S.problemChips(f), []);
	f.telemetry.fuelUntrusted = true;
	assert.strictEqual(S.problemChips(f).length, 1);
	const g = okFeeds();
	g.telemetry = { set: false };
	assert.deepStrictEqual(S.problemChips(g), []);
});

test('problemChips: telemetry on with nothing received yet is amber', () => {
	const f = okFeeds();
	f.telemetry.seenAgoS = null;
	assert.deepStrictEqual(S.problemChips(f).map((c) => [c.id, c.level, c.label]), [['telemetry', 'amber', 'Telem: no data yet']]);
});

test('problemChips: a stale live timing feed says how stale', () => {
	const f = okFeeds();
	f.timing.state = 'wait';
	f.timing.kind = 'stale';
	f.timing.ageS = 45;
	assert.deepStrictEqual(S.problemChips(f), [{ id: 'timing', level: 'amber', label: 'Timing: stale 45s', source: 'timing' }]);
});

test('problemChips: no live session is a chip only when a session is expected', () => {
	const f = okFeeds();
	f.timing.state = 'wait';
	f.timing.kind = 'nosession';
	f.timing.expected = false;
	assert.deepStrictEqual(S.problemChips(f), []);
	f.timing.expected = true;
	assert.deepStrictEqual(S.problemChips(f), [{ id: 'timing', level: 'amber', label: 'Timing: no session', source: 'timing' }]);
});

test('problemChips: live timing that cannot be reached is red; connecting is amber', () => {
	const f = okFeeds();
	f.timing.state = 'bad';
	assert.deepStrictEqual(S.problemChips(f).map((c) => [c.level, c.label]), [['red', 'Timing: no connection']]);
	f.timing.state = 'wait';
	assert.deepStrictEqual(S.problemChips(f).map((c) => [c.level, c.label]), [['amber', 'Timing: connecting']]);
});

test('problemChips: live timing rejecting our laps is red even with data arriving', () => {
	const f = okFeeds();
	f.timing.rejected = true;
	assert.deepStrictEqual(S.problemChips(f), [{ id: 'timing-rejected', level: 'red', label: 'Timing: laps rejected', source: 'timing' }]);
});

test('problemChips: live timing that is off or not set up gives no chip', () => {
	const f = okFeeds();
	f.timing.state = 'bad';
	f.timing.on = false;
	assert.deepStrictEqual(S.problemChips(f), []);
	f.timing = { set: false };
	assert.deepStrictEqual(S.problemChips(f), []);
});

test('problemChips: laps held waiting for official lap 1 is amber, whatever the feed state', () => {
	const f = okFeeds();
	f.telemetry.held = 3;
	assert.deepStrictEqual(S.problemChips(f), [{ id: 'held', level: 'amber', label: 'Waiting for official lap 1 (3 held)', source: 'telemetry' }]);
	f.telemetry.held = 0;
	assert.deepStrictEqual(S.problemChips(f), []);
});

test('clockText: a time on a later day than the reference carries +1', () => {
	const now = Date.UTC(2026, 11, 5, 22, 0, 0);   // 16:00 CST on the 5th
	const later = Date.UTC(2026, 11, 6, 7, 5, 0);  // 01:05 CST on the 6th
	assert.strictEqual(S.clockText(later, 'America/Chicago', now).text, '01:05 CST +1');
	assert.strictEqual(S.clockText(now + 3600000, 'America/Chicago', now).text, '17:00 CST');
	assert.strictEqual(S.clockText(later, 'America/Chicago').text, '01:05 CST');
});

test('driverView: absent drive time hides the panel', () => {
	assert.strictEqual(S.driverView(null), null);
	assert.strictEqual(S.driverView(undefined), null);
	assert.strictEqual(S.driverView({ laps: 0 }), null);
});

test('driverView: progress against the max, and the colour', () => {
	const mk = (ms, extra) => Object.assign({ laps: 20, ms: ms, maxMs: 10800000 }, extra || {});
	const ok = S.driverView(mk(56 * 60000 + 33000));
	assert.strictEqual(ok.state, 'ok');
	near(ok.pct, 31.4, 0.1, 'pct');
	assert.strictEqual(S.driverView(mk(2 * 3600000 + 41 * 60000)).state, 'near');
	assert.strictEqual(S.driverView(mk(10800000)).state, 'over');
	assert.strictEqual(S.driverView(mk(3 * 3600000 + 2 * 60000)).pct, 100);
});

test('driverView: a driver change nobody has named is coloured and measured by the worst case, the driver before stayed in', () => {
	const mk = (stayedMs, stayedState) => ({ laps: 3, ms: 600000, maxMs: 10800000, state: 'none', changeAtPit: 120, stayedDriverId: 4, stayedMs, stayedState });
	const over = S.driverView(mk(11000000, 'over'));
	assert.strictEqual(over.state, 'over');
	assert.strictEqual(over.pct, 100);
	const ok = S.driverView(mk(8160000, 'ok'));
	assert.strictEqual(ok.state, 'ok');
	assert.strictEqual(Math.round(ok.pct), 76);
	assert.strictEqual(S.driverView(mk(10000000, 'near')).state, 'near');
	assert.strictEqual(S.driverView({ laps: 3, ms: 600000, maxMs: 10800000, state: 'none', changeAtPit: 120, stayedMs: null, stayedState: null }).pct, null);
});

test('driverView: the engine own state wins when it gives one; no max means no bar', () => {
	assert.strictEqual(S.driverView({ laps: 5, ms: 1000, maxMs: 10800000, state: 'near' }).state, 'near');
	const free = S.driverView({ laps: 5, ms: 1000, maxMs: 0 });
	assert.strictEqual(free.pct, null);
	assert.strictEqual(free.state, 'ok');
});

// ── The pit window as a clock range ─────────────────────────────────────────

test('windowClock: the window laps as a clock range in the track zone, from the same lap clock as the by time', () => {
	const now = Date.UTC(2026, 11, 5, 20, 0, 0);   // 14:00 CST
	const est = S.stopTime(stopIn({ nowMs: now, lastCrossingMs: now - 20000 }));
	const w = S.windowClock(est, 'America/Chicago', now);
	assert.strictEqual(w.from, S.clockText(est.earliestAt, 'America/Chicago', now).clock);
	assert.strictEqual(w.to, S.clockText(est.latestAt, 'America/Chicago', now).clock);
	assert.strictEqual(w.opensMs, est.earliestMs);
	assert.strictEqual(w.closesMs, est.latestMs);
	assert.strictEqual(w.open, false);
	assert.strictEqual(w.text, w.from + '–' + w.to + ' CST');
});

test('windowClock: an open window starts now', () => {
	const now = Date.UTC(2026, 11, 5, 20, 0, 0);
	const est = S.stopTime(stopIn({ nowMs: now, lastCrossingMs: now - 20000, windows: [{ stop: 1, earliest: 20, latest: 24 }] }));
	assert.strictEqual(est.status, 'window');
	const w = S.windowClock(est, 'America/Chicago', now);
	assert.strictEqual(w.open, true);
	assert.strictEqual(w.from, '14:00');
});

test('windowClock: across midnight the later end carries +1', () => {
	const now = Date.UTC(2026, 11, 6, 5, 50, 0);   // 23:50 CST on the 5th
	const est = S.stopTime(stopIn({ nowMs: now, lastCrossingMs: now - 20000 }));
	const w = S.windowClock(est, 'America/Chicago', now);
	assert.strictEqual(w.from, '00:06');
	assert.ok(w.text.endsWith('CST +1'), w.text);
	assert.strictEqual(w.text, '00:06–00:13 CST +1');
});

test('windowClock: under caution the range uses the caution laps, later than green', () => {
	const now = Date.UTC(2026, 11, 5, 20, 0, 0);
	const green = S.stopTime(stopIn({ nowMs: now, lastCrossingMs: now - 20000 }));
	const caution = S.stopTime(stopIn({ nowMs: now, lastCrossingMs: now - 20000, liveFlag: { live: true, stale: false, flag: 'Yellow' } }));
	const g = S.windowClock(green, 'America/Chicago', now);
	const c = S.windowClock(caution, 'America/Chicago', now);
	assert.strictEqual(c.caution, true);
	assert.ok(c.closesMs > g.closesMs && c.opensMs > g.opensMs);
	assert.strictEqual(c.closesMs, caution.latestMs);
});

test('windowClock: one countdown, to the opening before the window opens and to the close after', () => {
	const now = Date.UTC(2026, 11, 5, 20, 0, 0);
	const wait = S.windowClock(S.stopTime(stopIn({ nowMs: now, lastCrossingMs: now - 20000 })), 'America/Chicago', now);
	assert.deepStrictEqual(wait.countdown, { kind: 'opens', ms: wait.opensMs });
	const open = S.windowClock(S.stopTime(stopIn({ nowMs: now, lastCrossingMs: now - 20000, windows: [{ stop: 1, earliest: 20, latest: 24 }] })), 'America/Chicago', now);
	assert.deepStrictEqual(open.countdown, { kind: 'closes', ms: open.closesMs });
});

test('windowClock: nothing for a finish, a stop now or no estimate', () => {
	assert.strictEqual(S.windowClock(null, 'America/Chicago', 0), null);
	assert.strictEqual(S.windowClock({ status: 'finish' }, 'America/Chicago', 0), null);
	assert.strictEqual(S.windowClock({ status: 'none' }, 'America/Chicago', 0), null);
});

test('problemChips: a note from the server about our laps is an amber chip', () => {
	const f = okFeeds();
	f.timing.note = 'Lap 12 is missing from official timing';
	assert.deepStrictEqual(S.problemChips(f), [{ id: 'timing-note', level: 'amber', label: 'Timing: Lap 12 is missing from official timing', source: 'timing' }]);
	f.timing.note = 'x'.repeat(80);
	assert.ok(S.problemChips(f)[0].label.length <= 50);
});

console.log(`${passed} strategy engine tests passed` + (process.exitCode ? ' (some failed, see above)' : ''));
