<?php
declare(strict_types=1);

namespace RaceWorks;

use RaceWorks\Core\Scope;
use RaceWorks\Core\Uuid;

/**
 * The run sheet's "Refuelled now" and "Undo last refuel" buttons, and what the
 * sheet does when an undo shows up in telemetry (docs/telemetry.md, "Refuel
 * and undo").
 *
 * A press stores a command row for the car. The bridge lists them in GET
 * /api/bridge, applies them to the car's fuel counters, and acks them in its
 * status report (Bridge::report()). The counters then say what happened: a
 * refuel raises calc_fuel_refuels, an undo raises calc_fuel_undone, and the
 * next lap that arrives carries it into the lap log.
 */
final class FuelCommands {
	public const KINDS = ['refuel', 'undo'];
	/**
	 * A command the bridge has not acked by now is failed: nobody is going to
	 * apply it, and the bridge itself refuses one older than 3 minutes (60 s poll,
	 * 30 s report, margin), so a later arrival would only be refused.
	 */
	public const STALE_S = 300;
	private const MESSAGE_MAX = 250;

	/**
	 * Store a command for one of the team's cars (one with a Podium device).
	 * When the newest pending command for the car is the same kind it is
	 * returned instead of a second one: a double click or two screens must not
	 * refuel twice.
	 *
	 * @throws \InvalidArgumentException for an unknown kind or a car that can't take one
	 */
	public static function create(Scope $s, string $assetId, string $kind, ?string $userId): string {
		if (!in_array($kind, self::KINDS, true)) {
			throw new \InvalidArgumentException('Unknown fuel command.');
		}
		return (string) $s->transaction(function () use ($s, $assetId, $kind, $userId) {
			$car = $s->one('SELECT id, podium_device FROM assets WHERE id = :id AND team_id = :team_id FOR UPDATE', ['id' => $assetId]);
			if ($car === null || (string) $car['podium_device'] === '') {
				throw new \InvalidArgumentException('This car has no Podium device, so no bridge follows it.');
			}
			self::expire($s);
			// A repeat of the newest pending command is the same press; refuel, undo,
			// refuel is three commands, applied in that order.
			$newest = $s->one(
				"SELECT id, kind FROM fuel_commands WHERE team_id = :team_id AND asset_id = :asset AND status = 'pending' ORDER BY created_at DESC, id DESC LIMIT 1",
				['asset' => $assetId],
			);
			// An undo names the refuel it is for, when the bridge's last report says which
			// (and nothing is pending ahead of it that could change that).
			$target = $kind === 'undo' && $newest === null ? self::reportedRefuels($s, $assetId) : null;
			return $newest !== null && $newest['kind'] === $kind ? $newest['id'] : $s->insert('fuel_commands', [
				'asset_id' => $assetId, 'kind' => $kind, 'status' => 'pending', 'created_by' => $userId, 'target' => $target,
				'created_at' => gmdate('Y-m-d H:i:s') . substr(sprintf('%.3f', microtime(true)), -4),
			], false);
		});
	}

	/** The refuel count the car's fuel bridge reported last (calc_fuel_refuels, within the report's freshness), or null. */
	public static function reportedRefuels(Scope $s, string $assetId): ?int {
		$fuelBridge = self::fuelBridgeFor($s, $assetId);
		$rows = $s->all(
			'SELECT bridge_id, report_json FROM bridge_reports WHERE team_id = :team_id AND reported_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . Bridge::REPORT_FRESH_S . ' SECOND) ORDER BY reported_at DESC',
		);
		foreach ($rows as $r) {
			if ($fuelBridge !== null && $r['bridge_id'] !== $fuelBridge) {
				continue;
			}
			foreach ((json_decode((string) $r['report_json'], true)['cars'] ?? []) as $car) {
				if (($car['asset_id'] ?? null) === $assetId && is_numeric($car['fuel']['refuels'] ?? null)) {
					return (int) $car['fuel']['refuels'];
				}
			}
		}
		return null;
	}

	/** Fail the commands nobody picked up. */
	public static function expire(Scope $s): void {
		$s->execute(
			"UPDATE fuel_commands SET status = 'failed', message = 'Expired, press again: the bridge did not pick this up (is it running?).', updated_at = UTC_TIMESTAMP()
			 WHERE team_id = :team_id AND status = 'pending' AND created_at < DATE_SUB(UTC_TIMESTAMP(3), INTERVAL " . self::STALE_S . ' SECOND)',
		);
	}

	/**
	 * The car's fuel bridge: the install that first sent for its current Podium
	 * session, whose counters the sheet reads (null while none has).
	 */
	public static function fuelBridgeFor(Scope $s, string $assetId): ?string {
		return $s->value(
			'SELECT fuel_bridge_id FROM telemetry_sessions WHERE team_id = :team_id AND asset_id = :asset ORDER BY last_seen_at DESC, created_at DESC LIMIT 1',
			['asset' => $assetId],
		);
	}

	/**
	 * The pending commands by car, oldest first, as GET /api/bridge lists them to
	 * the bridge `$bridgeId`: only for cars whose fuel bridge it is (or has none
	 * yet), so a second laptop never takes a command meant for the first.
	 * @return array<string, list<array>>
	 */
	public static function pendingByCar(Scope $s, ?string $bridgeId): array {
		self::expire($s);
		$out = [];
		foreach ($s->all("SELECT id, asset_id, kind, target, created_at FROM fuel_commands WHERE team_id = :team_id AND status = 'pending' ORDER BY created_at, id") as $r) {
			$fuelBridge = self::fuelBridgeFor($s, $r['asset_id']);
			if ($fuelBridge !== null && $fuelBridge !== $bridgeId) {
				continue;
			}
			$out[$r['asset_id']][] = ['id' => $r['id'], 'kind' => $r['kind'], 'created_utc' => Telemetry::dtToMs($r['created_at'])]
				+ ($r['kind'] === 'undo' ? ['target' => $r['target'] === null ? null : (int) $r['target']] : []);
		}
		return $out;
	}

	/**
	 * Record the bridge's acks ([{id, status: applied|failed, message, applied_utc}]).
	 * Only a pending command of this team changes, once, and only on the report of
	 * the car's fuel bridge.
	 */
	public static function ack(Scope $s, mixed $acks, ?string $bridgeId): void {
		if (!is_array($acks)) {
			return;
		}
		foreach (array_slice($acks, 0, 100) as $a) {
			$id = is_array($a) ? ($a['id'] ?? null) : null;
			$status = is_array($a) ? ($a['status'] ?? null) : null;
			if (!is_string($id) || !Uuid::valid($id) || !in_array($status, ['applied', 'failed'], true)) {
				continue;
			}
			$car = $s->value('SELECT asset_id FROM fuel_commands WHERE team_id = :team_id AND id = :id', ['id' => $id]);
			$fuelBridge = $car === null ? null : self::fuelBridgeFor($s, $car);
			if ($car === null || ($fuelBridge !== null && $fuelBridge !== $bridgeId)) {
				continue;
			}
			$at = is_numeric($a['applied_utc'] ?? null) && $a['applied_utc'] > 946684800000 && $a['applied_utc'] < (time() + 86400) * 1000 ? (int) $a['applied_utc'] : (int) floor(microtime(true) * 1000);
			$s->execute(
				"UPDATE fuel_commands SET status = :status, message = :message, applied_at = :at, updated_at = UTC_TIMESTAMP()
				 WHERE team_id = :team_id AND id = :id AND status = 'pending'",
				['status' => $status, 'message' => mb_substr(trim((string) ($a['message'] ?? '')), 0, self::MESSAGE_MAX) ?: null, 'at' => Telemetry::dt($at), 'id' => $id],
			);
		}
	}

	/** The car's latest commands (any state), newest first, for the sheet. @return list<array> */
	public static function recent(Scope $s, string $assetId, int $limit = 3): array {
		self::expire($s);
		return $s->all(
			'SELECT fc.kind, fc.status, fc.message, fc.created_at, fc.applied_at, fc.created_by FROM fuel_commands fc
			 WHERE fc.team_id = :team_id AND fc.asset_id = :asset ORDER BY fc.created_at DESC, fc.id DESC LIMIT ' . max(1, $limit),
			['asset' => $assetId],
		);
	}

	/**
	 * An undo reached the lap log: untick the stop the undone refuel ticked, and
	 * refill Dash used from the restored count.
	 *
	 * The undone refuel is the car's latest, so its stop is the telemetry-ticked
	 * row whose lap ended on the refuel count the undo lap started with
	 * ($undo['count']). A refuel with no such row (it came during missed laps,
	 * so nothing was ticked) matches nothing and leaves earlier stops alone. A stop
	 * the crew ticked or unticked (telemetry_pit_crew) is theirs and is left;
	 * where reconcile() had moved telemetry's stop onto the crew's row, the crew's
	 * tick stays and only telemetry's claim on the stop is dropped.
	 *
	 * Dash used on the stop's row and the laps after it (up to, not including,
	 * the undo lap, whose reading is already the restored count) was counted
	 * from the refuel. Where a row still holds exactly what telemetry put there
	 * (its lap's reading at the line) the restored figure is that reading plus
	 * the count before the refuel (the stop's telemetry_fuel_before_l). With no
	 * trusted reading from before the refuel the figure cannot be restored, and
	 * the reading is cleared: the bridge's count is not trusted from the undo
	 * until the next refuel either.
	 *
	 * The stop must come from the same bridge as the undo lap: another install's
	 * counter has its own numbering.
	 *
	 * The stop record of the undone refuel (by its count and bridge) names
	 * the row it ticked, which may not be the row whose lap saw the refuel
	 * (the stop went on the lap holding it); a record still waiting for its
	 * lap is cancelled instead. With no record, the row is found by its lap's count.
	 *
	 * @param array{refuels_channel: string, count: float, used_channel: string, unit: string, bridge_id: ?string, asset_id: ?string} $undo
	 */
	public static function undoStop(Scope $s, string $planId, int $undoSeq, array $undo): void {
		$rows = $s->all(
			'SELECT sl.id, sl.seq, sl.is_pit, sl.telemetry_pit, sl.telemetry_pit_crew, sl.dash_fuel_used_l, sl.telemetry_fuel_before_l, sl.notes, tl.stats_json, tl.bridge_id
			 FROM strategy_laps sl LEFT JOIN telemetry_laps tl ON tl.id = sl.telemetry_lap_id AND tl.team_id = sl.team_id
			 WHERE sl.team_id = :team_id AND sl.plan_id = :plan AND sl.deleted_at IS NULL ORDER BY sl.seq DESC',
			['plan' => $planId],
		);
		// The undone refuel's stop record names the row it ticked; one still
		// waiting for its lap is cancelled, so it never ticks one.
		$record = ($undo['asset_id'] ?? null) === null ? null : $s->one(
			'SELECT id, strategy_lap_id, applied_at FROM telemetry_pit_stops WHERE team_id = :team_id AND asset_id = :asset AND refuel = 1
			 AND refuel_count = :count AND bridge_id <=> :bridge ORDER BY start_at DESC LIMIT 1',
			['asset' => $undo['asset_id'], 'count' => (int) $undo['count'], 'bridge' => $undo['bridge_id'] ?? null],
		);
		if ($record !== null && $record['applied_at'] === null) {
			$s->execute('UPDATE telemetry_pit_stops SET applied_at = UTC_TIMESTAMP() WHERE id = :id AND team_id = :team_id', ['id' => $record['id']]);
			return;
		}
		$stop = null;
		foreach ($rows as $r) {
			if ($record !== null && $record['strategy_lap_id'] !== null) {
				if ($r['id'] === $record['strategy_lap_id']) {
					$stop = (int) $r['telemetry_pit'] === 1 && (int) $r['telemetry_pit_crew'] === 0 ? $r : null;
					break;
				}
				continue;
			}
			if ((int) $r['seq'] > $undoSeq) {
				continue;
			}
			$last = (json_decode((string) $r['stats_json'], true) ?: [])[$undo['refuels_channel']]['last'] ?? null;
			if ((int) $r['telemetry_pit'] === 1 && (int) $r['telemetry_pit_crew'] === 0 && is_numeric($last) && (float) $last === $undo['count']
				&& $r['bridge_id'] === ($undo['bridge_id'] ?? null)) {
				$stop = $r;
				break;
			}
		}
		if ($stop === null) {
			return;
		}
		$before = $stop['telemetry_fuel_before_l'] === null ? null : (float) $stop['telemetry_fuel_before_l'];
		Telemetry::write($s, 'strategy_laps', $stop['id'], [
			'telemetry_pit' => 0, 'is_pit' => 0, 'telemetry_fuel_before_l' => null, 'telemetry_fuel_after_l' => null,
		] + ($stop['notes'] === Telemetry::REFUEL_NOTE ? ['notes' => null] : []));
		$same = fn (mixed $a, mixed $b) => $a !== null && $b !== null && abs((float) $a - (float) $b) < 0.005;
		foreach ($rows as $r) {
			if ((int) $r['seq'] < (int) $stop['seq'] || (int) $r['seq'] >= $undoSeq) {
				continue;
			}
			$line = Telemetry::litres((json_decode((string) $r['stats_json'], true) ?: [])[$undo['used_channel']]['last'] ?? null, $undo['unit']);
			if ($line === null) {
				continue;
			}
			// The stop's own row holds the reading before the fill, and the restored count at its
			// line is that plus what burned to the line; other rows hold the line reading itself.
			$holdsBefore = $r['id'] === $stop['id'] && $before !== null && $same($r['dash_fuel_used_l'], $before);
			if (!$holdsBefore && !$same($r['dash_fuel_used_l'], $line)) {
				continue;
			}
			Telemetry::write($s, 'strategy_laps', $r['id'], ['dash_fuel_used_l' => $before === null ? null : round($line + $before, 2)]);
		}
	}
}
