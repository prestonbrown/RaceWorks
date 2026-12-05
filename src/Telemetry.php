<?php
declare(strict_types=1);

namespace RaceWorks;

use RaceWorks\Core\Db;
use RaceWorks\Core\Scope;
use RaceWorks\Core\Units;
use RaceWorks\Core\Uuid;

/**
 * Live telemetry from Podium, as sent by the podium-tap bridge.
 *
 * A batch is {"v": 1, "batch_id", "sent_utc", "event_device_id", "items": [...]}
 * where each item is a "session" (device, event and channel list), a "sample"
 * (every channel at one instant) or a "lap" (one completed lap with its time,
 * fuel readings and per-channel stats). The bridge re-sends a batch until it
 * gets a 2xx, so every write here is safe to repeat: sessions are keyed by
 * Podium's event-device id, laps by the time they ended, samples by their time.
 *
 * Completed laps also fill the strategy lap log when the car's plan has
 * the Telemetry light switched on (see fillStrategy()).
 */
final class Telemetry {
	public const MAX_ITEMS = 20000;
	/** Samples closer together than this to the last one kept are dropped (~1 Hz). */
	public const SAMPLE_GAP_MS = 900;
	private const MIN_UTC_MS = 946684800000;   // 2000-01-01
	private const MAX_UTC_MS = 4102444800000;  // 2100-01-01

	public function __construct(private Scope $s) {
	}

	// ── Keys ──────────────────────────────────────────────────────────────────

	public static function newKey(): string {
		return 'rwt_' . bin2hex(random_bytes(24));
	}

	public static function keyHash(string $raw): string {
		return hash('sha256', $raw);
	}

	/** The unrevoked key row for a raw key, or null. Records when it was last used. */
	public static function keyFor(Db $db, ?string $raw): ?array {
		$raw = trim((string) $raw);
		if ($raw === '' || strlen($raw) > 200) {
			return null;
		}
		$key = $db->one('SELECT id, team_id FROM telemetry_keys WHERE key_hash = :h AND revoked_at IS NULL', ['h' => self::keyHash($raw)]);
		if ($key !== null) {
			$db->run('UPDATE telemetry_keys SET last_used_at = :now WHERE id = :id', ['now' => gmdate('Y-m-d H:i:s'), 'id' => $key['id']]);
		}
		return $key;
	}

	/**
	 * Decode a request body (gzip or plain JSON) into a batch array, or null
	 * when it isn't JSON or is over $maxBytes once unzipped. Unzipping goes
	 * in chunks and stops at the limit, so a small body that would inflate
	 * to gigabytes can't exhaust memory.
	 */
	public static function decodeBody(string $body, ?string $encoding, int $maxBytes = 10_000_000): ?array {
		if (stripos((string) $encoding, 'gzip') !== false || str_starts_with($body, "\x1f\x8b")) {
			$ctx = @inflate_init(ZLIB_ENCODING_GZIP);
			if ($ctx === false) {
				return null;
			}
			$out = '';
			foreach (str_split($body, 8192) as $chunk) {
				$part = @inflate_add($ctx, $chunk, ZLIB_SYNC_FLUSH);
				if ($part === false) {
					return null;
				}
				$out .= $part;
				if (strlen($out) > $maxBytes) {
					return null;
				}
			}
			$body = $out;
		} elseif (strlen($body) > $maxBytes) {
			return null;
		}
		$batch = json_decode($body, true);
		return is_array($batch) ? $batch : null;
	}

	// ── Ingest ────────────────────────────────────────────────────────────────

	/**
	 * Store one batch. Malformed batches throw \InvalidArgumentException;
	 * malformed items inside a good batch are skipped and counted as ignored.
	 *
	 * @return array{samples: int, samples_dropped: int, flags: int, laps: int, filled: int, ignored: int}
	 */
	public function ingest(array $batch): array {
		$edId = $batch['event_device_id'] ?? null;
		$items = $batch['items'] ?? null;
		if (!is_string($edId) || !preg_match('/^[A-Za-z0-9-]{1,64}$/', $edId) || !is_array($items) || !array_is_list($items)) {
			throw new \InvalidArgumentException('A batch needs event_device_id and a list of items.');
		}
		if (count($items) > self::MAX_ITEMS) {
			throw new \InvalidArgumentException('At most ' . self::MAX_ITEMS . ' items per batch.');
		}
		// A batch that doesn't name its podium-tap install counts as one more
		// install ('') rather than whichever one the session follows.
		$bridge = is_string($batch['bridge_id'] ?? null) && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $batch['bridge_id']) ? $batch['bridge_id'] : '';
		$counts = ['samples' => 0, 'samples_dropped' => 0, 'flags' => 0, 'laps' => 0, 'filled' => 0, 'pit_stops' => 0, 'ignored' => 0];

		// First the batch itself (session, samples, laps) in one transaction;
		// then each lap fills the run sheet in a transaction of its own that
		// starts by locking the sheet (fill()).
		$fills = [];
		$sessionAsset = null;
		$pitAssets = [];
		self::ingestTransaction($this->s, function () use ($edId, $items, $bridge, &$counts, &$fills, &$sessionAsset, &$pitAssets) {
			$sessionItem = null;
			foreach ($items as $item) {
				if (is_array($item) && ($item['kind'] ?? null) === 'session') {
					$sessionItem = $item;
				}
			}
			$session = $this->session($edId, $sessionItem);
			$fuelFromThisBridge = $this->pinBridge($session, $bridge);
			$sessionAsset = $session['asset_id'];
			$lastSampleMs = $this->lastSampleMs($session['id']);
			$seenMs = null;

			foreach ($items as $item) {
				$kind = is_array($item) ? ($item['kind'] ?? null) : null;
				if ($kind === 'sample') {
					$utc = self::utcMs($item['utc'] ?? null);
					$data = $item['data'] ?? null;
					if ($utc === null || !is_array($data)) {
						$counts['ignored']++;
						continue;
					}
					$seenMs = max($seenMs ?? $utc, $utc);
					if ($lastSampleMs !== null && $utc - $lastSampleMs < self::SAMPLE_GAP_MS) {
						$counts['samples_dropped']++;
						continue;
					}
					$this->s->execute(
						'INSERT IGNORE INTO telemetry_samples (session_id, at, team_id, data_json) VALUES (:session, :at, :team_id, :data)',
						['session' => $session['id'], 'at' => self::dt($utc), 'data' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)],
					);
					$lastSampleMs = $utc;
					$counts['samples']++;
				} elseif ($kind === 'flag') {
					if (!$this->flag($session, $item)) {
						$counts['ignored']++;
						continue;
					}
					$counts['flags']++;
				} elseif ($kind === 'lap') {
					$lap = $this->lap($session, $item, $bridge, $fuelFromThisBridge);
					if ($lap === null) {
						$counts['ignored']++;
						continue;
					}
					$counts['laps']++;
					if (!empty($lap['is_new'])) {
						// Pair it with official timing's lap for the same crossing.
						(new Timing($this->s))->matchTelemetryLap($lap);
					}
					$seenMs = max($seenMs ?? 0, self::utcMs($item['end_utc']));
					if ($session['asset_id'] !== null) {
						$fills[] = [$lap, $session['asset_id'], $fuelFromThisBridge];
					}
				} elseif ($kind === 'pit_stop') {
					if (!$this->pitStop($session, $item, $bridge)) {
						$counts['ignored']++;
						continue;
					}
					$counts['pit_stops']++;
					$pitAssets[$session['asset_id']] = true;
				} elseif ($kind !== 'session') {
					$counts['ignored']++;
				}
			}
			if ($seenMs !== null) {
				$this->s->execute(
					'UPDATE telemetry_sessions SET last_seen_at = GREATEST(COALESCE(last_seen_at, :at), :at) WHERE id = :id AND team_id = :team_id',
					['id' => $session['id'], 'at' => self::dt($seenMs)],
				);
			}
		});
		// Laps held for a race's official lap 1 go first when they can be decided now (lap 1 is in, or the wait is over): any batch checks.
		// The batch's own laps are stored by now, so the release fills them with the held ones, in order, in one locked transaction:
		// lap 1 arriving between the two can't put rows out of order.
		$released = [];
		foreach (array_unique(array_filter([...array_column($fills, 1), $sessionAsset])) as $assetId) {
			$releasedNow = $this->releaseHeldForAsset($assetId);
			if ($releasedNow) {
				// Released laps are new rows a stored pit stop may belong on.
				$pitAssets[$assetId] = true;
			}
			$released = array_merge($released, $releasedNow);
		}
		$counts['filled'] += count(array_intersect($released, array_column(array_column($fills, 0), 'id')));
		foreach ($fills as [$lap, $assetId, $fuelOk]) {
			if (in_array($lap['id'], $released, true)) {
				continue;
			}
			if ($this->fill($lap, $assetId, $fuelOk)) {
				$counts['filled']++;
			}
			$pitAssets[$assetId] = true;
		}
		// After the laps, so a stop the refuel count already ticked is seen as ticked.
		foreach (array_keys($pitAssets) as $assetId) {
			$this->applyPitStops((string) $assetId);
		}
		return $counts;
	}

	/**
	 * Telemetry laps of the car not on a run sheet yet that the green gate may
	 * have held: from half an hour before the sheet's scheduled green (or its
	 * fill switch-on, if later), oldest first.
	 *
	 * @return list<array>
	 */
	private function pendingLaps(array $plan, string $assetId): array {
		$from = max((new StartGate($this->s))->pendingFrom($plan), $plan['telemetry_from_at'] ? self::dtToMs((string) $plan['telemetry_from_at']) : 0);
		// Left out: a race lap no crossing paired with that official timing has crossed well past (Timing::unpairedPlan's
		// 'leave' with margin for the clock offset), as nothing can still place it. Paired laps stay, to fill when their row comes.
		$left = (int) $plan['timing_fill'] !== 1 ? '' : '
				AND NOT (NOT EXISTS (SELECT 1 FROM timing_laps x WHERE x.team_id = tl.team_id AND x.telemetry_lap_id = tl.id)
					AND EXISTS (SELECT 1 FROM timing_laps x WHERE x.team_id = tl.team_id AND x.asset_id = tl.asset_id AND x.crossed_at > tl.end_at + INTERVAL ' . self::LEFT_MARGIN_S . ' SECOND)
					AND EXISTS (SELECT 1 FROM timing_laps x WHERE x.team_id = tl.team_id AND x.asset_id = tl.asset_id
						AND x.crossed_at BETWEEN tl.end_at - INTERVAL ' . intdiv(Timing::OFFICIAL_LIVE_MS, 1000) . ' SECOND AND tl.end_at))';
		// The newest PENDING_MAX, oldest first: laps that can't be placed yet don't keep new ones from filling.
		return array_reverse($this->s->all(
			'SELECT tl.*, ts.fuel_bridge_id FROM telemetry_laps tl JOIN telemetry_sessions ts ON ts.id = tl.session_id AND ts.team_id = tl.team_id
			 WHERE tl.team_id = :team_id AND tl.asset_id = :asset AND tl.partial = 0 AND tl.end_at >= :from
				AND NOT EXISTS (SELECT 1 FROM strategy_laps sl WHERE sl.team_id = tl.team_id AND sl.telemetry_lap_id = tl.id)' . $left . '
			 ORDER BY tl.end_at DESC LIMIT ' . self::PENDING_MAX,
			['asset' => $assetId, 'from' => self::dt($from)],
		));
	}

	/** How far past a lap's end (s) official timing's crossing shows it has gone past the lap, whatever the clock offset. */
	private const LEFT_MARGIN_S = 60;
	/** The most laps one batch re-tries. */
	public const PENDING_MAX = 60;

	/** Sheets of the car (fill on, following a Race Monitor race) from half an hour before their start to half an hour after their session ends. */
	private function holdingPlans(string $assetId, ?string $planId = null): array {
		return $this->s->all(
			"SELECT sp.* FROM strategy_plans sp JOIN event_entries en ON en.id = sp.entry_id AND en.team_id = sp.team_id JOIN events e ON e.id = sp.event_id AND e.team_id = sp.team_id
			 WHERE sp.team_id = :team_id AND en.asset_id = :asset AND sp.telemetry_fill = 1 AND e.race_monitor_race IS NOT NULL AND e.race_monitor_race <> ''
				AND sp.race_start_at IS NOT NULL AND sp.race_start_at <= DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 MINUTE)
				AND DATE_ADD(sp.race_start_at, INTERVAL (sp.race_length_ms DIV 1000) + 1800 SECOND) >= UTC_TIMESTAMP()"
				. ($planId === null ? '' : ' AND sp.id = :plan'),
			['asset' => $assetId] + ($planId === null ? [] : ['plan' => $planId]),
		);
	}

	/**
	 * Decide the laps the start gate held for this car, now that something may
	 * have changed (lap 1 came, the wait ran out, or more of the batch is in):
	 * in order, as they would have filled. Per sheet, in one transaction that
	 * starts by locking the plan row, as fill() does, so no lap fills between.
	 */
	public function releaseHeldForAsset(string $assetId, ?string $planId = null): array {
		$filled = [];
		foreach ($this->holdingPlans($assetId, $planId) as $plan) {
			// Nothing waiting: no lock, no re-judging.
			if ($this->pendingLaps($plan, $assetId) === []) {
				continue;
			}
			$filled = array_merge($filled, self::ingestTransaction($this->s, function () use ($plan, $assetId) {
				$locked = $this->s->one('SELECT * FROM strategy_plans WHERE id = :id AND team_id = :team_id FOR UPDATE', ['id' => $plan['id']]);
				$ids = [];
				foreach ($locked === null ? [] : $this->pendingLaps($locked, $assetId) as $lap) {
					if ($this->fill($lap, $assetId, $lap['bridge_id'] === $lap['fuel_bridge_id'])) {
						$ids[] = $lap['id'];
					}
				}
				return $ids;
			}));
		}
		return $filled;
	}

	/**
	 * Run $fn in the transaction a batch is stored in: READ COMMITTED, so its
	 * reads see what was committed meanwhile.
	 *
	 * MySQL refuses writes under READ COMMITTED when the binary log is on in
	 * STATEMENT format; then it stays REPEATABLE READ. Filling the run sheet
	 * is correct either way: it runs in its own transaction that starts by
	 * locking the plan row, so its reads (and REPEATABLE READ's snapshot,
	 * taken at the first plain read) come after every lap save before it.
	 */
	public static function ingestTransaction(Scope $s, callable $fn): mixed {
		$pdo = $s->db()->pdo();
		if (!$pdo->inTransaction() && self::readCommittedOk($s)) {
			$pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
		}
		return $s->transaction($fn);
	}

	private static ?bool $readCommittedOk = null;

	private static function readCommittedOk(Scope $s): bool {
		if (self::$readCommittedOk === null) {
			$vars = $s->db()->one('SELECT @@log_bin AS log_bin, @@binlog_format AS binlog_format');
			self::$readCommittedOk = self::readCommittedSafe((string) ($vars['log_bin'] ?? '0'), (string) ($vars['binlog_format'] ?? ''));
		}
		return self::$readCommittedOk;
	}

	/**
	 * Whether READ COMMITTED can write with this binary log setting. MIXED is
	 * fine: MySQL logs those statements row-based by itself.
	 */
	public static function readCommittedSafe(string $logBin, string $binlogFormat): bool {
		return !in_array(strtoupper($logBin), ['1', 'ON'], true) || strtoupper($binlogFormat) !== 'STATEMENT';
	}

	/**
	 * The podium-tap install whose fuel counts this session uses: the first
	 * one seen (claimed with a conditional UPDATE, so two laptops starting at
	 * once can't both win). Returns whether this batch's install is it;
	 * another one (a second laptop following the same car) is noted for the
	 * status line.
	 */
	private function pinBridge(array &$session, string $bridge): bool {
		if ($session['fuel_bridge_id'] === null) {
			$this->s->execute('UPDATE telemetry_sessions SET fuel_bridge_id = :b WHERE id = :id AND team_id = :team_id AND fuel_bridge_id IS NULL',
				['id' => $session['id'], 'b' => $bridge]);
			$session['fuel_bridge_id'] = $this->s->value('SELECT fuel_bridge_id FROM telemetry_sessions WHERE id = :id AND team_id = :team_id', ['id' => $session['id']]);
		}
		if ($session['fuel_bridge_id'] === $bridge) {
			return true;
		}
		$this->s->execute('UPDATE telemetry_sessions SET other_bridge_at = :now WHERE id = :id AND team_id = :team_id',
			['id' => $session['id'], 'now' => self::dt((int) floor(microtime(true) * 1000))]);
		return false;
	}

	/** Find or create the session row, applying a session item's details when there is one. */
	private function session(string $edId, ?array $item): array {
		$row = $this->s->one('SELECT * FROM telemetry_sessions WHERE team_id = :team_id AND podium_event_device_id = :ed', ['ed' => $edId]);
		$data = [];
		if ($item !== null) {
			$device = is_array($item['device'] ?? null) ? $item['device'] : [];
			$event = is_array($item['event'] ?? null) ? $item['event'] : [];
			$data = [
				'podium_device_id' => self::str($device['id'] ?? null, 64),
				'podium_streaming_key' => self::str($device['streamingKey'] ?? null, 64),
				'device_name' => self::str($device['name'] ?? null, 120),
				'event_name' => self::str($event['name'] ?? null, 160),
				'channels_json' => is_array($item['channels'] ?? null) ? json_encode($item['channels'], JSON_UNESCAPED_SLASHES) : null,
				'started_at' => self::isoToDt($item['start_time'] ?? null),
			];
		}
		if ($row === null) {
			$id = $this->s->insert('telemetry_sessions', $data + ['podium_event_device_id' => $edId], false);
			$row = $this->s->find('telemetry_sessions', $id);
		} elseif ($data) {
			$this->s->update('telemetry_sessions', $row['id'], $data, false);
			$row = array_merge($row, $data);
		}
		// Link to the car every time, so setting a car's Podium device later
		// (or moving the logger to another car) takes effect on the next batch.
		$assetId = $this->assetFor($row['podium_device_id'], $row['podium_streaming_key']);
		if ($assetId !== $row['asset_id'] && ($assetId !== null || $item !== null)) {
			$this->s->update('telemetry_sessions', $row['id'], ['asset_id' => $assetId], false);
			$row['asset_id'] = $assetId;
		}
		return $row;
	}

	private function assetFor(?string $deviceId, ?string $streamingKey): ?string {
		$candidates = array_values(array_filter([$deviceId, $streamingKey], fn ($v) => $v !== null && $v !== ''));
		if (!$candidates) {
			return null;
		}
		// Device id first: when the id and the streaming key match two
		// different cars, the id is the one Podium can't reuse.
		return $this->s->value(
			'SELECT id FROM assets WHERE team_id = :team_id AND podium_device IN (:a, :b) ORDER BY podium_device = :a DESC LIMIT 1',
			['a' => $candidates[0], 'b' => $candidates[1] ?? $candidates[0]],
		);
	}

	private function lastSampleMs(string $sessionId): ?int {
		$at = $this->s->value('SELECT MAX(at) FROM telemetry_samples WHERE team_id = :team_id AND session_id = :s', ['s' => $sessionId]);
		return $at === null ? null : self::dtToMs((string) $at);
	}

	/** How a flag period is shown; see migration 021. */
	public const FLAG_LEVELS = ['green', 'yellow', 'purple', 'red', 'black', 'white', 'checkered', 'blue', 'warn', 'info', 'none'];

	/** Full-track levels that make a lap a caution lap (Y; red and black make it R and B); the others that make it green. Anything else says nothing. */
	private const CAUTION_LEVELS = ['yellow', 'purple', 'red', 'black'];
	private const GREEN_LEVELS = ['green', 'white', 'checkered', 'info'];

	/** Store the start of a flag period; false if the item is unusable. Re-sent starts are ignored. */
	private function flag(array $session, array $item): bool {
		$startMs = self::utcMs($item['start_utc'] ?? null);
		$scope = $item['scope'] ?? null;
		$state = $item['state'] ?? null;
		$level = $item['level'] ?? null;
		if ($startMs === null || !in_array($scope, ['track', 'car', 'device', 'local'], true)
			|| !is_string($state) || !preg_match('/^[a-z0-9_]{1,32}$/', $state) || !in_array($level, self::FLAG_LEVELS, true)) {
			return false;
		}
		$code = filter_var($item['code'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => -2147483648, 'max_range' => 2147483647]]);
		$this->s->execute(
			'INSERT IGNORE INTO telemetry_flags (session_id, scope, started_at, team_id, state, label, level, code)
			 VALUES (:session, :scope, :at, :team_id, :state, :label, :level, :code)',
			['session' => $session['id'], 'scope' => $scope, 'at' => self::dt($startMs), 'state' => $state,
				'label' => self::str($item['label'] ?? null, 80) ?? $state, 'level' => $level, 'code' => $code === false ? null : $code],
		);
		return true;
	}

	/**
	 * A session's flag periods, oldest first: each with start_ms and end_ms
	 * (when the next period of its scope started; null while it lasts). A
	 * period repeating the state before it (a bridge restart sends the
	 * current state again) is folded into that one.
	 *
	 * @param string[] $scopes
	 * @return list<array{scope: string, state: string, label: string, level: string, start_ms: int, end_ms: ?int}>
	 */
	public function flagPeriods(string $sessionId, array $scopes = ['track', 'car', 'device']): array {
		if (!$scopes) {
			return [];
		}
		$in = [];
		$params = ['s' => $sessionId];
		foreach (array_values($scopes) as $i => $scope) {
			$in[] = ":scope{$i}";
			$params["scope{$i}"] = $scope;
		}
		$rows = $this->s->all(
			'SELECT scope, state, label, level, started_at FROM telemetry_flags
			 WHERE team_id = :team_id AND session_id = :s AND scope IN (' . implode(', ', $in) . ') ORDER BY started_at, scope',
			$params,
		);
		$out = [];
		$open = [];   // scope => index in $out of its latest period
		foreach ($rows as $r) {
			$ms = self::dtToMs((string) $r['started_at']);
			$prev = $open[$r['scope']] ?? null;
			if ($prev !== null && $out[$prev]['state'] === $r['state']) {
				continue;
			}
			if ($prev !== null) {
				$out[$prev]['end_ms'] = $ms;
			}
			$open[$r['scope']] = count($out);
			$out[] = ['scope' => $r['scope'], 'state' => $r['state'], 'label' => $r['label'], 'level' => $r['level'], 'start_ms' => $ms, 'end_ms' => null];
		}
		return $out;
	}

	/**
	 * A lap's flag from the full-track periods over it: R when a red flag
	 * was out at any time in it (session stopped), else B for a black flag
	 * to every car; otherwise G or Y when it was one throughout, GY when it
	 * started green and saw a caution, YG when it started under caution and
	 * went green.
	 * Null when no period says (no flag data, or only "no flag" states).
	 *
	 * @param list<array{scope: string, level: string, start_ms: int, end_ms: ?int}> $periods
	 */
	public static function lapFlag(array $periods, int $startMs, int $endMs): ?string {
		$seen = [];
		$stopped = null;   // 'R' or 'B': the lap is that whatever else it saw
		foreach ($periods as $p) {
			if ($p['scope'] !== 'track' || !self::overlaps($p, $startMs, $endMs)) {
				continue;
			}
			if ($p['level'] === 'red') {
				$stopped = 'R';
			} elseif ($p['level'] === 'black' && $stopped === null) {
				$stopped = 'B';
			}
			if (in_array($p['level'], self::CAUTION_LEVELS, true)) {
				$seen[] = 'Y';
			} elseif (in_array($p['level'], self::GREEN_LEVELS, true)) {
				$seen[] = 'G';
			}
		}
		if ($stopped !== null) {
			return $stopped;
		}
		if (!$seen) {
			return null;
		}
		// A caution that came and went within the lap still makes it GY: not a green-flag lap.
		if (count(array_unique($seen)) === 1) {
			return $seen[0];
		}
		return $seen[0] === 'G' ? 'GY' : 'YG';
	}

	/** Whether a flag period was out at any time during [$startMs, $endMs). */
	private static function overlaps(array $period, int $startMs, int $endMs): bool {
		return $period['start_ms'] < $endMs && ($period['end_ms'] === null || $period['end_ms'] > $startMs);
	}

	/** Upsert one lap item; returns the stored row, or null if the item is unusable. */
	private function lap(array $session, array $item, string $bridge, bool $fuelBridge): ?array {
		$endMs = self::utcMs($item['end_utc'] ?? null);
		$lapNo = filter_var($item['lap'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1_000_000]]);
		if ($endMs === null || $lapNo === false) {
			return null;
		}
		$startMs = self::utcMs($item['start_utc'] ?? null);
		$seconds = $item['lap_time_s'] ?? null;
		$lapMs = is_numeric($seconds) && $seconds > 0 && $seconds < 86400 ? (int) round($seconds * 1000) : null;
		$data = [
			'lap_no' => $lapNo,
			'lap_ms' => $lapMs,
			'lap_time_source' => self::str($item['lap_time_source'] ?? null, 10),
			'start_at' => $startMs === null ? null : self::dt($startMs),
			'end_at' => self::dt($endMs),
			'partial' => empty($item['partial']) ? 0 : 1,
			'laps_skipped' => max(0, min(1000, (int) ($item['laps_skipped'] ?? 0))),
			'fuel_json' => is_array($item['fuel'] ?? null) ? json_encode($item['fuel'], JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) : null,
			'stats_json' => is_array($item['stats'] ?? null) ? json_encode($item['stats'], JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) : null,
		];
		$existing = $this->s->one(
			'SELECT * FROM telemetry_laps WHERE team_id = :team_id AND session_id = :s AND end_at = :end',
			['s' => $session['id'], 'end' => $data['end_at']],
		);
		if ($existing !== null) {
			// Two laptops following one car send the same lap: the fuel
			// laptop's copy wins, so its fuel counts stay consistent lap to lap.
			if ($existing['bridge_id'] === $bridge || $fuelBridge) {
				$this->s->update('telemetry_laps', $existing['id'], $data + ['bridge_id' => $bridge], false);
				$existing = array_merge($existing, $data, ['bridge_id' => $bridge]);
			}
			return $existing + ['is_new' => false];
		}
		$id = $this->s->insert('telemetry_laps', $data + ['session_id' => $session['id'], 'asset_id' => $session['asset_id'], 'bridge_id' => $bridge], false);
		return $this->s->find('telemetry_laps', $id) + ['is_new' => true];
	}

	// ── Pit stops ─────────────────────────────────────────────────────────────

	/**
	 * Store a pit_stop item (the car stopped in the pit box and drove off),
	 * once per car and start. False when the item is unusable or the session
	 * has no car.
	 */
	private function pitStop(array $session, array $item, string $bridge): bool {
		$startMs = self::utcMs($item['start_utc'] ?? null);
		$endMs = self::utcMs($item['end_utc'] ?? null);
		if ($session['asset_id'] === null || $startMs === null || $endMs === null || $endMs < $startMs || $endMs - $startMs > 86_400_000) {
			return false;
		}
		$num = fn ($k, $max) => is_numeric($item[$k] ?? null) && abs((float) $item[$k]) <= $max ? round((float) $item[$k], 6) : null;
		// A refuel the refuel count already kept for this stop becomes this
		// record (keeping its count and fuel after), to be placed again by
		// the stop's own times; unless the tick it made is gone (the crew
		// unticked it): then it stays as it is, placed.
		$refuel = empty($item['refuel']) ? null : $this->s->one(
			'SELECT id, applied_at, strategy_lap_id FROM telemetry_pit_stops WHERE team_id = :team_id AND asset_id = :asset AND source = \'refuel\'
			 AND start_at BETWEEN :early AND :late ORDER BY start_at LIMIT 1',
			['asset' => $session['asset_id'], 'early' => self::dt($startMs - self::SAME_STOP_AFTER_S * 1000), 'late' => self::dt($endMs + self::SAME_STOP_BEFORE_S * 1000)],
		);
		if ($refuel !== null) {
			$ticked = $refuel['strategy_lap_id'] === null ? null
				: $this->s->value('SELECT is_pit FROM strategy_laps WHERE id = :id AND team_id = :team_id', ['id' => $refuel['strategy_lap_id']]);
			$again = $refuel['applied_at'] === null || (int) $ticked === 1;
			$this->s->execute(
				'UPDATE IGNORE telemetry_pit_stops SET source = \'bridge\', session_id = :session, bridge_id = :bridge, start_at = :start, end_at = :end,
				 trusted = :trusted, used_before_l = COALESCE(used_before_l, :used), lat = :lat, lon = :lon, dist_from_line_m = :dist' . ($again ? ', applied_at = NULL' : '') . '
				 WHERE id = :id AND team_id = :team_id',
				['id' => $refuel['id'], 'session' => $session['id'], 'bridge' => $bridge, 'start' => self::dt($startMs), 'end' => self::dt($endMs),
					'trusted' => empty($item['trusted']) ? 0 : 1, 'used' => self::litres($item['used_before_l'] ?? null, 'L'),
					'lat' => $num('lat', 90), 'lon' => $num('lon', 180), 'dist' => $num('dist_from_line_m', 100000)],
			);
			return true;
		}
		$this->s->execute(
			'INSERT IGNORE INTO telemetry_pit_stops (id, team_id, session_id, asset_id, bridge_id, source, start_at, end_at, refuel, refuel_count, trusted, used_before_l, lat, lon, dist_from_line_m)
			 VALUES (:id, :team_id, :session, :asset, :bridge, :source, :start, :end, :refuel, :count, :trusted, :used, :lat, :lon, :dist)',
			[
				'id' => Uuid::v7(), 'session' => $session['id'], 'asset' => $session['asset_id'], 'bridge' => $bridge, 'source' => 'bridge',
				'start' => self::dt($startMs), 'end' => self::dt($endMs),
				'refuel' => empty($item['refuel']) ? 0 : 1,
				'count' => is_numeric($item['refuel_count'] ?? null) ? (int) $item['refuel_count'] : null,
				'trusted' => empty($item['trusted']) ? 0 : 1,
				'used' => self::litres($item['used_before_l'] ?? null, 'L'),
				'lat' => $num('lat', 90), 'lon' => $num('lon', 180), 'dist' => $num('dist_from_line_m', 100000),
			],
		);
		return true;
	}

	/**
	 * Which row a stop goes on: the first lap whose crossing is at or after
	 * the stop, so the lap whose (previous crossing, its crossing] holds it.
	 * With the box past the line the car crosses, then stops: the stop is in
	 * the next lap (the long one). With it before the line the car stops,
	 * then crosses: the lap in progress. $crossings are in row order, null
	 * for a row with no known crossing (skipped). Null when the stop is after
	 * the last crossing: its lap hasn't posted yet.
	 *
	 * @param list<?int> $crossings
	 */
	public static function stopRowIndex(array $crossings, int $atMs): ?int {
		foreach ($crossings as $i => $c) {
			if ($c !== null && $c >= $atMs) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * A run sheet's rows in order, each with crossing_ms: when its lap ended
	 * on the car's (telemetry's) clock. Official timing's crossing first
	 * (moved by the car's latest clock offset), else the telemetry lap's end,
	 * else when the row was typed.
	 */
	private function stopRows(string $planId, string $assetId): array {
		$rows = $this->s->all(
			'SELECT sl.*, tl.end_at AS tl_end_at, tm.crossed_at AS tm_crossed_at
			 FROM strategy_laps sl
			 LEFT JOIN telemetry_laps tl ON tl.id = sl.telemetry_lap_id AND tl.team_id = sl.team_id
			 LEFT JOIN timing_laps tm ON tm.id = sl.timing_lap_id AND tm.team_id = sl.team_id
			 WHERE sl.team_id = :team_id AND sl.plan_id = :plan AND sl.deleted_at IS NULL ORDER BY sl.seq',
			['plan' => $planId],
		);
		$offset = null;
		foreach ($rows as &$r) {
			if ($r['tm_crossed_at'] !== null) {
				$offset ??= (new Timing($this->s))->latestClockOffset($assetId);
				$r['crossing_ms'] = self::dtToMs((string) $r['tm_crossed_at']) + $offset;
			} elseif ($r['tl_end_at'] !== null) {
				$r['crossing_ms'] = self::dtToMs((string) $r['tl_end_at']);
			} else {
				$r['crossing_ms'] = $r['entered_ms'] !== null ? (int) $r['entered_ms'] : null;
			}
		}
		unset($r);
		return $rows;
	}

	/** Seconds around a stop within which another record of the car is the same stop seen another way. */
	private const SAME_STOP_BEFORE_S = 60;
	private const SAME_STOP_AFTER_S = 60;

	/**
	 * Put the car's stored stops that aren't on a run sheet yet (the bridge's
	 * pit_stop items and the refuels the refuel count found) on the row of the
	 * lap holding the stop's start (stopRowIndex). A stop after the last
	 * crossing waits for the next lap to post (from telemetry or official
	 * timing), up to two days behind the car's newest lap.
	 */
	public function applyPitStops(string $assetId): void {
		$stops = $this->s->all(
			'SELECT * FROM telemetry_pit_stops WHERE team_id = :team_id AND asset_id = :asset AND applied_at IS NULL
			 AND end_at > (SELECT COALESCE(MAX(end_at), :none) FROM telemetry_laps WHERE team_id = :team_id AND asset_id = :asset) - INTERVAL 2 DAY ORDER BY start_at',
			['asset' => $assetId, 'none' => '9999-12-31'],
		);
		foreach ($stops as $stop) {
			$planId = $this->fillPlanId($assetId, $stop['end_at']);
			if ($planId === null) {
				continue;
			}
			self::ingestTransaction($this->s, function () use ($stop, $planId, $assetId) {
				$plan = $this->s->one('SELECT * FROM strategy_plans WHERE id = :id AND team_id = :team_id FOR UPDATE', ['id' => $planId]);
				if ($plan === null || (int) $plan['telemetry_fill'] !== 1 || $plan['telemetry_from_at'] === null || $plan['telemetry_from_at'] > $stop['end_at']) {
					return;
				}
				$rows = $this->stopRows($planId, $assetId);
				$startMs = self::dtToMs($stop['start_at']);
				$endMs = self::dtToMs($stop['end_at']);
				$index = self::stopRowIndex(array_column($rows, 'crossing_ms'), $startMs);
				// Not posted yet, or behind a row with no crossing (a lap telemetry missed): can't be placed yet.
				if ($index === null) {
					return;
				}
				if ($index > 0 && $rows[$index - 1]['crossing_ms'] === null) {
					// Say so on that row once the stop has waited a while: nothing will give it a crossing.
					$gap = $rows[$index - 1];
					if ($gap['notes'] === null && (int) $this->s->value('SELECT created_at < UTC_TIMESTAMP() - INTERVAL ' . self::STOP_WAIT_NOTE_S . ' SECOND FROM telemetry_pit_stops WHERE id = :id AND team_id = :team_id', ['id' => $stop['id']]) === 1) {
						self::write($this->s, 'strategy_laps', $gap['id'], ['notes' => sprintf(self::STOP_WAITING_NOTE, gmdate('H:i:s', intdiv($startMs, 1000)))]);
						$this->s->execute('UPDATE strategy_plans SET revision = revision + 1 WHERE id = :id AND team_id = :team_id', ['id' => $planId]);
					}
					return;
				}
				$target = $rows[$index];
				// The stop is already on the sheet when the target, a lap the stop
				// runs into, or the lap before has a tick (a crew tick on the in-lap
				// when the box is past the line), or the same stop was already put on
				// the sheet from the other source; and a row whose tick the crew changed is theirs.
				$near = [$index => $target, $index - 1 => $rows[$index - 1] ?? null];
				foreach ($rows as $i => $r) {
					if ($i > $index && $r['crossing_ms'] !== null && ($rows[$i - 1]['crossing_ms'] ?? PHP_INT_MAX) < $endMs) {
						$near[$i] = $r;
					}
				}
				$settled = (int) $this->s->value(
					'SELECT COUNT(*) FROM telemetry_pit_stops WHERE team_id = :team_id AND asset_id = :asset AND id <> :id AND applied_at IS NOT NULL
					 AND start_at BETWEEN DATE_SUB(:start, INTERVAL ' . self::SAME_STOP_BEFORE_S . ' SECOND) AND DATE_ADD(:end, INTERVAL ' . self::SAME_STOP_AFTER_S . ' SECOND)',
					['asset' => $assetId, 'id' => $stop['id'], 'start' => $stop['start_at'], 'end' => $stop['end_at']],
				) > 0;
				foreach (array_filter($near) as $r) {
					$settled = $settled || (int) $r['is_pit'] === 1 || (int) $r['telemetry_pit_crew'] === 1;
				}
				// A stop on a pace row (the car sitting on the grid off the racing line) is not a race stop: applied, not ticked.
				if (!$settled && $target['flag'] !== 'P') {
					$values = ['is_pit' => 1, 'full_tank' => 0, 'telemetry_pit' => 1];
					if ((int) $stop['refuel'] === 1) {
						$values['notes'] = $target['notes'] ?? self::REFUEL_NOTE;
						if ($stop['used_before_l'] !== null) {
							// Dash used on a stop row is the reading before the fill; the lap's own
							// (after the fill) is telemetry's until somebody saves the row.
							$values['dash_fuel_used_l'] = $target['created_by'] === null ? $stop['used_before_l'] : ($target['dash_fuel_used_l'] ?? $stop['used_before_l']);
							$values['telemetry_fuel_before_l'] = $stop['used_before_l'];
						}
						if ($stop['used_after_l'] !== null) {
							$values['telemetry_fuel_after_l'] = $stop['used_after_l'];
						}
					}
					self::write($this->s, 'strategy_laps', $target['id'], $values);
					LapDriver::pitTicked($this->s, $target['id']);
					$target['is_pit'] = 1;
					self::reconcile($this->s, $planId);
					$this->s->execute('UPDATE strategy_plans SET revision = revision + 1 WHERE id = :id AND team_id = :team_id', ['id' => $planId]);
				}
				// The row holding the stop's tick: the target, else the near row whose tick settled it.
				$holder = $target;
				foreach (array_filter($near) as $r) {
					$holder = (int) $holder['is_pit'] === 1 || (int) $r['is_pit'] !== 1 ? $holder : $r;
				}
				$this->stampStop($planId, $stop, $holder, $rows, $index);
				// The note a row got while the stop waited behind it is done with.
				$waiting = sprintf(self::STOP_WAITING_NOTE, gmdate('H:i:s', intdiv($startMs, 1000)));
				foreach ($rows as $r) {
					if ($r['notes'] === $waiting) {
						self::write($this->s, 'strategy_laps', $r['id'], ['notes' => null]);
						$this->s->execute('UPDATE strategy_plans SET revision = revision + 1 WHERE id = :id AND team_id = :team_id', ['id' => $planId]);
					}
				}
				$this->s->execute('UPDATE telemetry_pit_stops SET applied_at = UTC_TIMESTAMP() WHERE id = :id AND team_id = :team_id', ['id' => $stop['id']]);
			});
		}
	}

	/** How long a stop waits behind a row with no crossing before the sheet says so. */
	private const STOP_WAIT_NOTE_S = 300;
	public const STOP_WAITING_NOTE = 'pit stop at %s UTC waits: this lap has no crossing time';

	/**
	 * Note on a stop record the row holding its tick ($holder: the lap the
	 * stop is in, or the crew's tick that settled it), and on that row, when
	 * it is the ticked lap the stop is in ($rows[$index]), the stop's time in
	 * its lap: stop_offset_ms from the line before to the car stopping,
	 * stop_ms stood still. The bridge's stop, which saw the car stop and go,
	 * replaces a time from the refuel count (when the level rose).
	 */
	private function stampStop(string $planId, array $stop, array $holder, array $rows, int $index): void {
		$this->s->execute('UPDATE telemetry_pit_stops SET strategy_lap_id = :row WHERE id = :id AND team_id = :team_id', ['row' => $holder['id'], 'id' => $stop['id']]);
		$target = $rows[$index];
		if ($holder['id'] !== $target['id'] || (int) $holder['is_pit'] !== 1 || ($target['stop_offset_ms'] !== null && $stop['source'] !== 'bridge')) {
			return;
		}
		$prev = null;
		for ($i = $index - 1; $i >= 0 && $prev === null; $i--) {
			$prev = $rows[$i]['crossing_ms'];
		}
		if ($prev === null) {
			return;
		}
		$startMs = self::dtToMs($stop['start_at']);
		self::write($this->s, 'strategy_laps', $target['id'], ['stop_offset_ms' => $startMs - $prev, 'stop_ms' => self::dtToMs($stop['end_at']) - $startMs]);
		$this->s->execute('UPDATE strategy_plans SET revision = revision + 1 WHERE id = :id AND team_id = :team_id', ['id' => $planId]);
	}

	/**
	 * Keep a refuel the refuel count found as a stop of the car, at the time
	 * the count went up. One inside the bridge's pit_stop for it is that stop:
	 * the bridge's record takes the count and the fuel after the fill. On the
	 * row the lap filled ($rowId) it is applied there already; otherwise
	 * applyPitStops() puts it on its lap.
	 */
	private function recordRefuel(array $lap, array $fuel, array $plan, ?string $rowId): void {
		$bridge = $this->bridgeStop($lap['asset_id'], $fuel['at_ms']);
		if ($bridge !== null) {
			$this->s->execute(
				'UPDATE telemetry_pit_stops SET used_after_l = :after, refuel_count = COALESCE(:count, refuel_count) WHERE id = :id AND team_id = :team_id',
				['after' => $fuel['after'], 'count' => $fuel['count'], 'id' => $bridge['id']],
			);
			$id = $bridge['id'];
		} else {
			$id = Uuid::v7();
			$this->s->execute(
				'INSERT IGNORE INTO telemetry_pit_stops (id, team_id, session_id, asset_id, bridge_id, source, start_at, end_at, refuel, refuel_count, trusted, used_before_l, used_after_l)
				 VALUES (:id, :team_id, :session, :asset, :bridge, \'refuel\', :at, :at2, 1, :count, :trusted, :before, :after)',
				['id' => $id, 'session' => $lap['session_id'], 'asset' => $lap['asset_id'], 'bridge' => $lap['bridge_id'] ?? null,
					'at' => self::dt($fuel['at_ms']), 'at2' => self::dt($fuel['at_ms']), 'count' => $fuel['count'], 'trusted' => $fuel['before'] !== null ? 1 : 0,
					'before' => $fuel['before'], 'after' => $fuel['after']],
			);
		}
		if ($rowId === null) {
			return;
		}
		$this->s->execute('UPDATE telemetry_pit_stops SET applied_at = COALESCE(applied_at, UTC_TIMESTAMP()) WHERE id = :id AND team_id = :team_id', ['id' => $id]);
		$stop = $this->s->find('telemetry_pit_stops', $id);
		$rows = $this->stopRows($plan['id'], $lap['asset_id']);
		foreach ($rows as $i => $r) {
			if ($r['id'] === $rowId && $stop !== null) {
				$this->stampStop($plan['id'], $stop, $r, $rows, $i);
			}
		}
	}

	/** The bridge's pit_stop with a refuel that a refuel at $atMs falls in (a minute either side), or null. */
	private function bridgeStop(string $assetId, int $atMs): ?array {
		return $this->s->one(
			'SELECT * FROM telemetry_pit_stops WHERE team_id = :team_id AND asset_id = :asset AND source = \'bridge\' AND refuel = 1
			 AND start_at <= :late AND end_at >= :early ORDER BY start_at DESC LIMIT 1',
			['asset' => $assetId, 'late' => self::dt($atMs + self::SAME_STOP_BEFORE_S * 1000), 'early' => self::dt($atMs - self::SAME_STOP_AFTER_S * 1000)],
		);
	}

	// ── Run sheet lap log ─────────────────────────────────────────────────────

	/** What the run sheet's Logger data calls laps that come from telemetry. */
	public const LOGGER_SOURCE = 'Podium live';

	/**
	 * The logger's lap time (GPS timing) replaces a typed stopwatch time.
	 * Set to false to keep typed times instead.
	 */
	public const TYPED_LAP_TIME_WINS = false;

	/** Default channels podium-tap sends for the fuel count (each can be set per car). */
	public const DEFAULT_REFUELS_CHANNEL = 'calc_fuel_refuels';
	/** How far back a partial lap is looked through for the last full lap of its session: an endurance race's length, so a long repair stop followed by a counter reset still ticks its stop. */
	public const PARTIAL_SKIP_S = 21600;
	public const DEFAULT_TRUSTED_CHANNEL = 'calc_fuel_trusted';
	/**
	 * Cumulative refuels taken back with "Undo last refuel"; the refuel count itself never goes down.
	 * A fixed name, unlike the refuels channel: it is podium-tap's own counter with no per-car
	 * mapping, and a car whose refuels channel is renamed has no undo netting (undone reads as 0).
	 */
	public const DEFAULT_UNDONE_CHANNEL = 'calc_fuel_undone';

	/** Channels left out of the logger columns: clocks, not measurements. */
	private const NOT_LOGGER_CHANNELS = ['Utc', 'Interval'];

	/** Note on a row whose lap had fuel go in. */
	public const REFUEL_NOTE = 'refuel detected';
	public const PRESTART_REFUEL_NOTE = 'refuel before the start (not a stop)';

	/** Note on the lap that arrived after missed laps with a refuel among them. */
	public const REFUEL_MISSED_NOTE = 'refuel during missed laps';

	/**
	 * After a batch is stored, fill the car's run sheet with one of its laps
	 * if a sheet has telemetry fill on. $fuelOk is false for a second
	 * laptop's batches: they fill lap times, never fuel or stops.
	 *
	 * The candidate sheet is found first, then a transaction starts with
	 * locking that sheet's plan row. Lap saves take the same lock first, so
	 * a fill and a save never interleave, and every read after the lock sees
	 * the saves before it.
	 */
	private function fill(array $lap, string $assetId, bool $fuelOk): bool {
		$planId = $this->fillPlanId($assetId, $lap['end_at']);
		if ($planId === null) {
			return false;
		}
		return (bool) self::ingestTransaction($this->s, function () use ($lap, $assetId, $fuelOk, $planId) {
			$plan = $this->s->one('SELECT * FROM strategy_plans WHERE id = :id AND team_id = :team_id FOR UPDATE', ['id' => $planId]);
			if ($plan === null || (int) $plan['telemetry_fill'] !== 1 || $plan['telemetry_from_at'] === null || $plan['telemetry_from_at'] > $lap['end_at']) {
				return false;
			}
			$car = $this->s->one(
				'SELECT id, podium_fuel_used_channel, podium_fuel_used_unit, podium_fuel_refuels_channel, podium_fuel_trusted_channel
				 FROM assets WHERE id = :id AND team_id = :team_id',
				['id' => $assetId],
			) ?? [];
			$fuel = $fuelOk ? $this->fuelReading($lap, $car) : self::NO_FUEL;
			return $this->fillStrategy($lap, $plan, $fuel);
		});
	}

	private const NO_FUEL = ['ok' => false, 'refuel' => false, 'at_line' => null, 'before' => null, 'after' => null, 'undo' => null, 'at_ms' => null, 'count' => null, 'at_sampled' => false];

	/**
	 * The car's fuel channels and unit, with the defaults for the ones left
	 * blank on the car. 'used' is null when the car has no fuel channel.
	 *
	 * @return array{used: ?string, unit: string, refuels: string, trusted: string}
	 */
	public static function fuelChannels(array $car): array {
		return [
			'used' => ($car['podium_fuel_used_channel'] ?? null) ?: null,
			'unit' => $car['podium_fuel_used_unit'] ?? 'L',
			'refuels' => ($car['podium_fuel_refuels_channel'] ?? null) ?: self::DEFAULT_REFUELS_CHANNEL,
			'trusted' => ($car['podium_fuel_trusted_channel'] ?? null) ?: self::DEFAULT_TRUSTED_CHANNEL,
		];
	}

	/**
	 * What the lap says about fuel, from podium-tap's channels on the car:
	 * the fuel-used count (litres since the last refuel), the refuel count,
	 * and the trusted flag (1 while the count has run without a break since a
	 * refuel podium-tap saw happen).
	 *
	 * - A refuel lap: the refuel count went up since the car's previous lap
	 *   (looked up by car, so a new Podium session after a logger restart
	 *   still compares with the lap before). A count going down is another
	 *   laptop's counter: nothing from this lap is trusted.
	 * - at_line: the count at the line, when trusted for the whole lap.
	 * - On a refuel lap, before: the highest count before the fill, from
	 *   this lap if the count dropped within it, else the previous lap's
	 *   last (the fill registered on the crossing), when trusted up to the
	 *   fill; after: the count at the line, when trusted at the line.
	 *
	 * - A refuel taken back (the undone count went up) nets against the
	 *   refuels: refuel and undo within the lap is no stop. More undos than
	 *   refuels returns `undo`, for FuelCommands::undoStop() to find the
	 *   stop it undid.
	 *
	 * @return array{refuel: bool, at_line: ?float, before: ?float, after: ?float, undo: ?array}
	 */
	private function fuelReading(array $lap, array $car): array {
		$ch = $car['podium_fuel_used_channel'] ?? null;
		if (!$ch) {
			return ['ok' => true] + self::NO_FUEL;
		}
		['unit' => $unit, 'refuels' => $refCh, 'trusted' => $trustCh] = self::fuelChannels($car);
		$stats = json_decode((string) $lap['stats_json'], true) ?: [];
		$used = is_array($stats[$ch] ?? null) ? $stats[$ch] : [];
		$trust = is_array($stats[$trustCh] ?? null) ? $stats[$trustCh] : [];
		$refuels = $stats[$refCh]['last'] ?? null;

		// The car's previous lap from a fuel laptop: another laptop's refuel
		// count is a different counter.
		// Partial laps never fill a row, so a refuel or undo that fell in one is
		// seen from the next full lap: when the car's latest lap is partial, compare
		// with the last full lap of the same Podium session within PARTIAL_SKIP_S
		// (the first lap of every session is partial, and a fill between sessions
		// belongs to that boundary, not to the next session's first row); otherwise
		// with the latest lap. The fill's "before" is read from the partial laps between.
		$prev = $lap['asset_id'] === null ? null : $this->s->one(
			'SELECT tl.stats_json, tl.end_at, tl.partial, tl.session_id FROM telemetry_laps tl JOIN telemetry_sessions ts ON ts.id = tl.session_id AND ts.team_id = tl.team_id
			 WHERE tl.team_id = :team_id AND tl.asset_id = :asset AND tl.end_at < :end AND tl.bridge_id = ts.fuel_bridge_id
			 ORDER BY tl.end_at DESC LIMIT 1',
			['asset' => $lap['asset_id'], 'end' => $lap['end_at']],
		);
		if ($prev !== null && (int) $prev['partial'] === 1 && $prev['session_id'] === $lap['session_id']) {
			$full = $this->s->one(
				'SELECT tl.stats_json, tl.end_at, tl.partial, tl.session_id FROM telemetry_laps tl
				 WHERE tl.team_id = :team_id AND tl.session_id = :s AND tl.end_at < :end AND tl.end_at >= DATE_SUB(:end2, INTERVAL ' . self::PARTIAL_SKIP_S . ' SECOND)
				   AND tl.bridge_id = :bridge AND tl.partial = 0 ORDER BY tl.end_at DESC LIMIT 1',
				['s' => $lap['session_id'], 'end' => $lap['end_at'], 'end2' => $lap['end_at'], 'bridge' => $lap['bridge_id']],
			);
			$prev = $full ?? $prev;
		}
		$prevStats = json_decode((string) ($prev['stats_json'] ?? ''), true) ?: [];
		$between = $prev === null ? [] : array_map(fn ($j) => json_decode((string) $j, true) ?: [], $this->s->column(
			'SELECT tl.stats_json FROM telemetry_laps tl
			 WHERE tl.team_id = :team_id AND tl.session_id = :s AND tl.end_at < :end AND tl.end_at > :prev AND tl.bridge_id = :bridge AND tl.partial = 1',
			['s' => $prev['session_id'], 'end' => $lap['end_at'], 'prev' => $prev['end_at'], 'bridge' => $lap['bridge_id']],
		));
		$prevRefuels = $prevStats[$refCh]['last'] ?? null;
		if (is_numeric($refuels) && is_numeric($prevRefuels) && (float) $refuels < (float) $prevRefuels) {
			return ['ok' => true] + self::NO_FUEL;
		}
		$undone = $stats[self::DEFAULT_UNDONE_CHANNEL]['last'] ?? null;
		// A lap from before podium-tap sent the channel counts as none undone.
		$prevUndone = $prev === null ? null : ($prevStats[self::DEFAULT_UNDONE_CHANNEL]['last'] ?? 0);
		$undoDelta = is_numeric($undone) && is_numeric($prevUndone) ? max(0.0, (float) $undone - (float) $prevUndone) : 0.0;
		$net = (is_numeric($refuels) && is_numeric($prevRefuels) ? (float) $refuels - (float) $prevRefuels : 0.0) - $undoDelta;
		$refuel = $net > 0;
		$trustedAll = is_numeric($trust['min'] ?? null) && (float) $trust['min'] === 1.0;
		$out = ['ok' => true, 'refuel' => $refuel, 'at_line' => null, 'before' => null, 'after' => null, 'undo' => null, 'at_ms' => null, 'count' => null, 'at_sampled' => false];
		if ($net < 0 && is_numeric($stats[$refCh]['first'] ?? null)) {
			$out['undo'] = ['refuels_channel' => $refCh, 'count' => (float) $stats[$refCh]['first'], 'used_channel' => $ch, 'unit' => $unit,
				'bridge_id' => $lap['bridge_id'] ?? null, 'asset_id' => $lap['asset_id'] ?? null];
		}
		if (!$refuel) {
			$out['at_line'] = $trustedAll ? self::litres($used['last'] ?? null, $unit) : null;
			return $out;
		}
		$prevTrusted = is_numeric($prevStats[$trustCh]['min'] ?? null) && (float) $prevStats[$trustCh]['min'] === 1.0;
		$beforeCandidates = [];
		if (is_numeric($prevStats[$ch]['last'] ?? null)) {
			$beforeCandidates[] = (float) $prevStats[$ch]['last'];
		}
		foreach ($between as $p) {
			// A partial lap's highest reading counts only if the count held throughout it.
			$prevTrusted = $prevTrusted && is_numeric($p[$trustCh]['min'] ?? null) && (float) $p[$trustCh]['min'] === 1.0;
			if (is_numeric($p[$ch]['max'] ?? null)) {
				$beforeCandidates[] = (float) $p[$ch]['max'];
			}
		}
		if (is_numeric($used['min'] ?? null) && is_numeric($used['first'] ?? null) && (float) $used['min'] < (float) $used['first'] && is_numeric($used['max'] ?? null)) {
			$beforeCandidates[] = (float) $used['max'];
		}
		if ($prevTrusted && (float) ($trust['first'] ?? 0) === 1.0 && $beforeCandidates) {
			$out['before'] = self::litres(max($beforeCandidates), $unit);
		}
		if ((float) ($trust['last'] ?? 0) === 1.0) {
			$out['after'] = self::litres($used['last'] ?? null, $unit);
		}
		$out['at_ms'] = $this->refuelAtMs($lap, $prev, $refCh, (float) $prevRefuels, $sampled);
		$out['at_sampled'] = $sampled;
		$out['count'] = is_numeric($refuels) ? (int) $refuels : null;
		return $out;
	}

	/**
	 * When the refuel count went up: the first stored sample of the car after
	 * the previous lap whose count is past that lap's, else the middle of
	 * this lap (the samples are thinned and may have gaps).
	 */
	private function refuelAtMs(array $lap, ?array $prev, string $refCh, float $prevRefuels, ?bool &$sampled = null): int {
		$sampled = false;
		$endMs = self::dtToMs($lap['end_at']);
		$from = $prev['end_at'] ?? $lap['start_at'];
		if ($from !== null && $lap['asset_id'] !== null) {
			$at = $this->s->value(
				'SELECT s.at FROM telemetry_samples s JOIN telemetry_sessions ts ON ts.id = s.session_id AND ts.team_id = s.team_id
				 WHERE s.team_id = :team_id AND ts.asset_id = :asset AND s.at > :from AND s.at <= :end
				   AND CAST(JSON_UNQUOTE(JSON_EXTRACT(s.data_json, :path)) AS DECIMAL(12,3)) > :prev
				 ORDER BY s.at LIMIT 1',
				['asset' => $lap['asset_id'], 'from' => $from, 'end' => $lap['end_at'], 'path' => '$."' . str_replace('"', '', $refCh) . '"', 'prev' => $prevRefuels],
			);
			if ($at !== null) {
				$sampled = true;
				return self::dtToMs((string) $at);
			}
		}
		if ($lap['start_at'] !== null) {
			return intdiv(self::dtToMs($lap['start_at']) + $endMs, 2);
		}
		return $lap['lap_ms'] !== null ? $endMs - intdiv((int) $lap['lap_ms'], 2) : $endMs;
	}

	/**
	 * The car's run sheet with fill on that this lap belongs to, if any
	 * ($source 'telemetry', or 'timing' for official laps): the most recently
	 * switched on, among sheets whose event's dates cover the lap (and, with $eventId, of that event). Read without locks (fill() locks and re-checks the
	 * one it picks): locking through this join would also lock the team,
	 * event and track rows, which two cars of one team need at once.
	 */
	public function fillPlanId(string $assetId, string $endAt, string $source = 'telemetry', ?string $eventId = null): ?string {
		$source = $source === 'timing' ? 'timing' : 'telemetry';
		$candidates = $this->s->all(
			'SELECT sp.id, e.start_date AS event_start, e.end_date AS event_end, COALESCE(t.timezone, tm.timezone) AS event_zone
			 FROM strategy_plans sp
			 JOIN event_entries en ON en.id = sp.entry_id AND en.team_id = sp.team_id
			 JOIN events e ON e.id = sp.event_id AND e.team_id = sp.team_id
			 LEFT JOIN tracks t ON t.id = e.track_id AND t.team_id = e.team_id
			 JOIN teams tm ON tm.id = sp.team_id
			 WHERE sp.team_id = :team_id AND en.asset_id = :asset AND sp.' . $source . '_fill = 1
			 AND sp.' . $source . '_from_at IS NOT NULL AND sp.' . $source . '_from_at <= :end
			 ' . ($eventId === null ? '' : 'AND sp.event_id = :event') . '
			 ORDER BY sp.' . $source . '_from_at DESC',
			['asset' => $assetId, 'end' => $endAt] + ($eventId === null ? [] : ['event' => $eventId]),
		);
		foreach ($candidates as $c) {
			if (self::eventCovers(['start_date' => $c['event_start'], 'end_date' => $c['event_end']], (string) $c['event_zone'], $endAt)) {
				return $c['id'];
			}
		}
		return null;
	}

	/**
	 * Whether a moment (UTC) falls within an event's dates, in the event's
	 * time zone, with a day's grace either side for overnight testing and
	 * travel days entered tight.
	 */
	public static function eventCovers(array $event, string $zone, string $utc): bool {
		try {
			$tz = new \DateTimeZone($zone !== '' ? $zone : 'UTC');
		} catch (\Exception) {
			$tz = new \DateTimeZone('UTC');
		}
		$day = (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d');
		$from = (new \DateTimeImmutable((string) $event['start_date']))->modify('-1 day')->format('Y-m-d');
		$to = (new \DateTimeImmutable((string) $event['end_date']))->modify('+1 day')->format('Y-m-d');
		return $day >= $from && $day <= $to;
	}

	/**
	 * Put a completed telemetry lap into the run sheet's lap log.
	 *
	 * On a sheet filling from official timing, a lap goes on the row of the
	 * crossing it is paired with, and waits (or stays off) while it has none
	 * (officialPlace()). Otherwise telemetry laps go to log rows in order:
	 * each one takes the first row after the last row it filled (or after
	 * telemetry_seq_base when nothing is filled yet), one row further per lap
	 * the bridge missed. If no row is waiting, one is added, with blank rows
	 * before it for the missed laps.
	 * Telemetry writes the lap time, Dash used and when the car crossed the
	 * line; anything else typed is kept.
	 *
	 * A refuel lap is ticked as the stop (telemetry_pit), with Dash used from
	 * before the fill and both readings kept; reconcile() then moves it to
	 * the crew's in-lap if they ticked one.
	 *
	 * @param array{refuel: bool, at_line: ?float, before: ?float, after: ?float, undo: ?array} $fuel
	 */
	public function fillStrategy(array $lap, array $plan, array $fuel): bool {
		if ((int) $lap['partial'] === 1) {
			return false;
		}
		// The plan row is locked: lap saves for this sheet wait for this fill.
		$linked = $this->s->one('SELECT * FROM strategy_laps WHERE team_id = :team_id AND telemetry_lap_id = :lap', ['lap' => $lap['id']]);
		if ($linked !== null) {
			// Filled before from another laptop's copy: now add the fuel.
			if (!$fuel['ok'] || (int) $linked['telemetry_fuel_done'] === 1 || $linked['deleted_at'] !== null) {
				return false;
			}
			$pace = $linked['flag'] === 'P';
			$here = $this->refuelHere($fuel, $lap, $plan, $linked, $pace);
			$values = self::fuelValues($here ? $fuel : ['refuel' => false] + $fuel, $linked, (int) $lap['laps_skipped'], $pace);
			self::write($this->s, 'strategy_laps', $linked['id'], $values);
			if (!empty($values['is_pit']) && (int) $linked['is_pit'] === 0) {
				LapDriver::pitTicked($this->s, $linked['id']);
			}
			$this->keepRefuel($fuel, $lap, $plan, $here, $pace, $linked['id']);
			$fuel['undo'] === null || FuelCommands::undoStop($this->s, $plan['id'], (int) $linked['seq'], $fuel['undo']);
			self::reconcile($this->s, $plan['id']);
			$this->s->execute('UPDATE strategy_plans SET revision = revision + 1 WHERE id = :id AND team_id = :team_id', ['id' => $plan['id']]);
			return true;
		}
		$gate = new StartGate($this->s);
		if ($gate->held($plan, $lap)) {
			return false;
		}
		// A lap from before the session's start (the grid, formation or a pace
		// lap) fills a pace row (flag P) ahead of lap 1: it burns fuel and wears
		// the car, but isn't a race lap. After a known start, laps are race laps
		// even when the row before is a pace row.
		$preStart = $gate->preStart($plan, $lap) !== null;
		$started = !$preStart && $gate->start($plan, $lap) !== null;
		$rows = $this->s->all(
			'SELECT * FROM strategy_laps WHERE team_id = :team_id AND plan_id = :plan AND deleted_at IS NULL ORDER BY seq',
			['plan' => $plan['id']],
		);
		$lastFilled = 0;
		$maxSeq = 0;
		foreach ($rows as $r) {
			$maxSeq = max($maxSeq, (int) $r['seq']);
			if ($r['telemetry_lap_id'] !== null) {
				$lastFilled = max($lastFilled, (int) $r['seq']);
			}
		}
		// Laps the bridge missed take blank rows; those from before the start are pace rows.
		$missed = (int) $lap['laps_skipped'];
		$missedPre = $preStart ? $missed : $gate->missedBefore($plan, $lap);
		$next = max($lastFilled, (int) $plan['telemetry_seq_base']) + 1;
		$firstSeq = $next + $missed;
		$target = null;
		// Official timing already filled this lap (paired by when it crossed the line): that row.
		$official = $this->s->value('SELECT id FROM timing_laps WHERE team_id = :team_id AND telemetry_lap_id = :lap', ['lap' => $lap['id']]);
		if ($official !== null) {
			foreach ($rows as $r) {
				if ($r['timing_lap_id'] === $official && $r['telemetry_lap_id'] === null) {
					$target = $r;
				}
			}
		}
		$place = $target === null && !$preStart ? $this->officialPlace($plan, $lap, $official) : 'fill';
		if ($place === 'wait' || $place === 'leave') {
			$this->keepOffSheetRefuel($fuel, $lap, $plan);
			return false;
		}
		if ($place === 'quiet') {
			// Official timing has no crossing for it: on from the last row with a crossing, official or telemetry.
			foreach ($rows as $r) {
				if ($r['timing_lap_id'] !== null) {
					$lastFilled = max($lastFilled, (int) $r['seq']);
				}
			}
			$next = max($lastFilled, (int) $plan['telemetry_seq_base']) + 1;
			$firstSeq = $next + $missed;
		}
		foreach ($target === null ? $rows : [] as $r) {
			if ($r['telemetry_lap_id'] === null && (int) $r['seq'] >= $firstSeq) {
				$target = $r;
				break;
			}
		}
		$placeFrom = $maxSeq + 1;
		if ($preStart && $target !== null && $target['flag'] !== 'P') {
			// A row the crew typed for a race lap: the pre-start lap goes in ahead of it.
			$this->s->execute(
				'UPDATE strategy_laps SET seq = seq + :n WHERE team_id = :team_id AND plan_id = :plan AND deleted_at IS NULL AND seq >= :from',
				['n' => $missed + 1, 'plan' => $plan['id'], 'from' => $next],
			);
			[$target, $placeFrom] = [null, $next];
		}
		$seq = $target !== null ? (int) $target['seq'] : max($placeFrom, $firstSeq);
		$before = null;
		foreach ($rows as $r) {
			if ((int) $r['seq'] < $seq && ($before === null || (int) $r['seq'] > (int) $before['seq'])) {
				$before = $r;
			}
		}

		$pace = $preStart || ($target['flag'] ?? null) === 'P';
		$here = $this->refuelHere($fuel, $lap, $plan, $target, $pace);
		$values = self::lapTimeValues($target, $lap['lap_ms']) + [
			'entered_ms' => $target['entered_ms'] ?? self::dtToMs($lap['end_at']),
			'telemetry_lap_id' => $lap['id'],
		] + ($fuel['ok'] ? self::fuelValues($here ? $fuel : ['refuel' => false] + $fuel, $target ?? [], $missed, $pace) : []);
		// Race control's flags over the lap win over the sheet's flag, as the
		// logger's lap time does (Race Monitor's first, the FT200's where it has
		// none: LapFlags); a pace lap the crew marked stays one.
		$raceFlag = $lap['start_at'] === null ? null
			: (new LapFlags($this->s))->forLap($plan, $lap['session_id'], self::dtToMs($lap['start_at']), self::dtToMs($lap['end_at']));
		if ($preStart) {
			// Marked as telemetry's flag, so a save from a browser whose flag buttons were on G keeps P.
			$values += ['flag' => 'P', 'telemetry_flag' => 1];
		} elseif ($raceFlag !== null && ($target['flag'] ?? null) !== 'P') {
			$values += ['flag' => $raceFlag, 'telemetry_flag' => 1];
		}
		$rowId = $target['id'] ?? Uuid::v7();
		if ($target !== null) {
			self::write($this->s, 'strategy_laps', $target['id'], $values);
			if (!empty($values['is_pit']) && (int) ($target['is_pit'] ?? 0) === 0) {
				LapDriver::pitTicked($this->s, $target['id']);
			}
		} else {
			$flag = $before['flag'] ?? 'G';
			$flag = $started && $flag === 'P' ? 'G' : $flag;
			for ($blank = $placeFrom; $blank < $seq; $blank++) {
				$pace = $blank - $next < $missedPre;
				$this->s->insert('strategy_laps', ['plan_id' => $plan['id'], 'seq' => $blank, 'flag' => $pace ? 'P' : $flag, 'telemetry_placeholder' => 1]
					+ LapDriver::newRowValues($this->s, $plan['id'], $blank) + ($pace ? ['telemetry_flag' => 1] : []), false);
			}
			$this->s->insert('strategy_laps', $values + ['id' => $rowId, 'plan_id' => $plan['id'], 'seq' => $seq, 'flag' => $flag]
				+ LapDriver::newRowValues($this->s, $plan['id'], $seq, !empty($values['is_pit'])), false);
		}
		$this->keepRefuel($fuel, $lap, $plan, $here, $pace, $rowId);
		$fuel['undo'] === null || FuelCommands::undoStop($this->s, $plan['id'], $seq, $fuel['undo']);
		self::reconcile($this->s, $plan['id']);
		$this->s->execute('UPDATE strategy_plans SET revision = revision + 1 WHERE id = :id AND team_id = :team_id', ['id' => $plan['id']]);
		\RaceWorks\Controllers\StrategyController::syncTrackSession($this->s, $plan, false);
		return true;
	}

	/** A refuel this lap found that is a race stop the sheet can place (a refuel during missed laps or on a pace row isn't). */
	private static function placeableRefuel(array $fuel, array $lap, bool $pace): bool {
		return $fuel['ok'] && $fuel['refuel'] && !$pace && (int) $lap['laps_skipped'] === 0 && $fuel['at_ms'] !== null && $lap['asset_id'] !== null;
	}

	/**
	 * Whether the refuel this lap found goes on the row the lap fills ($row,
	 * null for a new row at the end): true when the row's lap holds the
	 * refuel's time (stopRowIndex), or there is no refuel to place. The
	 * refuel's time becomes the start of the bridge's pit_stop for it, when
	 * that came first, so both put the stop on the same lap.
	 */
	private function refuelHere(array &$fuel, array $lap, array $plan, ?array $row, bool $pace): bool {
		if (!self::placeableRefuel($fuel, $lap, $pace)) {
			return true;
		}
		$bridge = $this->bridgeStop($lap['asset_id'], $fuel['at_ms']);
		$fuel['at_ms'] = $bridge === null ? $fuel['at_ms'] : self::dtToMs((string) $bridge['start_at']);
		$lapEnd = self::dtToMs($lap['end_at']);
		$crossings = [];
		$filled = null;
		foreach ($this->stopRows($plan['id'], $lap['asset_id']) as $r) {
			if ($row !== null && $r['id'] === $row['id']) {
				$filled = count($crossings);
				$crossings[] = $r['tm_crossed_at'] !== null ? $r['crossing_ms'] : $lapEnd;
			} else {
				$crossings[] = $r['crossing_ms'];
			}
		}
		if ($filled === null) {
			$filled = count($crossings);
			$crossings[] = $lapEnd;
		}
		return self::stopRowIndex($crossings, $fuel['at_ms']) === $filled;
	}

	/**
	 * A refuel found by a lap not on the sheet (waiting, or left off) is still
	 * a stop when a stored sample shows when the count went up, before any
	 * hole the lap ended in: kept, for applyPitStops() to put on the lap
	 * holding its time, whatever laps the bridge missed after it. A time
	 * guessed from the middle of the lap isn't kept.
	 */
	private function keepOffSheetRefuel(array $fuel, array $lap, array $plan): void {
		if ($fuel['ok'] && $fuel['refuel'] && $fuel['at_sampled'] && $lap['asset_id'] !== null) {
			$this->recordRefuel($lap, $fuel, $plan, null);
		}
	}

	/** After the row is written: a placeable refuel is kept as a stop, to be put on its lap by applyPitStops() unless it went on this row ($rowId). */
	private function keepRefuel(array $fuel, array $lap, array $plan, bool $here, bool $pace, string $rowId): void {
		if (self::placeableRefuel($fuel, $lap, $pace)) {
			$this->recordRefuel($lap, $fuel, $plan, $here ? $rowId : null);
		}
	}

	/**
	 * Where a telemetry lap goes that official timing hasn't paired, on a
	 * sheet following a Race Monitor race and filling from official timing
	 * (Timing::unpairedPlan): 'quiet' (the next row after the last row with a
	 * crossing, official or telemetry), 'wait' or 'leave' (not on the sheet).
	 * 'fill' for any other lap: the next row in order. Laps not on the sheet
	 * are tried again with each batch and each official lap
	 * (releaseHeldForAsset), and pair when their crossing comes.
	 */
	private function officialPlace(array $plan, array $lap, ?string $officialId): string {
		if ($officialId !== null || (int) $plan['timing_fill'] !== 1 || $lap['asset_id'] === null || $this->holdingPlans($lap['asset_id'], $plan['id']) === []) {
			return 'fill';
		}
		$how = (new Timing($this->s))->unpaired($lap);
		return $how === 'fill' ? 'quiet' : $how;
	}

	/**
	 * The fuel a lap puts on its row: Dash used where blank, and on a refuel
	 * lap the stop. The stop is ticked as telemetry's (telemetry_pit) unless
	 * the crew already ticked this row, which stays theirs. Not "full tank":
	 * with Fuel added blank the sheet assumes a full fill anyway, and typed
	 * litres take over when entered. A refuel during laps telemetry missed
	 * can't be placed, so nothing is ticked and the arriving lap says so.
	 *
	 * @param array{ok: bool, refuel: bool, at_line: ?float, before: ?float, after: ?float} $fuel
	 */
	private static function fuelValues(array $fuel, array $row, int $lapsSkipped, bool $pace = false): array {
		$values = ['telemetry_fuel_done' => 1];
		$notes = $row['notes'] ?? null;
		if (!$fuel['refuel']) {
			$values['dash_fuel_used_l'] = $row['dash_fuel_used_l'] ?? $fuel['at_line'];
			return $values;
		}
		if ($lapsSkipped > 0) {
			$values['notes'] = $notes ?? self::REFUEL_MISSED_NOTE;
			return $values;
		}
		$values['dash_fuel_used_l'] = $row['dash_fuel_used_l'] ?? $fuel['before'];
		$values['notes'] = $notes ?? self::REFUEL_NOTE;
		$values['telemetry_fuel_before_l'] = $fuel['before'];
		$values['telemetry_fuel_after_l'] = $fuel['after'];
		// Fuel put in on a pace row (a top-off on the grid) is not a race stop: its
		// readings are kept, and the next lap's Dash used counts from the fill.
		if ($pace) {
			$values['notes'] = $notes ?? self::PRESTART_REFUEL_NOTE;
			return $values;
		}
		if ((int) ($row['is_pit'] ?? 0) === 0) {
			$values['telemetry_pit'] = 1;
			$values['is_pit'] = 1;
			$values['full_tank'] = 0;
		}
		return $values;
	}

	/**
	 * Settle where each refuel stop telemetry ticked belongs, whichever came
	 * first: the telemetry lap or the crew's ticks. Runs with the plan row
	 * locked (the transaction's first statement), after every fill and every
	 * lap save.
	 *
	 * When the crew ticked the row just before a telemetry stop (the pit box
	 * is past the timing line, so the fill showed up on the out-lap), the
	 * stop is theirs: the telemetry row is unticked and takes the reading
	 * after the fill, and the crew's row the reading before it (if blank).
	 * If the crew unticks that row again, the telemetry row is ticked again.
	 * A row whose tick the crew set or cleared themselves (telemetry_pit_crew)
	 * is never changed. Dash used is only rewritten while it still holds what
	 * telemetry put there.
	 */
	public static function reconcile(Scope $s, string $planId): void {
		$rows = $s->all(
			'SELECT id, seq, is_pit, telemetry_pit, telemetry_pit_crew, dash_fuel_used_l, telemetry_fuel_before_l, telemetry_fuel_after_l
			 FROM strategy_laps WHERE team_id = :team_id AND plan_id = :plan AND deleted_at IS NULL ORDER BY seq',
			['plan' => $planId],
		);
		$same = fn ($a, $b) => $a === null ? $b === null : ($b !== null && abs((float) $a - (float) $b) < 0.005);
		foreach ($rows as $i => $r) {
			if ((int) $r['telemetry_pit'] !== 1 || (int) $r['telemetry_pit_crew'] === 1) {
				continue;
			}
			$p = $rows[$i - 1] ?? null;
			$crewStop = $p !== null && (int) $p['is_pit'] === 1 && ((int) $p['telemetry_pit'] === 0 || (int) $p['telemetry_pit_crew'] === 1);
			$mine = $r['dash_fuel_used_l'] === null;
			if ($crewStop && (int) $r['is_pit'] === 1) {
				$mine = $mine || $same($r['dash_fuel_used_l'], $r['telemetry_fuel_before_l']);
				self::write($s, 'strategy_laps', $r['id'], ['is_pit' => 0] + ($mine ? ['dash_fuel_used_l' => $r['telemetry_fuel_after_l']] : []));
				LapDriver::pitUnticked($s, $r['id']);
				if ($p['dash_fuel_used_l'] === null && $r['telemetry_fuel_before_l'] !== null) {
					self::write($s, 'strategy_laps', $p['id'], ['dash_fuel_used_l' => $r['telemetry_fuel_before_l']]);
					$rows[$i - 1]['dash_fuel_used_l'] = $r['telemetry_fuel_before_l'];
				}
			} elseif (!$crewStop && (int) $r['is_pit'] === 0) {
				$mine = $mine || $same($r['dash_fuel_used_l'], $r['telemetry_fuel_after_l']);
				self::write($s, 'strategy_laps', $r['id'], ['is_pit' => 1, 'full_tank' => 0] + ($mine ? ['dash_fuel_used_l' => $r['telemetry_fuel_before_l']] : []));
				LapDriver::pitTicked($s, $r['id']);
				// The crew unticked the row the stop had moved to: take back the
				// reading put there, unless it has been changed since.
				if ($p !== null && $r['telemetry_fuel_before_l'] !== null && $same($p['dash_fuel_used_l'], $r['telemetry_fuel_before_l'])) {
					self::write($s, 'strategy_laps', $p['id'], ['dash_fuel_used_l' => null]);
				}
			}
		}
	}

	/**
	 * Update one of the team's rows without reading it first. Scope::update()
	 * reads the row again with a plain SELECT, which in a REPEATABLE READ
	 * transaction that has already read something comes from its snapshot
	 * and can miss a row committed since.
	 */
	public static function write(Scope $s, string $table, string $id, array $data): void {
		Db::assertIdentifier($table);
		$set = [];
		$params = ['id' => $id, 'updated_at' => gmdate('Y-m-d H:i:s')];
		foreach ($data as $column => $value) {
			Db::assertIdentifier((string) $column);
			$set[] = "`{$column}` = :v_{$column}";
			$params["v_{$column}"] = $value;
		}
		$s->execute("UPDATE `{$table}` SET " . implode(', ', $set) . ', updated_at = :updated_at WHERE id = :id AND team_id = :team_id', $params);
	}

	/**
	 * Lap time and its source when telemetry fills a row: official timing's
	 * time stays; otherwise telemetry's replaces a typed one (see lapTime()).
	 */
	public static function lapTimeValues(?array $row, mixed $telemetryMs): array {
		if (($row['lap_source'] ?? null) === Timing::OFFICIAL && $row['lap_ms'] !== null) {
			return ['lap_ms' => $row['lap_ms']];
		}
		$typed = $row['lap_ms'] ?? null;
		$ms = self::lapTime($typed, $telemetryMs);
		if ($ms === null) {
			return ['lap_ms' => null, 'lap_source' => null];
		}
		$usedTelemetry = $telemetryMs !== null && ($typed === null || !self::TYPED_LAP_TIME_WINS);
		return ['lap_ms' => $ms, 'lap_source' => $usedTelemetry ? Timing::TELEMETRY : ($row['lap_source'] ?? Timing::MANUAL)];
	}

	/** The lap time a row ends up with when telemetry fills it. */
	public static function lapTime(mixed $typed, mixed $telemetry): mixed {
		if (self::TYPED_LAP_TIME_WINS) {
			return $typed ?? $telemetry;
		}
		return $telemetry ?? $typed;
	}

	/** A reading in L or gal → litres, or null if unusable. */
	public static function litres(mixed $value, ?string $unit): ?float {
		if (!is_numeric($value)) {
			return null;
		}
		$litres = $unit === 'gal' ? Units::toLitres((float) $value, 'gal') : (float) $value;
		return $litres >= 0 && $litres <= 500 ? round($litres, 2) : null;
	}

	/**
	 * An editor save of an existing row. Telemetry fills lap time, dash used,
	 * when the lap ended and a refuel note: a save that sends those blank
	 * (the browser's copy predates the fill) keeps them, and a different
	 * value typed over them still wins; so does the lap's flag when it came
	 * from race control's flags. Saving a row telemetry added claims it
	 * (created_by), so it's no longer offered to "Add lap".
	 */
	public static function keepFilled(array $row, array $existing, ?string $userId = null, ?int $pitSeen = null, ?string $flagSeen = null): array {
		$row['created_by'] = $existing['created_by'] ?? $userId;
		$row['telemetry_placeholder'] = 0;
		// A flag set from race control's flags: a save carrying the flag that
		// browser last saw (it predates telemetry setting it) keeps telemetry's;
		// any other flag is the crew's choice and stays.
		if ((int) ($existing['telemetry_flag'] ?? 0) === 1 && array_key_exists('flag', $row) && $row['flag'] !== $existing['flag']) {
			if ($flagSeen !== null && $row['flag'] === $flagSeen) {
				$row['flag'] = $existing['flag'];
			} else {
				$row['telemetry_flag'] = 0;
			}
		}
		// On a stop telemetry ticked, the crew changing the tick is final. A
		// save whose tick is just what that browser last saw (it hadn't seen
		// telemetry's change yet) leaves the stored tick alone.
		if ((int) ($existing['telemetry_pit'] ?? 0) === 1 && array_key_exists('is_pit', $row) && (int) $row['is_pit'] !== (int) $existing['is_pit']) {
			if ($pitSeen !== null && (int) $row['is_pit'] === $pitSeen) {
				$row['is_pit'] = (int) $existing['is_pit'];
				$row['full_tank'] = (int) $existing['full_tank'];
			} else {
				$row['telemetry_pit_crew'] = 1;
			}
		}
		if ($existing['telemetry_lap_id'] !== null || ($existing['timing_lap_id'] ?? null) !== null) {
			foreach ($existing['telemetry_lap_id'] !== null ? ['lap_ms', 'dash_fuel_used_l', 'entered_ms', 'notes'] : ['lap_ms', 'entered_ms'] as $col) {
				if (($row[$col] ?? null) === null && $existing[$col] !== null) {
					$row[$col] = $existing[$col];
				}
			}
		}
		// The same time as stored keeps its source; a different one is the crew's.
		$row['lap_source'] = Timing::sourceAfterSave($row['lap_ms'] ?? null, $existing);
		return $row;
	}

	/**
	 * A new lap from the editor when telemetry already has a row waiting for
	 * it: a blank row for a missed lap, or a row a telemetry lap added that
	 * nobody has saved yet (the editor typed the lap before their sheet saw
	 * it, or pressed "Add lap" with rows waiting). The two are the same lap,
	 * so the editor's row takes the waiting row's place in the log (its seq),
	 * its telemetry link, its pit tick and any value the editor left blank,
	 * and the waiting row goes. The row with the same seq is taken if there is
	 * one; otherwise, while the sheet fills from telemetry, the earliest
	 * waiting row.
	 */
	public static function absorbTwin(Scope $s, string $planId, array $row, array &$absorbed): array {
		if ($row['deleted_at'] !== null) {
			return $row;
		}
		$waiting = 'team_id = :team_id AND plan_id = :plan AND deleted_at IS NULL AND created_by IS NULL
			AND (telemetry_lap_id IS NOT NULL OR timing_lap_id IS NOT NULL OR telemetry_placeholder = 1)';
		$twin = $s->one("SELECT * FROM strategy_laps WHERE {$waiting} AND seq = :seq LIMIT 1", ['plan' => $planId, 'seq' => $row['seq']]);
		if ($twin === null && (int) $s->value('SELECT telemetry_fill OR timing_fill FROM strategy_plans WHERE id = :plan AND team_id = :team_id', ['plan' => $planId]) === 1) {
			// Not a pace row: a lap the crew adds is a race lap.
			$twin = $s->one("SELECT * FROM strategy_laps WHERE {$waiting} AND flag <> 'P' ORDER BY seq LIMIT 1", ['plan' => $planId]);
		}
		if ($twin === null) {
			return $row;
		}
		self::write($s, 'strategy_laps', $twin['id'], ['telemetry_lap_id' => null, 'timing_lap_id' => null, 'telemetry_placeholder' => 0, 'deleted_at' => gmdate('Y-m-d H:i:s')]);
		$row['seq'] = (int) $twin['seq'];
		$row['telemetry_lap_id'] = $twin['telemetry_lap_id'];
		$row['timing_lap_id'] = $twin['timing_lap_id'];
		// The waiting row's time when it came from a better source than typing.
		$typed = $row['lap_ms'] ?? null;
		if ($twin['lap_source'] === Timing::OFFICIAL && $twin['lap_ms'] !== null) {
			[$row['lap_ms'], $row['lap_source']] = [(int) $twin['lap_ms'], Timing::OFFICIAL];
		} elseif ($twin['telemetry_lap_id'] !== null) {
			$row['lap_ms'] = self::lapTime($typed, $twin['lap_ms']);
			$row['lap_source'] = $row['lap_ms'] === null ? null : ($typed === null || ($twin['lap_ms'] !== null && !self::TYPED_LAP_TIME_WINS) ? Timing::TELEMETRY : Timing::MANUAL);
		} else {
			$row['lap_source'] = $typed === null ? null : Timing::MANUAL;
		}
		foreach (['dash_fuel_used_l', 'entered_ms', 'notes'] as $col) {
			$row[$col] ??= $twin[$col];
		}
		if ((int) $twin['is_pit'] === 1 && empty($row['is_pit'])) {
			$row['is_pit'] = 1;
			$row['full_tank'] = (int) $twin['full_tank'];
		}
		foreach (['telemetry_pit', 'telemetry_pit_crew', 'telemetry_fuel_before_l', 'telemetry_fuel_after_l', 'telemetry_fuel_done'] as $col) {
			$row[$col] = $twin[$col];
		}
		// The flag race control showed over the lap, not the one the editor's flag buttons were on.
		if ((int) $twin['telemetry_flag'] === 1 && ($row['flag'] ?? null) !== 'P') {
			$row['flag'] = $twin['flag'];
			$row['telemetry_flag'] = 1;
		}
		$absorbed[] = $twin['id'];
		return $row;
	}

	// ── Logger data, live ─────────────────────────────────────────────────────

	/**
	 * Columns the Logger data page offers for a sheet fed by telemetry: each
	 * channel in the car's latest session, as its per-lap average plus
	 * "<channel> min" and "<channel> max".
	 *
	 * @return string[]
	 */
	public static function liveColumns(Scope $s, array $plan): array {
		$json = $plan['entry_id'] ? $s->value(
			'SELECT ts.channels_json FROM telemetry_sessions ts JOIN event_entries en ON en.asset_id = ts.asset_id AND en.team_id = ts.team_id
			 WHERE ts.team_id = :team_id AND en.id = :entry AND ts.channels_json IS NOT NULL ORDER BY ts.last_seen_at DESC LIMIT 1',
			['entry' => $plan['entry_id']],
		) : null;
		$columns = [];
		foreach (array_column(json_decode((string) $json, true) ?: [], 'name') as $name) {
			if (is_string($name) && !in_array($name, self::NOT_LOGGER_CHANNELS, true)) {
				array_push($columns, $name, $name . ' min', $name . ' max');
			}
		}
		return $columns;
	}

	/**
	 * Per-lap values of the chosen columns for the laps this sheet's rows
	 * were filled from, read from the telemetry laps (nothing is stored for
	 * it). Only laps that ended after $afterMs, so an open sheet gets new
	 * laps without the whole table each time. Keyed by telemetry lap id,
	 * which the sheet's rows carry; a value the lap doesn't have is null.
	 *
	 * @param string[] $columns
	 * @return array{laps: array<string, array<string, ?float>>, cursor: int}
	 */
	public function liveLogger(array $plan, array $columns, int $afterMs): array {
		$select = [];
		$params = ['plan' => $plan['id'], 'after' => self::dt(max(0, $afterMs))];
		$keys = [];
		foreach (array_values($columns) as $i => $col) {
			$stat = 'avg';
			$channel = $col;
			if (preg_match('/^(.+) (min|max)$/', $col, $m)) {
				[$channel, $stat] = [$m[1], $m[2]];
			}
			if (!preg_match('/^[A-Za-z0-9_.\-]{1,60}$/', $channel)) {
				continue;
			}
			$select[] = "JSON_EXTRACT(tl.stats_json, :p{$i}) AS c{$i}";
			$params["p{$i}"] = '$."' . $channel . '".' . $stat;
			$keys["c{$i}"] = $col;
		}
		$rows = $this->s->all(
			'SELECT tl.id, tl.end_at' . ($select ? ', ' . implode(', ', $select) : '') . '
			 FROM strategy_laps sl JOIN telemetry_laps tl ON tl.id = sl.telemetry_lap_id AND tl.team_id = sl.team_id
			 WHERE sl.team_id = :team_id AND sl.plan_id = :plan AND sl.deleted_at IS NULL AND tl.end_at > :after
			 ORDER BY tl.end_at',
			$params,
		);
		$laps = [];
		$cursor = $afterMs;
		foreach ($rows as $r) {
			$values = [];
			foreach ($keys as $alias => $col) {
				$values[$col] = is_numeric($r[$alias]) ? (float) $r[$alias] : null;
			}
			$laps[$r['id']] = $values;
			$cursor = max($cursor, self::dtToMs((string) $r['end_at']));
		}
		return ['laps' => $laps, 'cursor' => $cursor];
	}

	/**
	 * What the run sheet shows about its car: is telemetry arriving, the last
	 * lap, and anything holding the fill back. hidden = the car has no
	 * Podium device and fill is off, so there's nothing to show.
	 */
	public function statusForPlan(array $plan, ?int $nowMs = null): array {
		$status = [
			'hidden' => false,
			'fill' => (bool) $plan['telemetry_fill'],
			'car' => null,
			'linked' => false,
			'last_seen_at' => null,
			'last_lap' => null,
			'logger_import' => null,
			'fuel_untrusted' => false,
			'live_fuel' => null,
			'second_bridge' => false,
			'alarm' => null,
			'pre_start' => null,
			'held' => 0,
			'no_official_lap' => null,
			'fuel_commands' => [],
			'flags' => null,
			'incidents' => [],
		];
		$car = $plan['entry_id'] ? $this->s->one(
			'SELECT a.id, a.nickname, a.podium_device, a.podium_fuel_used_channel, a.podium_fuel_used_unit, a.podium_fuel_refuels_channel, a.podium_fuel_trusted_channel, en.race_number FROM event_entries en JOIN assets a ON a.id = en.asset_id
			 WHERE en.id = :entry AND en.team_id = :team_id',
			['entry' => $plan['entry_id']],
		) : null;
		$status['linked'] = $car !== null && $car['podium_device'] !== null && $car['podium_device'] !== '';
		if (!$status['linked'] && !$status['fill']) {
			return ['hidden' => true] + $status;
		}
		$source = $this->s->value('SELECT source_name FROM strategy_logger WHERE team_id = :team_id AND plan_id = :plan', ['plan' => $plan['id']]);
		$status['logger_import'] = $source;
		if ($car === null) {
			return $status;
		}
		$status['car'] = $car['nickname'];
		$status['alarm'] = (new Bridge($this->s))->alarmFor($car['id']);
		$status['fuel_commands'] = FuelCommands::recent($this->s, $car['id']);
		$session = $this->s->one(
			'SELECT id, last_seen_at, other_bridge_at FROM telemetry_sessions WHERE team_id = :team_id AND asset_id = :asset
			 ORDER BY last_seen_at DESC LIMIT 1',
			['asset' => $car['id']],
		);
		if ($session !== null) {
			$status['last_seen_at'] = $session['last_seen_at'];
			$status['second_bridge'] = $session['other_bridge_at'] !== null;
			$last = $this->s->one(
				'SELECT lap_no, lap_ms, start_at, end_at, session_id, partial, stats_json FROM telemetry_laps WHERE team_id = :team_id AND session_id = :s ORDER BY end_at DESC LIMIT 1',
				['s' => $session['id']],
			);
			$lapStats = $last === null ? [] : (json_decode((string) $last['stats_json'], true) ?: []);
			if ($last !== null) {
				// Dash used is waiting for a trusted count (after an outage or restart: the next refuel).
				if ($car['podium_fuel_used_channel']) {
					$trust = $lapStats[self::fuelChannels($car)['trusted']]['last'] ?? null;
					$status['fuel_untrusted'] = !is_numeric($trust) || (float) $trust !== 1.0;
				}
				unset($last['stats_json']);
				// Why the last lap is a pace row: it is from before the start.
				$green = $status['fill'] && (int) $last['partial'] === 0 ? (new StartGate($this->s))->preStart($plan, $last) : null;
				$status['pre_start'] = $green === null ? null : ['lap' => (int) $last['lap_no'], 'start_ms' => $green];
				unset($last['start_at'], $last['session_id'], $last['partial']);
			}
			$status['last_lap'] = $last;
			$status['live_fuel'] = $this->liveFuel($session['id'], $car, $lapStats, $nowMs ?? (int) floor(microtime(true) * 1000));
			[$status['flags'], $status['incidents']] = $this->flagStatus($session['id'], $plan['id']);
			if ($status['fill'] && $plan['race_start_at']) {
				$gate = new StartGate($this->s);
				$status['no_official_lap'] = $gate->noOfficialLap($plan) ? (string) ($car['race_number'] ?? '') : null;
				$status['held'] = count(array_filter($this->pendingLaps($plan, $car['id']), fn ($l) => $gate->held($plan, $l)));
			}
		}
		return $status;
	}

	/** A live fuel sample older than this (ms) is not shown: the car's fuel now is unknown. */
	public const LIVE_FUEL_MAX_AGE_MS = 60000;

	/**
	 * The session's newest sample's fuel channels, for the readout between lap
	 * crossings: {utc, used_l, refuels, trusted, lap_refuels}. lap_refuels is
	 * the refuel count at the end of the newest lap, so a higher count in the
	 * sample is a refuel the lap rows haven't reached. Null when the car has
	 * no fuel channel, the sample is older than LIVE_FUEL_MAX_AGE_MS, or it
	 * lacks any of the three channels.
	 *
	 * @param array<string, mixed> $lapStats the newest lap's channel stats
	 */
	private function liveFuel(string $sessionId, array $car, array $lapStats, int $nowMs): ?array {
		$ch = self::fuelChannels($car);
		if ($ch['used'] === null) {
			return null;
		}
		$row = $this->s->one(
			'SELECT at, data_json FROM telemetry_samples WHERE team_id = :team_id AND session_id = :s ORDER BY at DESC LIMIT 1',
			['s' => $sessionId],
		);
		if ($row === null || $nowMs - self::dtToMs((string) $row['at']) > self::LIVE_FUEL_MAX_AGE_MS) {
			return null;
		}
		$data = json_decode((string) $row['data_json'], true) ?: [];
		$used = self::litres($data[$ch['used']] ?? null, $ch['unit']);
		if ($used === null || !is_numeric($data[$ch['refuels']] ?? null) || !is_numeric($data[$ch['trusted']] ?? null)) {
			return null;
		}
		$lapRefuels = $lapStats[$ch['refuels']]['last'] ?? null;
		return [
			'utc' => (string) $row['at'],
			'used_l' => $used,
			'refuels' => (int) $data[$ch['refuels']],
			'trusted' => (int) $data[$ch['trusted']],
			'lap_refuels' => is_numeric($lapRefuels) ? (int) $lapRefuels : null,
		];
	}

	/** Levels that count as an incident in the sheet's flag log. */
	private const INCIDENT_LEVELS = ['yellow', 'purple', 'red', 'black', 'warn'];

	/**
	 * What the run sheet shows of race control's flags: the current period of
	 * each scope (null with no flag data at all), and the incidents, newest
	 * first, each with the sheet's laps it covered (first and last seq).
	 *
	 * @return array{0: ?array, 1: list<array>}
	 */
	private function flagStatus(string $sessionId, string $planId): array {
		$periods = $this->flagPeriods($sessionId, ['track', 'car', 'device', 'local']);
		if (!$periods) {
			return [null, []];
		}
		$current = ['track' => null, 'car' => null, 'device' => null, 'local' => null];
		foreach ($periods as $p) {
			$current[$p['scope']] = $p;
		}
		$laps = $this->s->all(
			'SELECT sl.seq, tl.start_at, tl.end_at FROM strategy_laps sl JOIN telemetry_laps tl ON tl.id = sl.telemetry_lap_id
			 WHERE sl.team_id = :team_id AND sl.plan_id = :plan AND sl.deleted_at IS NULL AND tl.session_id = :s AND tl.start_at IS NOT NULL ORDER BY sl.seq',
			['plan' => $planId, 's' => $sessionId],
		);
		foreach ($laps as &$l) {
			$l = [(int) $l['seq'], self::dtToMs((string) $l['start_at']), self::dtToMs((string) $l['end_at'])];
		}
		unset($l);
		$incidents = [];
		foreach (array_reverse($periods) as $p) {
			if (!in_array($p['level'], self::INCIDENT_LEVELS, true)) {
				continue;
			}
			$from = $to = null;
			foreach ($laps as [$seq, $ls, $le]) {
				if (self::overlaps($p, $ls, $le)) {
					$from ??= $seq;
					$to = $seq;
				}
			}
			$incidents[] = $p + ['laps' => $from === null ? null : [$from, $to]];
			if (count($incidents) >= 200) {
				break;
			}
		}
		return [$current, $incidents];
	}

	/** Channel names from the car's latest telemetry session, for the car form's suggestions. */
	public static function channelNames(?string $assetId): array {
		if ($assetId === null) {
			return [];
		}
		$json = scope()->value(
			'SELECT channels_json FROM telemetry_sessions WHERE team_id = :team_id AND asset_id = :asset AND channels_json IS NOT NULL
			 ORDER BY last_seen_at DESC LIMIT 1',
			['asset' => $assetId],
		);
		$names = array_column(json_decode((string) $json, true) ?: [], 'name');
		return array_values(array_filter($names, 'is_string'));
	}

	// ── Conversions ───────────────────────────────────────────────────────────

	private static function utcMs(mixed $v): ?int {
		if (!is_int($v) && !is_float($v)) {
			return null;
		}
		$ms = (int) round($v);
		return $ms >= self::MIN_UTC_MS && $ms <= self::MAX_UTC_MS ? $ms : null;
	}

	/** Milliseconds since the epoch → 'Y-m-d H:i:s.v' in UTC. */
	public static function dt(int $ms): string {
		return gmdate('Y-m-d H:i:s', intdiv($ms, 1000)) . sprintf('.%03d', $ms % 1000);
	}

	public static function dtToMs(string $dt): int {
		[$whole, $frac] = array_pad(explode('.', $dt, 2), 2, '0');
		return (int) (new \DateTimeImmutable($whole, new \DateTimeZone('UTC')))->format('U') * 1000 + (int) str_pad(substr($frac, 0, 3), 3, '0');
	}

	private static function isoToDt(mixed $iso): ?string {
		if (!is_string($iso) || $iso === '') {
			return null;
		}
		try {
			$at = (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('UTC'));
			$ms = (int) $at->format('U') * 1000;
			return $ms >= self::MIN_UTC_MS && $ms <= self::MAX_UTC_MS ? $at->format('Y-m-d H:i:s') : null;
		} catch (\Exception) {
			return null;
		}
	}

	private static function str(mixed $v, int $max): ?string {
		if (!is_string($v) && !is_int($v)) {
			return null;
		}
		$v = trim((string) $v);
		return $v === '' ? null : mb_substr($v, 0, $max);
	}
}
