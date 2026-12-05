<?php
declare(strict_types=1);

namespace RaceWorks;

use RaceWorks\Core\Scope;
use RaceWorks\Core\Uuid;

/**
 * Official timing (Race Monitor) in the lap log, and its match with telemetry.
 *
 * A lap time comes from the best source that has it:
 *   1. official   the timing system's (transponder at the line)
 *   2. telemetry  the logger's, when official timing has no lap
 *   3. manual     typed by the crew, when neither has one
 * A better source arriving later replaces a lesser one; a lesser one never
 * replaces a better one. A time the crew types over a filled one is their
 * correction and stays (until a better source fills that lap afresh).
 *
 * Race Monitor's live feed reaches only the browser (a WebSocket), so the
 * run sheet's page sends our car's completed laps here (field-timing.js):
 * lap number, lap time, race time at the line, and when it crossed.
 *
 * Every official lap is kept in timing_laps for the car, whether or not a
 * sheet is filling, and paired with the telemetry lap that ended at the same
 * moment (within a window, allowing for the clocks' usual difference). The
 * pair keeps both lap times and the clock offset, so the two can be lined up
 * later.
 */
final class Timing {
	public const OFFICIAL = 'official';
	public const TELEMETRY = 'telemetry';
	public const MANUAL = 'manual';

	/** Laps a browser may send in one go. */
	public const MAX_LAPS = 200;

	public function __construct(private Scope $s) {
	}

	/** How a source ranks: higher wins. */
	public static function rank(?string $source): int {
		return match ($source) {
			self::OFFICIAL => 3,
			self::TELEMETRY => 2,
			self::MANUAL => 1,
			default => 0,
		};
	}

	/**
	 * How far apart (ms) two clocks' times for one line crossing may be: a
	 * quarter of a lap, at least 4 s and at most 20 s. Two crossings of the
	 * same car are a whole lap apart, so this can't mistake one for the next.
	 */
	public static function window(?int $lapMs): int {
		return (int) max(4000, min(20000, round(0.25 * ($lapMs ?: 120000))));
	}

	/**
	 * The usual offset (ms) of the car's telemetry clock from official timing
	 * (telemetry's lap end − official crossing): the median of its last 30
	 * matched laps in the 2 days before $at, else 0.
	 */
	public function clockOffset(string $assetId, string $at): int {
		$offsets = array_map('intval', $this->s->column(
			'SELECT clock_offset_ms FROM timing_laps WHERE team_id = :team_id AND asset_id = :asset AND clock_offset_ms IS NOT NULL
				AND crossed_at BETWEEN DATE_SUB(:at, INTERVAL 2 DAY) AND :at2 ORDER BY crossed_at DESC LIMIT 30',
			['asset' => $assetId, 'at' => $at, 'at2' => $at],
		));
		if (!$offsets) {
			return 0;
		}
		sort($offsets);
		$n = count($offsets);
		return $n % 2 ? $offsets[intdiv($n, 2)] : intdiv($offsets[$n / 2 - 1] + $offsets[$n / 2], 2);
	}

	/**
	 * The car's clock less official timing's now (ms): clockOffset() at the
	 * car's latest matched lap, so the median of its latest matched laps.
	 * Turns an official crossing into the car's (telemetry's) clock: crossing
	 * + offset. 0 with no matched lap.
	 */
	public function latestClockOffset(string $assetId): int {
		$at = $this->s->value('SELECT MAX(crossed_at) FROM timing_laps WHERE team_id = :team_id AND asset_id = :asset AND clock_offset_ms IS NOT NULL', ['asset' => $assetId]);
		return $at === null ? 0 : $this->clockOffset($assetId, (string) $at);
	}

	/**
	 * Keep the laps a run sheet's browser (or the bridge) saw for its car, and
	 * fill the sheet when it's filling from official timing. With no $plan
	 * the laps are only kept.
	 *
	 * @param array $laps [{lap, lap_ms, total_ms, crossed_ms}] crossed_ms on the server's clock
	 * @return array{recorded: int, filled: int, note: ?string}
	 */
	public function record(?array $plan, string $assetId, string $carNumber, string $sessionKey, ?string $sessionName, array $laps): array {
		$out = ['recorded' => 0, 'filled' => 0, 'note' => null];
		$now = (int) floor(microtime(true) * 1000);
		$fresh = [];
		foreach (array_slice($laps, 0, self::MAX_LAPS) as $lap) {
			$clean = self::cleanLap($lap, $now);
			if ($clean === null) {
				continue;
			}
			$id = Uuid::v7();
			$new = $this->s->execute(
				'INSERT IGNORE INTO timing_laps (id, team_id, asset_id, session_key, session_name, car_number, lap_no, lap_ms, total_ms, crossed_at, created_at, updated_at)
				 VALUES (:id, :team_id, :asset, :session, :name, :car, :lap, :ms, :total, :at, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
				['id' => $id, 'asset' => $assetId, 'session' => $sessionKey, 'name' => $sessionName, 'car' => $carNumber,
					'lap' => $clean['lap'], 'ms' => $clean['lap_ms'], 'total' => $clean['total_ms'], 'at' => Telemetry::dt($clean['crossed_ms'])],
			);
			if ($new > 0) {
				$out['recorded']++;
				$this->matchTelemetry($this->s->find('timing_laps', $id));
			}
			$fresh[] = $clean['lap'];
		}
		// Our car's lap 1 is where the sheet starts: the telemetry laps held for it can be decided.
		if ($out['recorded'] > 0 && in_array(1, $fresh, true)) {
			(new Telemetry($this->s))->releaseHeldForAsset($assetId);
		}
		if ($plan === null || (int) $plan['timing_fill'] !== 1 || !$fresh) {
			return $out;
		}
		// Fill in lap order: the sequence fallback places each from the last.
		$rows = $this->s->all(
			'SELECT * FROM timing_laps WHERE team_id = :team_id AND asset_id = :asset AND session_key = :session AND lap_no IN (' . implode(',', array_map('intval', $fresh)) . ') ORDER BY lap_no',
			['asset' => $assetId, 'session' => $sessionKey],
		);
		foreach ($rows as $t) {
			$r = $this->fill($plan['id'], $t);
			if ($r === true) {
				$out['filled']++;
			} elseif (is_string($r)) {
				$out['note'] = $r;
			}
		}
		if ($out['filled'] > 0) {
			// A stop waiting for its lap (it came after the last crossing) goes on the new rows.
			(new Telemetry($this->s))->applyPitStops($assetId);
			$fresh = $this->s->find('strategy_plans', $plan['id']);
			\RaceWorks\Controllers\StrategyController::syncTrackSession($this->s, $fresh, false);
		}
		return $out;
	}

	/**
	 * Keep the best lap in our class for a timing session (for the debrief):
	 * {class, ms, car, name} as the browser saw it. Only ever improves, so a
	 * screen that joined late can't replace it with a slower one.
	 */
	public function classBest(string $sessionKey, ?string $sessionName, mixed $best): void {
		if (!is_array($best) || !is_numeric($best['ms'] ?? null) || $best['ms'] < 1000 || $best['ms'] > 86_400_000 || trim((string) ($best['car'] ?? '')) === '') {
			return;
		}
		$this->s->execute(
			'INSERT INTO timing_class_bests (id, team_id, session_key, session_name, class_name, best_ms, best_car, best_name, created_at, updated_at)
			 VALUES (:id, :team_id, :session, :sname, :class, :ms, :car, :name, UTC_TIMESTAMP(), UTC_TIMESTAMP())
			 ON DUPLICATE KEY UPDATE
				best_car = IF(VALUES(best_ms) < best_ms, VALUES(best_car), best_car),
				best_name = IF(VALUES(best_ms) < best_ms, VALUES(best_name), best_name),
				best_ms = LEAST(best_ms, VALUES(best_ms)),
				session_name = COALESCE(VALUES(session_name), session_name), updated_at = UTC_TIMESTAMP()',
			[
				'id' => Uuid::v7(), 'session' => $sessionKey, 'sname' => $sessionName,
				'class' => mb_substr(trim((string) ($best['class'] ?? '')), 0, 80),
				'ms' => (int) $best['ms'],
				'car' => mb_substr(trim((string) $best['car']), 0, 10),
				'name' => mb_substr(trim((string) ($best['name'] ?? '')), 0, 120) ?: null,
			],
		);
	}

	/**
	 * Note the timing session a run sheet is about, for the debrief: only
	 * while the sheet's own session is on (30 min either side), or, with no
	 * start time, the first one it saw. $class (our class, when sent) is kept
	 * with it. $atSec is the moment the session is judged at (the bridge passes
	 * the lap's crossing; the browser's laps are live, so now). Shared by the browser's laps and the bridge's.
	 */
	public static function noteSession(Scope $s, array $plan, string $sessionKey, ?string $class = null, ?int $atSec = null): void {
		$at = $atSec ?? time();
		$start = $plan['race_start_at'] ? strtotime($plan['race_start_at'] . ' UTC') : null;
		$covers = $start === null ? $plan['timing_seen_session'] === null
			: $at >= $start - 1800 && $at <= $start + intdiv((int) $plan['race_length_ms'], 1000) + 1800;
		if ($covers && ($plan['timing_seen_session'] !== $sessionKey || $class !== null)) {
			$s->execute(
				'UPDATE strategy_plans SET timing_seen_session = :key, timing_class = COALESCE(:class, timing_class) WHERE id = :id AND team_id = :team_id',
				['id' => $plan['id'], 'key' => $sessionKey, 'class' => $class === null ? null : mb_substr(trim($class), 0, 80)],
			);
		}
	}

	/** One lap as sent, checked; null if unusable. */
	public static function cleanLap(mixed $lap, int $nowMs): ?array {
		if (!is_array($lap)) {
			return null;
		}
		$int = fn ($v, int $min, int $max) => is_numeric($v) && (float) $v >= $min && (float) $v <= $max ? (int) round((float) $v) : null;
		$out = [
			'lap' => $int($lap['lap'] ?? null, 1, 100000),
			'lap_ms' => $int($lap['lap_ms'] ?? null, 1000, 86_400_000),
			'total_ms' => $int($lap['total_ms'] ?? null, 0, 7 * 86_400_000),
			// From 2 days ago up to 2 minutes ahead (a fast clock).
			'crossed_ms' => $int($lap['crossed_ms'] ?? null, $nowMs - 2 * 86_400_000, $nowMs + 120_000),
		];
		return $out['lap'] === null || $out['lap_ms'] === null || $out['crossed_ms'] === null ? null : $out;
	}

	// ── Pairing with telemetry ──────────────────────────────────────────────

	/** Pair a new official lap with the car's telemetry lap that ended at the same moment. */
	public function matchTelemetry(?array $t): void {
		if ($t === null || $t['telemetry_lap_id'] !== null) {
			return;
		}
		$at = Telemetry::dtToMs($t['crossed_at']) + $this->clockOffset($t['asset_id'], $t['crossed_at']);
		$w = self::window((int) $t['lap_ms']);
		$candidates = $this->s->all(
			'SELECT tl.id, tl.lap_ms, tl.end_at FROM telemetry_laps tl
			 WHERE tl.team_id = :team_id AND tl.asset_id = :asset AND tl.partial = 0 AND tl.end_at BETWEEN :from AND :to
				AND NOT EXISTS (SELECT 1 FROM timing_laps x WHERE x.team_id = tl.team_id AND x.telemetry_lap_id = tl.id)',
			['asset' => $t['asset_id'], 'from' => Telemetry::dt($at - $w), 'to' => Telemetry::dt($at + $w)],
		);
		$best = self::nearest($candidates, fn ($c) => Telemetry::dtToMs($c['end_at']), $at);
		if ($best !== null) {
			$this->pair($t, $best);
		}
	}

	/** Pair a new telemetry lap with the official lap that crossed at the same moment. */
	public function matchTelemetryLap(array $lap): void {
		if ($lap['asset_id'] === null || (int) $lap['partial'] === 1) {
			return;
		}
		if ($this->s->value('SELECT id FROM timing_laps WHERE team_id = :team_id AND telemetry_lap_id = :lap', ['lap' => $lap['id']]) !== null) {
			return;
		}
		$end = Telemetry::dtToMs($lap['end_at']);
		$at = $end - $this->clockOffset($lap['asset_id'], $lap['end_at']);
		$w = self::window($lap['lap_ms'] === null ? null : (int) $lap['lap_ms']);
		$candidates = $this->s->all(
			'SELECT * FROM timing_laps WHERE team_id = :team_id AND asset_id = :asset AND telemetry_lap_id IS NULL AND crossed_at BETWEEN :from AND :to',
			['asset' => $lap['asset_id'], 'from' => Telemetry::dt($at - $w), 'to' => Telemetry::dt($at + $w)],
		);
		$best = self::nearest($candidates, fn ($c) => Telemetry::dtToMs($c['crossed_at']), $at);
		if ($best !== null) {
			$this->pair($best, $lap);
		}
	}

	private function pair(array $t, array $lap): void {
		$this->s->execute(
			'UPDATE timing_laps SET telemetry_lap_id = :lap, telemetry_lap_ms = :ms, lap_delta_ms = :delta, clock_offset_ms = :offset, updated_at = UTC_TIMESTAMP()
			 WHERE id = :id AND team_id = :team_id AND telemetry_lap_id IS NULL',
			[
				'id' => $t['id'],
				'lap' => $lap['id'],
				'ms' => $lap['lap_ms'],
				'delta' => $lap['lap_ms'] === null ? null : (int) $lap['lap_ms'] - (int) $t['lap_ms'],
				'offset' => Telemetry::dtToMs($lap['end_at']) - Telemetry::dtToMs($t['crossed_at']),
			],
		);
	}

	private static function nearest(array $rows, callable $msOf, int $at): ?array {
		$best = null;
		$bestD = PHP_INT_MAX;
		foreach ($rows as $r) {
			$d = abs($msOf($r) - $at);
			if ($d < $bestD) {
				[$best, $bestD] = [$r, $d];
			}
		}
		return $best;
	}

	// ── Filling the lap log ─────────────────────────────────────────────────

	/**
	 * Put one official lap on the sheet's lap log. Its row is, in order:
	 *   1. the row telemetry filled from the same crossing;
	 *   2. a row the crew typed at the line (its clock time from 5 s before the
	 *      crossing to half a lap after, as typing takes a moment);
	 *   3. by lap number: as many rows on from the last official row as laps
	 *      on from its lap; for the first, the first empty row after the
	 *      point fill was switched on, else a new row at the end.
	 * Official timing writes the lap time (and the lap clock if blank); the
	 * rest of the row is kept. Returns true when filled, a string when it
	 * can't (why), false when there's nothing to do.
	 */
	public function fill(string $planId, array $t): bool|string {
		return Telemetry::ingestTransaction($this->s, function () use ($planId, $t) {
			$plan = $this->s->one('SELECT * FROM strategy_plans WHERE id = :id AND team_id = :team_id FOR UPDATE', ['id' => $planId]);
			if ($plan === null || (int) $plan['timing_fill'] !== 1 || ($plan['timing_from_at'] !== null && $plan['timing_from_at'] > $t['crossed_at'])) {
				return false;
			}
			if ($plan['timing_session'] !== null && $plan['timing_session'] !== $t['session_key']) {
				return 'This run sheet fills from an earlier timing session; Race Monitor now shows ' . ($t['session_name'] ?: 'another') . '. Switch fill off and on to follow the new one.';
			}
			if ($this->s->value('SELECT id FROM strategy_laps WHERE team_id = :team_id AND timing_lap_id = :t', ['t' => $t['id']]) !== null) {
				return false;
			}
			$rows = $this->s->all('SELECT * FROM strategy_laps WHERE team_id = :team_id AND plan_id = :plan AND deleted_at IS NULL ORDER BY seq', ['plan' => $planId]);
			$crossed = Telemetry::dtToMs($t['crossed_at']);
			$target = null;
			// 1. Telemetry's row for the same crossing.
			if ($t['telemetry_lap_id'] !== null) {
				foreach ($rows as $r) {
					if ($r['telemetry_lap_id'] === $t['telemetry_lap_id'] && $r['timing_lap_id'] === null) {
						$target = $r;
					}
				}
			}
			// 2. A row typed at the line.
			if ($target === null) {
				$late = min(60000, intdiv((int) $t['lap_ms'], 2));
				$typed = array_filter($rows, fn ($r) => $r['timing_lap_id'] === null && $r['telemetry_lap_id'] === null && $r['entered_ms'] !== null
					&& (int) $r['entered_ms'] >= $crossed - 5000 && (int) $r['entered_ms'] <= $crossed + $late);
				$target = self::nearest($typed, fn ($r) => (int) $r['entered_ms'], $crossed);
			}
			// 3. By lap number.
			$maxSeq = $rows ? (int) max(array_column($rows, 'seq')) : 0;
			$seq = $target !== null ? (int) $target['seq'] : null;
			if ($seq === null) {
				$prev = $this->s->one(
					'SELECT sl.seq, tl.lap_no FROM strategy_laps sl JOIN timing_laps tl ON tl.id = sl.timing_lap_id AND tl.team_id = sl.team_id
					 WHERE sl.team_id = :team_id AND sl.plan_id = :plan AND sl.deleted_at IS NULL AND tl.session_key = :session AND tl.lap_no < :lap
					 ORDER BY tl.lap_no DESC LIMIT 1',
					['plan' => $planId, 'session' => $t['session_key'], 'lap' => $t['lap_no']],
				);
				if ($prev !== null) {
					$seq = (int) $prev['seq'] + (int) $t['lap_no'] - (int) $prev['lap_no'];
				} else {
					$base = (int) $plan['timing_seq_base'];
					foreach ($rows as $r) {
						if ((int) $r['seq'] > $base && $r['timing_lap_id'] === null && $r['telemetry_lap_id'] === null && $r['lap_ms'] === null) {
							$seq = (int) $r['seq'];
							break;
						}
					}
					$seq ??= max($maxSeq, $base) + 1;
				}
				foreach ($rows as $r) {
					if ((int) $r['seq'] === $seq) {
						$target = $r;
					}
				}
				if ($target !== null && $target['timing_lap_id'] !== null) {
					// That row has another official lap: never take it over.
					$target = null;
					$seq = $maxSeq + 1;
				}
			}
			$values = [
				'lap_ms' => (int) $t['lap_ms'],
				'lap_source' => self::OFFICIAL,
				'timing_lap_id' => $t['id'],
				'entered_ms' => $target['entered_ms'] ?? $crossed,
			];
			// The flag over the lap, as telemetry sets it (LapFlags): not on a pace lap, nor
			// on a telemetry row whose flag the crew has since changed.
			$tl = $t['telemetry_lap_id'] === null ? null : $this->s->one('SELECT session_id FROM telemetry_laps WHERE id = :id AND team_id = :team_id', ['id' => $t['telemetry_lap_id']]);
			$raceFlag = (new LapFlags($this->s))->forLap($plan, $tl['session_id'] ?? null, $crossed - (int) $t['lap_ms'], $crossed);
			// With no flag data yet the row is still race control's (it keeps the sheet's
			// flag): LapFlags::rejudge picks up the flags that arrive later.
			if (($target['flag'] ?? null) !== 'P' && !($target !== null && $target['telemetry_lap_id'] !== null && (int) $target['telemetry_flag'] === 0)) {
				$values += ($raceFlag !== null ? ['flag' => $raceFlag] : []) + ['telemetry_flag' => 1];
			}
			if ($target !== null) {
				Telemetry::write($this->s, 'strategy_laps', $target['id'], $values);
			} else {
				$before = null;
				foreach ($rows as $r) {
					if ((int) $r['seq'] < $seq) {
						$before = $r;
					}
				}
				// Official laps are race laps: never a pace row's flag.
				$flag = $before['flag'] ?? 'G';
				$flag = $flag === 'P' ? 'G' : $flag;
				for ($missed = $maxSeq + 1; $missed < $seq; $missed++) {
					$this->s->insert('strategy_laps', ['plan_id' => $planId, 'seq' => $missed, 'flag' => $flag, 'telemetry_placeholder' => 1,
						'driver_person_id' => LapDriver::forNewRow($this->s, $planId, $missed)], false);
				}
				$this->s->insert('strategy_laps', $values + ['plan_id' => $planId, 'seq' => $seq, 'flag' => $flag,
					'driver_person_id' => LapDriver::forNewRow($this->s, $planId, $seq)], false);
			}
			$this->s->execute(
				'UPDATE strategy_plans SET revision = revision + 1, timing_session = COALESCE(timing_session, :session) WHERE id = :id AND team_id = :team_id',
				['id' => $planId, 'session' => $t['session_key']],
			);
			return true;
		});
	}

	/**
	 * Where a saved row's lap time came from. Unchanged from what's stored:
	 * the stored source. Changed (or new): the crew's, so manual.
	 */
	public static function sourceAfterSave(?int $lapMs, ?array $existing): ?string {
		if ($lapMs === null) {
			return null;
		}
		if ($existing !== null && $existing['lap_ms'] !== null && (int) $existing['lap_ms'] === $lapMs && $existing['lap_source'] !== null) {
			return $existing['lap_source'];
		}
		return self::MANUAL;
	}
}
