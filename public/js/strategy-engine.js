/*
 * strategy-engine.js — every calculated number on the strategy sheet.
 *
 * This is the spreadsheet's grey "calculated, don't touch" columns, written
 * as plain functions. It takes the plan (the inputs at the top of the
 * sheet) and the lap rows (what was typed during the race) and returns new
 * rows with every derived column filled in. Nothing here touches the page
 * or the server, which means:
 *
 *   - every viewer computes identical numbers from identical inputs
 *   - it works offline (the browser has everything it needs)
 *   - it can be tested on its own: `node tests/strategy-engine.test.js`
 *
 * Units: fuel in litres, time in milliseconds, distance in km. The page
 * converts for display.
 *
 * docs/strategy-formulas.md maps each spreadsheet column to the formula here
 * and notes where this deliberately differs from the sheet.
 */
(function (root, factory) {
	if (typeof module === 'object' && module.exports) {
		module.exports = factory();
	} else {
		root.RWStrategy = factory();
	}
})(typeof self !== 'undefined' ? self : this, function () {
	'use strict';

	function num(v) {
		if (v === null || v === undefined || v === '') {
			return null;
		}
		var n = Number(v);
		return isFinite(n) ? n : null;
	}

	/**
	 * Normalise a plan from the server into numbers with defaults filled in.
	 * Blank rates fall back the way the spreadsheet's driver table does:
	 * yellow → green, pace → yellow, fuel save → green.
	 */
	function normalisePlan(p) {
		var capacity = num(p.tank_capacity_l) || 0;
		var green = num(p.fuel_per_lap_l) || 0;
		var cautionExplicit = num(p.fuel_per_lap_caution_l);
		var paceExplicit = num(p.fuel_per_lap_pace_l);
		var saveExplicit = num(p.fuel_per_lap_save_l);
		var caution = cautionExplicit !== null ? cautionExplicit : green;
		var fill = num(p.full_fill_seconds);
		var jugFill = num(p.jug_fill_l);
		var jugFillSource = 'plan';
		if (jugFill === null || jugFill <= 0) {
			jugFill = num(p.measured_jug_fill_l);
			jugFillSource = 'measured';
		}
		if (jugFill === null || jugFill <= 0) {
			jugFill = 22;   // the sheet's jugs2End constant
			jugFillSource = 'default';
		}
		var stops = {};
		(p.fuel_stops || []).forEach(function (st) {
			if (num(st.litres) !== null) {
				stops[st.stop_no] = num(st.litres);
			}
		});
		return {
			raceMs: num(p.race_length_ms) || 0,
			trackKm: num(p.track_length_km),
			capacity: capacity,
			reserve: num(p.reserve_l) || 0,
			startFuel: num(p.start_fuel_l) !== null ? num(p.start_fuel_l) : capacity,
			mode: p.mode || 'race',
			// Tires at the start: { set_id, tires: { FL: partId, ... } }
			startTires: p.start_tires && p.start_tires.tires ? p.start_tires : null,
			green: green,
			caution: caution,
			cautionExplicit: cautionExplicit,
			paceExplicit: paceExplicit,
			saveExplicit: saveExplicit,
			driverRates: p.driver_rates || {},
			targetMs: num(p.target_lap_ms) || 0,
			refuelRate: fill && fill > 0 ? capacity / fill : null,   // litres per second
			requiredStops: num(p.required_stops) || 0,
			minStopMs: num(p.min_stop_ms),
			pitLaneMs: num(p.pit_lane_ms),
			// Time a stop costs over a green lap: pit lane plus the stop itself
			// (the longer of the minimum stop time and a full fill).
			stopCostMs: (num(p.pit_lane_ms) || 0) + Math.max(num(p.min_stop_ms) || 0, fill && fill > 0 ? fill * 1000 : 0),
			minDriveMs: num(p.min_drive_ms),
			maxStintMs: num(p.max_stint_ms),
			// Longest a driver may stay in the car (blank = no limit), and how
			// long before it the driver time turns amber.
			maxDriveMs: num(p.max_drive_ms),
			driveWarnMs: num(p.drive_warn_ms) !== null ? num(p.drive_warn_ms) : DRIVE_WARN_MS,
			fueling: p.fueling === 'jugs' ? 'jugs' : 'rig',
			// Colour bands for fuel left and laps to reserve (plan settings).
			thresholds: {
				fuelWarn: num(p.fuel_warn_l) !== null ? num(p.fuel_warn_l) : 20,
				fuelDanger: num(p.fuel_danger_l) !== null ? num(p.fuel_danger_l) : 10,
				lapsWarn: num(p.laps_warn) !== null ? num(p.laps_warn) : 10,
				lapsDanger: num(p.laps_danger) !== null ? num(p.laps_danger) : 5
			},
			cautionLapFactor: num(p.caution_lap_factor) > 0 ? num(p.caution_lap_factor) : CAUTION_LAP_FACTOR,
			cautionFuelFactor: num(p.caution_fuel_factor) > 0 ? num(p.caution_fuel_factor) : CAUTION_FUEL_FACTOR,
			cautionLaps: num(p.caution_laps) > 0 ? Math.round(num(p.caution_laps)) : CAUTION_LAPS_ASSUMED,
			jugFill: jugFill,
			jugFillSource: jugFillSource,
			jugStops: stops
		};
	}

	/**
	 * Litres per lap for one lap: the driver's own rates if they have them
	 * (the sheet's "Lance" / "LanceY" / "LanceFS" rows), else the plan's.
	 * burn   = what this lap used (depends on the flag and fuel-save mode)
	 * racing = what a racing lap would use now, for "laps to reserve"
	 */
	function ratesFor(lap, p) {
		var d = p.driverRates[lap.driver_person_id] || {};
		var green = num(d.green_l) !== null ? num(d.green_l) : p.green;
		var caution = num(d.caution_l) !== null ? num(d.caution_l) : (p.cautionExplicit !== null ? p.cautionExplicit : green);
		var save = num(d.save_l) !== null ? num(d.save_l) : (p.saveExplicit !== null ? p.saveExplicit : green);
		var pace = p.paceExplicit !== null ? p.paceExplicit : caution;
		var racing = Number(lap.fuel_save) ? save : green;
		var burn;
		switch (lap.flag || 'G') {
			case 'P': burn = pace; break;
			case 'Y':
			case 'R':   // red flag: crawl to the stop, then engine off
			case 'B':   // black flag to every car: slow to the pits
				burn = caution; break;
			case 'GY':
			case 'YG': burn = (racing + caution) / 2; break;
			default: burn = racing;
		}
		return { burn: burn, racing: racing };
	}

	/**
	 * The "before the race" numbers from the top of the sheet:
	 * laps per tank, time per tank, estimated total laps/fuel/distance, stops.
	 */
	function planSummary(plan) {
		var p = normalisePlan(plan);
		var usable = Math.max(p.capacity - p.reserve, 0);
		var lapsPerTank = p.green > 0 ? usable / p.green : null;
		var totalLaps = p.targetMs > 0 ? p.raceMs / p.targetMs : null;
		var totalFuel = totalLaps !== null ? totalLaps * p.green : null;
		var startUsable = Math.max(p.startFuel - p.reserve, 0);
		// Fuel still needed after the starting tank runs down to reserve,
		// in tanks. 0.8 means "most of one more tank" → one stop.
		var extraTanks = totalFuel !== null && usable > 0 ? Math.max(totalFuel - startUsable, 0) / usable : null;
		var fuelStops = extraTanks !== null ? Math.ceil(extraTanks - 1e-9) : null;
		return {
			usable: usable,
			lapsPerTank: lapsPerTank,
			timePerTankMs: lapsPerTank !== null ? lapsPerTank * p.targetMs : null,
			totalLaps: totalLaps,
			totalFuel: totalFuel,
			totalKm: totalLaps !== null && p.trackKm ? totalLaps * p.trackKm : null,
			refuelRate: p.refuelRate,
			extraTanks: extraTanks,
			fuelStops: fuelStops,
			plannedStops: fuelStops !== null ? Math.max(fuelStops, p.requiredStops) : p.requiredStops,
			// Time to fill an empty-to-full tank isn't the stop time: the rules'
			// minimum stop time is, if it's longer.
			fullFillMs: p.refuelRate ? (p.capacity / p.refuelRate) * 1000 : null
		};
	}

	/**
	 * Run the lap log. Returns { rows, summary }: each row is the input lap
	 * plus calculated fields; summary is the state after the last lap.
	 */
	// The dash reads whole litres, so one lap is +-30%. The recent rate is
	// this reading against an earlier one in the dash count (the stint, or since
	// a restart or an after-fill pit row), 2 to 5 laps back and as near 3 as
	// there is (the farther on a tie). Earlier readings above this one are
	// skipped. Returns null when none qualifies.
	function recentDashRate(readings, n, used) {
		var best = null;
		readings.forEach(function (r) {
			var back = n - r.n;
			if (back < 2 || back > 5 || r.used > used) { return; }
			if (best === null || Math.abs(back - 3) < Math.abs(best.back - 3) || (Math.abs(back - 3) === Math.abs(best.back - 3) && back > best.back)) {
				best = { back: back, r: r };
			}
		});
		return best === null ? null : { rate: (used - best.r.used) / best.back, laps: best.back, fromLabel: best.r.row.label };
	}

	function compute(plan, laps) {
		var p = normalisePlan(plan);
		var rows = [];

		var fuel = p.startFuel;          // estimated litres in the tank at the end of the latest lap
		var stintStartFuel = p.startFuel;
		var usedThisStint = 0;
		var sinceStop = 0;
		var afterFillShare = 0;      // the share of the last pit lap driven after its fill
		var raceLap = 0;
		var paceLap = 0;
		var elapsed = 0;                 // race time from the green flag (pace laps excluded)
		var greenSum = 0;
		var greenCount = 0;
		var bestMs = null;
		// Tires on the car now, and laps run on them since they went on.
		var tires = p.startTires ? Object.assign({}, p.startTires.tires) : {};
		var tireSetId = p.startTires ? p.startTires.set_id || null : null;
		var lapsOnTires = 0;
		var stintMs = 0;
		var stintDriver = null;
		var stops = 0;
		var prevPit = false;
		var dashReadings = [];           // this stint's dash readings: {n, used, row}
		var dashRate = null;             // measured litres/lap from the latest dash reading
		var measuredRate = null;         // litres/lap of the last stint, from fuel measured at a stop
		var dashHigh = null;             // the highest dash reading since the last stop or restart: {row, litres}
		var dashBase = 0;                // sinceStop where the dash count last started
		var lastRates = ratesFor({ flag: 'G' }, p);

		var ordered = laps.filter(function (l) { return !l.deleted_at && !l.deleted; })
			.slice().sort(function (a, b) { return (a.seq || 0) - (b.seq || 0); });

		ordered.forEach(function (lap, index) {
			var flag = lap.flag || 'G';
			var isPace = flag === 'P';
			var isPit = !!Number(lap.is_pit);
			var lapMs = num(lap.lap_ms);
			var inCar = num(lap.fuel_in_car_l);
			var rates = ratesFor(lap, p);
			lastRates = rates;
			var excluded = !!Number(lap.excluded);
			var row = Object.assign({}, lap);
			row.fuelSource = null;
			// A stop whose time in the lap is known: the lap's burn is split at
			// it, the part driven before the stop from the old fuel, the part
			// after the fill from the new, so fuel left is the fuel as the car
			// crosses the line. With no stop time, the whole lap is before the fill.
			var split = pitSplit(lap);
			var beforeShare = split && split.beforeMs + split.afterMs > 0 ? split.beforeMs / (split.beforeMs + split.afterMs) : 1;

			// Fuel typed into "Fuel in car" is the fuel left at the end of this
			// row (the sheet's F = M). On a pit lap it's handled with the stop below.
			if (inCar !== null && !isPit) {
				fuel = inCar;
				stintStartFuel = inCar;
				usedThisStint = 0;
				row.fuelSource = 'reading';
			} else {
				fuel -= rates.burn * beforeShare;
				usedThisStint += rates.burn * beforeShare;
			}

			// Dash reading: litres the car says it has used since the last fill.
			// It's a measurement, so it replaces the per-lap estimate: fuel left
			// becomes (fuel at the fill − dash), and every later lap counts down
			// from there. On a pit lap it's read on the in-lap, before the fill.
			// A "fuel in car" reading on the same lap is more direct and wins.
			var dashUsed = num(lap.dash_fuel_used_l);
			row.usedDash = dashUsed;
			// The dash only counts up between fills. A pit row's reading lower than
			// the stint's was read after the fill (the car crosses the line after
			// the stop), so it starts the new stint: handled after the stop below.
			// A drop of more than DASH_DROP_L on any other row is a stop nobody
			// ticked: the count restarts from it. Smaller drops are rounding or a
			// typo and stay as data without lowering the stint's high.
			var afterFill = null;
			var restart = false;
			if (dashUsed !== null && dashReadingIsAfterFill(isPit, dashUsed, dashHigh ? dashHigh.litres : null)) {
				afterFill = dashUsed;
				row.dashAfterFill = true;
				dashUsed = null;
			} else if (dashUsed !== null && !isPit && dashHigh !== null && dashUsed < dashHigh.litres - DASH_DROP_L) {
				row.dashRestart = { label: dashHigh.row.label, litres: dashHigh.litres };
				restart = true;
				stintStartFuel = p.capacity;
				dashBase = sinceStop;
				dashReadings = [];
				dashHigh = { row: row, litres: dashUsed };
			} else if (dashUsed !== null && (dashHigh === null || dashUsed >= dashHigh.litres)) {
				dashHigh = { row: row, litres: dashUsed };
			}
			var estUsed = usedThisStint;    // what the rates alone said
			var dashLeft = null;
			if (dashUsed !== null && !(inCar !== null && !isPit)) {
				dashLeft = stintStartFuel - dashUsed;
				fuel = dashLeft;
				usedThisStint = dashUsed;
				dashRate = dashUsed / (sinceStop - dashBase + 1);
				row.dashRate = dashRate;
				row.dashLaps = sinceStop - dashBase + 1;
				row.dashRecent = recentDashRate(dashReadings, row.dashLaps, dashUsed);
				dashReadings.push({ n: row.dashLaps, used: dashUsed, row: row });
				if (!isPit) {
					row.fuelSource = 'dash';
				}
			}

			if (isPace) {
				paceLap += 1;
				row.label = 'P' + paceLap;
			} else {
				raceLap += 1;
				row.label = String(raceLap);
				if (lapMs !== null) {
					elapsed += lapMs;
					// Gap to the best lap before this one; a new best is flagged.
					// Laps with "Include" off never set the best.
					row.deltaBestMs = bestMs !== null ? lapMs - bestMs : null;
					if (!excluded && (bestMs === null || lapMs < bestMs)) {
						bestMs = lapMs;
						row.isBest = true;
					}
				}
			}
			row.bestSoFarMs = bestMs;

			// Tires this lap ran on. Tires fitted at a stop run from the next lap.
			lapsOnTires += 1;
			row.tires = Object.assign({}, tires);
			row.tireSetId = tireSetId;
			row.lapsOnTires = lapsOnTires;
			var stop = lap.stop_data || null;
			if (isPit && stop && stop.tires) {
				tires = Object.assign({}, tires, stop.tires);
				tireSetId = stop.tire_set_id || null;
				lapsOnTires = 0;
				row.tireChange = true;
			}

			// Average green lap leaves out pit (in) laps and out laps, which
			// would drag the average and every "laps left" figure off.
			if (flag === 'G' && !isPit && !prevPit && lapMs !== null && !excluded) {
				greenSum += lapMs;
				greenCount += 1;
			}

			// Stint time, as in the sheet: resets at every pit stop (the pit lap
			// itself counts for nobody), and also if the driver changes without one.
			var driver = lap.driver_person_id || null;
			if (isPit) {
				stintMs = 0;
			} else if (driver !== stintDriver && index > 0 && !prevPit) {
				stintMs = lapMs || 0;
			} else if (!isPace) {
				stintMs += lapMs || 0;
			}
			stintDriver = driver;

			var fuelBeforeStop = fuel;
			var usedBeforeStop = usedThisStint;
			var added = null;
			var measured = null;     // litres measured going in (typed or weighed), uncapped
			if (isPit) {
				stops += 1;
				row.stopNo = stops;
				// Laps since the last fill: the part of the last pit lap after it, the laps between, this lap up to the stop.
				var lapsInStint = afterFillShare + sinceStop + beforeShare;
				var addedL = num(lap.fuel_added_l);
				var plugged = num(lap.seconds_plugged);
				var jugs = p.jugStops[stops];
				var fullTank = !!Number(lap.full_tank);
				// "Full tank" ticked: the car leaves with the usable capacity, full
				// stop. Litres added (typed or weighed) are kept for information
				// and to measure the stint's real L/lap below.
				// Otherwise the most direct measurement wins: fuel in the car,
				// then remaining + litres typed in, then the jugs weighed for this
				// stop, then seconds plugged in, and only then "assume it was filled up".
				if (fullTank) {
					fuel = p.capacity;
					measured = addedL !== null ? addedL : (jugs !== undefined ? jugs : null);
					row.fuelSource = 'full';
				} else if (inCar !== null) {
					fuel = inCar;
					row.fuelSource = 'reading';
				} else if (addedL !== null) {
					measured = addedL;
					fuel = Math.min(p.capacity, fuel + addedL);
					row.fuelSource = 'typed';
				} else if (jugs !== undefined) {
					measured = jugs;
					fuel = Math.min(p.capacity, fuel + jugs);
					row.fuelSource = 'jugs';
				} else if (plugged !== null && p.refuelRate) {
					fuel = Math.min(p.capacity, fuel + plugged * p.refuelRate);
					row.fuelSource = 'plugged';
				} else {
					fuel = p.capacity;
					row.fuelSource = 'assumed';
				}
				added = fuel - fuelBeforeStop;
				if (measured !== null) {
					// The measured litres are the truth. If more went in than the
					// estimate said there was room for, the car used more than the
					// per-lap rate assumed: that gap is worth knowing.
					added = measured;
					row.fuelOver = Math.max(measured - (p.capacity - fuelBeforeStop), 0);
					// Filling up replaces exactly what the stint used, so the
					// stint's real consumption is the measured litres per lap (the
					// spreadsheet's reason for weighing jugs). Only meaningful when
					// the last fill was a full one.
					if (stintStartFuel >= p.capacity - 0.5 && lapsInStint > 0) {
						row.measuredRate = measured / lapsInStint;
						measuredRate = row.measuredRate;
					}
				}
				stintStartFuel = fuel;
				usedThisStint = 0;
				sinceStop = 0;
				dashBase = 0;
				dashReadings = [];
				dashHigh = null;
				afterFillShare = 1 - beforeShare;
				if (afterFill !== null) {
					// The reading at the line that ended the stop is the new stint's first lap.
					dashHigh = { row: row, litres: afterFill };
					dashBase = -1;
					usedThisStint = afterFill;
					fuel = stintStartFuel - afterFill;
					dashRate = afterFill;
					row.dashRate = dashRate;
					row.dashLaps = 1;
					dashReadings.push({ n: 1, used: afterFill, row: row });
				} else {
					// A typed "fuel in car" is the fuel at the line already (F = M).
					if (row.fuelSource !== 'reading') {
						fuel -= rates.burn * afterFillShare;
						usedThisStint = rates.burn * afterFillShare;
					}
				}
			} else {
				sinceStop += 1;
			}

			var avgGreen = greenCount > 0 ? greenSum / greenCount : (p.targetMs || null);
			var avgLap = raceLap > 0 && elapsed > 0 ? elapsed / raceLap : avgGreen;
			var timeLeft = p.raceMs - elapsed;
			var running = timeLeft > 0;
			// Max laps (sheet MaxL2Go): time left at green pace.
			var lapsLeftGreen = avgGreen ? (running ? timeLeft / avgGreen : 0) : null;
			// Laps to go (sheet Lap2Go): time left at the average lap, plus the
			// lap in progress when the clock runs out, which still has to be run.
			var lapsLeftAvg = avgLap ? (running ? timeLeft / avgLap + 1 : 0) : lapsLeftGreen;
			var lapsToReserve = rates.racing > 0 ? (fuel - p.reserve) / rates.racing : null;
			// Fuel for the rest of the race (sheet FuelLiters2End): max laps plus one, at the plan rate.
			var fuelToEnd = lapsLeftGreen !== null ? (running ? (lapsLeftGreen + 1) * p.green : 0) : null;

			row.flag = flag;
			row.isPace = isPace;
			row.isPit = isPit;
			row.fuelSave = !!Number(lap.fuel_save);
			row.burn = rates.burn;
			row.raceLap = raceLap;
			row.sinceStop = sinceStop;
			row.fuelLeft = fuel;
			row.fuelBeforeStop = isPit ? fuelBeforeStop : null;
			row.fuelAdded = added;
			row.usedThisStint = usedThisStint;
			// "Used est" column: the rate estimate for the stint so far (on a pit
			// lap, the stint's total before the fill). On a dash row it's the
			// estimate the dash replaced, so the two sit side by side.
			row.usedEst = isPit ? (dashUsed !== null ? estUsed : usedBeforeStop) : estUsed;
			row.dashDelta = dashUsed !== null ? dashUsed - estUsed : null;
			row.lapsToReserve = lapsToReserve;
			row.timeToReserveMs = lapsToReserve !== null && avgGreen ? lapsToReserve * avgGreen : null;
			row.secsToFull = p.refuelRate ? Math.max(p.capacity - fuel, 0) / p.refuelRate : null;
			row.jugsToFull = p.jugFill ? Math.max(p.capacity - fuel, 0) / p.jugFill : null;
			row.jugsToEnd = p.jugFill && lapsLeftAvg !== null ? lapsLeftAvg * p.green / p.jugFill : null;
			row.dashLeft = dashLeft;
			row.dashLapsLeft = dashLeft !== null && rates.racing > 0 ? (dashLeft - p.reserve) / rates.racing : null;
			row.avgGreenMs = greenCount > 0 ? greenSum / greenCount : null;
			row.avgLapMs = raceLap > 0 && elapsed > 0 ? elapsed / raceLap : null;
			row.elapsedMs = elapsed;
			row.timeLeftMs = timeLeft;
			row.lapsLeftGreen = lapsLeftGreen;
			row.lapsLeftAvg = lapsLeftAvg;
			row.fuelToEnd = fuelToEnd;
			// Fractional tanks still needed after this one, and the whole stops that means.
			// Stops still to make: the same sum as the progress bar's windows
			// (current burn rate, finish lap net of the time the stops cost),
			// so the column, the read-out and the bar always agree.
			row.tanksLeft = tanksNeeded(p, raceLap, fuel, rates.racing,
				raceLap + finishLaps(p, raceLap, fuel, rates.racing, timeLeft, avgGreen));
			row.stopsLeft = row.tanksLeft !== null ? Math.ceil(row.tanksLeft - 1e-9) : null;
			row.excluded = excluded;
			row.stintMs = stintMs;
			row.stintState = stintState(stintMs, p);
			row.lowFuel = lapsToReserve !== null && lapsToReserve < 2;
			rows.push(row);
			prevPit = isPit;
		});

		var last = rows.length ? rows[rows.length - 1] : null;
		var pre = planSummary(plan);
		var summary = {
			plan: pre,
			mode: p.mode,
			tires: tires,
			tireSetId: tireSetId,
			lapsOnTires: lapsOnTires,
			fueling: p.fueling,
			jugFill: p.jugFill,
			jugFillSource: p.jugFillSource,
			lap: raceLap,
			paceLaps: paceLap,
			stops: stops,
			requiredStopsLeft: Math.max(p.requiredStops - stops, 0),
			elapsedMs: elapsed,
			timeLeftMs: p.raceMs - elapsed,
			fuelLeft: fuel,
			lapsToReserve: last ? last.lapsToReserve : (lastRates.racing > 0 ? (fuel - p.reserve) / lastRates.racing : null),
			pitByLap: null,
			avgGreenMs: greenCount > 0 ? greenSum / greenCount : null,
			bestMs: bestMs,
			lastMs: last ? num(last.lap_ms) : null,
			lapsLeftGreen: last ? last.lapsLeftGreen : (p.targetMs ? p.raceMs / p.targetMs : null),
			lapsLeftAvg: last ? last.lapsLeftAvg : (p.targetMs ? p.raceMs / p.targetMs + 1 : null),
			stopsLeft: last ? last.stopsLeft : pre.fuelStops,
			tanksLeft: last ? last.tanksLeft : pre.extraTanks,
			stintMs: last ? last.stintMs : 0,
			stintState: last ? last.stintState : 'none',
			minDriveLeftMs: p.minDriveMs !== null ? Math.max(p.minDriveMs - (last ? last.stintMs : 0), 0) : null,
			stintStartFuel: stintStartFuel,
			dashRate: dashRate,
			measuredRate: measuredRate,
			jugsToFull: p.jugFill ? Math.max(p.capacity - fuel, 0) / p.jugFill : null,
			jugsToEnd: last ? last.jugsToEnd : null,
			fuelToAddToFinish: null,
			secondsToAddToFinish: null,
			jugsToFinish: null,
			canFinishOnNextFill: null,
			windowOpensLap: null
		};
		if (summary.lapsToReserve !== null) {
			summary.pitByLap = raceLap + Math.floor(Math.max(summary.lapsToReserve, 0));
		}
		// The final-stint numbers (sheet FuelLiters2End / FuelS2End):
		// "stop now and add X litres to finish".
		if (last && last.fuelToEnd !== null) {
			// Once the race clock has run out there's nothing left to fuel for.
			var need = last.timeLeftMs > 0 ? last.fuelToEnd + p.reserve - fuel : 0;
			summary.fuelToAddToFinish = Math.max(need, 0);
			summary.canFinishOnNextFill = need <= Math.max(p.capacity - fuel, 0) + 1e-9;
			summary.secondsToAddToFinish = p.refuelRate ? summary.fuelToAddToFinish / p.refuelRate : null;
			summary.jugsToFinish = p.jugFill ? summary.fuelToAddToFinish / p.jugFill : null;
			// Pit window for the last stop. At a steady pace the fuel needed
			// to finish doesn't change lap to lap (laps left and fuel left both
			// drop by one lap's worth), while the room in the tank grows. The
			// window opens on the first lap where the room covers the need.
			if (summary.stopsLeft === 1 && p.green > 0) {
				var lapsUntilRoom = (need - (p.capacity - fuel)) / p.green;
				summary.windowOpensLap = raceLap + Math.max(0, Math.ceil(lapsUntilRoom - 1e-9));
			}
		}
		// Where the race ends and where the stops have to go, at the current
		// burn rate (the latest lap's driver and mode).
		var avgG = summary.avgGreenMs || p.targetMs;
		summary.thresholds = p.thresholds;
		summary.burnRate = lastRates.racing;
		summary.lapsToFinish = finishLaps(p, raceLap, fuel, lastRates.racing, summary.timeLeftMs, avgG);
		summary.finishLap = raceLap + summary.lapsToFinish;
		summary.pitLaps = rows.filter(function (r) { return r.isPit; }).map(function (r) { return r.raceLap; });
		summary.windows = stopWindows(p, raceLap, fuel, lastRates.racing, summary.finishLap, stops);
		summary.runs = runsOf(rows, p);
		summary.drive = driveNow(rows, summary, p);
		return { rows: rows, summary: summary };
	}

	/** Driver time turns amber this long before the max, unless the plan says otherwise. */
	var DRIVE_WARN_MS = 30 * 60000;

	/**
	 * Unbroken time in the car, per driver: each stretch runs from the lap a
	 * driver got in to the lap they got out. Unlike the stint, a fuel stop
	 * where the same driver stays in doesn't end it, and the time in the pits
	 * counts. ms is time in the car, pace laps included (the max drive time
	 * rule); raceMs leaves them out (the stats' drive time, race time only).
	 * rows lists the indexes of the rows it covers.
	 *
	 * A pit row holds the driver getting in (each row is the car as it
	 * crosses the line). With the stop's time known (pitSplit) the lap is
	 * split: up to the stop for the driver before, the stop and the rest for
	 * the one getting in, whose lap it is. Without it, the whole lap is the
	 * driver getting in's.
	 *
	 * A pit row with no driver is a change nobody has named yet: it and the
	 * rows after it with no driver, or with a copy of the driver before
	 * (driver_carried not 0), go to the next driver the crew names. Until
	 * then they are a stretch of their own with driverId null and
	 * changeAtPit, the pit row's lap.
	 *
	 * Other rows with no driver are the driver before's (the first driver's,
	 * at the start); blankLaps counts such rows at the end. Takes compute()
	 * rows; predicted rows are left out. A row with no lap time (a timing
	 * dropout) counts at fallbackMs, the average lap: estimatedLaps counts those.
	 */
	function driveStretches(rows, fallbackMs) {
		var out = [];
		var cur = null;
		var lead = [];             // rows with no driver before the first one named
		var open = null;           // a change at a pit row with no driver: { pitLabel, parts }
		var add = function (st, r, ms, lap) {
			st.ms += ms;
			st.raceMs += r.isPace ? 0 : ms;
			st.laps += lap ? 1 : 0;
			st.estimatedLaps += lap && r.estimated ? 1 : 0;
			st.rows.push(r.index);
			st.firstLabel = st.firstLabel === null ? r.label : st.firstLabel;
			st.lastLabel = r.label;
		};
		var start = function (driverId) {
			cur = { driverId: driverId, ms: 0, raceMs: 0, laps: 0, firstLabel: null, lastLabel: null, blankLaps: 0, estimatedLaps: 0, rows: [] };
			out.push(cur);
			lead.forEach(function (p) { add(cur, p.r, p.ms, true); });
			lead = [];
		};
		// The open change's rows as a stretch of nobody's, at its pit row.
		var closeOpen = function () {
			var pitLabel = open.pitLabel;
			var parts = open.parts;
			open = null;
			start(null);
			parts.forEach(function (p) { add(cur, p.r, p.ms, true); });
			cur.changeAtPit = pitLabel;
		};
		rows.forEach(function (row, index) {
			if (row.predicted) {
				return;
			}
			var ms = num(row.lap_ms);
			var r = { index: index, isPace: row.isPace, label: row.label, estimated: ms === null };
			ms = ms === null ? (fallbackMs || 0) : ms;
			var d = row.driver_person_id || null;
			// A copy of the driver before, after a change nobody has named, names nobody.
			if (open && cur && d === cur.driverId && Number(row.driver_carried) !== 0) {
				d = null;
			}
			var split = row.isPit ? pitSplit(row) : null;
			var mine = split ? split.stoppedMs + split.afterMs : ms;
			if (row.isPit && (!cur || d !== cur.driverId)) {
				if (open && d !== null) {
					// Named at the next stop while the last change is still open: that one stays unnamed.
					closeOpen();
				}
				// A change at this stop: the driver getting out keeps the lap up to it.
				if (cur && split && !open) {
					add(cur, r, split.beforeMs, false);
				}
				if (d === null) {
					open = open || { pitLabel: r.label, parts: [] };
					open.parts.push({ r: r, ms: mine });
					return;
				}
				start(d);
				add(cur, r, mine, true);
				return;
			}
			if (d === null) {
				if (open) {
					open.parts.push({ r: r, ms: ms });
				} else if (cur) {
					add(cur, r, ms, true);
					cur.blankLaps += 1;
				} else {
					lead.push({ r: r, ms: ms });
				}
				return;
			}
			if (open) {
				// The crew named who got in at the open change: theirs from the pit row on.
				var parts = open.parts;
				open = null;
				if (!cur || d !== cur.driverId) {
					start(d);
				}
				parts.forEach(function (p) { add(cur, p.r, p.ms, true); });
			} else if (!cur || d !== cur.driverId) {
				start(d);
			}
			cur.blankLaps = 0;
			add(cur, r, ms, true);
		});
		if (open) {
			closeOpen();
		} else if (lead.length) {
			start(null);
		}
		return out;
	}

	/** Time in the car against the max: 'none' with no max, 'ok', 'near' within the warning, 'over' at or past it. */
	function driveState(ms, p) {
		if (!p.maxDriveMs) {
			return 'none';
		}
		return ms >= p.maxDriveMs ? 'over' : (p.maxDriveMs - ms <= p.driveWarnMs ? 'near' : 'ok');
	}

	/** The lap time to assume where none is known: the average green lap, else the plan's target, else 0. */
	function paceMs(s, p) {
		return Math.round(s.avgGreenMs || p.targetMs || 0);
	}

	/**
	 * The current driver's time, its colour state ('none' with no max or
	 * with changeAtPit, a driver change at that pit row nobody has named;
	 * 'ok', 'near' within the warning, 'over' at or past max) and, with a
	 * max, when to change:
	 * - leftMs, the time to max: by the clock, the deadline is the last
	 *   crossing plus leftMs whatever the pace. afterFlag when that is after
	 *   the flag.
	 * - changeLap, an estimate: the last lap the driver can finish inside max
	 *   at the forecast's pace (average green lap, plus the stop time at the
	 *   latest lap of each window, the driver staying in); changeInMs how long
	 *   after the latest row that lap ends. changeNow when not even the next
	 *   lap fits. Null with no pace yet.
	 * - A stop whose window opens after that lap is overBeforeStop; one whose
	 *   window holds it is inWindowStop.
	 * - With changeAtPit, the worst case: stayedMs, the driver before's time
	 *   had they stayed in (stayedDriverId), and its stayedState.
	 */
	function driveNow(rows, s, p) {
		var all = driveStretches(rows, paceMs(s, p));
		var cur = all.length ? all[all.length - 1] : { driverId: null, ms: 0, laps: 0, firstLabel: null, lastLabel: null, blankLaps: 0, estimatedLaps: 0 };
		var max = p.maxDriveMs;
		var d = {
			driverId: cur.driverId, ms: cur.ms, laps: cur.laps, firstLabel: cur.firstLabel,
			blankLaps: cur.blankLaps, unknown: cur.blankLaps > 0 || cur.driverId === null, estimatedLaps: cur.estimatedLaps,
			changeAtPit: cur.changeAtPit || null, stayedDriverId: null, stayedMs: null, stayedState: null,
			maxMs: max, warnMs: p.driveWarnMs, leftMs: null, afterFlag: false, state: 'none',
			changeLap: null, changeInMs: null, changeNow: false, overBeforeStop: null, inWindowStop: null
		};
		// A change at a stop nobody has named yet: whose time it is isn't
		// known. The worst case stays in view: the driver before stayed in.
		if (d.changeAtPit && all.length > 1) {
			var prev = all[all.length - 2];
			d.stayedDriverId = prev.driverId;
			d.stayedMs = prev.ms + cur.ms;
			d.stayedState = driveState(d.stayedMs, p);
		}
		if (!max || d.changeAtPit) {
			return d;
		}
		d.leftMs = Math.max(max - cur.ms, 0);
		d.afterFlag = d.leftMs >= s.timeLeftMs;
		d.state = driveState(cur.ms, p);
		var lapMs = paceMs(s, p);
		if (d.state === 'over' || d.afterFlag || !lapMs) {
			return d;
		}
		var pits = {};
		(s.windows || []).forEach(function (w) { pits[w.latest] = true; });
		var ms = cur.ms;
		var ahead = 0;
		for (var lap = s.lap + 1; lap <= s.finishLap; lap++) {
			var next = lapMs + (pits[lap] ? p.stopCostMs || 0 : 0);
			if (ms + next > max) {
				break;
			}
			ms += next;
			ahead += next;
			d.changeLap = lap;
			d.changeInMs = ahead;
		}
		d.changeNow = d.changeLap === null;
		var by = d.changeNow ? s.lap : d.changeLap;
		(s.windows || []).some(function (w) {
			if (w.earliest > by) {
				d.overBeforeStop = w.stop;
				return true;
			}
			if (w.latest >= by) {
				d.inWindowStop = w.stop;
				return true;
			}
			return false;
		});
		return d;
	}

	/** A dash reading this many litres below the stint's highest, off a pit row, is a stop nobody ticked; less is rounding or a typo. */
	var DASH_DROP_L = 5;

	/**
	 * Whether a pit row's dash reading was taken after the fill. A row is the car
	 * as it crosses the line; when the box is past the line, the pit row's reading
	 * is after the fill and belongs to the new stint. It shows as a reading below
	 * the stint's highest so far; one that continues the rising count is the
	 * in-lap's, before the fill. Nothing to compare with means in-lap.
	 */
	function dashReadingIsAfterFill(isPit, litres, stintHigh) {
		return !!isPit && stintHigh !== null && litres < stintHigh - 0.05;
	}

	/**
	 * A pit row's lap split at the stop, from the stop time telemetry put on
	 * it: {beforeMs (lap start to the car stopping), stoppedMs, afterMs
	 * (driving off to the crossing)}. Null on other rows, or with no stop time
	 * inside the lap (a crew tick on its own).
	 */
	function pitSplit(row) {
		var lapMs = num(row.lap_ms);
		var before = num(row.stop_offset_ms);
		if (!Number(row.is_pit) || lapMs === null || before === null || before < 0 || before > lapMs) {
			return null;
		}
		var stopped = Math.min(Math.max(num(row.stop_ms) || 0, 0), lapMs - before);
		return { beforeMs: before, stoppedMs: stopped, afterMs: lapMs - before - stopped };
	}

	/** A live fuel sample older than this (ms) says nothing about the car now. */
	var LIVE_FUEL_MAX_AGE_MS = 60000;

	/**
	 * The readout's fuel figures from the car's live telemetry, between lap
	 * crossings. `result` is compute()'s output for the same plan; `live` is
	 * the latest sample { utc, used_l, refuels, trusted, lap_refuels } where
	 * lap_refuels is the refuel count at the end of the newest lap row.
	 *
	 * - A refuel newer than the last row (refuels > lap_refuels): the tank is
	 *   what the stop puts in (capacity, or the litres the crew entered for
	 *   that stop added to what the last row had) less what's been used since.
	 * - Same stint: the stint's starting fuel less what's been used since.
	 * Returns null when the sample is stale, untrusted, or there is no row to
	 * build on, so the readout keeps the row figures.
	 */
	function liveFuel(plan, result, live, nowMs) {
		if (!live || !result || !result.rows.some(function (r) { return !r.predicted; })) {
			return null;
		}
		var usedL = num(live.used_l);
		var sampleMs = Date.parse(String(live.utc).replace(' ', 'T') + (/[zZ]|[+-]\d\d:?\d\d$/.test(String(live.utc)) ? '' : 'Z'));
		if (usedL === null || !(Number(live.trusted) === 1) || !isFinite(sampleMs) || nowMs - sampleMs > LIVE_FUEL_MAX_AGE_MS) {
			return null;
		}
		var p = normalisePlan(plan);
		var s = result.summary;
		var refuelSeen = num(live.refuels) !== null && num(live.lap_refuels) !== null && num(live.refuels) > num(live.lap_refuels);
		var fuel;
		if (refuelSeen) {
			var entered = p.jugStops[s.stops + 1];
			fuel = (entered !== undefined ? Math.min(p.capacity, s.fuelLeft + entered) : p.capacity) - usedL;
		} else {
			fuel = s.stintStartFuel - usedL;
		}
		var rate = s.burnRate;
		var out = { fuelLeft: fuel, refuelSeen: refuelSeen, refuelUtc: refuelSeen ? live.utc : null, utc: live.utc };
		out.lapsToReserve = rate > 0 ? (fuel - p.reserve) / rate : null;
		out.pitByLap = out.lapsToReserve !== null ? s.lap + Math.floor(Math.max(out.lapsToReserve, 0)) : null;
		var finishLap = s.lap + finishLaps(p, s.lap, fuel, rate, s.timeLeftMs, s.avgGreenMs || p.targetMs);
		out.windows = stopWindows(p, s.lap, fuel, rate, finishLap, s.stops + (refuelSeen ? 1 : 0));
		var tanks = tanksNeeded(p, s.lap, fuel, rate, finishLap);
		out.stopsLeft = tanks !== null ? Math.ceil(tanks - 1e-9) : null;
		return out;
	}

	/**
	 * Practice runs: the laps from the out-lap to the next in-lap. Run 1
	 * starts with the first lap; each pit lap ends a run and the next lap
	 * starts another. Each run is keyed by the pit lap before it (null for
	 * run 1), which is how its start/end record is stored. Sets row.runNo.
	 */
	function runsOf(rows, p) {
		var runs = [];
		var run = null;
		var fuelAtStart = p.startFuel;
		rows.forEach(function (r, i) {
			if (!run) {
				run = { no: runs.length + 1, afterLapId: i > 0 ? rows[i - 1].id : null, first: i, last: i, laps: 0,
					driverId: r.driver_person_id || null, tires: r.tires, tireSetId: r.tireSetId,
					bestMs: null, greenSum: 0, greenCount: 0, fuelStart: fuelAtStart, firstLabel: r.label };
				runs.push(run);
			}
			r.runNo = run.no;
			run.last = i;
			run.lastLabel = r.label;
			if (!r.isPace) { run.laps += 1; }
			var ms = num(r.lap_ms);
			var outLap = i === run.first && i > 0;
			if (ms !== null && !r.isPace && !r.excluded && !r.isPit && !outLap) {
				if (run.bestMs === null || ms < run.bestMs) { run.bestMs = ms; }
				if (r.flag === 'G') { run.greenSum += ms; run.greenCount += 1; }
			}
			if (r.isPit) {
				run.fuelEnd = r.fuelBeforeStop;
				run.endLapId = r.id;
				fuelAtStart = r.fuelLeft;
				run = null;
			} else {
				run.fuelEnd = r.fuelLeft;
				fuelAtStart = r.fuelLeft;
			}
		});
		runs.forEach(function (x) {
			x.avgGreenMs = x.greenCount ? x.greenSum / x.greenCount : null;
			x.fuelUsed = x.fuelStart !== null && x.fuelEnd !== null && x.fuelEnd !== undefined ? x.fuelStart - x.fuelEnd : null;
			x.open = !x.endLapId;
		});
		return runs;
	}

	/**
	 * Laps still to run before the flag: time left at the average green lap,
	 * less the time the fuel stops still to make will cost. The stop count
	 * depends on the lap count, so settle it in a few passes.
	 */
	function finishLaps(p, lap, fuel, rate, timeLeftMs, avgG) {
		if (!(timeLeftMs > 0) || !avgG) {
			return 0;
		}
		var n = Math.ceil(timeLeftMs / avgG - 1e-9);
		if (!p.stopCostMs) {
			return n;
		}
		for (var i = 0; i < 4; i++) {
			var stops = stopWindows(p, lap, fuel, rate, lap + n).length;
			var next = Math.max(Math.ceil((timeLeftMs - stops * p.stopCostMs) / avgG - 1e-9), 0);
			if (next === n) {
				break;
			}
			n = next;
		}
		return n;
	}

	/**
	 * Full tanks still needed to reach the flag: laps the fuel aboard won't
	 * cover (down to reserve) ÷ laps per tank. 0 when it'll make it; null
	 * when there's no rate or tank to work from.
	 */
	function tanksNeeded(p, lap, fuel, rate, finishLap) {
		var usable = Math.max(p.capacity - p.reserve, 0);
		if (!(rate > 0) || usable <= 0) {
			return null;
		}
		var uncovered = (finishLap - lap) - (fuel - p.reserve) / rate;
		return uncovered > 1e-9 ? uncovered / (usable / rate) : 0;
	}

	/**
	 * Fuel stop windows for the rest of the race.
	 *
	 * latest   (forward from now): run to reserve, then a full tank per stop
	 *          → lap + laps to reserve + (k − 1) × laps per tank
	 * earliest (backward from the flag): every later stint is a full tank
	 *          → finish lap − (stops still to make from this one) × laps per tank
	 *
	 * Stop k can be made anywhere from earliest to latest and still reach the
	 * flag on the fuel stops that are left. no is its number in the race,
	 * after the `done` stops already made.
	 */
	function stopWindows(p, lap, fuel, rate, finishLap, done) {
		var tanks = tanksNeeded(p, lap, fuel, rate, finishLap);
		if (!tanks) {
			return [];
		}
		var perTank = Math.max(p.capacity - p.reserve, 0) / rate;
		var toReserve = (fuel - p.reserve) / rate;
		var stops = Math.ceil(tanks - 1e-9);
		var out = [];
		for (var k = 1; k <= stops; k++) {
			var latest = Math.floor(lap + toReserve + (k - 1) * perTank + 1e-9);
			var earliest = Math.ceil(finishLap - (stops - k + 1) * perTank - 1e-9);
			earliest = Math.max(earliest, lap + 1);
			latest = Math.max(latest, lap + 1);
			if (earliest > latest) {
				earliest = latest;
			}
			out.push({ stop: k, no: (done || 0) + k, earliest: earliest, latest: latest });
		}
		return out;
	}

	/**
	 * The whole race: the laps typed so far, then predicted laps to the flag
	 * at the average green lap, with a stop at the latest lap of each window.
	 * Predicted rows carry predicted: true. The summary is from real laps only.
	 */
	function forecast(plan, laps) {
		var actual = compute(plan, laps);
		var s = actual.summary;
		var p = normalisePlan(plan);
		var real = laps.filter(function (l) { return !l.deleted_at && !l.deleted; })
			.slice().sort(function (a, b) { return (a.seq || 0) - (b.seq || 0); });
		var last = real.length ? real[real.length - 1] : null;
		var avgG = Math.round(s.avgGreenMs || p.targetMs || 0);
		var n = Math.min(s.lapsToFinish, 1000);
		if (!avgG || n <= 0) {
			return actual;
		}
		var pits = {};
		s.windows.forEach(function (w) { pits[w.latest] = true; });
		var maxSeq = real.reduce(function (m, l) { return Math.max(m, l.seq || 0); }, 0);
		var pitExtra = p.stopCostMs || 0;
		var synth = [];
		for (var i = 1; i <= n; i++) {
			var isPit = !!pits[s.lap + i];
			synth.push({
				id: 'forecast-' + i,
				seq: maxSeq + i,
				flag: 'G',
				lap_ms: avgG + (isPit ? pitExtra : 0),
				driver_person_id: last ? last.driver_person_id : null,
				fuel_save: last ? last.fuel_save : 0,
				is_pit: isPit ? 1 : 0,
				full_tank: isPit ? 1 : 0,
				predicted: true
			});
		}
		var full = compute(plan, real.concat(synth));
		return { rows: full.rows, summary: s };
	}

	/**
	 * Race stats per driver and overall, from the laps actually run.
	 *
	 * Lap times: best and average green lap, with the same rule as the sheet's
	 * average (green flag, not an in-lap or out-lap; pace laps never count).
	 *
	 * Fuel per lap uses measurements only, never the rates typed into the
	 * plan: for each stint, the most complete measurement wins (litres put
	 * back in at a full-to-full stop over the whole stint, else the latest
	 * dash reading over the laps up to it). That stint's litres per lap is
	 * credited to whoever drove each of those laps.
	 */
	function stats(plan, laps) {
		var computed = compute(plan, laps);
		var rows = computed.rows;
		// Who drove each row, and drive time per driver, from the stretches:
		// the same attribution as the driver time card.
		var stretches = driveStretches(rows, paceMs(computed.summary, normalisePlan(plan)));
		var driverAt = {};
		var by = {};
		var overall = { laps: 0, driveMs: 0, bestMs: null, greenSum: 0, greenCount: 0, fuelL: 0, fuelLaps: 0 };
		function bucket(id) {
			var key = id || '';
			if (!by[key]) {
				by[key] = { driverId: id || null, laps: 0, driveMs: 0, longestMs: null, currentMs: null, bestMs: null, greenSum: 0, greenCount: 0, fuelL: 0, fuelLaps: 0 };
			}
			return by[key];
		}
		function credit(stint, upTo, litres) {
			var covered = stint.slice(0, upTo);
			if (!covered.length || !(litres > 0)) {
				return;
			}
			var rate = litres / covered.length;
			covered.forEach(function (k) {
				var b = bucket(driverAt[k]);
				b.fuelL += rate;
				b.fuelLaps += 1;
				overall.fuelL += rate;
				overall.fuelLaps += 1;
			});
		}
		stretches.forEach(function (st, i) {
			st.rows.forEach(function (k) { driverAt[k] = st.driverId; });
			var b = bucket(st.driverId);
			b.driveMs += st.raceMs;
			overall.driveMs += st.raceMs;
			b.longestMs = Math.max(b.longestMs || 0, st.ms);
			if (i === stretches.length - 1) {
				b.currentMs = st.ms;
			}
		});
		var stint = [];
		var best = null;          // { upTo, litres } for the current stint
		var prevPit = false;
		rows.forEach(function (r, index) {
			var b = bucket(driverAt[index]);
			var ms = num(r.lap_ms);
			if (!r.isPace) {
				b.laps += 1;
				overall.laps += 1;
				if (ms !== null && !r.excluded) {
					if (b.bestMs === null || ms < b.bestMs) { b.bestMs = ms; }
					if (overall.bestMs === null || ms < overall.bestMs) { overall.bestMs = ms; }
				}
				if (r.flag === 'G' && !r.isPit && !prevPit && ms !== null && !r.excluded) {
					b.greenSum += ms; b.greenCount += 1;
					overall.greenSum += ms; overall.greenCount += 1;
				}
			}
			prevPit = r.isPit;
			if (r.dashRestart || r.dashAfterFill) {
				// The dash count starts again here: what the stint measured so far is credited first.
				if (r.dashAfterFill && r.measuredRate) {
					best = { upTo: stint.length, litres: r.measuredRate * stint.length };
				}
				if (best) { credit(stint, best.upTo, best.litres); }
				stint = [];
				best = null;
			}
			stint.push(index);
			if (r.usedDash !== null && r.usedDash !== undefined) {
				best = { upTo: stint.length, litres: r.usedDash };
			}
			if (r.isPit && !r.dashAfterFill) {
				if (r.measuredRate) {
					best = { upTo: stint.length, litres: r.measuredRate * stint.length };
				}
				if (best) { credit(stint, best.upTo, best.litres); }
				stint = [];
				best = null;
			}
		});
		if (best) { credit(stint, best.upTo, best.litres); }
		function finish(b) {
			b.avgGreenMs = b.greenCount ? b.greenSum / b.greenCount : null;
			b.fuelPerLap = b.fuelLaps ? b.fuelL / b.fuelLaps : null;
			return b;
		}
		return {
			drivers: Object.keys(by).map(function (k) { return finish(by[k]); })
				.filter(function (d) { return d.laps > 0 || d.fuelLaps > 0; })
				.sort(function (a, b) { return b.laps - a.laps; }),
			overall: finish(overall)
		};
	}

	/**
	 * The baseline tire pressure method (from the team's tire workbooks).
	 *
	 * Pressures in kPa, temperatures in °C; the method's two constants are
	 * defined in psi and °F and converted here:
	 *   0.06 psi per °F of tire temperature   (tires warmer than the baseline
	 *                                          tire temp need more pressure)
	 *   1 psi per 20 °F of track temperature  (a hotter track adds growth,
	 *                                          so start lower)
	 *
	 * corrected start = baseline + 0.06 × (tire − base tire) − (track − base track) / 20
	 * hot equivalent  = last hot reading + every bleed before it (the air let
	 *                   out at earlier stops is added back)
	 * growth          = hot equivalent − baseline
	 * suggested new baseline
	 *                 = baseline + (hot target − hot equivalent) × baseline / hot equivalent
	 *                   (the workbook's ((target − growth) − baseline) × baseline / (baseline + growth) + baseline:
	 *                   the error scaled by base:hot instead of 1:1)
	 *
	 * A corner whose tire is changed at a stop starts over from the next run:
	 * readings before the change were on the old tire.
	 *
	 * opts: { positions, baseTireC, baseTrackC, coldMinFront, coldMinRear, hotMin,
	 *         start: { baseline, target, actual: {pos: kPa}, tire_c, track_c },
	 *         stops: [{ label, hot: {pos: kPa}, bled: {pos: kPa}, changed: {pos: true} }] }
	 */
	var KPA_PER_PSI = 6.894757293;
	var TIRE_KPA_PER_C = 0.06 * KPA_PER_PSI * 9 / 5;
	var TRACK_KPA_PER_C = KPA_PER_PSI * 9 / 5 / 20;
	function pressureMethod(opts) {
		var st = opts.start || {};
		var out = {};
		(opts.positions || []).forEach(function (pos) {
			var front = pos.charAt(0) === 'F';
			var baseline = num(st.baseline && st.baseline[pos]);
			var target = num(st.target && st.target[pos]);
			var actual = num(st.actual && st.actual[pos]);
			var c = { baseline: baseline, target: target, actual: actual, corrected: null, stops: [],
				lastHot: null, bleed: 0, hotEq: null, growth: null, suggested: null, warnings: [] };
			if (baseline !== null) {
				var corr = baseline;
				if (num(st.tire_c) !== null && num(opts.baseTireC) !== null) { corr += TIRE_KPA_PER_C * (num(st.tire_c) - num(opts.baseTireC)); }
				if (num(st.track_c) !== null && num(opts.baseTrackC) !== null) { corr -= TRACK_KPA_PER_C * (num(st.track_c) - num(opts.baseTrackC)); }
				c.corrected = corr;
			}
			// Walk the stops: only those since this corner's last tire change count.
			var chain = [];
			(opts.stops || []).forEach(function (stop, i) {
				var hot = num(stop.hot && stop.hot[pos]);
				var bled = num(stop.bled && stop.bled[pos]);
				c.stops.push({ hot: hot, bled: bled, delta: hot !== null && bled !== null ? bled - hot : null });
				chain.push({ hot: hot, bled: bled });
				if (stop.changed && stop.changed[pos]) {
					chain = [];   // a new tire from here on
					c.restartedAfter = i;
				}
			});
			var lastIdx = -1;
			chain.forEach(function (x, i) { if (x.hot !== null) { lastIdx = i; } });
			if (lastIdx >= 0) {
				var addedBack = 0;
				chain.forEach(function (x, i) {
					var d = x.hot !== null && x.bled !== null ? x.hot - x.bled : 0;
					if (i < lastIdx) { addedBack += d; }
					c.bleed += d;
				});
				c.lastHot = chain[lastIdx].hot;
				c.hotEq = c.lastHot + addedBack;
				if (baseline !== null) {
					c.growth = c.hotEq - baseline;
					if (target !== null && c.hotEq > 0) {
						c.suggested = baseline + (target - c.hotEq) * baseline / c.hotEq;
					}
				}
			}
			var coldMin = num(front ? opts.coldMinFront : opts.coldMinRear);
			if (coldMin !== null && actual !== null && actual < coldMin - 1e-9) { c.warnings.push('cold'); }
			if (coldMin !== null && c.suggested !== null && c.suggested < coldMin - 1e-9) { c.warnings.push('suggested'); }
			var hotMin = num(opts.hotMin);
			if (hotMin !== null && c.stops.some(function (x) { return x.hot !== null && x.hot < hotMin - 1e-9; })) { c.warnings.push('hot'); }
			out[pos] = c;
		});
		return out;
	}

	/**
	 * Fuel for a session without fuel stops (sprint race, practice,
	 * qualifying): the team workbook's Fuel tab.
	 *
	 * Before the session:
	 *   est. max laps   = session length ÷ regular lap time
	 *   max required    = L/lap × max laps + reserve + transit/warm-up
	 *   required        = L/lap × intended laps + reserve + transit/warm-up
	 *   intended laps left blank → the most the session allows: max laps
	 *     rounded up, as the lap under way when time runs out is still run
	 * After it (laps from the lap log, pace laps not counted):
	 *   pump used = installed − pumped out          → ÷ laps = pump L/lap
	 *   dash used = dash level start − dash level end → ÷ laps = dash L/lap
	 * All litres; the page shows kg with the event's fuel density.
	 *
	 * inp: { sessionMs, lapMs, rate, reserve, transit, intendedLaps, capacity,
	 *        installed, pumpout, dashStart, dashEnd, lapsRun }
	 */
	function fuelPlan(inp) {
		var rate = num(inp.rate);
		var extra = (num(inp.reserve) || 0) + (num(inp.transit) || 0);
		var out = { maxLaps: null, maxReq: null, req: null, overCapacity: false, intendedOver: false,
			pumpUsed: null, pumpRate: null, dashUsed: null, dashRate: null };
		var lapMs = num(inp.lapMs);
		if (num(inp.sessionMs) > 0 && lapMs > 0) {
			out.maxLaps = num(inp.sessionMs) / lapMs;
			if (rate !== null) { out.maxReq = rate * out.maxLaps + extra; }
		}
		var intended = num(inp.intendedLaps);
		out.intendedDefault = false;
		if (intended === null && out.maxLaps !== null) {
			intended = Math.ceil(out.maxLaps - 1e-9);
			out.intendedDefault = true;
		}
		out.intended = intended;
		if (rate !== null && intended !== null) {
			out.req = rate * intended + extra;
			out.intendedOver = out.maxLaps !== null && intended > out.maxLaps + 1e-9;
		}
		var cap = num(inp.capacity);
		if (cap) {
			out.overCapacity = out.req !== null && out.req > cap + 1e-9;
			out.maxOverCapacity = out.maxReq !== null && out.maxReq > cap + 1e-9;
		}
		var laps = num(inp.lapsRun);
		if (num(inp.installed) !== null && num(inp.pumpout) !== null) {
			out.pumpUsed = num(inp.installed) - num(inp.pumpout);
			out.pumpRate = laps ? out.pumpUsed / laps : null;
		}
		if (num(inp.dashStart) !== null && num(inp.dashEnd) !== null) {
			out.dashUsed = num(inp.dashStart) - num(inp.dashEnd);
			out.dashRate = laps ? out.dashUsed / laps : null;
		}
		return out;
	}

	/** 'none' | 'short' (well under min drive) | 'near' (within 5 min) | 'ok' (min met) | 'over' (past max stint) */
	function stintState(ms, p) {
		if (p.maxStintMs && ms > p.maxStintMs) {
			return 'over';
		}
		if (p.minDriveMs) {
			if (ms >= p.minDriveMs) {
				return 'ok';
			}
			if (ms >= p.minDriveMs - 5 * 60 * 1000) {
				return 'near';
			}
			return 'short';
		}
		return 'none';
	}

	/** 95500 → "1:35.500"; 7200000 → "2:00:00.000" with hours. */
	function fmtMs(ms, withHours, decimals) {
		if (ms === null || ms === undefined || !isFinite(ms)) {
			return '';
		}
		var d = decimals === undefined ? 3 : decimals;
		var sign = ms < 0 ? '-' : '';
		ms = Math.abs(Math.round(ms));
		var h = Math.floor(ms / 3600000);
		var m = Math.floor((ms % 3600000) / 60000);
		var s = (ms % 60000) / 1000;
		var sText = d > 0 ? s.toFixed(d) : String(Math.floor(s));
		if (s < 10) {
			sText = '0' + sText;
		}
		if (withHours || h > 0) {
			return sign + h + ':' + (m < 10 ? '0' : '') + m + ':' + sText;
		}
		return sign + m + ':' + sText;
	}

	/** "1:35.5", "95.5", "2:00:00" → milliseconds (null if it can't be read). */
	/**
	 * "1:35.500" → 95500 ms. Phone number pads have no colon, so dots and
	 * commas work too: with two or more, all but the last are colons
	 * ("1.35.500", "1,35,500"); a single one is the decimal point
	 * ("95.5", "95,5" = 95.5 s). Server twin: Time::parseDuration.
	 */
	function normaliseTime(t) {
		t = t.replace(/,/g, '.');
		var parts = t.split('.');
		if (t.indexOf(':') === -1 && parts.length >= 3) {
			t = parts.slice(0, -1).join(':') + '.' + parts[parts.length - 1];
		}
		return t;
	}

	function parseMs(text) {
		var t = normaliseTime(String(text === undefined || text === null ? '' : text).trim());
		if (t === '') {
			return null;
		}
		var m = /^(-)?(?:(\d+):)?(?:(\d+):)?(\d+(?:\.\d+)?)$/.exec(t);
		if (!m) {
			return null;
		}
		var hours = 0;
		var minutes = 0;
		if (m[3] !== undefined) {
			hours = Number(m[2]);
			minutes = Number(m[3]);
		} else if (m[2] !== undefined) {
			minutes = Number(m[2]);
		}
		var ms = Math.round((hours * 3600 + minutes * 60 + Number(m[4])) * 1000);
		return m[1] ? -ms : ms;
	}

	/** Median of a list of numbers (null for an empty list). */
	function median(list) {
		if (!list.length) {
			return null;
		}
		var a = list.slice().sort(function (x, y) { return x - y; });
		var m = a.length >> 1;
		return a.length % 2 ? a[m] : (a[m - 1] + a[m]) / 2;
	}

	var CAUTION_LAP_FACTOR = 1.4;
	var CAUTION_FUEL_FACTOR = 0.5;
	var CAUTION_LAPS_ASSUMED = 3;
	var GREEN_LAPS_USED = 5;
	var GREEN_LAPS_MIN = 3;
	var CAUTION_LAPS_USED = 5;
	var CAUTION_LAPS_MIN = 2;

	/** True for a flag text that means a full-course caution (Race Monitor's or the FT200's wording). */
	function isCautionFlagText(text) {
		return /yellow|fcy|caution|full[\s-]*course|code[\s-]*35/i.test(String(text || ''));
	}

	/**
	 * The colour band a lap's flag reads as on the run sheet, for the table's
	 * rows and the race timeline alike: 'yellow', 'yellow-part' (a lap that
	 * was green and yellow, GY or YG), 'red', or null (green, pace, black).
	 */
	function flagBand(flag) {
		return { Y: 'yellow', GY: 'yellow-part', YG: 'yellow-part', R: 'red' }[flag] || null;
	}

	/**
	 * When each race lap ends in race time, for placing laps on a time axis:
	 * [0, end of lap 1, end of lap 2, …], adding up the lap times of the
	 * laps run, then predicted ones. Pace rows add no race time and are
	 * skipped. A lap with no time takes fallbackMs (the average lap), so a
	 * flag typed on it still shows; without one it adds nothing.
	 */
	function lapEndsMs(rows, fallbackMs) {
		var ends = [0];
		(rows || []).forEach(function (r) {
			if (!r.isPace && r.raceLap > 0) {
				var ms = num(r.lap_ms);
				ends[r.raceLap] = (ends[r.raceLap - 1] || 0) + (ms !== null ? ms : fallbackMs || 0);
			}
		});
		return ends;
	}

	/**
	 * Race time at a (fractional) race lap: lap 3.5 is halfway through lap 4's
	 * time. Past the last lap in ends, laps run at lapMs each.
	 */
	function lapToMs(ends, lap, lapMs) {
		var last = ends.length - 1;
		if (lap >= last) {
			return ends[last] + (lap - last) * (lapMs || 0);
		}
		var n = Math.max(0, Math.floor(lap));
		return ends[n] + (ends[n + 1] - ends[n]) * (Math.max(lap, 0) - n);
	}

	/**
	 * The green flag by the clock, for placing clock times on the race time
	 * axis: the last crossing less the race time of the laps up to it. The
	 * scheduled start (lap 1 can come minutes after it) only before any lap.
	 */
	function raceClockStart(lastCrossingMs, lastLapEndMs, scheduledMs) {
		return lastCrossingMs ? lastCrossingMs - lastLapEndMs : (scheduledMs || null);
	}

	/**
	 * Until when something still going (a flag with no end) counts: now, or
	 * when telemetry was last seen once that is more than staleS ago.
	 */
	function liveUntil(nowMs, lastSeenMs, staleS) {
		return lastSeenMs && nowMs - lastSeenMs > staleS * 1000 ? lastSeenMs : nowMs;
	}

	/** The (fractional) race lap at a race time: the inverse of lapToMs. */
	function msToLap(ends, ms, lapMs) {
		var last = ends.length - 1;
		if (ms <= 0) {
			return 0;
		}
		if (ms >= ends[last]) {
			return last + (lapMs > 0 ? (ms - ends[last]) / lapMs : 0);
		}
		var n = 1;
		while (ends[n] < ms) {
			n++;
		}
		return n - 1 + (ms - ends[n - 1]) / Math.max(ends[n] - ends[n - 1], 1);
	}

	/**
	 * The red flags in the flags log, for the race timeline: [{from, to, ms,
	 * open}] in race laps. Only track-scope reds are red flags (car-scope
	 * "red" levels are the car's own alerts, such as an emergency g event),
	 * the same rule as the server's lap flags. startMs is the green flag by
	 * the clock; a period's race time is its clock time less that, so it lands
	 * by the lap times, not by when rows were typed. A red still out runs to
	 * nowMs, past the last crossing at lapMs a lap; ms is the length drawn.
	 */
	function redPeriods(incidents, ends, startMs, nowMs, lapMs) {
		if (!startMs) {
			return [];
		}
		return (incidents || []).filter(function (i) { return i.scope === 'track' && i.level === 'red'; })
			.map(function (i) {
				var open = i.end_ms === null || i.end_ms === undefined;
				var fromMs = Math.max(i.start_ms - startMs, 0);
				var toMs = (open ? nowMs : i.end_ms) - startMs;
				return toMs <= fromMs ? null
					: { from: msToLap(ends, fromMs, lapMs), to: msToLap(ends, toMs, lapMs), ms: toMs - fromMs, open: open };
			})
			.filter(Boolean);
	}

	/** Live timing's flag text as a band: 'red', 'yellow' (yellow, FCY, Code 35, caution), or null. */
	function liveFlagBand(text) {
		if (/\bred\b/i.test(String(text || ''))) {
			return 'red';
		}
		return isCautionFlagText(text) ? 'yellow' : null;
	}

	/**
	 * Where the laps run were under yellow or red, for the race timeline:
	 * [{from, to, band}] in race laps (lap n runs from n - 1 to n), with
	 * neighbours of the same band merged. Pace rows aren't race laps and
	 * predicted rows haven't been run, so neither counts. A GY or YG lap is
	 * split at mid-lap in the order of its letters: the sheet doesn't keep
	 * when in the lap the flag changed.
	 */
	function flagSpans(rows) {
		var spans = [];
		var lap = 0;
		(rows || []).forEach(function (r) {
			var flag = r.flag || 'G';
			if (r.predicted || flag === 'P') {
				return;
			}
			var parts = flagBand(flag) === 'yellow-part' ? flag.split('') : [flag];
			parts.forEach(function (part, i) {
				var band = flagBand(part);
				var from = lap + i / parts.length;
				var to = lap + (i + 1) / parts.length;
				var last = spans[spans.length - 1];
				if (band === null) {
					return;
				}
				if (last && last.band === band && last.to === from) {
					last.to = to;
				} else {
					spans.push({ from: from, to: to, band: band });
				}
			});
			lap += 1;
		});
		return spans;
	}

	/**
	 * Estimated time until the next fuel stop, for the run sheet.
	 *
	 * Laps until the stop come from the sheet's own stop window (the earliest
	 * and latest lap). Time is those laps at the expected lap time, less what
	 * has already run of the lap in progress.
	 *
	 * Green: lap time = median of the last 5 green laps of the current stint
	 * (3 at least), else the sheet's average green lap, else the plan's target.
	 *
	 * Caution (the live flag says so, or with no live flag the latest lap's
	 * flag is Y, GY, YG, R or B): lap time and fuel per lap are the medians of
	 * the sheet's recent Y laps (2 at least; the fuel only when the plan has a
	 * yellow rate). Without them the lap time is the plan's caution factor
	 * (default x1.4) and the fuel is the plan's yellow rate, else its fuel
	 * factor (default x0.5). The caution is assumed to last cautionLaps more
	 * laps (default 3; 1 once it has run longer than that), then green: the
	 * first laps take caution time and fuel, the rest green. "finish" is
	 * decided at green pace, never by the caution assumption.
	 *
	 * in:  rows (compute() rows), windows, lap, fuelLeft, reserve, burnRate,
	 *      avgGreenMs, targetMs, timeLeftMs, nowMs, lastCrossingMs,
	 *      liveFlag ({live, stale, flag} from field timing, or null),
	 *      cautionRateKnown, cautionRateL (the plan's yellow litres per lap or null), lapFactor, fuelFactor,
	 *      cautionLaps
	 * out: { status, caution, cautionLeft, lapMs, earliestMs, latestMs, earliestAt, latestAt,
	 *        earliestLap, latestLap }
	 *   status: 'none' (no window or no lap time) | 'finish' (the fuel lasts to
	 *           the flag) | 'wait' (the stop is ahead) | 'window' (the window is
	 *           open) | 'now' (this lap is the last chance to pit)
	 */
	function stopTime(o) {
		var windows = o.windows || [];
		var none = { status: 'none', caution: false, cautionLeft: 0, lapMs: null, earliestMs: null, latestMs: null, earliestAt: null, latestAt: null, earliestLap: null, latestLap: null };
		if (!windows.length || !(o.burnRate > 0)) {
			return none;
		}
		var rows = (o.rows || []).filter(function (r) { return !r.predicted; });
		var last = rows.length ? rows[rows.length - 1] : null;

		var live = o.liveFlag && o.liveFlag.live && !o.liveFlag.stale ? o.liveFlag : null;
		var caution = live
			? isCautionFlagText(live.flag)
			: !!last && (last.flag === 'Y' || last.flag === 'GY' || last.flag === 'YG' || last.flag === 'R' || last.flag === 'B');

		// A usable lap: not a pit lap, not the lap after one, not excluded.
		var usable = function (r, i) {
			return !r.isPit && !(i > 0 && rows[i - 1].isPit) && !r.excluded && !r.isPace && num(r.lap_ms) !== null && num(r.lap_ms) > 0;
		};
		var stintStart = 0;
		rows.forEach(function (r, i) { if (r.isPit) { stintStart = i + 1; } });
		var greens = [];
		var cautions = [];
		rows.forEach(function (r, i) {
			if (!usable(r, i)) {
				return;
			}
			if (r.flag === 'G' && i >= stintStart) {
				greens.push(num(r.lap_ms));
			} else if (r.flag === 'Y') {
				cautions.push(r);
			}
		});
		greens = greens.slice(-GREEN_LAPS_USED);
		cautions = cautions.slice(-CAUTION_LAPS_USED);
		var greenMs = greens.length >= GREEN_LAPS_MIN ? median(greens) : (o.avgGreenMs || o.targetMs || null);

		var lapMs = greenMs;
		var burn = o.burnRate;
		if (caution) {
			var lapFactor = o.lapFactor > 0 ? o.lapFactor : CAUTION_LAP_FACTOR;
			var fuelFactor = o.fuelFactor > 0 ? o.fuelFactor : CAUTION_FUEL_FACTOR;
			var enough = cautions.length >= CAUTION_LAPS_MIN;
			lapMs = enough ? median(cautions.map(function (r) { return num(r.lap_ms); })) : (greenMs ? greenMs * lapFactor : null);
			var burns = o.cautionRateKnown ? cautions.map(function (r) { return r.burn; }).filter(function (b) { return b > 0; }) : [];
			if (enough && burns.length) {
				burn = median(burns);
			} else if (o.cautionRateL > 0) {
				burn = o.cautionRateL;
			} else {
				burn = o.burnRate * fuelFactor;
			}
		}
		if (!(lapMs > 0)) {
			return none;
		}

		var w = windows[0];
		var greenMsLap = greenMs || lapMs;
		var since = o.lastCrossingMs ? Math.max(o.nowMs - o.lastCrossingMs, 0) : 0;

		// The caution is assumed to last cautionLaps more laps from now (1 more
		// once it has already run longer than that), then green.
		var cautionLeft = 0;
		if (caution) {
			var run = 0;
			for (var k = rows.length - 1; k >= 0 && (rows[k].flag === 'Y' || rows[k].flag === 'YG'); k--) {
				run++;
			}
			if (live) {
				run++;
			}
			var assumed = o.cautionLaps > 0 ? Math.round(o.cautionLaps) : CAUTION_LAPS_ASSUMED;
			cautionLeft = run > assumed ? 1 : assumed;
		}

		// Time until the end of lap lapNo: what is left of the lap in progress,
		// then whole laps; the first cautionLeft laps at caution pace.
		var until = function (lapNo, cLeft) {
			var m = Math.max(lapNo - o.lap, 1);
			var cLaps = Math.min(m, cLeft);
			if (cLaps === 0) {
				return Math.max(greenMsLap - since, 0) + (m - 1) * greenMsLap;
			}
			return Math.max(lapMs - since, 0) + (cLaps - 1) * lapMs + (m - cLaps) * greenMsLap;
		};

		// The latest lap the fuel allows: caution laps at the caution burn,
		// then green laps at the green burn.
		var latestLap = w.latest;
		var earliestLap = w.earliest;
		var greenLatestLap = w.latest;
		if (cautionLeft > 0) {
			var spare = o.fuelLeft - o.reserve;
			var laps = spare / burn < cautionLeft
				? Math.floor(spare / burn + 1e-9)
				: cautionLeft + Math.floor((spare - cautionLeft * burn) / o.burnRate + 1e-9);
			latestLap = Math.max(o.lap + laps, o.lap + 1);
			earliestLap = Math.min(earliestLap, latestLap);
		}

		var latestMs = until(latestLap, cautionLeft);
		var earliestMs = until(earliestLap, cautionLeft);
		var out = {
			status: 'wait', caution: caution, cautionLeft: cautionLeft, lapMs: lapMs,
			earliestMs: earliestMs, latestMs: latestMs,
			earliestAt: o.nowMs + earliestMs, latestAt: o.nowMs + latestMs,
			earliestLap: earliestLap, latestLap: latestLap
		};
		// "No stop needed" is a green-pace fact: a caution assumption alone never says it.
		if (o.timeLeftMs > 0 && until(greenLatestLap, 0) >= o.timeLeftMs) {
			out.status = 'finish';
		} else if (latestLap <= o.lap + 1) {
			out.status = 'now';
		} else if (earliestLap <= o.lap + 1) {
			out.status = 'window';
		}
		return out;
	}

	/**
	 * What kind of stop a sheet row is: 'pit' for a lap the car pitted on,
	 * 'planned' for a stop the forecast predicts (a future lap: the plan, not
	 * a pit), or null for no stop.
	 */
	function stopKind(row) {
		if (!row || !row.isPit) {
			return null;
		}
		return row.predicted ? 'planned' : 'pit';
	}

	// ── Run sheet header ───────────────────────────────────────────────────

	/**
	 * A clock time in the track's time zone with its label ("14:55 CST").
	 * An unset or unknown zone falls back to the browser's, still labelled. Given
	 * a reference time (now), a time on a later local day than it carries "+1".
	 */
	function clockText(ms, zone, refMs) {
		var opts = { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZoneName: 'short' };
		var fmt = function (at, o) {
			try {
				return new Intl.DateTimeFormat('en-US', Object.assign({ timeZone: zone || undefined }, o)).formatToParts(new Date(at));
			} catch (e) {
				return new Intl.DateTimeFormat('en-US', o).formatToParts(new Date(at));
			}
		};
		var get = function (parts, type) {
			for (var i = 0; i < parts.length; i++) { if (parts[i].type === type) { return parts[i].value; } }
			return '';
		};
		var parts = fmt(ms, opts);
		var clock = get(parts, 'hour') + ':' + get(parts, 'minute');
		var label = get(parts, 'timeZoneName');
		var day = '';
		if (refMs !== undefined && refMs !== null) {
			var dayOf = function (at) {
				var p = fmt(at, { year: 'numeric', month: '2-digit', day: '2-digit' });
				return get(p, 'year') + get(p, 'month') + get(p, 'day');
			};
			day = dayOf(ms) > dayOf(refMs) ? ' +1' : '';
		}
		return { clock: clock, zone: label, text: clock + ' ' + label + day };
	}

	/**
	 * The stop window as a clock range, for the same laps as the lap window:
	 * both ends come from stopTime's lap clock (the pace and caution rules of
	 * the "by" time). An open window starts now. The day marker is on the end
	 * ("23:50–00:13 CST +1"). Null when there is no window to show.
	 */
	function windowClock(est, zone, nowMs) {
		if (!est || (est.status !== 'wait' && est.status !== 'window')) { return null; }
		var open = est.status === 'window';
		var from = clockText(open ? nowMs : est.earliestAt, zone, nowMs);
		var to = clockText(est.latestAt, zone, nowMs);
		return {
			open: open, caution: !!est.caution,
			from: from.clock, to: to.clock, zone: to.zone,
			text: from.clock + '–' + to.clock + ' ' + to.zone + to.text.slice(to.clock.length + 1 + to.zone.length),
			opensMs: open ? 0 : est.earliestMs, closesMs: est.latestMs,
			countdown: open ? { kind: 'closes', ms: est.latestMs } : { kind: 'opens', ms: est.earliestMs }
		};
	}

	/** "PIT IN 6": laps from the last lap done to the last lap of the next stop window. */
	function pitIn(s) {
		var w = s && s.windows && s.windows.length ? s.windows[0] : null;
		if (!w || s.pitByLap === null || s.pitByLap === undefined) {
			return { kind: 'none', laps: null, soon: false, open: false };
		}
		var laps = s.pitByLap - s.lap;
		return {
			kind: laps <= 0 ? 'now' : 'in',
			laps: Math.max(laps, 0),
			soon: laps <= 3,
			open: w.earliest <= s.lap + 1
		};
	}

	/** An age in seconds as the short text beside a feed dot: 35s, 4m, 2h. */
	function shortAge(s) {
		if (s === null || s === undefined || !isFinite(s)) { return ''; }
		return s < 90 ? Math.round(s) + 's' : (s < 5400 ? Math.round(s / 60) + 'm' : Math.round(s / 3600) + 'h');
	}

	var TELEMETRY_STALE_S = 60;

	/**
	 * The problems worth a chip under the status strip. A feed that is fine
	 * shows only its green dot; each problem here carries the source whose
	 * full text a click opens. Telemetry that is off or not set up is the
	 * crew's choice, not a problem; fuel untrusted and a bridge alarm are
	 * about the car's data and show regardless.
	 */
	function problemChips(feeds) {
		var chips = [];
		var t = feeds && feeds.telemetry;
		if (t && t.set) {
			if (t.on && (t.seenAgoS === null || t.seenAgoS === undefined)) {
				chips.push({ id: 'telemetry', level: 'amber', label: 'Telem: no data yet', source: 'telemetry' });
			} else if (t.on && t.seenAgoS > TELEMETRY_STALE_S) {
				var s = t.seenAgoS;
				chips.push({ id: 'telemetry', level: 'amber', label: 'Telem: no data ' + (s < 90 ? Math.round(s) + ' s' : (s < 5400 ? Math.round(s / 60) + ' min' : Math.round(s / 3600) + ' h')), source: 'telemetry' });
			}
			if (t.fuelUntrusted) { chips.push({ id: 'fuel', level: 'red', label: 'Fuel untrusted', source: 'telemetry' }); }
			if (t.alarm) { chips.push({ id: 'bridge', level: 'red', label: 'Bridge: ' + t.alarm, source: 'telemetry' }); }
			if (t.secondBridge) { chips.push({ id: 'second', level: 'amber', label: 'Second bridge', source: 'telemetry' }); }
		}
		if (t && t.set && t.held > 0) {
			chips.push({ id: 'held', level: 'amber', label: 'Waiting for official lap 1 (' + t.held + ' held)', source: 'telemetry' });
		}
		var l = feeds && feeds.timing;
		if (l && l.set && l.on) {
			if (l.note) {
				chips.push({ id: 'timing-note', level: 'amber', label: 'Timing: ' + (l.note.length > 40 ? l.note.slice(0, 39) + '…' : l.note), source: 'timing' });
			}
			if (l.rejected) {
				chips.push({ id: 'timing-rejected', level: 'red', label: 'Timing: laps rejected', source: 'timing' });
			} else if (l.state === 'bad') {
				chips.push({ id: 'timing', level: 'red', label: 'Timing: no connection', source: 'timing' });
			} else if (l.state === 'wait') {
				if (l.kind === 'stale') {
					chips.push({ id: 'timing', level: 'amber', label: 'Timing: stale ' + shortAge(l.ageS), source: 'timing' });
				} else if (l.kind === 'nosession') {
					// Between sessions is normal; it is a problem only when this sheet's session should be live.
					if (l.expected) { chips.push({ id: 'timing', level: 'amber', label: 'Timing: no session', source: 'timing' }); }
				} else {
					chips.push({ id: 'timing', level: 'amber', label: 'Timing: connecting', source: 'timing' });
				}
			}
		}
		return chips;
	}

	var DRIVE_NEAR_MS = 30 * 60000;

	/**
	 * The DRIVER panel from the engine's summary.drive (drive time branch), or
	 * null when there is none. The colour is the engine's own state when it
	 * gives one, else amber within 30 minutes of the max and red at it.
	 */
	function driverView(drive) {
		if (!drive || !drive.laps) { return null; }
		var max = drive.maxMs || 0;
		if (drive.changeAtPit) {
			// Whose time it is isn't known until the crew names the driver: the worst case, the driver before staying in, sets the colour and the bar.
			var sm = drive.stayedMs;
			return {
				state: drive.stayedState === 'near' || drive.stayedState === 'over' ? drive.stayedState : 'ok',
				pct: max && sm !== null && sm !== undefined ? Math.min(100, sm / max * 100) : null
			};
		}
		var state = drive.state === 'near' || drive.state === 'over' ? drive.state : 'ok';
		if (drive.state === undefined && max) {
			state = drive.ms >= max ? 'over' : (max - drive.ms <= DRIVE_NEAR_MS ? 'near' : 'ok');
		}
		return { state: state, pct: max ? Math.min(100, drive.ms / max * 100) : null };
	}

	return {
		clockText: clockText,
		windowClock: windowClock,
		pitIn: pitIn,
		shortAge: shortAge,
		problemChips: problemChips,
		driverView: driverView,
		stopKind: stopKind,
		stopTime: stopTime,
		isCautionFlagText: isCautionFlagText,
		flagBand: flagBand,
		liveFlagBand: liveFlagBand,
		flagSpans: flagSpans,
		lapEndsMs: lapEndsMs,
		msToLap: msToLap,
		raceClockStart: raceClockStart,
		liveUntil: liveUntil,
		redPeriods: redPeriods,
		lapToMs: lapToMs,
		compute: compute,
		dashReadingIsAfterFill: dashReadingIsAfterFill,
		recentDashRate: recentDashRate,
		liveFuel: liveFuel,
		forecast: forecast,
		pitSplit: pitSplit,
		driveStretches: driveStretches,
		stats: stats,
		pressureMethod: pressureMethod,
		fuelPlan: fuelPlan,
		stopWindows: stopWindows,
		planSummary: planSummary,
		normalisePlan: normalisePlan,
		ratesFor: ratesFor,
		fmtMs: fmtMs,
		parseMs: parseMs
	};
});
