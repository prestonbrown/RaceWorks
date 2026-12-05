<?php
/**
 * tests/run.php — integration tests against a real MySQL/MariaDB database.
 *
 *     php tests/run.php
 *
 * Like ShopWorks' tests, it creates a scratch database, runs every migration
 * into it, exercises the code, then drops it. It never touches the app's own
 * database. Connection details come from RW_TEST_DB_HOST / RW_TEST_DB_USER /
 * RW_TEST_DB_PASS (defaults: 127.0.0.1, root, no password). Without a
 * database it prints SKIP and exits 0.
 *
 * What it guards, most important first:
 *   - one team can never read or attach another team's records
 *   - part mileage is derived correctly from installs x sessions
 *   - private data is encrypted and tamper-evident
 *   - time zone, unit and duration conversions round-trip
 */

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use RaceWorks\Controllers\ImportController;
use RaceWorks\Controllers\SetupController;
use RaceWorks\Core\Auth;
use RaceWorks\Core\Config;
use RaceWorks\Core\Crypto;
use RaceWorks\Core\Db;
use RaceWorks\Core\Form;
use RaceWorks\Core\Migrator;
use RaceWorks\Core\Scope;
use RaceWorks\Core\Time;
use RaceWorks\Core\Units;
use RaceWorks\Core\Uuid;
use RaceWorks\Bridge;
use RaceWorks\FuelCommands;
use RaceWorks\Debrief;
use RaceWorks\Garage;
use RaceWorks\LapFlags;
use RaceWorks\RaceMonitorFinder;
use RaceWorks\StartGate;
use RaceWorks\Telemetry;
use RaceWorks\LapDriver;
use RaceWorks\Timing;

$host = getenv('RW_TEST_DB_HOST') ?: '127.0.0.1';
$user = getenv('RW_TEST_DB_USER') ?: 'root';
$pass = getenv('RW_TEST_DB_PASS') ?: '';
$name = 'rw_test_' . getmypid();

try {
	$server = new PDO("mysql:host={$host}", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (PDOException $e) {
	echo "SKIP: no test database reachable ({$host} as {$user}): {$e->getMessage()}\n";
	exit(0);
}
register_shutdown_function(fn () => $server->exec("DROP DATABASE IF EXISTS `{$name}`"));

Config::set([
	'db' => ['host' => $host, 'port' => 3306, 'name' => $name, 'user' => $user, 'pass' => $pass],
	'app_key' => str_repeat('ab', 32),
	'base_path' => '',
]);

$passed = 0;
$failed = 0;
function check(bool $ok, string $label): void {
	global $passed, $failed;
	if ($ok) {
		$passed++;
	} else {
		$failed++;
		echo "FAIL: {$label}\n";
	}
}
function throws(callable $fn): bool {
	try {
		$fn();
	} catch (Throwable) {
		return true;
	}
	return false;
}

// ── Schema ───────────────────────────────────────────────────────────────────
$migrator = new Migrator(db(), RW_ROOT . '/migrations');
$applied = $migrator->migrate();
check(count($applied) >= 4, 'all migrations apply to an empty database');
check($migrator->pending() === [], 'nothing pending after migrating');
check($migrator->migrate() === [], 'running migrations again does nothing');

// ── Two teams ────────────────────────────────────────────────────────────────
$teamA = SetupController::createTeam('Team A', 'America/New_York', 'mi');
$teamB = SetupController::createTeam('Team B', 'Europe/London', 'km');
$a = new Scope(db(), $teamA, null);
$b = new Scope(db(), $teamB, null);
Auth::useTeamForDisplay(db()->one('SELECT * FROM teams WHERE id = :id', ['id' => $teamA]));

check(count($a->all('SELECT * FROM part_types WHERE team_id = :team_id')) === 3, 'new team gets three standard part types');

// ── Isolation ────────────────────────────────────────────────────────────────
$trackB = $b->insert('tracks', ['name' => 'Team B secret track', 'timezone' => 'Europe/London']);
check($a->find('tracks', $trackB) === null, 'team A cannot find team B\'s track by id');
check(throws(fn () => $a->findOrFail('tracks', $trackB)), 'findOrFail on another team\'s id is a 404');
check(throws(fn () => $a->update('tracks', $trackB, ['name' => 'hijacked'])), 'team A cannot update team B\'s track');
check(throws(fn () => $a->delete('tracks', $trackB)), 'team A cannot delete team B\'s track');
check($b->find('tracks', $trackB)['name'] === 'Team B secret track', 'team B\'s track is untouched');
check(throws(fn () => $a->all('SELECT * FROM tracks')), 'scope refuses SQL without :team_id');
check(count($a->all('SELECT * FROM tracks WHERE team_id = :team_id', ['team_id' => $teamB])) === 0, 'a passed-in team_id is overwritten with the scope\'s own');

// Forms only accept offered options, and options come from team-scoped queries.
$errors = [];
$fields = ['track_id' => ['label' => 'Track', 'type' => 'select', 'options' => options($a->all('SELECT id, name FROM tracks WHERE team_id = :team_id'), 'name')]];
Form::parse($fields, ['track_id' => $trackB], form_ctx(), $errors);
check(isset($errors['track_id']), 'a form rejects another team\'s id in a select');

// ── Audit log ────────────────────────────────────────────────────────────────
$trackA = $a->insert('tracks', ['name' => 'VIR', 'timezone' => 'America/New_York']);
$a->update('tracks', $trackA, ['city' => 'Alton']);
$a->update('tracks', $trackA, ['city' => 'Alton']);   // no change → no log line
$log = $a->all("SELECT action, changes FROM audit_log WHERE team_id = :team_id AND entity_id = :id ORDER BY created_at, id", ['id' => $trackA]);
// Ids are time-ordered only to the millisecond, so a create and an update in
// the same millisecond can sort either way: look rows up by action, not position.
$byAction = array_column($log, null, 'action');
check(count($log) === 2 && isset($byAction['create'], $byAction['update']), 'create and one real update are logged; a no-op update is not');
check(str_contains((string) ($byAction['update']['changes'] ?? ''), 'Alton'), 'the update log holds old and new values');

// ── Garage: usage derived from installs x sessions ───────────────────────────
$layout = $a->insert('track_layouts', ['track_id' => $trackA, 'name' => 'Full course', 'length_km' => 5.2627, 'is_default' => 1]);
$car = $a->insert('assets', ['kind' => 'car', 'nickname' => '979', 'base_km' => 0]);
$tireType = $a->value("SELECT id FROM part_types WHERE team_id = :team_id AND category = 'tire'");
$padType = $a->value("SELECT id FROM part_types WHERE team_id = :team_id AND category = 'brake_pad'");
$tire = $a->insert('parts', ['part_type_id' => $tireType, 'serial' => 'T-1', 'initial_km' => 10]);
$pad = $a->insert('parts', ['part_type_id' => $padType, 'serial' => 'P-1', 'initial_km' => 0]);

$a->insert('track_sessions', ['asset_id' => $car, 'layout_id' => $layout, 'starts_at' => '2026-06-01 14:00:00', 'laps' => 5]);       // before install
$a->insert('installations', ['part_id' => $tire, 'asset_id' => $car, 'position' => 'FL', 'installed_at' => '2026-06-02 12:00:00']);
$a->insert('installations', ['part_id' => $pad, 'asset_id' => $car, 'position' => 'FL', 'installed_at' => '2026-06-02 12:00:00']);
$a->insert('track_sessions', ['asset_id' => $car, 'layout_id' => $layout, 'starts_at' => '2026-06-03 14:00:00', 'laps' => 10]);
$a->insert('track_sessions', ['asset_id' => $car, 'layout_id' => $layout, 'starts_at' => '2026-06-04 14:00:00', 'laps' => 20, 'distance_km_override' => 100]);

$garage = new Garage($a);
$usage = $garage->usage([$tire, $pad]);
check($usage[$tire]['sessions'] === 2, 'sessions before the install don\'t count');
check(abs($usage[$tire]['km'] - (10 * 5.2627 + 100)) < 0.001, 'distance = laps x layout length, or the manual override');
check($usage[$pad]['sessions'] === 2, 'a pad and a tire can share a position');

$a->execute("UPDATE installations SET removed_at = '2026-06-03 20:00:00' WHERE team_id = :team_id AND part_id = :part", ['part' => $tire]);
$usage = $garage->usage([$tire]);
check($usage[$tire]['sessions'] === 1, 'sessions after removal don\'t count');
$decorated = $garage->parts('AND p.id = :id', ['id' => $tire])[0];
check(abs($decorated['total_km'] - (10 + 10 * 5.2627)) < 0.001, 'total includes distance the part had when entered');
check($decorated['status'] === 'spare', 'a removed part is a spare');

// Correcting a layout length fixes every total, because nothing is stored.
$a->update('track_layouts', $layout, ['length_km' => 5.0]);
check(abs($garage->usage([$tire])[$tire]['km'] - 50.0) < 0.001, 'changing a layout length updates derived mileage');

// Team B's sessions on a car id they don't own can't leak into team A's usage.
$b->insert('assets', ['kind' => 'car', 'nickname' => 'B car', 'base_km' => 0]);
check($garage->usage([$tire])[$tire]['sessions'] === 1, 'usage is unaffected by another team\'s data');

// ── Run sheet tires: laps per tire, and no double counting in Garage ─────────
// The car has tire $t1 installed through the garage. A run sheet logged as a
// session starts on $t1 at FL and swaps to $t2 at a pit stop on lap 3.
$t1 = $a->insert('parts', ['part_type_id' => $tireType, 'serial' => 'RS-1', 'initial_km' => 0]);
$t2 = $a->insert('parts', ['part_type_id' => $tireType, 'serial' => 'RS-2', 'initial_km' => 0]);
$a->insert('installations', ['part_id' => $t1, 'asset_id' => $car, 'position' => 'FL', 'installed_at' => '2026-07-01 00:00:00']);
$ev = $a->insert('events', ['name' => 'Test day', 'start_date' => '2026-07-02', 'end_date' => '2026-07-02', 'layout_id' => $layout]);
$sess = $a->insert('track_sessions', ['asset_id' => $car, 'layout_id' => $layout, 'starts_at' => '2026-07-02 15:00:00', 'laps' => 5, 'kind' => 'practice']);
$sheet = $a->insert('strategy_plans', ['event_id' => $ev, 'name' => 'FP1', 'mode' => 'practice', 'race_length_ms' => 3600000, 'tank_capacity_l' => 80,
	'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 95000, 'session_id' => $sess, 'start_tires' => json_encode(['set_id' => null, 'tires' => ['FL' => $t1]])]);
foreach ([1, 2, 3, 4, 5] as $n) {
	$a->insert('strategy_laps', ['plan_id' => $sheet, 'seq' => $n, 'flag' => 'G', 'lap_ms' => 95000, 'is_pit' => $n === 3 ? 1 : 0,
		'stop_data' => $n === 3 ? json_encode(['tires' => ['FL' => $t2]]) : null]);
}
\RaceWorks\RunSheetTires::rebuild($a, $sheet);
$u = $garage->usage([$t1, $t2]);
check($u[$t1]['laps'] === 3, 'run sheet: the old tire gets laps 1-3 (the in-lap included), not the whole session');
check($u[$t2]['laps'] === 2, 'run sheet: the new tire counts from the lap after the stop');
check(abs($u[$t2]['km'] - 2 * 5.0) < 0.001, 'run sheet tire distance uses the session layout length');

// Odometer readings are the truth: a test drive between sessions counts.
$padType2 = $a->insert('part_types', ['name' => 'Pad (odo)', 'category' => 'brake_pad']);
$odoPad = $a->insert('parts', ['part_type_id' => $padType2, 'serial' => 'OD-1', 'initial_km' => 0]);
$a->insert('installations', ['part_id' => $odoPad, 'asset_id' => $car, 'position' => 'FL', 'installed_at' => '2026-08-01 00:00:00']);
$a->insert('odometer_readings', ['asset_id' => $car, 'read_at' => '2026-08-01 01:00:00', 'odometer_km' => 5000]);
$a->insert('track_sessions', ['asset_id' => $car, 'layout_id' => $layout, 'starts_at' => '2026-08-02 15:00:00', 'laps' => 4, 'kind' => 'test']);
$a->insert('odometer_readings', ['asset_id' => $car, 'read_at' => '2026-08-03 12:00:00', 'odometer_km' => 5045]);
check(abs($garage->usage([$odoPad])[$odoPad]['km'] - 45.0) < 0.001, 'odometer: a pad gets the 20 km session and the 25 km test drive the session list never saw');
check(abs($garage->usage([$odoPad], '2026-08-02 16:00:00')[$odoPad]['km'] - 45.0) < 0.001 && abs($garage->usage([$odoPad], '2026-08-02 12:00:00')[$odoPad]['km']) < 0.001, 'odometer: distance up to a moment (for the wear chart)');
check(\RaceWorks\Odometer::check($a, $car, $a->insert('odometer_readings', ['asset_id' => $car, 'read_at' => '2026-08-04 00:00:00', 'odometer_km' => 4990])) !== null, 'odometer: a reading lower than an earlier one is flagged');

// Sub-jobs: "-" lines nest under the heading above; a heading follows its sub-jobs.
$jl = $a->insert('job_lists', ['title' => 'Unpack & Setup']);
foreach (['Unpack Trailer - Items to Garage:', '-Tire carts', '-Tool box', 'Unpack Trailer - Items to Pit Lane:', '-Timing stand', '-Fire extinguisher', 'Fuel up'] as $n => $t) {
	$a->insert('jobs', ['list_id' => $jl, 'title' => $t, 'sort_order' => ($n + 1) * 10]);
}
check(\RaceWorks\Jobs::nestDashes($a, $jl) === 4, 'sub-jobs: four "-" lines nest under their headings');
$garage = $a->value("SELECT id FROM jobs WHERE team_id = :team_id AND list_id = :l AND title LIKE 'Unpack Trailer - Items to Garage%'", ['l' => $jl]);
$subs = $a->all('SELECT * FROM jobs WHERE team_id = :team_id AND parent_id = :p ORDER BY sort_order', ['p' => $garage]);
check(array_column($subs, 'title') === ['Tire carts', 'Tool box'], 'sub-jobs: dashes dropped, order kept');
$counts = fn () => $a->one('SELECT ' . \RaceWorks\Jobs::countsSql() . ' FROM job_lists l WHERE l.team_id = :team_id AND l.id = :l', ['l' => $jl]);
check((int) $counts()['total'] === 5, 'sub-jobs: progress counts work items (4 sub-jobs + 1 plain job), not headings');
\RaceWorks\Jobs::setDone($a, $subs[0], true);
check($a->value('SELECT status FROM jobs WHERE team_id = :team_id AND id = :id', ['id' => $garage]) === 'todo', 'sub-jobs: one of two done, heading still open');
\RaceWorks\Jobs::setDone($a, $a->find('jobs', $subs[1]['id']), true);
check($a->value('SELECT status FROM jobs WHERE team_id = :team_id AND id = :id', ['id' => $garage]) === 'done', 'sub-jobs: all done ticks the heading');
$a->insert('jobs', ['list_id' => $jl, 'parent_id' => $garage, 'title' => 'Car', 'sort_order' => 30]);
\RaceWorks\Jobs::syncParent($a, $garage);
check($a->value('SELECT status FROM jobs WHERE team_id = :team_id AND id = :id', ['id' => $garage]) === 'todo', 'sub-jobs: a new open sub-job reopens the heading');
\RaceWorks\Jobs::setDone($a, $a->find('jobs', $garage), true);
check((int) $a->value("SELECT COUNT(*) FROM jobs WHERE team_id = :team_id AND parent_id = :p AND status = 'done'", ['p' => $garage]) === 3 && (int) $counts()['done'] === 3, 'sub-jobs: ticking the heading ticks all its sub-jobs');
check($u[$t1]['sessions'] === 1, 'the logged session is not counted again through the installation');

// Bulk naming: "18-R08-{S}{P}" in sets of four gives 18-R08-11..14, 21..24.
[$names, $groups] = \RaceWorks\Controllers\GarageController::fromPattern('18-R08-{S}{P}', 2, 1, true, ['FL', 'FR', 'RL', 'RR']);
check($names === ['18-R08-11', '18-R08-12', '18-R08-13', '18-R08-14', '18-R08-21', '18-R08-22', '18-R08-23', '18-R08-24'], 'tire names from a set/position pattern');
check($groups['18-R08-23'] === [2, 2], 'each name knows its set and position');
[$names] = \RaceWorks\Controllers\GarageController::fromPattern('P-{NNN}', 3, 9, false, ['FL']);
check($names === ['P-009', 'P-010', 'P-011'], 'running numbers pad to the number of Ns');

// ── Checklist templates ─────────────────────────────────────────────────────
$ck = \RaceWorks\Checklist::parse("# comment\n## After\nClean car\nPads | input: mm | fields: FA 1, FA 2\nPump out fuel | link: pumpout | note: litres\nTires off | choice: Save, Discard\nNotes | text\nOdd | link: nonsense");
check(count($ck) === 6 && $ck[0]['section'] === 'After' && $ck[0]['spec'] === [], 'checklist: sections and plain items');
check($ck[1]['spec'] === ['input' => 'mm', 'fields' => ['FA 1', 'FA 2']], 'checklist: several numbers with a unit');
check($ck[2]['spec'] === ['link' => 'pumpout', 'note' => 'litres'], 'checklist: run sheet links and notes');
check($ck[3]['spec']['choice'] === ['Save', 'Discard'] && $ck[4]['spec'] === ['text' => true], 'checklist: choices and text');
check(!isset($ck[5]['spec']['link']), 'checklist: unknown links are ignored');
check(count(\RaceWorks\Checklist::parse(\RaceWorks\Checklist::WORK_LIST_718)) === 22, 'the 718 work list template parses to 22 items');
$pads = \RaceWorks\Controllers\ChecklistsController::padsByCorner(['FA 1' => 14, 'FA 2' => 13.5, 'FA 3' => 13, 'FA 4' => 12.5, 'RA 2' => 11, 'RA 4' => 'x']);
check($pads['FL'] === ['inside_mm' => 13.5, 'center_mm' => null, 'outside_mm' => 14.0] && $pads['FR'] === ['inside_mm' => 13.0, 'center_mm' => null, 'outside_mm' => 12.5], 'pads: FA 1-4 read LF outer, LF inner, RF inner, RF outer');
check(array_keys($pads) === ['FL', 'FR', 'RL'] && $pads['RL']['inside_mm'] === 11.0 && $pads['RL']['outside_mm'] === null, 'pads: rear the same way, blank and bad corners left out');

// ── Odometer ────────────────────────────────────────────────────────────────
$sess = ['s1' => ['2026-05-01 10:00:00', 10.0], 's2' => ['2026-05-02 10:00:00', 10.0], 's3' => ['2026-05-10 10:00:00', 10.0]];
$plain = \RaceWorks\Odometer::fromArrays('car', 100.0, [], $sess);
check(abs($plain->at('car', '2026-05-03 00:00:00') - 120.0) < 1e-9, 'odometer: no readings = base + sessions, as before');
$odo = \RaceWorks\Odometer::fromArrays('car', 100.0, [['2026-05-01 09:00:00', 1000.0], ['2026-05-03 00:00:00', 1050.0]], $sess);
check(abs($odo->sessionKm('car', 's1') - 25.0) < 1e-9 && abs($odo->sessionKm('car', 's2') - 25.0) < 1e-9, 'odometer: 50 km between readings shared over two 10 km sessions = 25 each');
check(abs($odo->at('car', '2026-05-01 12:00:00') - 1025.0) < 1e-9, 'odometer: after the first session, 1000 + 25');
check(abs($odo->at('car', '2026-05-11 00:00:00') - 1060.0) < 1e-9, 'odometer: after the last reading, sessions add on top (1050 + 10)');
check(abs($odo->at('car', '2026-04-30 00:00:00') - 1000.0) < 1e-9, 'odometer: before the first reading, counting back over sessions');
$show = \RaceWorks\Odometer::fromArrays('car', 0.0, [['2026-06-01 00:00:00', 2000.0], ['2026-06-03 00:00:00', 2040.0]], []);
check(abs($show->at('car', '2026-06-02 00:00:00') - 2020.0) < 1e-9, 'odometer: no sessions between readings (a car show), spread by time');

// ── Garage: axle sets ─────────────────────────────────────────────────────────
$pad = ['category' => 'brake_pad', 'positions' => 'FL,FR,RL,RR'];
check(\RaceWorks\Garage::setPositions($pad, 'front') === ['FL', 'FR'] && \RaceWorks\Garage::setPositions($pad, 'rear') === ['RL', 'RR'], 'brake pad sets cover one axle');
check(\RaceWorks\Garage::setPositions(['category' => 'tire', 'positions' => 'FL,FR,RL,RR'], 'front') === ['FL', 'FR', 'RL', 'RR'], 'tire sets cover every corner, whatever axle says');
check(\RaceWorks\Garage::setPositions($pad, null) === ['FL', 'FR', 'RL', 'RR'], 'a pad set with no axle yet still lists every corner (flagged on the Sets page)');

// ── Typing times on a phone number pad ───────────────────────────────────────
check(\RaceWorks\Core\Time::parseDuration('1.35.500') === 95500 && \RaceWorks\Core\Time::parseDuration('1,35,5') === 95500
	&& \RaceWorks\Core\Time::parseDuration('95,5') === 95500 && \RaceWorks\Core\Time::parseDuration('0.30.00') === 30000 && \RaceWorks\Core\Time::parseDuration('0.30.00.0') === 1800000, 'times: dots and commas stand in for colons (two or more), the last is always the decimal point');

// ── Weather ──────────────────────────────────────────────────────────────────
check(\RaceWorks\Weather::compass(200) === 'SSW' && \RaceWorks\Weather::compass(359) === 'N' && \RaceWorks\Weather::compass(90) === 'E', 'weather: wind direction as a compass point');
$fc = ['hourly' => ['time' => [0, 3600, 7200, 10800, 14400], 'precipitation_probability' => [10, 60, 80, 20, 50], 'precipitation' => [0, 0, 1.2, 0, 0],
	'weather_code' => [0, 61, 63, 3, 80], 'temperature_2m' => [20, 19, 18, 18, 17], 'wind_speed_10m' => [10, 12, 14, 9, 8], 'wind_gusts_10m' => [20, 25, 30, 15, 12],
	'wind_direction_10m' => [180, 190, 200, 210, 220], 'is_day' => [1, 1, 1, 1, 0]]];
check(\RaceWorks\Weather::spells($fc, 0, 18000) === [['from' => 3600, 'to' => 10800], ['from' => 14400, 'to' => 18000]], 'weather: wet hours make rain spells, start to end');
$h = \RaceWorks\Weather::hour($fc, 15000);
check($h['icon'] === 'rain' && $h['label'] === 'Rain showers' && \RaceWorks\Weather::hour($fc, 99999) === null, 'weather: the hour for a time, and nothing past the forecast');

// ── Race control sheet ───────────────────────────────────────────────────────
use RaceWorks\RaceControl;
check(RaceControl::sheetId('https://docs.google.com/spreadsheets/d/1teBnLDWmf4Gu7GTAPcXRQJUKCFXaVDCPEAg3ci1boq0/edit?usp=drivesdk') === '1teBnLDWmf4Gu7GTAPcXRQJUKCFXaVDCPEAg3ci1boq0'
	&& RaceControl::gidFromUrl('https://docs.google.com/spreadsheets/d/x/edit#gid=1923638711') === '1923638711', 'race control: sheet id and tab id from links');
// A made-up tab in WRL's layout (the first heading is a paragraph ending in "Time", with a line break).
$rcCsv = "\"TEST TRACK SATURDAY Penalties will be assessed by corner call\nTime\",\"Corner\",\"Car #\",\"Car #\",\"Note\",\"Status\",\"Penalty / Action\",\"Status Key Penalty/Action Key \",\"Final 1 Lap \",\"OverTurned Warning \"\n"
	. "\"7:59 AM\",\"\",\"\",\"\",\"GREEN FLAG\",\"\",\"\",\"\",\"\",\"\"\n"
	. "\"8:03 AM\",\"7\",\"62\",\"\",\"TRACK LIMITS\",\"FINAL\",\"WARNING\",\"\",\"\",\"\"\n"
	. "\"8:20 AM\",\"\",\"62\",\"\",\"PIT INFRACTION\",\"FINAL\",\"DRIVE THRU\",\"CAR RUNNING WHILE FUELING\",\"\",\"\"\n"
	. "\"8:31 AM\",\"11\",\"424\",\"45\",\"CONTACT\",\"FINAL\",\"1 LAP\",\"\",\"\",\"\"\n"
	. "\"8:40 AM\",\"3\",\"18\",\"\",\"4 OFF - CONTINUED\",\"FINAL\",\"NO ACTION REQUIRED\",\"\",\"\",\"\"\n"
	. "\"8:45 AM\",\"\",\"53\",\"\",\"TRACK LIMITS\",\"\",\"WARNING\",\"\",\"\",\"YES\"\n"
	. "\"\",\"\",\"\",\"\",\"\",\"\",\"\",\"\",\"\",\"\"\n";
$rc = RaceControl::parse($rcCsv);
check(count($rc) === 6 && array_column($rc, 'kind') === ['session', 'warning', 'penalty', 'penalty', 'incident', 'incident'], 'race control: rows read past a multi-line heading; session, warning, penalty, no action, overturned');
check($rc[3]['cars'] === ['424', '45'] && $rc[2]['notes'] === 'CAR RUNNING WHILE FUELING' && $rc[2]['penalty'] === 'DRIVE THRU', 'race control: both cars of a contact, notes and the penalty');
$rcTabs = [['gid' => '1', 'name' => 'WGI SATURDAY 2025'], ['gid' => '2', 'name' => 'Copy of WGI SATURDAY 2026'], ['gid' => '3', 'name' => 'WGI SATURDAY 2026'],
	['gid' => '4', 'name' => 'Road ATL-Saturday'], ['gid' => '5', 'name' => 'UMC SATURDAY '], ['gid' => '6', 'name' => 'COTA 24 FRIDAY']];
check(RaceControl::pickTab($rcTabs, '2026-08-15', ['Watkins', 'Glen', 'WGI'])['gid'] === '3', 'race control: the tab for the weekday, year and track (not last year\'s, not a copy)');
check(RaceControl::pickTab($rcTabs, '2026-06-06', ['Utah', 'Motorsports', 'Campus', 'UMC'])['gid'] === '5' && RaceControl::pickTab($rcTabs, '2024-11-01', ['Circuit', 'Americas', 'COTA'])['gid'] === '6', 'race control: short names and two-digit years');
check(RaceControl::pickTab($rcTabs, '2026-08-15', ['Sebring']) === null, 'race control: a weekday alone is not a match');

// ── Uploads ──────────────────────────────────────────────────────────────────
check(\RaceWorks\Uploads::isLocal('/f/' . str_repeat('a1', 16)) && !\RaceWorks\Uploads::isLocal('https://example.com/logo.png') && !\RaceWorks\Uploads::isLocal('/f/../config'), 'uploads: our files are told apart from links elsewhere (and odd paths)');

// ── Pit clock ────────────────────────────────────────────────────────────────
$entries = [['id' => 'e1', 'race_number' => '979', 'nickname' => 'Cayman'], ['id' => 'e2', 'race_number' => '980', 'nickname' => 'Cayman 2']];
$items = [
	['starts_at' => '2026-12-05 09:00:00', 'ends_at' => null, 'title' => 'Driver meeting', 'entry_id' => null, 'is_internal' => 0],
	['starts_at' => '2026-12-05 14:30:00', 'ends_at' => null, 'title' => '#979 R1 grid closed', 'entry_id' => 'e1', 'is_internal' => 1],
	['starts_at' => '2026-12-05 15:00:00', 'ends_at' => '2026-12-05 15:40:00', 'title' => '#979 R1', 'entry_id' => 'e1', 'is_internal' => 0],
	['starts_at' => '2026-12-05 15:00:00', 'ends_at' => '2026-12-05 15:40:00', 'title' => '#980 R1', 'entry_id' => 'e2', 'is_internal' => 0],
];
$cars = \RaceWorks\Controllers\ClockController::cars($items, $entries);
check(array_column($cars[0]['items'], 'label') === ['Driver meeting', 'R1 grid closed', 'R1 start', 'R1 end'], 'pit clock: a car gets all-car items and its own, in order, with start and end, its number left off');
check(array_column($cars[1]['items'], 'label') === ['Driver meeting', 'R1 start', 'R1 end'] && $cars[1]['label'] === '#980', "pit clock: another car doesn't get the first car's items");
check(count(\RaceWorks\Controllers\ClockController::cars($items, [])) === 1, 'pit clock: no cars entered, one countdown with everything');
check(array_column($cars[0]['items'], 'side') === ['series', 'team', 'series', 'series'], "pit clock: the series schedule and the team's own items are told apart");

// ── Logger CSV ───────────────────────────────────────────────────────────────
$lg = \RaceWorks\LoggerImport::parse("Lap number;Laps;Oil (°C);Lap time;Lap number\n;1 (Out Lap);88,5;02:54.368;1\n;2;94;02:12.821;2\n;6 (In Lap);98;00:43.598;6\n;0 (Prac 2);89;04:21.452;0\n;1;90;02:10.000;1");
check($lg['lapColumn'] === 'Laps' && $lg['columns'] === ['Oil (°C)', 'Lap time'], 'logger: lap column found, repeated lap columns skipped, semicolons');
check(count($lg['blocks']) === 2 && $lg['blocks'][0][0]['lap'] === 1 && $lg['blocks'][1][0]['lap'] === 0, 'logger: a restart in lap numbers starts a new session');
check($lg['blocks'][0][0]['values']['Oil (°C)'] === 88.5 && abs($lg['blocks'][0][1]['values']['Lap time'] - 132.821) < 1e-9, 'logger: decimal commas and mm:ss lap times');

// ── Encryption ───────────────────────────────────────────────────────────────
$secret = Crypto::encrypt('TT1274B76');
check(str_starts_with((string) $secret, 'v1:') && !str_contains((string) $secret, 'TT1274'), 'encrypted value hides the plain text');
check(Crypto::decrypt($secret) === 'TT1274B76', 'decrypts back to the original');
$tampered = substr((string) $secret, 0, -2) . (substr((string) $secret, -2) === 'AA' ? 'BB' : 'AA');
check(Crypto::decrypt($tampered) === null, 'a tampered value fails to decrypt instead of returning garbage');
check(Crypto::mask('TT1274B76') === '••••B76', 'masking shows only the tail');

// ── Time, units, durations ───────────────────────────────────────────────────
check(Time::toUtc('2026-12-05T10:00', 'America/Chicago') === '2026-12-05 16:00:00', 'track local time → UTC (CST)');
check(Time::toUtc('2026-07-05T10:00', 'America/Chicago') === '2026-07-05 15:00:00', 'track local time → UTC (CDT)');
check(Time::inputValue('2026-12-05 16:00:00', 'America/Chicago') === '2026-12-05T10:00', 'UTC → form value in track time');
check(Time::parseDuration('1:35.5') === 95500 && Time::parseDuration('2:00:00') === 7200000, 'durations parse');
check(Time::duration(95500) === '1:35.500' && Time::duration(7200000, true, 0) === '2:00:00', 'durations format');
check(abs(Units::toKm(2.279, 'mi') - 3.66766) < 0.0001, 'miles → km');
check(abs(Units::mmTo(Units::toMm(10.0, '32nds'), '32nds') - 10.0) < 1e-9, 'tread 32nds round-trip');
check(Uuid::valid(Uuid::v7()) && Uuid::v7() !== Uuid::v7(), 'UUIDv7 ids are valid and unique');

// ── Setup sheets ─────────────────────────────────────────────────────────────
$sheet = \RaceWorks\SetupSheet::parse("# comment\n## Alignment\nCamber | deg | corners\nCaster | deg | axle\n## Aero\nRear wing | deg\nRear wing | deg");
check(count($sheet) === 2 && count($sheet[0]['fields']) === 2, 'template text parses into sections and fields');
check($sheet[0]['fields'][0]['key'] === 'alignment.camber' && $sheet[0]['fields'][0]['layout'] === 'corners', 'field keys and layouts');
check($sheet[1]['fields'][0]['key'] !== $sheet[1]['fields'][1]['key'], 'two fields with the same label still get different keys');
check(count(\RaceWorks\SetupSheet::parse(\RaceWorks\SetupSheet::DEFAULT_TEMPLATE)) >= 6, 'the standard sheet parses');
$before = \RaceWorks\SetupSheet::collect($sheet, ['alignment.camber' => ['FL' => '-3.2', 'FR' => '-3.2'], 'alignment.caster' => ['F' => '7'], 'aero.rear-wing' => ['_' => ' 6 ']]);
$after = \RaceWorks\SetupSheet::collect($sheet, ['alignment.camber' => ['FL' => '-3.4', 'FR' => '-3.2'], 'alignment.caster' => ['F' => '7'], 'aero.rear-wing' => ['_' => '7']]);
check(($before['aero.rear-wing'] ?? null) === '6', 'single values are trimmed and stored as text');
$diff = \RaceWorks\SetupSheet::diff($sheet, $before, $after);
check(count($diff) === 2, 'diff finds exactly the changed values');
check($diff[0]['slot'] === 'FL' && abs($diff[0]['delta'] + 0.2) < 1e-9, 'diff reports the corner and the numeric change');
check(\RaceWorks\SetupSheet::formatDelta(-0.2) === '−0.2' && \RaceWorks\SetupSheet::formatDelta(1.0) === '+1', 'deltas read like a setup sheet');

// ── Fuel jugs (the "Pit stop gas jug weights" sheet's own numbers) ───────────
$lb = fn (float $v) => Units::toKg($v, 'lb');
$density = Units::toDensity(6.05, 'lb');
check(abs($density - 0.72495) < 0.00001, '6.05 lb/gal is 0.72495 kg/L');
check(abs(Units::densityTo($density, 'lb') - 6.05) < 1e-9, 'density round-trips');
$sheetJugs = [];
foreach ([['1', 8, 14.65], ['2', 8, 14.65], ['3', 8, 14.65], ['4', 8, 14.65], ['5', 5, 15.55], ['6', 5, null]] as [$label, $gal, $dry]) {
	$sheetJugs[] = ['id' => 'jug' . $label, 'label' => $label, 'capacity_l' => Units::toLitres($gal, 'gal'), 'empty_kg' => $dry === null ? null : $lb($dry)];
}
$weights = [
	'jug1' => ['before_kg' => $lb(51.35), 'after_kg' => $lb(14.75)],
	'jug2' => ['before_kg' => $lb(50.65), 'after_kg' => $lb(18.65)],
	'jug3' => ['before_kg' => $lb(51.1), 'after_kg' => $lb(51.1)],
	'jug4' => ['before_kg' => $lb(51.3), 'after_kg' => $lb(14.85)],
];
$calc = \RaceWorks\FuelJugs::stop($sheetJugs, $weights, $density);
check(abs($calc['used_l'] - 65.73) < 0.01, 'sample stop: 105.05 lb used = 65.73 L (sheet shows 65.74 from rounding each jug)');
check($calc['complete'] && $calc['rows'][2]['state'] === 'unused', 'a jug with before = after is unused and the stop is complete');
check(abs($calc['rows'][0]['fuel_before_l'] - (36.70 / 6.05 * 3.785411784)) < 0.001, 'fuel in the jug before = (before - dry) / density');
check($calc['rows'][5]['state'] === 'unweighed', 'jugs with no weights are ignored');
$missing = \RaceWorks\FuelJugs::stop($sheetJugs, $weights + ['jug5' => ['before_kg' => $lb(40.1), 'after_kg' => null]], $density);
check(!$missing['complete'] && abs($missing['used_l'] - $calc['used_l']) < 1e-9, 'a jug weighed before but not after holds the stop back instead of counting as emptied');
$heavier = \RaceWorks\FuelJugs::stop($sheetJugs, ['jug1' => ['before_kg' => $lb(20), 'after_kg' => $lb(30)]], $density);
check(!$heavier['complete'] && $heavier['rows'][0]['state'] === 'heavier', 'after heavier than before is flagged');

// ── Router ───────────────────────────────────────────────────────────────────
$router = new \RaceWorks\Core\Router();
$router->post('/strategy/{id}/fuel/{stopId}', fn () => 'ok');
$match = $router->match(new \RaceWorks\Core\Request('POST', '/strategy/abc/fuel/def'));
check($match !== null && $match['params'] === ['id' => 'abc', 'stopId' => 'def'], 'camelCase route parameters match');

// ── Migrations splitter, CSV import parsing ──────────────────────────────────
check(count(Migrator::split("-- comment; with a semicolon\nCREATE TABLE a (x INT);\nCREATE TABLE b (y INT);")) === 2, 'migration splitter ignores comment lines');
[$headers, $rows] = ImportController::parseCsv("\xEF\xBB\xBFTrack Name,City,Length (Miles)\nCMP,Kershaw,2.279\n,,\nVIR,Alton,3.27\n");
check($headers[0] === 'Track Name' && count($rows) === 2, 'CSV parser drops the BOM and blank rows');
check(ImportController::mapHeaders('tracks', $headers) === [0 => 'name', 1 => 'city', 2 => 'length'], 'sheet headings map to fields');
check(ImportController::mapHeaders('people', ['Name', 'Alergies', 'Coffee Drinker?', 'AAdvantage #'])[3] === 'loyalty:American AAdvantage', 'loyalty columns are recognised');

// ── Telemetry ────────────────────────────────────────────────────────────────

$rawKeyA = Telemetry::newKey();
$keyIdA = $a->insert('telemetry_keys', ['name' => 'Pit laptop', 'key_hash' => Telemetry::keyHash($rawKeyA)], false);
$rawKeyOld = Telemetry::newKey();
$a->insert('telemetry_keys', ['name' => 'Old', 'key_hash' => Telemetry::keyHash($rawKeyOld), 'revoked_at' => '2026-01-01 00:00:00'], false);
check((Telemetry::keyFor(db(), $rawKeyA)['team_id'] ?? null) === $teamA, 'a telemetry key names its team');
check(Telemetry::keyFor(db(), $rawKeyOld) === null, 'a revoked key is refused');
check(Telemetry::keyFor(db(), 'rwt_' . str_repeat('0', 48)) === null && Telemetry::keyFor(db(), '') === null, 'an unknown or empty key is refused');
check($a->value('SELECT last_used_at FROM telemetry_keys WHERE id = :id AND team_id = :team_id', ['id' => $keyIdA]) !== null, 'using a key records when');

$gz = gzencode('{"event_device_id":"ed-1","items":[]}');
check((Telemetry::decodeBody($gz, 'gzip')['event_device_id'] ?? null) === 'ed-1', 'gzip bodies decode');
check(Telemetry::decodeBody('{"x":1}', null) === ['x' => 1] && Telemetry::decodeBody('not json', null) === null, 'plain JSON decodes; junk does not');

$tA = new Telemetry($a);
check(throws(fn () => $tA->ingest(['items' => []])), 'a batch without event_device_id is refused');
check(throws(fn () => $tA->ingest(['event_device_id' => 'ed-1', 'items' => 'x'])), 'a batch whose items are not a list is refused');

// Car 979 carries the Podium logger with streaming key TEST0KEY.
$a->update('assets', $car, ['podium_device' => 'TEST0KEY']);
$t0 = 1796080000000;   // 2026-11-30, ms
$session = ['kind' => 'session', 'event_device_id' => 'ed-1', 'device' => ['id' => 'dev-uuid', 'name' => 'GT4', 'streamingKey' => 'TEST0KEY'],
	'event' => ['id' => 'ev', 'name' => 'Ad-hoc'], 'start_time' => '2026-11-30T18:21:04+00:00', 'channels' => [['name' => 'dash_fuel_l', 'units' => '']]];
$samples = [];
for ($i = 0; $i < 30; $i++) {   // 3 s at 10 Hz: kept at 0, 0.9, 1.8, 2.7 s
	$samples[] = ['kind' => 'sample', 'utc' => $t0 + $i * 100, 'data' => ['Utc' => $t0 + $i * 100, 'dash_fuel_l' => 44]];
}
$batch = ['v' => 1, 'batch_id' => 'b1', 'event_device_id' => 'ed-1', 'items' => array_merge([$session], $samples, [['kind' => 'mystery']])];
$first = $tA->ingest($batch);
check($first['samples'] === 4 && $first['samples_dropped'] === 26, '10 Hz samples are thinned to about 1 Hz');
check($first['ignored'] === 1, 'unknown item kinds are ignored, not refused');
$again = $tA->ingest($batch);
$sessionRow = $a->one("SELECT * FROM telemetry_sessions WHERE team_id = :team_id AND podium_event_device_id = 'ed-1'");
check((int) $a->value('SELECT COUNT(*) FROM telemetry_samples WHERE team_id = :team_id') === 4 && $again['samples'] === 0, 'sending the same batch again stores nothing new');
check((int) $a->value('SELECT COUNT(*) FROM telemetry_sessions WHERE team_id = :team_id') === 1, 'one session per Podium event device');
check($sessionRow['asset_id'] === $car, 'the session is matched to the car by streaming key');
check($sessionRow['device_name'] === 'GT4' && str_contains((string) $sessionRow['channels_json'], 'dash_fuel_l'), 'session details are kept');

$car2 = $a->insert('assets', ['kind' => 'car', 'nickname' => '980', 'base_km' => 0, 'podium_device' => 'dev-2']);
$tA->ingest(['event_device_id' => 'ed-2', 'items' => [['kind' => 'session', 'device' => ['id' => 'dev-2', 'streamingKey' => 'ZZZ']]]]);
check($a->value("SELECT asset_id FROM telemetry_sessions WHERE team_id = :team_id AND podium_event_device_id = 'ed-2'") === $car2, 'the session is matched to the car by Podium device id');

$tB = new Telemetry($b);
$tB->ingest(['event_device_id' => 'ed-1', 'items' => [$session]]);
check($b->value("SELECT asset_id FROM telemetry_sessions WHERE team_id = :team_id AND podium_event_device_id = 'ed-1'") === null, 'another team\'s data never links to this team\'s car');
check((int) $a->value('SELECT COUNT(*) FROM telemetry_sessions WHERE team_id = :team_id') === 2, 'another team\'s batch adds nothing to this team');

// A run sheet for car 979 at an event covering the laps.
$editor = Uuid::v7();
$event = $a->insert('events', ['name' => 'IMS', 'start_date' => '2026-11-29', 'end_date' => '2026-12-01']);
$entry = $a->insert('event_entries', ['event_id' => $event, 'asset_id' => $car]);
$plan = $a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $entry, 'name' => 'Race', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000]);
// calc_fuel_used_l counts up 2.6 L a lap from the last fill.
$lapItem = fn (int $n, int $endMs, array $extra = []) => array_merge(['kind' => 'lap', 'lap' => $n, 'lap_time_s' => 100.5,
	'lap_time_source' => 'logger', 'start_utc' => $endMs - 100500, 'end_utc' => $endMs, 'partial' => false, 'laps_skipped' => 0,
	'fuel' => ['dash_fuel_l' => ['at_line' => 50, 'used' => 2]],
	'stats' => ['Utc' => ['min' => $endMs - 100500, 'max' => $endMs, 'avg' => $endMs - 50000, 'first' => $endMs - 100500, 'last' => $endMs, 'n' => 1000],
		'ecu_toil' => ['min' => 100, 'max' => 110, 'avg' => 105.5, 'first' => 101, 'last' => 109, 'n' => 1000],
		'calc_fuel_used_l' => ['min' => 2.6 * ($n - 1), 'max' => 2.6 * $n, 'avg' => 2.6 * $n - 1.3, 'first' => 2.6 * ($n - 1), 'last' => 2.6 * $n, 'n' => 1000],
		'calc_fuel_trusted' => ['min' => 1, 'max' => 1, 'avg' => 1, 'first' => 1, 'last' => 1, 'n' => 1000],
		'calc_fuel_refuels' => ['min' => 0, 'max' => 0, 'avg' => 0, 'first' => 0, 'last' => 0, 'n' => 1000]]], $extra);
$logRows = fn () => $a->all('SELECT * FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $plan]);

$res = $tA->ingest(['event_device_id' => 'ed-1', 'items' => [$lapItem(1, $t0 + 10000)]]);
check($res['laps'] === 1 && $res['filled'] === 0 && $logRows() === [], 'with fill off, laps are stored but the lap log is untouched');

// Fill on from t0 + 20 s, with two laps already typed.
$a->insert('strategy_laps', ['plan_id' => $plan, 'seq' => 1, 'flag' => 'P', 'created_by' => $editor], false);
$a->insert('strategy_laps', ['plan_id' => $plan, 'seq' => 2, 'flag' => 'G', 'lap_ms' => 99000, 'created_by' => $editor], false);
$a->update('strategy_plans', $plan, ['telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($t0 + 20000), 'telemetry_seq_base' => 2]);
$a->update('assets', $car, ['podium_fuel_used_channel' => 'calc_fuel_used_l', 'podium_fuel_used_unit' => 'L']);
$rev0 = (int) $a->value('SELECT revision FROM strategy_plans WHERE id = :id AND team_id = :team_id', ['id' => $plan]);

$tA->ingest(['event_device_id' => 'ed-1', 'items' => [$lapItem(2, $t0 + 15000)]]);
check(count($logRows()) === 2, 'laps that ended before fill was switched on are left out');

$tA->ingest(['event_device_id' => 'ed-1', 'items' => [$lapItem(3, $t0 + 120000, ['partial' => true])]]);
check(count($logRows()) === 2, 'a partial lap (joined mid-lap) does not fill');

$tA->ingest(['event_device_id' => 'ed-1', 'items' => [$lapItem(4, $t0 + 220000)]]);
$rows = $logRows();
check(count($rows) === 3 && (int) $rows[2]['seq'] === 3 && (int) $rows[2]['lap_ms'] === 100500, 'with no row waiting, telemetry adds the next row with the lap time');
check((float) $rows[2]['dash_fuel_used_l'] === 10.4, 'dash used is the fuel-used channel at the line');
check((int) $rows[2]['entered_ms'] === $t0 + 220000, 'the row\'s lap clock time is when the car crossed the line');
check($rows[2]['created_by'] === null && $rows[2]['fuel_in_car_l'] === null && (int) $rows[2]['is_pit'] === 0, 'telemetry adds the row unclaimed, and never ticks a pit stop');
check($rows[0]['lap_ms'] === null && $rows[0]['telemetry_lap_id'] === null, 'rows before the fill started are not touched');
check((int) $a->value('SELECT revision FROM strategy_plans WHERE id = :id AND team_id = :team_id', ['id' => $plan]) > $rev0, 'a fill bumps the plan revision so open sheets refresh');

// Live logger data is built when read, from the laps the sheet's rows link to: nothing is stored.
check((int) $a->value('SELECT COUNT(*) FROM strategy_logger WHERE team_id = :team_id AND plan_id = :p', ['p' => $plan]) === 0, 'live laps store nothing in the logger table');
$planRow = $a->find('strategy_plans', $plan);
check(Telemetry::liveColumns($a, $planRow) === ['dash_fuel_l', 'dash_fuel_l min', 'dash_fuel_l max'], 'the column picker lists the session\'s channels with min and max');
$live = $tA->liveLogger($planRow, ['ecu_toil', 'ecu_toil max', 'no_such min'], 0);
$toil = $live['laps'][$rows[2]['telemetry_lap_id']] ?? [];
check($toil === ['ecu_toil' => 105.5, 'ecu_toil max' => 110.0, 'no_such min' => null], 'live values are the chosen columns only; a missing one stays empty');
check($live['cursor'] === $t0 + 220000, 'the cursor is the end of the newest lap sent');
check($tA->liveLogger($planRow, ['ecu_toil'], $live['cursor'])['laps'] === [], 'asking after the cursor sends nothing already sent');

// The logger's GPS lap time replaces a typed stopwatch time; everything else typed is kept.
$typed4 = $a->insert('strategy_laps', ['plan_id' => $plan, 'seq' => 4, 'flag' => 'G', 'lap_ms' => 101000, 'entered_ms' => $t0 + 321000, 'notes' => 'traffic', 'created_by' => $editor], false);
$tA->ingest(['event_device_id' => 'ed-1', 'items' => [$lapItem(5, $t0 + 320000)]]);
$row4 = $a->find('strategy_laps', $typed4);
check((int) $row4['lap_ms'] === 100500 && $row4['telemetry_lap_id'] !== null, 'the logger\'s lap time replaces a typed one; the row is linked');
check((float) $row4['dash_fuel_used_l'] === 13.0 && (int) $row4['entered_ms'] === $t0 + 321000 && $row4['notes'] === 'traffic', 'blank fields are filled; typed lap clock time and notes are kept');
check(Telemetry::lapTime(101000, 100500) === 100500 && Telemetry::lapTime(101000, null) === 101000, 'lap time precedence: the logger\'s, else the typed one');

$count = count($logRows());
$res = $tA->ingest(['event_device_id' => 'ed-1', 'items' => [$lapItem(5, $t0 + 320000)]]);
check($res['filled'] === 0 && count($logRows()) === $count, 're-sent laps do not fill twice');

// The sheet's Sessions entry follows the laps telemetry adds.
$sessionId = $a->value('SELECT session_id FROM strategy_plans WHERE id = :id AND team_id = :team_id', ['id' => $plan]);
check($sessionId !== null && (int) $a->value('SELECT laps FROM track_sessions WHERE id = :id AND team_id = :team_id', ['id' => $sessionId]) === $count, 'filling a lap keeps the car\'s track session (mileage) current');

// A refuel (podium-tap's refuel count went up since the car's previous lap): that lap is the stop.
$counter = fn (float $v) => ['min' => $v, 'max' => $v, 'avg' => $v, 'first' => $v, 'last' => $v, 'n' => 1000];
$trusted = $counter(1);
$refuelStats = fn (float $before, float $after, int $refuels) => ['calc_fuel_used_l' => ['min' => 0.0, 'max' => $before, 'avg' => 8, 'first' => $before - 0.5, 'last' => $after, 'n' => 1000],
	'calc_fuel_trusted' => $trusted, 'calc_fuel_refuels' => ['min' => $refuels - 1, 'max' => $refuels, 'avg' => $refuels, 'first' => $refuels - 1, 'last' => $refuels, 'n' => 1000]];
$tA->ingest(['event_device_id' => 'ed-1', 'items' => [$lapItem(6, $t0 + 420000, ['stats' => $refuelStats(16.1, 0.4, 1)])]]);
$rows = $logRows();
$refuelRow = end($rows);
check((int) $refuelRow['is_pit'] === 1 && (int) $refuelRow['telemetry_pit'] === 1, 'a lap with a refuel becomes the pit stop, marked as ticked by telemetry');
check((int) $refuelRow['full_tank'] === 0, 'the auto-ticked stop isn\'t marked full: the sheet works the fill out from the fuel added');
check((float) $refuelRow['dash_fuel_used_l'] === 16.1 && $refuelRow['notes'] === 'refuel detected', 'its Dash used is the reading before the fill, with a note');
check((float) $refuelRow['telemetry_fuel_before_l'] === 16.1 && (float) $refuelRow['telemetry_fuel_after_l'] === 0.4, 'the readings before and after the fill are kept on the row');
$kept = Telemetry::keepFilled(['notes' => null, 'lap_ms' => null, 'dash_fuel_used_l' => null, 'entered_ms' => null] + $refuelRow, $refuelRow, $editor);
check($kept['notes'] === 'refuel detected', 'completing the row without notes keeps telemetry\'s note');

// The fuel went in on the out-lap (pit box past the line) and the crew ticked the in-lap first.
$tA->ingest(['event_device_id' => 'ed-1', 'items' => [$lapItem(7, $t0 + 520000, ['stats' => ['calc_fuel_used_l' => ['min' => 0.4, 'max' => 3.0, 'avg' => 1, 'first' => 0.4, 'last' => 3.0, 'n' => 1000], 'calc_fuel_trusted' => $trusted, 'calc_fuel_refuels' => $counter(1)]])]]);
$rows = $logRows();
$inLap = end($rows);
$a->update('strategy_laps', $inLap['id'], ['is_pit' => 1, 'dash_fuel_used_l' => null, 'created_by' => $editor]);
$tA->ingest(['event_device_id' => 'ed-1', 'items' => [$lapItem(8, $t0 + 620000, ['stats' => $refuelStats(21.0, 1.0, 2)])]]);
$rows = $logRows();
$outLap = end($rows);
check((float) $a->find('strategy_laps', $inLap['id'])['dash_fuel_used_l'] === 21.0, 'the crew\'s stop row gets the reading before the fill');
check((int) $outLap['is_pit'] === 0 && (float) $outLap['dash_fuel_used_l'] === 1.0, 'the out-lap isn\'t ticked and gets the reading after the fill');

// The other order: telemetry ticks the out-lap, then the crew ticks the in-lap (saveLaps runs the same reconcile).
$tA->ingest(['event_device_id' => 'ed-1', 'items' => [$lapItem(9, $t0 + 720000, ['stats' => ['calc_fuel_used_l' => ['min' => 1.0, 'max' => 3.6, 'avg' => 2, 'first' => 1.0, 'last' => 3.6, 'n' => 1000], 'calc_fuel_trusted' => $trusted, 'calc_fuel_refuels' => $counter(2)]])]]);
$rows = $logRows();
$inLap2 = end($rows);
$a->update('strategy_laps', $inLap2['id'], ['created_by' => $editor]);
$tA->ingest(['event_device_id' => 'ed-1', 'items' => [$lapItem(10, $t0 + 820000, ['stats' => $refuelStats(25.0, 0.9, 3)])]]);
$rows = $logRows();
$outLap2 = end($rows);
check((int) $outLap2['is_pit'] === 1 && (float) $outLap2['dash_fuel_used_l'] === 25.0, 'with no crew stop before it, the refuel lap is the stop');
$a->update('strategy_laps', $inLap2['id'], ['is_pit' => 1, 'dash_fuel_used_l' => null]);
Telemetry::reconcile($a, $plan);
$outLap2 = $a->find('strategy_laps', $outLap2['id']);
check((int) $outLap2['is_pit'] === 0 && (float) $outLap2['dash_fuel_used_l'] === 0.9 && (float) $a->find('strategy_laps', $inLap2['id'])['dash_fuel_used_l'] === 25.0,
	'when the crew ticks the in-lap afterwards, the stop moves there the same way');

// The crew's own pit ticks on a telemetry stop are final: an untick isn't undone, a re-tick isn't moved.
$untick = Telemetry::keepFilled(['is_pit' => 0] + $refuelRow, $refuelRow, $editor);
check((int) $untick['telemetry_pit_crew'] === 1, 'unticking telemetry\'s stop records the crew\'s decision');
$a->update('strategy_laps', $refuelRow['id'], $untick);
Telemetry::reconcile($a, $plan);
check((int) $a->find('strategy_laps', $refuelRow['id'])['is_pit'] === 0, 'a stop the crew unticked stays unticked');
$retick = Telemetry::keepFilled(['is_pit' => 1] + $outLap2, $outLap2, $editor);
$a->update('strategy_laps', $outLap2['id'], $retick);
Telemetry::reconcile($a, $plan);
check((int) $a->find('strategy_laps', $outLap2['id'])['is_pit'] === 1 && (int) $a->find('strategy_laps', $inLap2['id'])['is_pit'] === 1,
	'a drive-through then a fuel stop: the crew re-ticking the refuel lap keeps both stops');

// Missed laps get blank rows to type into, before the lap that arrived.
$a->update('strategy_laps', $outLap2['id'], ['flag' => 'Y']);
$drvA = $a->insert('people', ['first_name' => 'Ann', 'is_crew' => 1]);
$drvLast = array_slice($logRows(), -1)[0];
$a->update('strategy_laps', $drvLast['id'], ['driver_person_id' => $drvA, 'is_pit' => 0], false);
$tA->ingest(['event_device_id' => 'ed-1', 'items' => [$lapItem(12, $t0 + 1020000, ['laps_skipped' => 1])]]);
$rows = $logRows();
[$gap, $after] = array_slice($rows, -2);
check((int) $gap['telemetry_placeholder'] === 1 && $gap['telemetry_lap_id'] === null && $gap['lap_ms'] === null && (int) $after['seq'] === (int) $gap['seq'] + 1, 'a skipped lap gets a blank row before the next telemetry lap');
check($gap['flag'] === 'Y' && $after['flag'] === 'Y', 'rows telemetry adds take the flag of the row before');
check($gap['driver_person_id'] === $drvA && $after['driver_person_id'] === $drvA, 'rows telemetry adds (blank row and lap) take the previous row\'s driver');
$a->update('strategy_laps', $after['id'], ['is_pit' => 1], false);
$tA->ingest(['event_device_id' => 'ed-1', 'items' => [$lapItem(130, $t0 + 1040000)]]);
$afterPit = array_slice($logRows(), -1)[0];
check((int) $afterPit['seq'] === (int) $after['seq'] + 1 && $afterPit['driver_person_id'] === $drvA, 'telemetry adds the row after a pit stop row with that row\'s driver');
$a->update('strategy_laps', $after['id'], ['is_pit' => 0], false);

// The crew sets a driver: blank rows after it take it up to the next pit row (exclusive); chosen drivers stay.
$cp = $a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $entry, 'name' => 'Drv', 'race_length_ms' => 900000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000]);
$drvB = $a->insert('people', ['first_name' => 'Bob', 'is_crew' => 1]);
$cpRow = [];
foreach ([1 => [], 2 => [], 3 => ['is_pit' => 1], 4 => [], 5 => [], 6 => ['driver_person_id' => $drvB], 7 => []] as $n => $extra) {
	$cpRow[$n] = $a->insert('strategy_laps', ['plan_id' => $cp, 'seq' => $n, 'flag' => 'G'] + $extra, false);
}
$cpDrivers = fn () => array_map(fn ($n) => $a->find('strategy_laps', $cpRow[$n])['driver_person_id'], array_keys($cpRow));
$a->update('strategy_laps', $cpRow[1], ['driver_person_id' => $drvA], false);
check(LapDriver::cascade($a, $cp, $cpRow[1]) === 1 && $cpDrivers() === [$drvA, $drvA, null, null, null, $drvB, null], 'a crew-set driver fills blank rows up to the next pit row, not into it');
$a->update('strategy_laps', $cpRow[3], ['driver_person_id' => $drvA], false);
check(LapDriver::cascade($a, $cp, $cpRow[3]) === 2 && $cpDrivers() === [$drvA, $drvA, $drvA, $drvA, $drvA, $drvB, null], 'a driver set on a pit row starts the new stint and fills down, stopping at a row the crew set');
$a->update('strategy_laps', $cpRow[1], ['driver_person_id' => $drvB], false);
check(LapDriver::cascade($a, $cp, $cpRow[1]) === 1 && $cpDrivers() === [$drvB, $drvB, $drvA, $drvA, $drvA, $drvB, null], 'carried copies after the row are replaced, but not past the next pit row');
$a->update('strategy_laps', $cpRow[2], ['driver_person_id' => $drvA, 'driver_carried' => 0], false);
check(LapDriver::cascade($a, $cp, $cpRow[1]) === 0 && $cpDrivers() === [$drvB, $drvA, $drvA, $drvA, $drvA, $drvB, null], 'without the old driver, a row the crew set is not rewritten');
check(LapDriver::cascade($a, $cp, $cpRow[1], $drvA) === 1 && $cpDrivers() === [$drvB, $drvB, $drvA, $drvA, $drvA, $drvB, null], 'a correction also fixes the crew-set rows that carry the old driver, up to the pit row (exclusive)');
$a->update('strategy_laps', $cpRow[1], ['driver_person_id' => null], false);
check(LapDriver::cascade($a, $cp, $cpRow[1]) === 0 && $cpDrivers() === [null, $drvB, $drvA, $drvA, $drvA, $drvB, null], 'clearing a driver does not cascade');
check(LapDriver::forNewRow($a, $cp, 4) === $drvA && LapDriver::forNewRow($a, $cp, 4, true) === null && LapDriver::forNewRow($a, $cp, 1) === null, 'a new row takes the previous row\'s driver, a pit row included; a new pit row starts blank; none with no row before');
$a->update('strategy_laps', $cpRow[4], ['driver_person_id' => $drvA, 'driver_carried' => 1], false);
$a->update('strategy_laps', $cpRow[3], ['driver_person_id' => $drvB, 'driver_carried' => 1], false);
LapDriver::pitTicked($a, $cpRow[3]);
LapDriver::pitTicked($a, $cpRow[4]);
LapDriver::pitTicked($a, $cpRow[6]);
check($cpDrivers() === [null, $drvB, null, null, $drvA, $drvB, null], 'pitTicked clears a carried copy and never a crew-set driver');

// "Add lap" fills the earliest waiting row: the missed lap's blank row first.
foreach ($rows as $r) {
	if ((int) $r['seq'] < (int) $gap['seq']) {
		$a->update('strategy_laps', $r['id'], ['created_by' => $editor], false);
	}
}
$absorbed = [];
$editorRow = ['id' => Uuid::v7(), 'seq' => 99, 'flag' => 'Y', 'lap_ms' => 102000, 'dash_fuel_used_l' => null, 'entered_ms' => null, 'notes' => null, 'deleted_at' => null];
$merged = Telemetry::absorbTwin($a, $plan, $editorRow, $absorbed);
check($absorbed === [$gap['id']] && (int) $merged['seq'] === (int) $gap['seq'] && (int) $merged['lap_ms'] === 102000, 'a new lap fills the missed lap\'s blank row first');
$absorbed = [];
$merged = Telemetry::absorbTwin($a, $plan, ['id' => Uuid::v7()] + $editorRow, $absorbed);
check($absorbed === [$after['id']] && $merged['telemetry_lap_id'] === $after['telemetry_lap_id'] && (int) $merged['lap_ms'] === 100500, 'then the waiting telemetry row, whose logger lap time wins');

$filled = $a->one('SELECT * FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND seq = 3', ['p' => $plan]);
$kept = Telemetry::keepFilled(['lap_ms' => null, 'dash_fuel_used_l' => 7.0, 'entered_ms' => null] + $filled, $filled);
check((int) $kept['lap_ms'] === 100500 && $kept['dash_fuel_used_l'] === 7.0 && (int) $kept['entered_ms'] === $t0 + 220000, 'an editor save keeps filled values it sends blank, and can overwrite them');
$none = [];
$a->update('strategy_plans', $plan, ['telemetry_fill' => 0]);
check(Telemetry::absorbTwin($a, $plan, ['seq' => 2] + $editorRow, $none) === ['seq' => 2] + $editorRow && $none === [], 'with fill off a typed row at that seq is not taken over');
$a->update('strategy_plans', $plan, ['telemetry_fill' => 1]);

// A CSV import on the sheet is never overwritten by live laps.
$plan2 = $a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $entry, 'name' => 'Q', 'race_length_ms' => 900000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($t0 + 1100000)]);
$a->insert('strategy_logger', ['plan_id' => $plan2, 'source_name' => 'session.csv', 'columns_json' => '{"columns":["Oil"],"block":0,"lap_column":"Lap"}', 'rows_json' => '[[{"lap":1,"label":"1","values":{"Oil":99}}]]']);
$tA->ingest(['event_device_id' => 'ed-1', 'items' => [$lapItem(13, $t0 + 1120000)]]);
check($a->value('SELECT rows_json FROM strategy_logger WHERE team_id = :team_id AND plan_id = :p', ['p' => $plan2]) === '[[{"lap":1,"label":"1","values":{"Oil":99}}]]', 'a CSV import is left alone');
check((int) $a->value('SELECT COUNT(*) FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p', ['p' => $plan2]) === 1, 'the lap still fills the newest sheet with fill on');
$status = $tA->statusForPlan($a->find('strategy_plans', $plan2));
check($status['logger_import'] === 'session.csv' && $status['fill'] && $status['car'] === '979' && (int) $status['last_lap']['lap_no'] === 13, 'the status says the logger data holds an import');

// ── Telemetry: race-control flags ───────────────────────────────────────────

// The lap's flag from the full-track periods over it (lap 100–200 s).
$per = fn (string $scope, string $level, int $s, ?int $e) => ['scope' => $scope, 'level' => $level, 'start_ms' => $s * 1000, 'end_ms' => $e === null ? null : $e * 1000];
$lapFlagCases = [
	'green throughout' => [[$per('track', 'green', 0, null)], 'G'],
	'caution throughout' => [[$per('track', 'yellow', 50, 250)], 'Y'],
	'green, then full course yellow' => [[$per('track', 'green', 0, 150), $per('track', 'yellow', 150, null)], 'GY'],
	'code 35, then green' => [[$per('track', 'purple', 0, 120), $per('track', 'green', 120, null)], 'YG'],
	'a caution that came and went inside the lap' => [[$per('track', 'green', 0, 130), $per('track', 'yellow', 130, 160), $per('track', 'green', 160, null)], 'GY'],
	'a period ending as the lap starts says nothing' => [[$per('track', 'yellow', 0, 100), $per('track', 'none', 100, null)], null],
	'no flag data' => [[], null],
	'a flag for this car is not the track\'s' => [[$per('car', 'black', 0, null)], null],
	'red flag in the lap: R, whatever else it saw' => [[$per('track', 'green', 0, 150), $per('track', 'red', 150, null)], 'R'],
	'black flag to every car: B' => [[$per('track', 'yellow', 0, 140), $per('track', 'black', 140, null)], 'B'],
	'red and black in one lap: red wins' => [[$per('track', 'black', 0, 120), $per('track', 'red', 120, null)], 'R'],
];
foreach ($lapFlagCases as $label => [$periods, $want]) {
	check(Telemetry::lapFlag($periods, 100000, 200000) === $want, "lap flag: {$label}");
}

// Car 981 with its own run sheet; flags then laps arrive as podium-tap sends them.
$fCar = $a->insert('assets', ['kind' => 'car', 'nickname' => '981', 'base_km' => 0, 'podium_device' => 'FLAGKEY']);
$fEvent = $a->insert('events', ['name' => 'Flags', 'start_date' => '2026-11-29', 'end_date' => '2026-12-01']);
$fEntry = $a->insert('event_entries', ['event_id' => $fEvent, 'asset_id' => $fCar]);
$fPlan = $a->insert('strategy_plans', ['event_id' => $fEvent, 'entry_id' => $fEntry, 'name' => 'Flag race', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($t0)]);
$flagItem = fn (string $scope, string $state, string $level, int $atMs, string $label = 'x') => ['kind' => 'flag', 'scope' => $scope, 'state' => $state, 'label' => $label, 'level' => $level, 'code' => 1, 'start_utc' => $atMs];
$fSession = ['kind' => 'session', 'device' => ['id' => 'flag-dev', 'streamingKey' => 'FLAGKEY']];
$res = $tA->ingest(['event_device_id' => 'ed-flags', 'items' => [$fSession,
	$flagItem('track', 'green', 'green', $t0 + 1000, 'Green'),
	$flagItem('track', 'fcy', 'yellow', $t0 + 150000, 'Full Course Yellow'),
	$flagItem('track', 'bogus', 'chartreuse', $t0 + 160000),
	$lapItem(1, $t0 + 100500), $lapItem(2, $t0 + 201000)]]);
check($res['flags'] === 2 && $res['ignored'] === 1, 'flag periods are stored; one with an unknown level is ignored');
$fRows = fn () => $a->all('SELECT seq, flag, telemetry_flag FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $fPlan]);
$got = $fRows();
check($got[0]['flag'] === 'G' && (int) $got[0]['telemetry_flag'] === 1, 'a green lap is filled G from the flags');
check($got[1]['flag'] === 'GY' && (int) $got[1]['telemetry_flag'] === 1, 'a lap where the full course yellow came out is filled GY');

// A bridge restart sends the current state again: folded into the period it repeats.
$tA->ingest(['event_device_id' => 'ed-flags', 'items' => [$flagItem('track', 'fcy', 'yellow', $t0 + 230000), $flagItem('track', 'green', 'green', $t0 + 260000, 'Green')]]);
$tA->ingest(['event_device_id' => 'ed-flags', 'items' => [$flagItem('track', 'green', 'green', $t0 + 260000, 'Green')]]);
$fSessionId = $a->value("SELECT id FROM telemetry_sessions WHERE team_id = :team_id AND podium_event_device_id = 'ed-flags'");
$track = $tA->flagPeriods($fSessionId, ['track']);
check(array_column($track, 'state') === ['green', 'fcy', 'green'] && $track[1]['end_ms'] === $t0 + 260000 && $track[2]['end_ms'] === null,
	'a repeated state is folded in, and each period ends when the next starts');

$tA->ingest(['event_device_id' => 'ed-flags', 'items' => [$lapItem(3, $t0 + 301500)]]);
check($fRows()[2]['flag'] === 'YG', 'a lap that started under the yellow and went green is YG');

// A pace lap the crew marked is not overwritten.
$a->insert('strategy_laps', ['plan_id' => $fPlan, 'seq' => 4, 'flag' => 'P', 'created_by' => $editor], false);
$tA->ingest(['event_device_id' => 'ed-flags', 'items' => [$lapItem(4, $t0 + 402000)]]);
check($fRows()[3]['flag'] === 'P' && (int) $fRows()[3]['telemetry_flag'] === 0, 'a lap the crew marked as pace stays pace');

// Editor saves: a stale copy keeps telemetry's flag; a changed one is the crew's.
$gyRow = $a->one('SELECT * FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND seq = 2', ['p' => $fPlan]);
$stale = Telemetry::keepFilled(['flag' => 'G'] + $gyRow, $gyRow, $editor, null, 'G');
check($stale['flag'] === 'GY', 'a save from a browser that had not seen telemetry\'s flag keeps it');
$crew = Telemetry::keepFilled(['flag' => 'Y'] + $gyRow, $gyRow, $editor, null, 'GY');
check($crew['flag'] === 'Y' && (int) $crew['telemetry_flag'] === 0, 'the crew changing telemetry\'s flag is final');

// "Add lap" with the flag buttons on G takes the waiting row's race-control flag.
$tA->ingest(['event_device_id' => 'ed-flags', 'items' => [$flagItem('track', 'fcy', 'yellow', $t0 + 420000, 'Full Course Yellow'), $lapItem(5, $t0 + 502500)]]);
$absorbed = [];
$typed = Telemetry::absorbTwin($a, $fPlan, ['id' => Uuid::v7(), 'seq' => 5, 'flag' => 'G', 'lap_ms' => null, 'dash_fuel_used_l' => null, 'entered_ms' => null, 'notes' => null, 'deleted_at' => null], $absorbed);
check($typed['flag'] === 'GY' && (int) $typed['telemetry_flag'] === 1 && count($absorbed) === 1, 'a typed lap taking telemetry\'s row takes the flag race control showed');

// The status: current flags, and incidents with the sheet's laps they covered.
$tA->ingest(['event_device_id' => 'ed-flags', 'items' => [$flagItem('car', 'meatball', 'black', $t0 + 430000, 'Meatball'), $flagItem('device', 'pit_timer', 'info', $t0 + 440000)]]);
$fStatus = $tA->statusForPlan($a->find('strategy_plans', $fPlan));
check($fStatus['flags']['track']['state'] === 'fcy' && $fStatus['flags']['car']['state'] === 'meatball', 'the status carries the flag showing for the track and for the car');
check(array_column($fStatus['incidents'], 'state') === ['meatball', 'fcy', 'fcy'], 'incidents are the caution and car flags, newest first (green and info are not incidents)');
check($fStatus['incidents'][2]['laps'] === [2, 3] && $fStatus['incidents'][2]['end_ms'] === $t0 + 260000, 'an incident says which of the sheet\'s laps it covered and when it ended');
check($tA->statusForPlan($a->find('strategy_plans', $plan))['flags'] === null, 'a car with no flag data has none in its status');

// ── Telemetry: concurrency, dates, limits ───────────────────────────────────

// Race: the editor saves lap 1 (holding the sheet's lock) while that lap arrives from
// telemetry in another process: telemetry must wait and fill the editor's row, not add another.
$raceCar = $a->insert('assets', ['kind' => 'car', 'nickname' => '981', 'base_km' => 0, 'podium_device' => 'race-dev']);
$raceEntry = $a->insert('event_entries', ['event_id' => $event, 'asset_id' => $raceCar]);
$racePlan = $a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $raceEntry, 'name' => 'Race 981', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($t0)]);
$tA->ingest(['event_device_id' => 'ed-race', 'items' => [['kind' => 'session', 'device' => ['id' => 'race-dev']]]]);
$runAll = function (array $jobs) use ($host, $user, $pass, $name, $teamA): array {
	$procs = [];
	$pipes = [];
	foreach ($jobs as $i => [$mode, $arg, $start]) {
		$procs[$i] = proc_open([PHP_BINARY, __DIR__ . '/telemetry-worker.php', $host, $user, $pass, $name, $teamA, $mode, $arg, (string) $start],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
	}
	$out = [];
	foreach ($procs as $i => $proc) {
		$out[$i] = trim(stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2]));
		proc_close($proc);
	}
	return $out;
};
$raceOut = $runAll([['editor', $racePlan, $t0], ['lap', 'ed-race', $t0 - 99500]]);
$raceRows = $a->all('SELECT seq, telemetry_lap_id FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $racePlan]);
check(count($raceRows) === 1 && $raceRows[0]['telemetry_lap_id'] !== null, 'a lap the editor saves while it arrives from telemetry is filled, not duplicated (' . implode(' | ', $raceOut) . ')');

// "Add lap" after telemetry's row arrived: the editor's new lap takes the
// earliest unclaimed telemetry row, whatever seq the browser gave it.
$tA->ingest(['event_device_id' => 'ed-race', 'items' => [$lapItem(2, $t0 + 201000), $lapItem(3, $t0 + 302000)]]);
$unclaimed = $a->all('SELECT id, seq FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND created_by IS NULL AND deleted_at IS NULL ORDER BY seq', ['p' => $racePlan]);
check(count($unclaimed) === 2 && (int) $unclaimed[0]['seq'] === 2, 'telemetry added two unclaimed rows');
$absorbed = [];
$newLap = ['id' => Uuid::v7(), 'seq' => 4, 'flag' => 'Y', 'lap_ms' => null, 'dash_fuel_used_l' => null, 'entered_ms' => null, 'notes' => 'traffic', 'deleted_at' => null];
$merged = Telemetry::absorbTwin($a, $racePlan, $newLap, $absorbed);
check($absorbed === [$unclaimed[0]['id']] && (int) $merged['seq'] === 2 && (int) $merged['lap_ms'] === 100500 && $merged['notes'] === 'traffic', 'a new lap typed while telemetry rows wait takes the earliest of them');
$claimed = Telemetry::keepFilled(['created_by' => null] + $a->find('strategy_laps', $unclaimed[1]['id']), $a->find('strategy_laps', $unclaimed[1]['id']), $editor);
check($claimed['created_by'] === $editor, 'the editor saving a telemetry row claims it');
$a->update('strategy_plans', $racePlan, ['telemetry_fill' => 0]);
$absorbed = [];
check(Telemetry::absorbTwin($a, $racePlan, ['seq' => 9] + $newLap, $absorbed)['seq'] === 9 && $absorbed === [], 'with fill off a new lap is just appended');
$a->update('strategy_plans', $racePlan, ['telemetry_fill' => 1]);

// A sheet left with fill on doesn't take laps from another weekend.
$oldEvent = $a->insert('events', ['name' => 'Old weekend', 'start_date' => '2026-10-01', 'end_date' => '2026-10-02']);
$oldEntry = $a->insert('event_entries', ['event_id' => $oldEvent, 'asset_id' => $car2]);
$oldPlan = $a->insert('strategy_plans', ['event_id' => $oldEvent, 'entry_id' => $oldEntry, 'name' => 'Old race', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => '2026-10-01 12:00:00.000']);
$res = $tA->ingest(['event_device_id' => 'ed-2', 'items' => [$lapItem(1, $t0 + 900000)]]);
check($res['filled'] === 0 && (int) $a->value('SELECT COUNT(*) FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p', ['p' => $oldPlan]) === 0, 'laps outside the event\'s dates don\'t fill its sheet');
check(Telemetry::eventCovers(['start_date' => '2026-11-29', 'end_date' => '2026-11-29'], 'America/Los_Angeles', '2026-11-30 07:30:00.000'), 'an event covers its last day in track time (UTC is already the next day)');
check(!Telemetry::eventCovers(['start_date' => '2026-11-27', 'end_date' => '2026-11-28'], 'UTC', '2026-11-30 07:30:00.000'), 'two days after the event is outside it');

// Bodies that can never be accepted: too big once unzipped, dates out of range.
check(Telemetry::decodeBody(gzencode('{"a":"' . str_repeat('x', 11_000_000) . '"}'), 'gzip') === null, 'a body over 10 MB once unzipped is refused');
$res = $tA->ingest(['event_device_id' => 'ed-dates', 'items' => [['kind' => 'session', 'start_time' => '0001-01-01T00:00:00Z']]]);
check($a->value("SELECT started_at FROM telemetry_sessions WHERE team_id = :team_id AND podium_event_device_id = 'ed-dates'") === null, 'an out-of-range start time is dropped, not a database error');

// Device id beats streaming key when they point at different cars.
$byKey = $a->insert('assets', ['kind' => 'car', 'nickname' => 'K', 'base_km' => 0, 'podium_device' => 'AA-KEY']);
$byId = $a->insert('assets', ['kind' => 'car', 'nickname' => 'D', 'base_km' => 0, 'podium_device' => 'zz-dev']);
$tA->ingest(['event_device_id' => 'ed-both', 'items' => [['kind' => 'session', 'device' => ['id' => 'zz-dev', 'streamingKey' => 'AA-KEY']]]]);
check($a->value("SELECT asset_id FROM telemetry_sessions WHERE team_id = :team_id AND podium_event_device_id = 'ed-both'") === $byId, 'a device id match wins over a streaming key match');

// Dash used is filled only from a count podium-tap vouches for (calc_fuel_trusted stayed 1 all lap).
$fuelCar = $a->insert('assets', ['kind' => 'car', 'nickname' => '982', 'base_km' => 0, 'podium_device' => 'gap-dev', 'podium_fuel_used_channel' => 'calc_fuel_used_l']);
$fuelEntry = $a->insert('event_entries', ['event_id' => $event, 'asset_id' => $fuelCar]);
$fuelPlan = $a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $fuelEntry, 'name' => 'Race 982', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($t0)]);
$tA->ingest(['event_device_id' => 'ed-gap', 'items' => [['kind' => 'session', 'device' => ['id' => 'gap-dev']]]]);
$fuelLap = fn (int $n, array $used, array $trust, float $refuels) => $lapItem($n, $t0 + $n * 101000, ['stats' => [
	'calc_fuel_used_l' => ['min' => min($used), 'max' => max($used), 'avg' => 1, 'first' => $used[0], 'last' => $used[count($used) - 1], 'n' => 1000],
	'calc_fuel_trusted' => ['min' => min($trust), 'max' => max($trust), 'avg' => 1, 'first' => $trust[0], 'last' => $trust[count($trust) - 1], 'n' => 1000],
	'calc_fuel_refuels' => $counter($refuels)]]);
$fuelRows = fn () => array_map(fn ($r) => [$r['dash_fuel_used_l'] === null ? null : (float) $r['dash_fuel_used_l'], (int) $r['is_pit']],
	$a->all('SELECT dash_fuel_used_l, is_pit FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $fuelPlan]));
$tA->ingest(['event_device_id' => 'ed-gap', 'items' => [$fuelLap(1, [0, 2.6], [1, 1], 0), $fuelLap(2, [2.6, 5.2], [1, 0], 0), $fuelLap(3, [5.2, 7.8], [0, 0], 0)]]);
check($fuelRows() === [[2.6, 0], [null, 0], [null, 0]], 'Dash used is filled only for laps the count was trusted throughout');
check($tA->statusForPlan($a->find('strategy_plans', $fuelPlan))['fuel_untrusted'] === true, 'the status line says the fuel count isn\'t trusted');
// The refuel that makes it trusted again: the reading before the fill isn't, the one after is.
$tA->ingest(['event_device_id' => 'ed-gap', 'items' => [$fuelLap(4, [8.5, 9.0, 0.0, 1.1], [0, 1], 1), $fuelLap(5, [1.1, 3.7], [1, 1], 1)]]);
check($fuelRows() === [[2.6, 0], [null, 0], [null, 0], [null, 1], [3.7, 0]], 'the refuel lap is the stop; Dash used waits for a trusted count, then resumes');
check((float) $a->value('SELECT telemetry_fuel_after_l FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND seq = 4', ['p' => $fuelPlan]) === 1.1, 'the trusted reading after the fill is kept for the row');
check($tA->statusForPlan($a->find('strategy_plans', $fuelPlan))['fuel_untrusted'] === false, 'the status line clears once the count is trusted');
// The logger power-cycles (a new Podium session): the previous lap is the car's, not the session's.
$tA->ingest(['event_device_id' => 'ed-gap-2', 'items' => [['kind' => 'session', 'device' => ['id' => 'gap-dev']], $fuelLap(6, [3.7, 6.3], [1, 1], 1), $fuelLap(7, [6.3, 6.9, 0.0, 0.5], [1, 1], 2)]]);
$fr = $fuelRows();
check($fr[5] === [6.3, 0] && $fr[6] === [6.9, 1], 'a refuel is spotted against the car\'s previous lap across Podium sessions');
// The fill registered on the crossing sample: this lap's highest reading is after the fill, so before = the previous lap's last.
$tA->ingest(['event_device_id' => 'ed-gap-2', 'items' => [$fuelLap(8, [0.5, 3.1], [1, 1], 2), $fuelLap(9, [0.0, 2.0], [1, 1], 3)]]);
$fr = $fuelRows();
check($fr[8] === [3.1, 1], 'a refuel at the start of the lap takes the reading before it from the previous lap');
// A refuel count going backwards is a different counter (another laptop): not trusted.
$tA->ingest(['event_device_id' => 'ed-gap-2', 'items' => [$fuelLap(10, [2.0, 4.6], [1, 1], 0)]]);
$fr = $fuelRows();
check($fr[9] === [null, 0], 'a refuel count going backwards isn\'t trusted');

// The newest live sample's fuel channels ride in the status, for the readout between lap crossings.
$liveAt = $t0 + 11 * 101000;
$tA->ingest(['event_device_id' => 'ed-gap-2', 'items' => [['kind' => 'sample', 'utc' => $liveAt, 'data' => ['calc_fuel_used_l' => 2.5, 'calc_fuel_refuels' => 3, 'calc_fuel_trusted' => 1]]]]);
$liveStatus = fn (int $nowMs) => $tA->statusForPlan($a->find('strategy_plans', $fuelPlan), $nowMs)['live_fuel'];
$lf = $liveStatus($liveAt + 5000);
check(is_array($lf) && $lf['used_l'] === 2.5 && $lf['refuels'] === 3 && $lf['trusted'] === 1 && $lf['utc'] === Telemetry::dt($liveAt), 'live fuel: the newest sample\'s used, refuels and trusted');
check($lf['lap_refuels'] === 0, 'live fuel: the refuel count at the end of the newest lap, to tell a newer refuel');
check($liveStatus($liveAt + 90000) === null, 'live fuel: a sample older than a minute is null');
$tA->ingest(['event_device_id' => 'ed-gap-2', 'items' => [['kind' => 'sample', 'utc' => $liveAt + 5000, 'data' => ['calc_fuel_used_l' => 2.6]]]]);
check($liveStatus($liveAt + 6000) === null, 'live fuel: a sample without the refuel and trusted channels is null');
$a->update('assets', $fuelCar, ['podium_fuel_used_channel' => null]);
check($liveStatus($liveAt + 6000) === null, 'live fuel: a car with no fuel channel is null');
$a->update('assets', $fuelCar, ['podium_fuel_used_channel' => 'calc_fuel_used_l']);

// Two laptops on one car: fuel follows the first bridge seen; the other's laps don't fill Dash used or stops.
$bCar = $a->insert('assets', ['kind' => 'car', 'nickname' => '984', 'base_km' => 0, 'podium_device' => 'two-dev', 'podium_fuel_used_channel' => 'calc_fuel_used_l']);
$bEntry = $a->insert('event_entries', ['event_id' => $event, 'asset_id' => $bCar]);
$bPlan = $a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $bEntry, 'name' => 'Race 984', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($t0)]);
$tA->ingest(['bridge_id' => 'laptop-A', 'event_device_id' => 'ed-two', 'items' => [['kind' => 'session', 'device' => ['id' => 'two-dev']], $fuelLap(1, [0, 2.6], [1, 1], 0)]]);
$tA->ingest(['bridge_id' => 'laptop-B', 'event_device_id' => 'ed-two', 'items' => [$fuelLap(1, [9, 9.5], [1, 1], 7), $fuelLap(2, [0, 0.4, 0.0, 1.0], [1, 1], 8)]]);
$bRows = $a->all('SELECT dash_fuel_used_l, is_pit, lap_ms FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $bPlan]);
check(count($bRows) === 2 && (float) $bRows[0]['dash_fuel_used_l'] === 2.6 && $bRows[1]['dash_fuel_used_l'] === null && (int) $bRows[1]['is_pit'] === 0 && (int) $bRows[1]['lap_ms'] === 100500,
	'a second laptop\'s laps fill lap times but never Dash used or stops');
check(str_contains((string) $a->value("SELECT stats_json FROM telemetry_laps tl JOIN telemetry_sessions ts ON ts.id = tl.session_id WHERE tl.team_id = :team_id AND ts.podium_event_device_id = 'ed-two' AND tl.lap_no = 1"), '"last":2.6'),
	'the second laptop doesn\'t overwrite the first one\'s copy of a lap');
check($tA->statusForPlan($a->find('strategy_plans', $bPlan))['second_bridge'] === true, 'the status line says a second laptop is ignored for fuel');

// The track session telemetry keeps current isn't a change-log line per lap.
check((int) $a->value("SELECT COUNT(*) FROM audit_log WHERE team_id = :team_id AND entity_type = 'track_sessions' AND entity_id = :id", ['id' => $sessionId]) === 0,
	'telemetry\'s track session updates stay out of the change log');

// A second laptop's copy of a lap arrives before the fuel laptop's: the fuel laptop's copy
// replaces it and brings the fuel (and the refuel stop) the row didn't get the first time.
$pCar = $a->insert('assets', ['kind' => 'car', 'nickname' => '985', 'base_km' => 0, 'podium_device' => 'p-dev', 'podium_fuel_used_channel' => 'calc_fuel_used_l']);
$pEntry = $a->insert('event_entries', ['event_id' => $event, 'asset_id' => $pCar]);
$pPlan = $a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $pEntry, 'name' => 'Race 985', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($t0)]);
$pRows = fn () => array_map(fn ($r) => [$r['dash_fuel_used_l'] === null ? null : (float) $r['dash_fuel_used_l'], (int) $r['is_pit']],
	$a->all('SELECT dash_fuel_used_l, is_pit FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $pPlan]));
$tA->ingest(['bridge_id' => 'A', 'event_device_id' => 'ed-p', 'items' => [['kind' => 'session', 'device' => ['id' => 'p-dev']], $fuelLap(1, [0, 2.6], [1, 1], 5)]]);
$tA->ingest(['bridge_id' => 'B', 'event_device_id' => 'ed-p', 'items' => [$fuelLap(2, [0, 0.4, 0.0, 1.0], [1, 1], 2)]]);
check($pRows() === [[2.6, 0], [null, 0]], 'the second laptop\'s lap fills the lap time only');
$pLap2 = $a->value('SELECT id FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND seq = 2', ['p' => $pPlan]);
$a->update('strategy_laps', $pLap2, ['driver_person_id' => $drvA, 'driver_carried' => 1], false);
$tA->ingest(['bridge_id' => 'A', 'event_device_id' => 'ed-p', 'items' => [$fuelLap(2, [2.6, 3.0, 0.0, 1.0], [1, 1], 6), $fuelLap(3, [1.0, 3.6], [1, 1], 6)]]);
check($pRows() === [[2.6, 0], [3.0, 1], [3.6, 0]], 'the fuel laptop\'s copy arriving later brings Dash used and the refuel stop');
check($a->find('strategy_laps', $pLap2)['driver_person_id'] === null, 'a stop ticked by late fuel clears the row\'s carried driver');
check(str_contains((string) $a->value("SELECT stats_json FROM telemetry_laps tl JOIN telemetry_sessions ts ON ts.id = tl.session_id WHERE tl.team_id = :team_id AND ts.podium_event_device_id = 'ed-p' AND tl.lap_no = 2"), '"last":6'),
	'the fuel laptop\'s copy replaces the other one\'s');
$tA->ingest(['bridge_id' => 'B', 'event_device_id' => 'ed-p', 'items' => [$fuelLap(4, [0, 0.5], [1, 1], 2)]]);
$tA->ingest(['bridge_id' => 'A', 'event_device_id' => 'ed-p', 'items' => [$fuelLap(5, [3.6, 6.2], [1, 1], 6)]]);
$pr = $pRows();
check(end($pr) === [6.2, 0], 'refuel counts are compared only with the fuel laptop\'s laps');
$tA->ingest(['event_device_id' => 'ed-p', 'items' => [$fuelLap(6, [6.2, 6.5, 0.0, 0.3], [1, 1], 9)]]);
$pr = $pRows();
check(end($pr) === [null, 0], 'a batch without a laptop id doesn\'t take over the fuel');

// The crew ticked the in-lap and the out-lap before telemetry filled them: both stops stay theirs.
$qCar = $a->insert('assets', ['kind' => 'car', 'nickname' => '986', 'base_km' => 0, 'podium_device' => 'q-dev', 'podium_fuel_used_channel' => 'calc_fuel_used_l']);
$qEntry = $a->insert('event_entries', ['event_id' => $event, 'asset_id' => $qCar]);
$qPlan = $a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $qEntry, 'name' => 'Race 986', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($t0)]);
$tA->ingest(['event_device_id' => 'ed-q', 'items' => [['kind' => 'session', 'device' => ['id' => 'q-dev']], $fuelLap(1, [0, 2.6], [1, 1], 0)]]);
$a->insert('strategy_laps', ['plan_id' => $qPlan, 'seq' => 2, 'flag' => 'G', 'is_pit' => 1, 'created_by' => $editor], false);
$a->insert('strategy_laps', ['plan_id' => $qPlan, 'seq' => 3, 'flag' => 'G', 'is_pit' => 1, 'created_by' => $editor], false);
$tA->ingest(['event_device_id' => 'ed-q', 'items' => [$fuelLap(2, [2.6, 5.2], [1, 1], 0), $fuelLap(3, [5.2, 5.5, 0.0, 1.0], [1, 1], 1)]]);
$qRows = array_map(fn ($r) => [(int) $r['seq'], (int) $r['is_pit']], $a->all('SELECT seq, is_pit FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $qPlan]));
check($qRows === [[1, 0], [2, 1], [3, 1]], 'crew ticks on an in-lap and the out-lap both survive');

// A save from a sheet that hadn't seen telemetry's stop yet doesn't untick it.
$stale = $a->one('SELECT * FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND seq = 4', ['p' => $fuelPlan]);
check((int) $stale['is_pit'] === 1 && (int) $stale['telemetry_pit'] === 1, 'telemetry ticked this stop');
$kept = Telemetry::keepFilled(['is_pit' => 0] + $stale, $stale, $editor, 0);
check((int) $kept['is_pit'] === 1 && (int) ($kept['telemetry_pit_crew'] ?? 0) === 0, 'a save that didn\'t touch the pit tick keeps telemetry\'s stop');
$kept = Telemetry::keepFilled(['is_pit' => 0] + $stale, $stale, $editor, 1);
check((int) $kept['is_pit'] === 0 && (int) $kept['telemetry_pit_crew'] === 1, 'unticking it in the form is the crew\'s decision');

// A refuel during laps telemetry missed: no stop is guessed, the arriving lap says so.
$tA->ingest(['event_device_id' => 'ed-gap-2', 'items' => [$lapItem(12, $t0 + 12 * 101000, ['laps_skipped' => 1, 'stats' => [
	'calc_fuel_used_l' => ['min' => 0.5, 'max' => 2.0, 'avg' => 1, 'first' => 0.5, 'last' => 2.0, 'n' => 1000], 'calc_fuel_trusted' => $counter(1), 'calc_fuel_refuels' => $counter(4)]])]]);
$last = $a->one('SELECT * FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq DESC LIMIT 1', ['p' => $fuelPlan]);
check((int) $last['is_pit'] === 0 && (int) $last['telemetry_pit'] === 0 && $last['dash_fuel_used_l'] === null && $last['notes'] === 'refuel during missed laps',
	'a refuel during missed laps ticks nothing and notes it on the arriving lap');

// The crew unticking their in-lap after the stop moved there takes back the reading telemetry put on it.
$p2 = $a->one('SELECT * FROM strategy_laps WHERE team_id = :team_id AND id = :id', ['id' => $inLap2['id']]);
check((float) $p2['dash_fuel_used_l'] === 25.0, 'the in-lap holds the reading before the fill');
$a->update('strategy_laps', $outLap2['id'], ['telemetry_pit_crew' => 0, 'is_pit' => 0]);
$a->update('strategy_laps', $inLap2['id'], ['is_pit' => 0]);
Telemetry::reconcile($a, $plan);
check((int) $a->find('strategy_laps', $outLap2['id'])['is_pit'] === 1 && $a->find('strategy_laps', $inLap2['id'])['dash_fuel_used_l'] === null,
	'the stop moves back and the in-lap loses telemetry\'s reading');

// READ COMMITTED is refused for writes with statement-based binary logging (MySQL 5.7).
check(!Telemetry::readCommittedSafe('1', 'STATEMENT') && Telemetry::readCommittedSafe('1', 'MIXED') && Telemetry::readCommittedSafe('1', 'ROW') && Telemetry::readCommittedSafe('0', 'STATEMENT'),
	'READ COMMITTED is used unless the binary log is on in STATEMENT format');

// A car with no Podium device and fill off: no telemetry line, no queries.
$plainCar = $a->insert('assets', ['kind' => 'car', 'nickname' => '983', 'base_km' => 0]);
$plainEntry = $a->insert('event_entries', ['event_id' => $event, 'asset_id' => $plainCar]);
$plainPlan = $a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $plainEntry, 'name' => 'No logger', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000]);
check(($tA->statusForPlan($a->find('strategy_plans', $plainPlan))['hidden'] ?? false) === true, 'a sheet whose car has no Podium device hides the telemetry line');

// Two cars of one team filling at once must not deadlock.
$dl = [];
foreach (['dl-1', 'dl-2'] as $i => $dev) {
	$dlCar = $a->insert('assets', ['kind' => 'car', 'nickname' => "99$i", 'base_km' => 0, 'podium_device' => $dev]);
	$dlEntry = $a->insert('event_entries', ['event_id' => $event, 'asset_id' => $dlCar]);
	$a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $dlEntry, 'name' => "R $dev", 'race_length_ms' => 3600000,
		'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($t0)]);
	$tA->ingest(['event_device_id' => "ed-$dev", 'items' => [['kind' => 'session', 'device' => ['id' => $dev]]]]);
}
$out = $runAll([['car', 'ed-dl-1', $t0], ['car', 'ed-dl-2', $t0 + 1000]]);
check(str_contains($out[0], 'filled=1') && str_contains($out[1], 'filled=1'), 'two cars of one team filling at the same time both succeed (' . trim(implode(' | ', $out)) . ')');

// ── Lap times: official timing, then telemetry, then typed ───────────────────

check(Timing::window(100000) === 20000 && Timing::window(10000) === 4000 && Timing::window(60000) === 15000, 'a crossing matches within a quarter lap, 4 to 20 s');
check(Timing::sourceAfterSave(90000, ['lap_ms' => 90000, 'lap_source' => 'official']) === 'official'
	&& Timing::sourceAfterSave(90500, ['lap_ms' => 90000, 'lap_source' => 'official']) === 'manual'
	&& Timing::sourceAfterSave(null, ['lap_ms' => 90000, 'lap_source' => 'official']) === null, 'saving the same time keeps its source; a changed time is the crew\'s');
$T = (int) floor(microtime(true) * 1000) - 3600000;   // an hour ago: within what a browser may send
$tmCar = $a->insert('assets', ['kind' => 'car', 'nickname' => '62', 'base_km' => 0, 'podium_device' => 'TIMEKEY']);
$tmEvent = $a->insert('events', ['name' => 'Timing test', 'start_date' => gmdate('Y-m-d', intdiv($T, 1000) - 86400), 'end_date' => gmdate('Y-m-d', intdiv($T, 1000) + 86400)]);
$tmEntry = $a->insert('event_entries', ['event_id' => $tmEvent, 'asset_id' => $tmCar, 'race_number' => '62']);
$tmPlan = $a->insert('strategy_plans', ['event_id' => $tmEvent, 'entry_id' => $tmEntry, 'name' => 'P1', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000]);
$tmRows = fn () => $a->all('SELECT * FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $tmPlan]);
$tmPlanRow = fn () => $a->find('strategy_plans', $tmPlan);
$timing = new Timing($a);
// Lap n crossed at T + n × 100 s; Race Monitor says 100.000 s, the logger 100.2 s and 1.5 s later on its clock.
$off = fn (int $n) => ['lap' => $n, 'lap_ms' => 100000, 'total_ms' => $n * 100000, 'crossed_ms' => $T + $n * 100000];
$tele = fn (int $n) => ['kind' => 'lap', 'lap' => $n, 'lap_time_s' => 100.2, 'start_utc' => $T + $n * 100000 + 1500 - 100200, 'end_utc' => $T + $n * 100000 + 1500, 'partial' => false, 'laps_skipped' => 0];
$tA->ingest(['event_device_id' => 'ed-tm', 'items' => [['kind' => 'session', 'device' => ['id' => 'TIMEKEY', 'streamingKey' => 'TIMEKEY']]]]);

$r = $timing->record($tmPlanRow(), $tmCar, '62', 'rm:1:5', 'Practice 1', [$off(1), $off(2), 'junk', ['lap' => 3, 'lap_ms' => 5]]);
check($r['recorded'] === 2 && $r['filled'] === 0 && $tmRows() === [], 'with official fill off, laps are kept for the car but the lap log is untouched');
$r = $timing->record($tmPlanRow(), $tmCar, '62', 'rm:1:5', 'Practice 1', [$off(1), $off(2)]);
check($r['recorded'] === 0 && (int) $a->value('SELECT COUNT(*) FROM timing_laps WHERE team_id = :team_id AND asset_id = :c', ['c' => $tmCar]) === 2, 'the same laps sent again (a second screen) are kept once');

$tA->ingest(['event_device_id' => 'ed-tm', 'items' => [$tele(1)]]);
$t1 = $a->one('SELECT * FROM timing_laps WHERE team_id = :team_id AND asset_id = :c AND lap_no = 1', ['c' => $tmCar]);
check($t1['telemetry_lap_id'] !== null && (int) $t1['telemetry_lap_ms'] === 100200 && (int) $t1['lap_delta_ms'] === 200 && (int) $t1['clock_offset_ms'] === 1500,
	'a telemetry lap arriving after the official one is paired with it: both times, the difference and the clock offset are kept');

// Fill on, with the crew's lap 3 typed 8 s after the car crossed, and telemetry fill on too.
$a->update('strategy_plans', $tmPlan, ['timing_fill' => 1, 'timing_from_at' => Telemetry::dt($T + 250000), 'timing_seq_base' => 0,
	'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($T + 250000), 'telemetry_seq_base' => 0]);
$typed3 = $a->insert('strategy_laps', ['plan_id' => $tmPlan, 'seq' => 1, 'flag' => 'G', 'lap_ms' => 101300, 'lap_source' => 'manual', 'entered_ms' => $T + 308000, 'created_by' => $editor], false);
$r = $timing->record($tmPlanRow(), $tmCar, '62', 'rm:1:5', 'Practice 1', [$off(2), $off(3)]);
$rows = $tmRows();
check($r['filled'] === 1 && count($rows) === 1, 'laps that crossed before fill was switched on are left out');
check((int) $rows[0]['lap_ms'] === 100000 && $rows[0]['lap_source'] === 'official' && $rows[0]['timing_lap_id'] !== null && (int) $rows[0]['entered_ms'] === $T + 308000,
	'official timing replaces the time typed at the line, and keeps the row\'s clock time');

// Lap 4: official first, then telemetry: one row, official time, telemetry linked.
$timing->record($tmPlanRow(), $tmCar, '62', 'rm:1:5', 'Practice 1', [$off(4)]);
$tA->ingest(['event_device_id' => 'ed-tm', 'items' => [$tele(4)]]);
$rows = $tmRows();
check(count($rows) === 2 && (int) $rows[1]['lap_ms'] === 100000 && $rows[1]['lap_source'] === 'official' && $rows[1]['telemetry_lap_id'] !== null,
	'telemetry for a lap official timing filled joins its row and leaves the official time');
check((int) $a->value('SELECT lap_delta_ms FROM timing_laps WHERE team_id = :team_id AND asset_id = :c AND lap_no = 4', ['c' => $tmCar]) === 200, 'and the pair is recorded');

// Lap 5: telemetry first (official is late), then official: one row, official time wins.
$tA->ingest(['event_device_id' => 'ed-tm', 'items' => [$tele(5)]]);
$rows = $tmRows();
check(count($rows) === 3 && (int) $rows[2]['lap_ms'] === 100200 && $rows[2]['lap_source'] === 'telemetry', 'with no official lap yet, telemetry fills the row');
$timing->record($tmPlanRow(), $tmCar, '62', 'rm:1:5', 'Practice 1', [$off(5)]);
$rows = $tmRows();
check(count($rows) === 3 && (int) $rows[2]['lap_ms'] === 100000 && $rows[2]['lap_source'] === 'official', 'official timing arriving later replaces telemetry\'s time on the same row');

// Lap 7 with lap 6 missing everywhere: a blank row is kept for 6.
$timing->record($tmPlanRow(), $tmCar, '62', 'rm:1:5', 'Practice 1', [$off(7)]);
$rows = $tmRows();
check(count($rows) === 5 && $rows[3]['lap_ms'] === null && (int) $rows[3]['telemetry_placeholder'] === 1 && (int) $rows[4]['lap_ms'] === 100000,
	'a lap official timing skipped gets a blank row, and the next lap the row after it');

// The crew corrects an official time: theirs stays, marked manual.
$fixed = Telemetry::keepFilled(['lap_ms' => 99900, 'flag' => 'G'], $rows[2], $editor);
$same = Telemetry::keepFilled(['lap_ms' => null, 'flag' => 'G'], $rows[2], $editor);
check($fixed['lap_source'] === 'manual' && (int) $same['lap_ms'] === 100000 && $same['lap_source'] === 'official', 'a changed time is the crew\'s; a save sending it blank keeps official timing\'s');

// A new session while the sheet still fills from the first: not mixed in.
$r = $timing->record($tmPlanRow(), $tmCar, '62', 'rm:2:6', 'Practice 2', [['lap' => 1, 'lap_ms' => 99000, 'total_ms' => 99000, 'crossed_ms' => $T + 900000]]);
check($r['filled'] === 0 && str_contains((string) $r['note'], 'Practice 2') && count($tmRows()) === 5, 'laps from another timing session don\'t fill a sheet already filling from one');
check((int) $b->value('SELECT COUNT(*) FROM timing_laps WHERE team_id = :team_id') === 0, 'another team sees none of it');

// saveLaps' batch: new rows carry the driver, a crew edit cascades, a correction fixes the run.
$ctl = new \RaceWorks\Controllers\StrategyController();
$people = [$drvA => 0, $drvB => 1];
$sl = fn (string $pl, array $laps) => (function () use ($ctl, $a, $pl, $laps, $people) {
	$saved = $rej = $abs = [];
	$a->transaction(function ($sc) use ($ctl, $pl, $laps, $people, &$saved, &$rej, &$abs) {
		$ctl->storeLaps($sc, ['id' => $pl], $laps, $people, $saved, $rej, $abs);
	});
	return [$saved, $rej];
})();
$slLap = fn (string $id, int $n, array $x = []) => ['id' => $id, 'seq' => $n, 'flag' => 'G'] + $x;
$slPlan = fn () => $a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $entry, 'name' => 'SL', 'race_length_ms' => 900000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000]);
$slDrivers = fn (string $pl) => array_map(fn ($r) => $r['driver_person_id'], $a->all('SELECT driver_person_id FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $pl]));
$sp = $slPlan();
$ids = array_map(fn () => Uuid::v7(), range(0, 5));
[$saved] = $sl($sp, [$slLap($ids[0], 1, ['driver_person_id' => $drvA]), $slLap($ids[2], 3), $slLap($ids[1], 2)]);
check(count($saved) === 3 && $slDrivers($sp) === [$drvA, $drvA, $drvA], 'saveLaps: new rows with no driver take the previous row\'s, a batch carrying it down in seq order');
[$saved] = $sl($sp, [$slLap($ids[3], 4, ['is_pit' => 1]), $slLap($ids[4], 5)]);
check($slDrivers($sp) === [$drvA, $drvA, $drvA, null, null], 'saveLaps: a new pit row starts blank, and the row after it carries that blank');
$sl($sp, [$slLap($ids[3], 4, ['is_pit' => 1, 'driver_person_id' => $drvB])]);
check($slDrivers($sp) === [$drvA, $drvA, $drvA, $drvB, $drvB], 'saveLaps: the crew naming the incoming driver on the pit row fills the rows after it');
$sl($sp, [$slLap($ids[1], 2, ['driver_person_id' => $drvB])]);
check($slDrivers($sp) === [$drvA, $drvB, $drvB, $drvB, $drvB], 'saveLaps: editing a driver corrects the carried copies of the old one up to the pit row (exclusive)');
$sl($sp, [$slLap($ids[1], 2, ['driver_person_id' => null])]);
check($slDrivers($sp) === [$drvA, null, $drvB, $drvB, $drvB], 'saveLaps: clearing a driver clears that row only and does not cascade');

// Race 1: the in-lap keeps the outgoing driver; the pit row (the long lap) takes the incoming one.
$r1 = $slPlan();
$r1i = array_map(fn () => Uuid::v7(), range(0, 6));
$sl($r1, [$slLap($r1i[0], 1, ['driver_person_id' => $drvA]), $slLap($r1i[1], 2), $slLap($r1i[2], 3)]);
$sl($r1, [$slLap($r1i[3], 4, ['is_pit' => 1])]);
check($slDrivers($r1) === [$drvA, $drvA, $drvA, null], 'Race 1: a pit row is created blank, the in-lap before it keeps the outgoing driver');
$sl($r1, [$slLap($r1i[3], 4, ['is_pit' => 1, 'driver_person_id' => $drvB]), $slLap($r1i[4], 5), $slLap($r1i[5], 6)]);
check($slDrivers($r1) === [$drvA, $drvA, $drvA, $drvB, $drvB, $drvB], 'Race 1: the crew sets the incoming driver on the pit row and the rows after it carry them');
// A same-driver stop: the crew confirms A on the pit row.
$sl($r1, [$slLap($r1i[6], 7, ['is_pit' => 1])]);
check($slDrivers($r1) === [$drvA, $drvA, $drvA, $drvB, $drvB, $drvB, null], 'Race 1: the next pit row is blank');
$sl($r1, [$slLap($r1i[6], 7, ['is_pit' => 1, 'driver_person_id' => $drvB]), $slLap(Uuid::v7(), 8)]);
check(array_slice($slDrivers($r1), 6) === [$drvB, $drvB], 'Race 1: a stop with the same driver: the crew names them on the pit row and the rows after carry it');

// A missed driver filled late on the pit row fills down to the current lap, stopping before the next pit row.
$ml = $slPlan();
$mli = array_map(fn () => Uuid::v7(), range(0, 5));
$sl($ml, [$slLap($mli[0], 1, ['driver_person_id' => $drvA]), $slLap($mli[1], 2, ['is_pit' => 1]), $slLap($mli[2], 3), $slLap($mli[3], 4), $slLap($mli[4], 5, ['is_pit' => 1]), $slLap($mli[5], 6)]);
check($slDrivers($ml) === [$drvA, null, null, null, null, null], 'a pit row created blank leaves the rows after it blank');
$sl($ml, [$slLap($mli[1], 2, ['is_pit' => 1, 'driver_person_id' => $drvB])]);
check($slDrivers($ml) === [$drvA, $drvB, $drvB, $drvB, null, null], 'a driver filled late on a pit row fills down the blank rows to the next pit row, not into it');

// The add-lap form's pre-filled driver is sent as a prefill: stored as a carried copy, blank on a new pit row.
$pf = $slPlan();
$pfi = array_map(fn () => Uuid::v7(), range(0, 4));
$sl($pf, [$slLap($pfi[0], 1, ['driver_person_id' => $drvA]), $slLap($pfi[1], 2, ['driver_person_id' => $drvA, 'driver_prefilled' => 1]),
	$slLap($pfi[2], 3, ['is_pit' => 1, 'driver_person_id' => $drvA, 'driver_prefilled' => 1])]);
check($slDrivers($pf) === [$drvA, $drvA, null], 'a prefilled driver on a new pit row is dropped');
$sl($pf, [$slLap($pfi[2], 3, ['is_pit' => 1, 'driver_person_id' => $drvB]), $slLap($pfi[3], 4, ['driver_person_id' => $drvB, 'driver_prefilled' => 1])]);
$sl($pf, [$slLap($pfi[0], 1, ['driver_person_id' => $drvB])]);
check($slDrivers($pf) === [$drvB, $drvB, $drvB, $drvB], 'a prefilled driver is a carried copy: a later crew edit replaces it');
$sl($pf, [$slLap($pfi[2], 3, ['is_pit' => 0])]);
check($slDrivers($pf) === [$drvB, $drvB, $drvB, $drvB], 'unticking a pit row keeps the crew-named driver');
$sl($pf, [$slLap($pfi[4], 5, ['driver_person_id' => $drvB, 'driver_prefilled' => 1, 'is_pit' => 1])]);
$sl($pf, [$slLap($pfi[4], 5, ['driver_person_id' => null, 'is_pit' => 0])]);
check(array_slice($slDrivers($pf), 4) === [$drvB], 'unticking a pit row with no driver gives it the previous row\'s again');

// A pit tick after creation clears a carried driver, never one the crew set.
$tk = $slPlan();
$tki = array_map(fn () => Uuid::v7(), range(0, 3));
$sl($tk, [$slLap($tki[0], 1, ['driver_person_id' => $drvA]), $slLap($tki[1], 2), $slLap($tki[2], 3), $slLap($tki[3], 4)]);
$sl($tk, [$slLap($tki[1], 2, ['driver_person_id' => $drvA, 'is_pit' => 1])]);
check($slDrivers($tk) === [$drvA, null, $drvA, $drvA], 'a crew tick on a row whose driver was only carried clears it');
$sl($tk, [$slLap($tki[2], 3, ['driver_person_id' => $drvB]), $slLap($tki[3], 4, ['driver_person_id' => $drvB])]);
$sl($tk, [$slLap($tki[3], 4, ['driver_person_id' => $drvB, 'is_pit' => 1])]);
check($slDrivers($tk) === [$drvA, null, $drvB, $drvB], 'a crew tick leaves a driver the crew chose');
$sp2 = $slPlan();
$ids2 = array_map(fn () => Uuid::v7(), range(0, 3));
$sl($sp2, [$slLap($ids2[0], 1, ['driver_person_id' => $drvA]), $slLap($ids2[1], 2, ['driver_person_id' => $drvA]), $slLap($ids2[2], 3, ['driver_person_id' => $drvB]), $slLap($ids2[3], 4, ['driver_person_id' => $drvA])]);
$sl($sp2, [$slLap($ids2[0], 1, ['driver_person_id' => $drvB])]);
check($slDrivers($sp2) === [$drvB, $drvB, $drvB, $drvA], 'saveLaps: a correction stops at a row with a different driver');

// Official timing's new rows carry the previous driver forward.
$tmDrv = $a->insert('people', ['first_name' => 'Cy', 'is_crew' => 1]);
$rows = $tmRows();
$a->update('strategy_laps', $rows[4]['id'], ['driver_person_id' => $tmDrv, 'is_pit' => 0], false);
$timing->record($tmPlanRow(), $tmCar, '62', 'rm:1:5', 'Practice 1', [$off(8)]);
$rows = $tmRows();
check(count($rows) === 6 && $rows[5]['driver_person_id'] === $tmDrv, 'a row official timing adds takes the previous row\'s driver');
$a->update('strategy_laps', $rows[5]['id'], ['is_pit' => 1], false);
$timing->record($tmPlanRow(), $tmCar, '62', 'rm:1:5', 'Practice 1', [$off(9)]);
$rows = $tmRows();
check(count($rows) === 7 && $rows[6]['driver_person_id'] === $tmDrv, 'and the row after a pit stop row too');

// ── Debrief ──────────────────────────────────────────────────────────────────

$lap = fn (string $flag, ?string $driver, ?int $ms, int $pit = 0, int $excl = 0, ?string $notes = null) => ['flag' => $flag, 'driver_person_id' => $driver, 'lap_ms' => $ms, 'is_pit' => $pit, 'excluded' => $excl, 'notes' => $notes];
$sum = Debrief::summarize([
	$lap('P', 'ann', null, 0, 0, 'pace: brakes soft'),
	$lap('G', 'ann', 101000),
	$lap('G', 'ann', 99500),
	$lap('G', 'ann', 98000, 1, 0, 'in: box for fuel'),   // in-lap: counts for best, not the green average
	$lap('G', 'bob', 120000),                            // out-lap: not in the green average
	$lap('Y', 'bob', 97000, 0, 1),                      // left out: never the best
	$lap('G', 'bob', 99000),
], ['ann' => 'Ann', 'bob' => 'Bob']);
check($sum['overall']['laps'] === 6, 'debrief: a pace lap isn\'t counted as a lap');
check($sum['overall']['best_ms'] === 98000 && $sum['overall']['best_lap'] === '3' && $sum['overall']['best_driver'] === 'Ann', 'debrief: best lap, its label and driver follow the run sheet (in-lap counts, a left-out lap doesn\'t)');
check($sum['overall']['avg_green_ms'] === 99833, 'debrief: average green leaves out pace, in- and out-laps and left-out laps');
check(count($sum['drivers']) === 2 && $sum['drivers'][0]['name'] === 'Ann' && $sum['drivers'][0]['laps'] === 3 && $sum['drivers'][1]['best_ms'] === 99000,
	'debrief: per driver, in the order they drove');
check(array_column($sum['lap_notes'], 'lap') === ['P1', '3'] && $sum['lap_notes'][1]['driver'] === 'Ann', 'debrief: lap notes are listed with the sheet\'s lap labels');

$d = new Debrief($a);
$timing->classBest('rm:9:1', 'P1', ['class' => 'GTO', 'ms' => 98500, 'car' => '44', 'name' => 'Ann A']);
$timing->classBest('rm:9:1', 'P1', ['class' => 'GTO', 'ms' => 99900, 'car' => '7', 'name' => 'Late screen']);
$timing->classBest('rm:9:1', 'P1', ['class' => 'GTU', 'ms' => 104000, 'car' => '3', 'name' => 'Other class']);
$a->update('strategy_plans', $tmPlan, ['timing_session' => null, 'timing_seen_session' => 'rm:9:1', 'timing_class' => 'GTO']);
$cb = $d->classBest($tmPlanRow());
check($cb !== null && $cb['ms'] === 98500 && $cb['by'] === '#44 Ann A' && $cb['source'] === 'official', 'class best: our class\'s, and a slower one from a late screen doesn\'t replace it');
$a->update('strategy_plans', $tmPlan, ['timing_class' => null]);
check($d->classBest($tmPlanRow()) === null, 'class best: with several classes and ours unknown, none is guessed');
$a->update('strategy_plans', $tmPlan, ['class_best_ms' => 97000, 'class_best_by' => '#1 Typed']);
check($d->classBest($tmPlanRow())['source'] === 'typed', 'class best: a typed one wins (a correction, or a session without official timing)');

// Run sheet basics from the car (tank) and the event (target lap).
$rsd = new \RaceWorks\RunSheetDefaults($a);
$rsCar = $a->insert('assets', ['kind' => 'car', 'nickname' => 'Tank car', 'base_km' => 0, 'tank_capacity_l' => 95]);
$rsEv = $a->insert('events', ['name' => 'Future race', 'start_date' => '2099-05-01', 'end_date' => '2099-05-03', 'target_lap_ms' => 115000]);
$rsOld = $a->insert('events', ['name' => 'Past race', 'start_date' => '2020-05-01', 'end_date' => '2020-05-03', 'target_lap_ms' => 115000]);
$rsEntry = $a->insert('event_entries', ['event_id' => $rsEv, 'asset_id' => $rsCar]);
$rsOldEntry = $a->insert('event_entries', ['event_id' => $rsOld, 'asset_id' => $rsCar]);
$errs = [];
$filled = $rsd->fill(['entry_id' => $rsEntry, 'tank_capacity_l' => null, 'target_lap_ms' => null], $rsEv, $errs);
check($errs === [] && (float) $filled['tank_capacity_l'] === 95.0 && $filled['target_lap_ms'] === 115000, 'run sheet basics: blank tank and lap take the car\'s and the event\'s');
$errs = [];
$typed = $rsd->fill(['entry_id' => $rsEntry, 'tank_capacity_l' => 80.0, 'target_lap_ms' => 117000], $rsEv, $errs);
check($typed['tank_capacity_l'] === 80.0 && $typed['target_lap_ms'] === 117000, 'run sheet basics: typed values are kept');
$errs = [];
$rsd->fill(['entry_id' => null, 'tank_capacity_l' => null, 'target_lap_ms' => null], $rsOld, $errs);
check(isset($errs['tank_capacity_l']) && !isset($errs['target_lap_ms']), 'run sheet basics: no car and no tank typed asks for one');
check($rsd->tankForForm([$rsEntry => '#1', $rsOldEntry => '#1']) === 95.0 && $rsd->tankForForm([$rsEntry => '#1', $entry ?? 'none' => 'x']) === null,
	'run sheet basics: the new form shows a tank only when every car entered agrees');
$rsBase = ['mode' => 'race', 'race_length_ms' => 3600000, 'fuel_per_lap_l' => 3];
$rsSame = $a->insert('strategy_plans', $rsBase + ['event_id' => $rsEv, 'entry_id' => $rsEntry, 'name' => 'R1', 'tank_capacity_l' => 95, 'target_lap_ms' => 115000]);
$rsTyped = $a->insert('strategy_plans', $rsBase + ['event_id' => $rsEv, 'entry_id' => $rsEntry, 'name' => 'Q', 'tank_capacity_l' => 60, 'target_lap_ms' => 112000]);
$rsPast = $a->insert('strategy_plans', $rsBase + ['event_id' => $rsOld, 'entry_id' => $rsOldEntry, 'name' => 'R', 'tank_capacity_l' => 95, 'target_lap_ms' => 115000]);
check($rsd->carTankChanged($rsCar, 95.0, 100.0) === 1 && (float) $a->value('SELECT tank_capacity_l FROM strategy_plans WHERE id = :id AND team_id = :team_id', ['id' => $rsSame]) === 100.0,
	'car tank changed: its run sheets still on the old value follow');
check((float) $a->value('SELECT tank_capacity_l FROM strategy_plans WHERE id = :id AND team_id = :team_id', ['id' => $rsTyped]) === 60.0
	&& (float) $a->value('SELECT tank_capacity_l FROM strategy_plans WHERE id = :id AND team_id = :team_id', ['id' => $rsPast]) === 95.0,
	'car tank changed: a typed value and a finished event\'s run sheet stay');
check($rsd->eventLapChanged($rsEv, 115000, 114000) === 1 && (int) $a->value('SELECT target_lap_ms FROM strategy_plans WHERE id = :id AND team_id = :team_id', ['id' => $rsTyped]) === 112000,
	'event target lap changed: sheets still on the old time follow, a typed one stays');

// ── Bridge: what podium-tap follows, its health, official timing ─────────────

$bgNow = (int) floor(microtime(true) * 1000);
$bgToday = gmdate('Y-m-d', intdiv($bgNow, 1000));
$bgCar = $a->insert('assets', ['kind' => 'car', 'nickname' => 'Bridge car', 'base_km' => 0, 'podium_device' => 'BRIDGEKEY', 'default_number' => '77']);
$bgNoDevice = $a->insert('assets', ['kind' => 'car', 'nickname' => 'No device', 'base_km' => 0]);
$bgEvent = $a->insert('events', ['name' => 'Bridge race', 'start_date' => $bgToday, 'end_date' => $bgToday, 'race_monitor_race' => '4242']);
$bgEntry = $a->insert('event_entries', ['event_id' => $bgEvent, 'asset_id' => $bgCar, 'race_number' => '88']);
$bgEntry2 = $a->insert('event_entries', ['event_id' => $bgEvent, 'asset_id' => $bgNoDevice]);
$a->insert('events', ['name' => 'Last month', 'start_date' => '2020-01-01', 'end_date' => '2020-01-03', 'race_monitor_race' => '1']);
$bgOther = $b->insert('assets', ['kind' => 'car', 'nickname' => 'B car', 'base_km' => 0, 'podium_device' => 'BKEY']);
$b->insert('events', ['name' => 'B race', 'start_date' => $bgToday, 'end_date' => $bgToday, 'race_monitor_race' => '4242']);

$bg = (new Bridge($a))->follow();
$bgCars = array_column($bg['cars'], null, 'asset_id');
check(isset($bgCars[$bgCar]) && !isset($bgCars[$bgNoDevice]) && $bgCars[$bgCar]['podium_device'] === 'BRIDGEKEY' && $bgCars[$bgCar]['number'] === '77', 'bridge: cars are the team\'s with a Podium device, with their usual number');
$bgEv = array_column($bg['events'], null, 'id');
check(isset($bgEv[$bgEvent]) && count(array_filter($bgEv, fn ($e) => $e['name'] === 'Last month')) === 0 && $bgEv[$bgEvent]['race_monitor_race'] === '4242' && $bgEv[$bgEvent]['starts_on'] === $bgToday, 'bridge: only events around today, with their Race Monitor race');
check(array_column($bgEv[$bgEvent]['entries'], 'number', 'asset_id') === [$bgCar => '88', $bgNoDevice => ''], 'bridge: entries carry the event\'s race number');
$bgB = (new Bridge($b))->follow();
check(array_column($bgB['cars'], 'asset_id') === [$bgOther] && !str_contains(json_encode($bgB), $bgCar) && !str_contains(json_encode($bgB), 'Bridge race'), 'bridge: another team sees none of our cars or events');
check($bg['podium_cookie'] === null, 'bridge: no cookie pasted yet');

(new Bridge($a))->setCookie('first-token');
(new Bridge($a))->setCookie('second-token');
$bgCookie = (new Bridge($a))->follow()['podium_cookie'];
check($bgCookie !== null && $bgCookie['value'] === 'second-token' && (int) $a->value('SELECT COUNT(*) FROM bridge_cookies WHERE team_id = :team_id') === 1, 'bridge: a pasted cookie replaces the earlier one');
check(!str_contains((string) $a->value('SELECT value_enc FROM bridge_cookies WHERE team_id = :team_id'), 'second-token'), 'bridge: the cookie is stored encrypted');
check((new Bridge($b))->follow()['podium_cookie'] === null, 'bridge: another team\'s cookie is not ours');
$bgReport = fn (array $over = []) => $over + ['v' => 1, 'bridge_id' => 'b-1', 'version' => '0.2.0', 'sent_utc' => $bgNow, 'cookie_taken' => null,
	'podium' => ['state' => 'ok', 'cookie_saved_utc' => $bgNow - 86400000, 'error' => null],
	'cars' => [['asset_id' => $bgCar, 'number' => '88', 'state' => 'streaming', 'alarm' => null]], 'race_monitor' => []];
(new Bridge($a))->report($bgReport(['cookie_taken' => 'not-the-id']));
check((new Bridge($a))->follow()['podium_cookie'] !== null, 'bridge: a report naming another cookie leaves ours pending');
(new Bridge($a))->report($bgReport(['cookie_taken' => $bgCookie['id'], 'version' => '0.2.1']));
check((new Bridge($a))->follow()['podium_cookie'] === null, 'bridge: a report naming the cookie clears it');
check((int) $a->value('SELECT COUNT(*) FROM bridge_reports WHERE team_id = :team_id') === 1 && $a->value('SELECT version FROM bridge_reports WHERE team_id = :team_id') === '0.2.1', 'bridge: the latest report per bridge is kept');
(new Bridge($a))->report($bgReport(['bridge_id' => 'b-2']));
check((int) $a->value('SELECT COUNT(*) FROM bridge_reports WHERE team_id = :team_id') === 2 && (int) $b->value('SELECT COUNT(*) FROM bridge_reports WHERE team_id = :team_id') === 0, 'bridge: one report per bridge install, per team');
check((new Bridge($a))->alarmFor($bgCar) === null, 'bridge: no alarm when the report has none');
$bgAlarm = $bgReport(['bridge_id' => 'b-2']);
$bgAlarm['cars'][0]['alarm'] = 'moving 4 min with no lap counted';
(new Bridge($a))->report($bgAlarm);
check((new Bridge($a))->alarmFor($bgCar) === 'moving 4 min with no lap counted' && (new Bridge($b))->alarmFor($bgCar) === null, 'bridge: a car\'s alarm shows for its team only');
$a->execute('UPDATE bridge_reports SET reported_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE team_id = :team_id');
check((new Bridge($a))->alarmFor($bgCar) === null, 'bridge: an old report\'s alarm is not shown');

// Official laps from the bridge: kept once, with the browser's path or without it.
$bgPlan = $a->insert('strategy_plans', ['event_id' => $bgEvent, 'entry_id' => $bgEntry, 'name' => 'Bridge sheet', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000]);
$bgLap = fn (int $n, string $car = '88', string $race = '4242') => ['kind' => 'official_lap', 'race' => $race, 'session_key' => 'rm:4242:9', 'session_name' => 'Race 1',
	'car' => $car, 'lap' => $n, 'lap_ms' => 100000, 'total_ms' => $n * 100000, 'crossed_utc' => $bgNow - 600000 + $n * 100000];
$bgCount = fn () => (int) $a->value('SELECT COUNT(*) FROM timing_laps WHERE team_id = :team_id AND asset_id = :c', ['c' => $bgCar]);
$r = (new Bridge($a))->timing(['items' => [$bgLap(1), $bgLap(2), $bgLap(1, '999'), $bgLap(1, '88', '5'), ['kind' => 'mystery'], 'junk']]);
check($r['laps'] === 2 && $r['ignored'] === 4 && $r['filled'] === 0 && $bgCount() === 2, 'timing: official laps are kept for the car; unknown car, race or item are ignored, not errors');
$r = (new Bridge($a))->timing(['items' => [$bgLap(2), $bgLap(3)]]);
check($r['laps'] === 1 && $bgCount() === 3, 'timing: a lap sent twice is kept once');
$browser = (new Timing($a))->record(null, $bgCar, '88', 'rm:4242:9', 'Race 1', [['lap' => 3, 'lap_ms' => 100000, 'total_ms' => 300000, 'crossed_ms' => $bgNow - 300000], ['lap' => 4, 'lap_ms' => 100000, 'total_ms' => 400000, 'crossed_ms' => $bgNow - 200000]]);
check($browser['recorded'] === 1 && $bgCount() === 4, 'timing: the browser path and the bridge store a lap once between them (same session key)');
check((int) $b->value('SELECT COUNT(*) FROM timing_laps WHERE team_id = :team_id') === 0, 'timing: another team has none of it');
$a->update('strategy_plans', $bgPlan, ['timing_fill' => 1, 'timing_from_at' => Telemetry::dt($bgNow - 900000), 'timing_seq_base' => 0]);
$r = (new Bridge($a))->timing(['items' => [$bgLap(5), $bgLap(6)]]);
$bgRows = $a->all('SELECT * FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $bgPlan]);
check($r['laps'] === 2 && $r['filled'] === 2 && count($bgRows) === 2 && $bgRows[0]['lap_source'] === 'official', 'timing: with the sheet\'s live timing on, bridge laps fill its lap log');
(new Bridge($a))->timing(['items' => [['kind' => 'class_best', 'race' => '4242', 'session_key' => 'rm:4242:9', 'session_name' => 'Race 1', 'class' => 'GTO', 'ms' => 98000, 'car' => '12', 'name' => 'Someone'],
	['kind' => 'official_flag', 'race' => '4242', 'session_key' => 'rm:4242:9', 'flag' => 'Yellow', 'start_utc' => $bgNow - 1000]]]);
check((int) $a->value("SELECT best_ms FROM timing_class_bests WHERE team_id = :team_id AND session_key = 'rm:4242:9'") === 98000, 'timing: a class best is kept');
$bgFlag = fn () => (int) $a->value("SELECT COUNT(*) FROM timing_flags WHERE team_id = :team_id AND session_key = 'rm:4242:9'");
(new Bridge($a))->timing(['items' => [['kind' => 'official_flag', 'race' => '4242', 'session_key' => 'rm:4242:9', 'flag' => 'Yellow', 'start_utc' => $bgNow - 1000]]]);
check($bgFlag() === 1, 'timing: the official flag is kept once');

// The timing session a run sheet saw, shared by the browser and the bridge.
$bgSeen = fn () => $a->find('strategy_plans', $bgPlan)['timing_seen_session'];
check($bgSeen() === 'rm:4242:9', 'seen session: bridge laps note the session on the car\'s run sheet');
$a->update('strategy_plans', $bgPlan, ['timing_seen_session' => null]);
Timing::noteSession($a, $a->find('strategy_plans', $bgPlan), 'rm:4242:10', 'GTU');
$bgPlanNow = $a->find('strategy_plans', $bgPlan);
check($bgPlanNow['timing_seen_session'] === 'rm:4242:10' && $bgPlanNow['timing_class'] === 'GTU', 'seen session: noting a session sets it and the class');
$a->update('strategy_plans', $bgPlan, ['race_start_at' => Telemetry::dt($bgNow - 600000)]);
Timing::noteSession($a, $a->find('strategy_plans', $bgPlan), 'rm:4242:11', null);
$bgPlanNow = $a->find('strategy_plans', $bgPlan);
check($bgPlanNow['timing_seen_session'] === 'rm:4242:11' && $bgPlanNow['timing_class'] === 'GTU', 'seen session: no class sent keeps the class');
$a->update('strategy_plans', $bgPlan, ['race_start_at' => Telemetry::dt($bgNow - 5 * 86400000), 'race_length_ms' => 3600000]);
Timing::noteSession($a, $a->find('strategy_plans', $bgPlan), 'rm:4242:12', null);
check($a->find('strategy_plans', $bgPlan)['timing_seen_session'] === 'rm:4242:11', 'seen session: a session far from the sheet\'s own isn\'t noted');

// Review fixes: big batches, the sheet that is noted, class for our car, event filter, clamps.
$bigLaps = [];
for ($n = 1; $n <= 250; $n++) {
	$bigLaps[] = ['kind' => 'official_lap', 'race' => '4242', 'session_key' => 'rm:4242:big', 'session_name' => 'Big', 'car' => '88', 'lap' => $n,
		'lap_ms' => 100000, 'total_ms' => $n * 100000, 'crossed_utc' => $bgNow - 400000 + $n * 1000];
}
$r = (new Bridge($a))->timing(['items' => $bigLaps]);
check($r['laps'] === 250 && (int) $a->value("SELECT COUNT(*) FROM timing_laps WHERE team_id = :team_id AND session_key = 'rm:4242:big'") === 250, 'timing: a batch of 250 laps for one car is kept whole');

$a->update('strategy_plans', $bgPlan, ['race_start_at' => Telemetry::dt($bgNow - 600000), 'timing_seen_session' => null, 'timing_class' => null, 'timing_fill' => 1]);
$bgIdle = $a->insert('strategy_plans', ['event_id' => $bgEvent, 'entry_id' => $bgEntry, 'name' => 'Idle sheet', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000]);
$bgLap2 = fn (int $n) => ['kind' => 'official_lap', 'race' => '4242', 'session_key' => 'rm:4242:20', 'session_name' => 'Q', 'car' => '88', 'lap' => $n,
	'lap_ms' => 100000, 'total_ms' => $n * 100000, 'crossed_utc' => $bgNow - 100000 + $n * 1000];
(new Bridge($a))->timing(['items' => [$bgLap2(1)]]);
check($a->find('strategy_plans', $bgPlan)['timing_seen_session'] === 'rm:4242:20' && $a->find('strategy_plans', $bgIdle)['timing_seen_session'] === null, 'bridge: only the sheet the laps go to learns the session');
$a->update('strategy_plans', $bgPlan, ['timing_seen_session' => null, 'race_start_at' => Telemetry::dt($bgNow - 5 * 86400000)]);
(new Bridge($a))->timing(['items' => [$bgLap2(2)]]);
check($a->find('strategy_plans', $bgPlan)['timing_seen_session'] === null, 'bridge: a lap far from the sheet\'s own session isn\'t noted on it');

$a->update('strategy_plans', $bgPlan, ['race_start_at' => Telemetry::dt($bgNow - 600000)]);
$bgClass = fn (array $over) => $over + ['kind' => 'class_best', 'race' => '4242', 'session_key' => 'rm:4242:20', 'session_name' => 'Q', 'class' => 'GTO', 'ms' => 97000, 'car' => '12', 'name' => 'X'];
(new Bridge($a))->timing(['items' => [$bgClass([])]]);
check($a->find('strategy_plans', $bgPlan)['timing_class'] === null, 'class best: without for_car the sheet\'s class is left alone');
(new Bridge($a))->timing(['items' => [$bgClass(['for_car' => '88'])]]);
check($a->find('strategy_plans', $bgPlan)['timing_class'] === 'GTO', 'class best: for_car sets that car\'s sheet class');

$bgEvent2 = $a->insert('events', ['name' => 'Other event', 'start_date' => $bgToday, 'end_date' => $bgToday]);
$bgEntryB = $a->insert('event_entries', ['event_id' => $bgEvent2, 'asset_id' => $bgCar, 'race_number' => '88']);
$bgPlan2 = $a->insert('strategy_plans', ['event_id' => $bgEvent2, 'entry_id' => $bgEntryB, 'name' => 'Other sheet', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'timing_fill' => 1, 'timing_from_at' => Telemetry::dt($bgNow - 500000)]);
$a->update('strategy_plans', $bgPlan, ['timing_from_at' => Telemetry::dt($bgNow - 900000), 'timing_session' => null]);
$r = (new Bridge($a))->timing(['items' => [$bgLap2(3)]]);
check($r['filled'] === 1 && (int) $a->value('SELECT COUNT(*) FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p', ['p' => $bgPlan2]) === 0, 'timing: laps fill the sheet of the event the race belongs to, not the car\'s newest sheet');

(new Bridge($a))->report($bgReport(['bridge_id' => 'b-3', 'podium' => ['state' => 'ok', 'cookie_saved_utc' => -5]]));
(new Bridge($a))->report($bgReport(['bridge_id' => 'b-4', 'podium' => ['state' => 'ok', 'cookie_saved_utc' => 99999999999999999]]));
check($a->value("SELECT COUNT(*) FROM bridge_reports WHERE team_id = :team_id AND bridge_id IN ('b-3', 'b-4') AND cookie_saved_at IS NULL") == 2, 'status: an impossible cookie time is dropped');
$r = (new Bridge($a))->timing(['items' => [['kind' => 'official_flag', 'race' => '4242', 'session_key' => 'rm:4242:20', 'flag' => 'Red', 'start_utc' => 0]]]);
check($r['flags'] === 0 && $r['ignored'] === 1, 'timing: an impossible flag time is ignored');

// ── Lap flags: Race Monitor's official flags first, the FT200's where it has none ──

check(LapFlags::level('Green') === 'green' && LapFlags::level(' yellow ') === 'yellow' && LapFlags::level('Red') === 'red' && LapFlags::level('White') === 'white'
	&& LapFlags::level('Black') === 'black' && LapFlags::level('Finish') === 'checkered' && LapFlags::level('Checkered') === 'checkered', 'official flag names map to flag levels');
check(LapFlags::level('Unflagged') === null && LapFlags::level('') === null && LapFlags::level(null) === null, 'an official flag we don\'t know says nothing');

$off = fn (string $level, int $s, ?int $e) => $per('track', $level, $s, $e);
$mergeCases = [
	'no official data: the FT200 as it is' => [[], [$per('track', 'yellow', 0, null)], 'Y'],
	'official green over an FT200 yellow: official wins' => [[$off('green', 0, null)], [$per('track', 'yellow', 0, null)], 'G'],
	'official yellow, then no official data and the FT200 green' => [[$off('yellow', 0, 150)], [$per('track', 'green', 0, null)], 'YG'],
	'official covers the start, the FT200 the rest' => [[$off('green', 0, 120)], [$per('track', 'yellow', 0, null)], 'GY'],
	'Code 35 inside an official green is a caution' => [[$off('green', 0, 300)], [$per('track', 'purple', 120, 160)], 'GY'],
	'a plain FT200 yellow inside an official green is not' => [[$off('green', 0, 300)], [$per('track', 'yellow', 120, 160)], 'G'],
	'Code 35 does not change an official yellow' => [[$off('yellow', 0, 300)], [$per('track', 'purple', 120, 160)], 'Y'],
	'official only' => [[$off('red', 150, null)], [], 'R'],
	'the FT200 for this car is not track data either way' => [[], [$per('car', 'black', 0, null)], null],
];
foreach ($mergeCases as $label => [$official, $ft, $want]) {
	check(Telemetry::lapFlag(LapFlags::merge($official, $ft), 100000, 200000) === $want, "official over FT200: {$label}");
}
check(Telemetry::lapFlag(LapFlags::merge([], [$per('local', 'yellow', 0, null)]), 100000, 200000) === null, 'a flag station\'s local yellow doesn\'t make a caution lap');

// Official periods from the bridge's flags: each lasts until the next of its session; the last one to the session's
// last flag or lap, plus a grace.
$ofCar = $a->insert('assets', ['kind' => 'car', 'nickname' => 'OF', 'base_km' => 0, 'podium_device' => 'OFKEY', 'default_number' => '51']);
$ofEvent = $a->insert('events', ['name' => 'Official flags', 'start_date' => '2026-11-29', 'end_date' => '2026-12-01', 'race_monitor_race' => '5151']);
$ofEntry = $a->insert('event_entries', ['event_id' => $ofEvent, 'asset_id' => $ofCar]);
$ofPlan = $a->insert('strategy_plans', ['event_id' => $ofEvent, 'entry_id' => $ofEntry, 'name' => 'OF', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($t0)]);
$ofFlag = fn (string $flag, int $atMs, string $session = 'rm:5151:1', string $race = '5151') => $a->insert('timing_flags', ['race' => $race, 'session_key' => $session, 'flag' => $flag, 'started_at' => Telemetry::dt($atMs)], false);
$ofFlag('Green', $t0 - 1000);
$ofFlag('Yellow', $t0 + 150000);
$ofFlag('Green', $t0 + 5000000, 'rm:5151:9');
$lf = new LapFlags($a);
$p = $lf->officialPeriods('5151', $t0, $t0 + 400000);
check(array_column($p, 'level') === ['green', 'yellow'] && $p[0]['end_ms'] === $t0 + 150000 && $p[1]['end_ms'] === $t0 + 150000 + LapFlags::GRACE_MS && $p[0]['scope'] === 'track',
	'official periods run to the next flag; the last to the last flag plus a grace, not forever');
$a->insert('timing_laps', ['asset_id' => $ofCar, 'session_key' => 'rm:5151:1', 'car_number' => '51', 'lap_no' => 1, 'lap_ms' => 100000, 'crossed_at' => Telemetry::dt($t0 + 190000)], false);
$p = $lf->officialPeriods('5151', $t0, $t0 + 400000);
check($p[1]['end_ms'] === $t0 + 190000 + LapFlags::GRACE_MS, 'a later official lap extends the last flag\'s period');
check($lf->officialPeriods('9999', $t0, $t0 + 400000) === [] && (new LapFlags($b))->officialPeriods('5151', $t0, $t0 + 400000) === [], 'no official flags for another race or another team');

// The FT200 says yellow all along; Race Monitor says green for the first part. Official wins where it has data.
$tA->ingest(['event_device_id' => 'ed-of', 'items' => [['kind' => 'session', 'device' => ['id' => 'of-dev', 'streamingKey' => 'OFKEY']],
	$flagItem('track', 'fcy', 'yellow', $t0 + 500, 'Full Course Yellow'),
	$lapItem(1, $t0 + 100500), $lapItem(2, $t0 + 201000), $lapItem(3, $t0 + 301500)]]);
$ofRows = fn () => $a->all('SELECT seq, flag, telemetry_flag FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $ofPlan]);
// Official coverage ends t0+190000+120000 = t0+310000: lap 1 (0.5–100.5 s) is official green, lap 2 (100.5–201 s) is green then the
// official yellow from 150 s, lap 3 (201–301.5 s) the yellow (official to 310 s).
check(array_column($ofRows(), 'flag') === ['G', 'GY', 'Y'], 'laps take the official flag over the FT200\'s (a lap\'s own periods: green, green then yellow, yellow)');
$ofLate = $tA->ingest(['event_device_id' => 'ed-of', 'items' => [$lapItem(4, $t0 + 402000)]]);
check($ofRows()[3]['flag'] === 'Y' && (int) $ofRows()[3]['telemetry_flag'] === 1, 'with no official data left for a lap, the FT200\'s flag is used');

// An official flag that arrives after the lap was filled re-judges the rows race control set, not the crew's or a pace lap.
$ofRowsFull = $a->all('SELECT id, seq FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p ORDER BY seq', ['p' => $ofPlan]);
$a->update('strategy_laps', $ofRowsFull[3]['id'], ['flag' => 'Y', 'telemetry_flag' => 0], false);   // the crew's own call
$a->update('strategy_laps', $ofRowsFull[2]['id'], ['flag' => 'P', 'telemetry_flag' => 0], false);   // a pace lap
$ofFlag('Green', $t0 + 305000);
$n = $lf->rejudge($ofPlan, $t0);
check($n === 0, 'a re-judge changes nothing when the official flags agree with the rows race control set');
check(array_column($ofRows(), 'flag')[2] === 'P' && array_column($ofRows(), 'flag')[3] === 'Y', 'a re-judge leaves a pace lap and a crew-set flag alone');
$a->update('strategy_laps', $ofRowsFull[1]['id'], ['flag' => 'Y', 'telemetry_flag' => 1], false);   // as if filled from the FT200 alone
$ofFlag('Green', $t0 + 120000, 'rm:5151:1');                                                         // ...and an official green arrives for the start of lap 2
$lf->rejudge($ofPlan, $t0);
check(array_column($ofRows(), 'flag')[1] === 'GY', 'a row race control set is re-judged when official flags arrive');

// Official laps fill the flag too.
$ofCar2 = $a->insert('assets', ['kind' => 'car', 'nickname' => 'OF2', 'base_km' => 0]);
$ofEntry2 = $a->insert('event_entries', ['event_id' => $ofEvent, 'asset_id' => $ofCar2, 'race_number' => '52']);
$ofPlan2 = $a->insert('strategy_plans', ['event_id' => $ofEvent, 'entry_id' => $ofEntry2, 'name' => 'OF2', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'timing_fill' => 1, 'timing_from_at' => Telemetry::dt($t0)]);
$nowMs = (int) floor(microtime(true) * 1000);
$a->update('strategy_plans', $ofPlan2, ['timing_from_at' => Telemetry::dt($nowMs - 3600000)]);
$a->update('events', $ofEvent, ['start_date' => gmdate('Y-m-d', intdiv($nowMs, 1000)), 'end_date' => gmdate('Y-m-d', intdiv($nowMs, 1000))]);
$ofFlag('Yellow', $nowMs - 400000, 'rm:5151:2');
$r = (new Timing($a))->record($a->find('strategy_plans', $ofPlan2), $ofCar2, '52', 'rm:5151:2', 'Race', [['lap' => 1, 'lap_ms' => 100000, 'total_ms' => 100000, 'crossed_ms' => $nowMs - 300000]]);
$of2 = $a->all('SELECT flag, telemetry_flag FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL', ['p' => $ofPlan2]);
check($r['filled'] === 1 && $of2[0]['flag'] === 'Y' && (int) $of2[0]['telemetry_flag'] === 1, 'a lap filled from official timing takes the official flag over it');

// A lap Race Monitor timed that the logger never linked (no telemetry row) takes the flags over it, and stays race control's.
$tfCar = $a->insert('assets', ['kind' => 'car', 'nickname' => 'TF', 'base_km' => 0]);
$tfEvent = $a->insert('events', ['name' => 'Timing only', 'start_date' => gmdate('Y-m-d', intdiv($nowMs, 1000)), 'end_date' => gmdate('Y-m-d', intdiv($nowMs, 1000)), 'race_monitor_race' => '7171']);
$tfEntry = $a->insert('event_entries', ['event_id' => $tfEvent, 'asset_id' => $tfCar, 'race_number' => '53']);
$tfPlan = $a->insert('strategy_plans', ['event_id' => $tfEvent, 'entry_id' => $tfEntry, 'name' => 'TF', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'timing_fill' => 1, 'timing_from_at' => Telemetry::dt($nowMs - 3600000)]);
$ofFlag('Green', $nowMs - 2000000, 'rm:7171:1', '7171');
$ofFlag('Red', $nowMs - 1500000, 'rm:7171:1', '7171');
$ofFlag('Yellow', $nowMs - 600000, 'rm:7171:1', '7171');
$tfRows = fn () => $a->all('SELECT id, seq, flag, telemetry_flag, telemetry_lap_id FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $tfPlan]);
// Lap 1 ran green into the red, lap 2 spanned the red and the yellow, lap 3 was all yellow.
(new Timing($a))->record($a->find('strategy_plans', $tfPlan), $tfCar, '53', 'rm:7171:1', 'Race', [
	['lap' => 1, 'lap_ms' => 600000, 'total_ms' => 600000, 'crossed_ms' => $nowMs - 1400000],
	['lap' => 2, 'lap_ms' => 1000000, 'total_ms' => 1600000, 'crossed_ms' => $nowMs - 400000],
	['lap' => 3, 'lap_ms' => 100000, 'total_ms' => 1700000, 'crossed_ms' => $nowMs - 300000]]);
$tf = $tfRows();
check(array_column($tf, 'flag') === ['R', 'R', 'Y'] && array_sum(array_column($tf, 'telemetry_flag')) === 3 && $tf[0]['telemetry_lap_id'] === null,
	'a lap only Race Monitor timed takes the official flags over it (red anywhere in the lap makes it R)');
$a->update('strategy_laps', $tf[2]['id'], ['flag' => 'G', 'telemetry_flag' => 0], false);   // the crew's own call
$a->update('strategy_laps', $tf[1]['id'], ['flag' => 'P'], false);                          // a pace lap
(new LapFlags($a))->rejudge($tfPlan, $nowMs - 3600000);
check(array_column($tfRows(), 'flag') === ['R', 'P', 'G'], 'a re-judge leaves a crew-set flag and a pace lap on timing-only rows alone');
$a->update('strategy_laps', $tf[2]['id'], ['telemetry_flag' => 1], false);
$ofFlag('Green', $nowMs - 350000, 'rm:7171:1', '7171');
(new LapFlags($a))->rejudge($tfPlan, $nowMs - 3600000);
check(array_column($tfRows(), 'flag')[2] === 'YG', 'a re-judge picks up a late official flag for a timing-only row');

// A timing-only lap filled before any flag reached us is race control's too: the flags that arrive later judge it.
$tfEvent2 = $a->insert('events', ['name' => 'Timing only, flags late', 'start_date' => gmdate('Y-m-d', intdiv($nowMs, 1000)), 'end_date' => gmdate('Y-m-d', intdiv($nowMs, 1000)), 'race_monitor_race' => '8181']);
$tfEntry2 = $a->insert('event_entries', ['event_id' => $tfEvent2, 'asset_id' => $tfCar, 'race_number' => '53']);
$tfPlan2 = $a->insert('strategy_plans', ['event_id' => $tfEvent2, 'entry_id' => $tfEntry2, 'name' => 'TF2', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'timing_fill' => 1, 'timing_from_at' => Telemetry::dt($nowMs - 3600000)]);
(new Timing($a))->record($a->find('strategy_plans', $tfPlan2), $tfCar, '53', 'rm:8181:1', 'Race', [['lap' => 1, 'lap_ms' => 600000, 'total_ms' => 600000, 'crossed_ms' => $nowMs - 100000]]);
$tf2 = fn () => $a->all('SELECT flag, telemetry_flag FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $tfPlan2]);
check($tf2()[0]['flag'] === 'G' && (int) $tf2()[0]['telemetry_flag'] === 1, 'a timing-only lap with no flag data yet keeps the sheet\'s G, as race control\'s');
$ofFlag('Green', $nowMs - 800000, 'rm:8181:1', '8181');
$ofFlag('Red', $nowMs - 300000, 'rm:8181:1', '8181');
(new LapFlags($a))->rejudge($tfPlan2, $nowMs - 3600000);
check($tf2()[0]['flag'] === 'R', 'a red flag that arrives after a timing-only lap was filled makes it R');

// Through the bridge: an official flag arriving re-judges the sheets of its race.
$ofCar3 = $a->insert('assets', ['kind' => 'car', 'nickname' => 'OF3', 'base_km' => 0, 'podium_device' => 'OF3KEY']);
$ofEvent3 = $a->insert('events', ['name' => 'Bridge flags', 'start_date' => gmdate('Y-m-d', intdiv($nowMs, 1000)), 'end_date' => gmdate('Y-m-d', intdiv($nowMs, 1000)), 'race_monitor_race' => '6161']);
$ofEntry3 = $a->insert('event_entries', ['event_id' => $ofEvent3, 'asset_id' => $ofCar3]);
$ofPlan3 = $a->insert('strategy_plans', ['event_id' => $ofEvent3, 'entry_id' => $ofEntry3, 'name' => 'OF3', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($nowMs - 3600000)]);
$tA->ingest(['event_device_id' => 'ed-of3', 'items' => [['kind' => 'session', 'device' => ['id' => 'of3-dev', 'streamingKey' => 'OF3KEY']],
	$flagItem('track', 'fcy', 'yellow', $nowMs - 500000, 'Full Course Yellow'), $lapItem(1, $nowMs - 300000)]]);
$of3 = fn () => array_column($a->all('SELECT flag FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $ofPlan3]), 'flag');
check($of3() === ['Y'], 'FT200 alone: the lap is a caution lap');
(new Bridge($a))->timing(['items' => [['kind' => 'official_flag', 'race' => '6161', 'session_key' => 'rm:6161:1', 'flag' => 'Green', 'start_utc' => $nowMs - 410000]]]);
check($of3() === ['G'], 'the bridge\'s official green re-judges the lap the FT200 called yellow');

// Local flags (the flag station the car is passing) show in the log and the banner's data but never make a caution lap.
$tA->ingest(['event_device_id' => 'ed-flags', 'items' => [$flagItem('local', 'station_y', 'yellow', $t0 + 600000, 'Local yellow')]]);
$fStatus = $tA->statusForPlan($a->find('strategy_plans', $fPlan));
check(($fStatus['flags']['local']['level'] ?? null) === 'yellow' && count(array_filter($fStatus['incidents'], fn ($i) => $i['scope'] === 'local')) === 1, 'a local flag is in the flag status and the incident log');
// ── Race Monitor race finder ────────────────────────────────────────────────

$rmHtml = (string) file_get_contents(__DIR__ . '/fixtures/race-monitor-live.html');
$rmRaces = RaceMonitorFinder::parse($rmHtml);
$rmById = array_column($rmRaces, null, 'id');
check(count($rmRaces) === 42 && isset($rmById['162619']), 'finder: every race on Race Monitor\'s live page is read');
check($rmById['162619']['series'] === 'WRL - Championship' && $rmById['162619']['track'] === 'Circuit of the Americas'
	&& $rmById['162619']['start'] === 1796392800 && $rmById['162619']['end'] === 1796601600, 'finder: a race\'s series, track and span');
check($rmById['171660']['track'] === 'Autódromo Int de Chapecó' && $rmById['171625']['track'] === 'The Dome @ America\'s Center', 'finder: HTML entities are decoded, and a track may hold an @');
check(RaceMonitorFinder::parse('<html>nothing here</html>') === [], 'finder: a page with no races parses to none');

$rmEvent = ['start_date' => '2026-12-04', 'end_date' => '2026-12-06', 'zone' => 'America/Chicago',
	'track_name' => 'Circuit of the Americas', 'track_short' => 'COTA', 'series_name' => 'World Racing League', 'series_short' => 'WRL'];
$ranked = RaceMonitorFinder::rank($rmRaces, $rmEvent);
check($ranked !== [] && $ranked[0]['id'] === '162619' && $ranked[0]['best'] === true && $ranked[1]['best'] === false, 'finder: the COTA event\'s own race ranks first, as the best match');
$rmAlias = RaceMonitorFinder::rank($rmRaces, ['track_name' => 'COTA', 'track_short' => 'COTA'] + $rmEvent);
check($rmAlias[0]['id'] === '162619', 'finder: the track\'s initials match "Circuit of the Americas"');
$rmShort = RaceMonitorFinder::rank($rmRaces, ['track_name' => 'Circuit of the Americas Full', 'track_short' => 'COTA', 'series_name' => null, 'series_short' => null] + $rmEvent);
check($rmShort[0]['id'] === '162619', 'finder: a longer track name and a short name still find it');
$rmVir = RaceMonitorFinder::rank($rmRaces, ['track_name' => 'Virginia International Raceway', 'track_short' => 'VIR', 'series_name' => null, 'series_short' => null] + $rmEvent);
check(in_array($rmVir[0]['id'], ['171669', '171671'], true), 'finder: VIR matches the VIR races on those days');
$rmNoSeries = RaceMonitorFinder::rank($rmRaces, ['series_name' => null, 'series_short' => null] + $rmEvent);
check($rmNoSeries[0]['id'] === '162619', 'finder: the track alone is enough');
check($ranked[0]['score'] > RaceMonitorFinder::rank($rmRaces, ['series_name' => null, 'series_short' => null] + $rmEvent)[0]['score'], 'finder: the series\' name or abbreviation in the race title adds to the score');
$rmLate = RaceMonitorFinder::rank($rmRaces, ['start_date' => '2026-12-20', 'end_date' => '2026-12-21'] + $rmEvent);
check($rmLate === [], 'finder: only races overlapping the event\'s dates (a day either side) are offered');
$rmDay = RaceMonitorFinder::rank($rmRaces, ['start_date' => '2026-12-07', 'end_date' => '2026-12-07'] + $rmEvent);
check(in_array('162619', array_column($rmDay, 'id'), true), 'finder: a day after the race still counts (a day\'s grace)');
$rmNoTrack = RaceMonitorFinder::rank($rmRaces, ['track_name' => null, 'track_short' => null] + $rmEvent);
check($rmNoTrack[0]['id'] === '162619', 'finder: an event with no track still ranks by series');

// Fetching: cached, and a failure (or a page that parses to nothing) says so instead of throwing.
$rmCalls = 0;
$rmGet = function () use (&$rmCalls, $rmHtml) {
	$rmCalls++;
	return $rmHtml;
};
db()->run('DELETE FROM weather_cache WHERE position_key = :k', ['k' => RaceMonitorFinder::CACHE_KEY]);
$first = RaceMonitorFinder::races($rmGet);
$second = RaceMonitorFinder::races($rmGet);
check(count($first['races']) === 42 && $rmCalls === 1 && count($second['races']) === 42, 'finder: the list is fetched once and shared for a while');
db()->run('UPDATE weather_cache SET fetched_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE position_key = :k', ['k' => RaceMonitorFinder::CACHE_KEY]);
$stale = RaceMonitorFinder::races(fn () => null);
check(count($stale['races'] ?? []) === 42, 'finder: when Race Monitor can\'t be read, the last list is used');
db()->run('DELETE FROM weather_cache WHERE position_key = :k', ['k' => RaceMonitorFinder::CACHE_KEY]);
$none = RaceMonitorFinder::races(fn () => null);
check(isset($none['error']) && !isset($none['races']), 'finder: no list and no cache: an error for the page to show');
$empty = RaceMonitorFinder::races(fn () => '<html>changed</html>');
check(isset($empty['error']) && (int) db()->value('SELECT COUNT(*) FROM weather_cache WHERE position_key = :k', ['k' => RaceMonitorFinder::CACHE_KEY]) === 0, 'finder: a page that parses to no races is an error and is not cached');

// ── Start gate: laps from before the start fill pace rows ahead of lap 1 ─────

$gEvent = $a->insert('events', ['name' => 'Start gate', 'start_date' => '2026-11-29', 'end_date' => '2026-12-01']);
$gSetup = function (string $key, array $plan = [], array $car = []) use ($a, $gEvent, $t0, $tA) {
	$carId = $a->insert('assets', ['kind' => 'car', 'nickname' => $key, 'base_km' => 0, 'podium_device' => $key] + $car);
	$entry = $a->insert('event_entries', ['event_id' => $gEvent, 'asset_id' => $carId]);
	$planId = $a->insert('strategy_plans', $plan + ['event_id' => $gEvent, 'entry_id' => $entry, 'name' => $key, 'race_length_ms' => 3600000,
		'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($t0 - 86400000)]);
	$tA->ingest(['event_device_id' => 'ed-' . $key, 'items' => [['kind' => 'session', 'device' => ['id' => $key . '-dev', 'streamingKey' => $key]]]]);
	return [$carId, $planId];
};
$gRows = fn (string $planId) => $a->all('SELECT seq, flag, lap_ms, lap_source, telemetry_lap_id, is_pit, telemetry_fuel_before_l, telemetry_fuel_after_l FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $planId]);
// The sheet's shape: P for a pace row, R for a race lap.
$gFlags = fn (string $planId) => implode(',', array_map(fn ($r) => $r['flag'] === 'P' ? 'P' : 'R', $gRows($planId)));
$gLap = fn (int $n, int $startMs, int $endMs, array $extra = []) => $lapItem($n, $endMs, ['start_utc' => $startMs, 'lap_time_s' => ($endMs - $startMs) / 1000] + $extra);
$gStart = $t0 + 1000000;
$gFuel = fn (array $used, float $refuels) => ['stats' => [
	'calc_fuel_used_l' => ['min' => min($used), 'max' => max($used), 'avg' => 1, 'first' => $used[0], 'last' => $used[count($used) - 1], 'n' => 1000],
	'calc_fuel_trusted' => ['min' => 1, 'max' => 1, 'avg' => 1, 'first' => 1, 'last' => 1, 'n' => 1000],
	'calc_fuel_refuels' => $counter($refuels)]];

// An event with no Race Monitor race: the scheduled start. The grid lap, and a pace lap that ends just after the start, fill pace rows. The first lap after it is race lap 1.
[$g1Car, $g1] = $gSetup('GG1KEY', ['race_start_at' => Telemetry::dt($gStart)]);
$tA->ingest(['event_device_id' => 'ed-GG1KEY', 'items' => [$gLap(1, $t0, $t0 + 990000)]]);
check($gFlags($g1) === 'P', 'start gate: the lap from the grid (from before the start) fills a pace row');
$tA->ingest(['event_device_id' => 'ed-GG1KEY', 'items' => [$gLap(2, $t0 + 990000, $gStart + 600)]]);
check($gFlags($g1) === 'P,P', 'start gate: a pace lap that ends at the start crossing is a pace row');
$g1Status = $tA->statusForPlan($a->find('strategy_plans', $g1));
check(($g1Status['pre_start']['lap'] ?? null) === 2 && ($g1Status['pre_start']['start_ms'] ?? null) === $gStart, 'start gate: the status says which lap was a pre-start lap and the start it was judged against');
$tA->ingest(['event_device_id' => 'ed-GG1KEY', 'items' => [$gLap(3, $gStart + 500, $gStart + 101000)]]);
$g1Rows = $gRows($g1);
check($gFlags($g1) === 'P,P,R' && (int) $g1Rows[2]['lap_ms'] === 100500 && $g1Rows[2]['flag'] === 'G', 'start gate: the first lap that starts after the start is race lap 1 (green, not the pace rows\' flag), after the pace rows');
check($tA->statusForPlan($a->find('strategy_plans', $g1))['pre_start'] === null, 'start gate: nothing to say once a race lap filled');
$gate = new StartGate($a);
$g1Plan = $a->find('strategy_plans', $g1);
$gl = fn (int $startMs) => ['session_id' => null, 'start_at' => Telemetry::dt($startMs), 'end_at' => Telemetry::dt($startMs + 100000), 'lap_ms' => 100000];
check($gate->preStart($g1Plan, $gl($gStart - 1500)) === null && $gate->preStart($g1Plan, $gl($gStart - 2500)) === $gStart, 'start gate: a 2 s tolerance on the start');
[$g4Car, $g4] = $gSetup('GG4KEY');
$tA->ingest(['event_device_id' => 'ed-GG4KEY', 'items' => [$gLap(1, $t0, $t0 + 990000)]]);
check(count($gRows($g4)) === 1, 'start gate: a sheet with no start time known fills as before');
[$g5Car, $g5] = $gSetup('GG5KEY', ['mode' => 'practice', 'race_start_at' => Telemetry::dt($gStart)]);
$tA->ingest(['event_device_id' => 'ed-GG5KEY', 'items' => [$gLap(1, $t0, $t0 + 990000), $gLap(2, $gStart, $gStart + 100000)]]);
check($gFlags($g5) === 'P,R', 'start gate: on a practice sheet a lap from before the session started is a pace row');
[$g6Car, $g6] = $gSetup('GG6KEY', ['race_start_at' => Telemetry::dt($gStart)], ['podium_fuel_used_channel' => 'calc_fuel_used_l']);
$tA->ingest(['event_device_id' => 'ed-GG6KEY', 'items' => [$gLap(1, $t0, $gStart - 5000, $gFuel([0, 8.5], 0)), $gLap(2, $gStart, $gStart + 100000, $gFuel([8.5, 9.0, 0.0, 1.1], 1))]]);
$g6Rows = $gRows($g6);
check($gFlags($g6) === 'P,R' && (int) $g6Rows[1]['is_pit'] === 1 && (float) $g6Rows[1]['telemetry_fuel_before_l'] === 9.0 && (float) $g6Rows[1]['telemetry_fuel_after_l'] === 1.1,
	'start gate: a refuel on the first lap after the start is found against the pace row\'s count');

// An event with a Race Monitor race: our official lap 1 is the start. Laps wait for it, then fill from the lap paired with it.
$hNow = (int) floor(microtime(true) * 1000);
$hToday = gmdate('Y-m-d', intdiv($hNow, 1000));
$hSetup = function (string $key, string $race, int $schedMs, array $car = []) use ($a, $hToday, $tA, $hNow) {
	$event = $a->insert('events', ['name' => 'Hold ' . $key, 'start_date' => $hToday, 'end_date' => $hToday, 'race_monitor_race' => $race]);
	$carId = $a->insert('assets', ['kind' => 'car', 'nickname' => $key, 'base_km' => 0, 'podium_device' => $key] + $car);
	$entry = $a->insert('event_entries', ['event_id' => $event, 'asset_id' => $carId, 'race_number' => substr($race, -2)]);
	$planId = $a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $entry, 'name' => $key, 'race_length_ms' => 3600000, 'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5,
		'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($hNow - 7200000), 'timing_fill' => 1, 'timing_from_at' => Telemetry::dt($hNow - 7200000),
		'race_start_at' => Telemetry::dt($schedMs)]);
	$tA->ingest(['event_device_id' => 'ed-' . $key, 'items' => [['kind' => 'session', 'device' => ['id' => $key . '-dev', 'streamingKey' => $key]]]]);
	return [$carId, $planId];
};
$hOfficial = fn (string $planId, string $carId, string $race, int $lapMs, int $crossedMs) => (new Timing($a))->record($a->find('strategy_plans', $planId), $carId, substr($race, -2), 'rm:' . $race . ':1', 'Race', [['lap' => 1, 'lap_ms' => $lapMs, 'total_ms' => $lapMs, 'crossed_ms' => $crossedMs]]);

// Today's real race: a yellow start. Laps 1 to 3 count, under whatever flag; the grid lap, the formation lap and the pace lap before them are pace rows.
$hSched = $hNow - 900000;
[$h1Car, $h1] = $hSetup('HH1KEY', '8801', $hSched);
$a->insert('timing_flags', ['race' => '8801', 'session_key' => 'rm:8801:1', 'flag' => 'Yellow', 'started_at' => Telemetry::dt($hSched - 100000)], false);
$tA->ingest(['event_device_id' => 'ed-HH1KEY', 'items' => [$flagItem('track', 'fcy', 'yellow', $hSched - 100000, 'Yellow'),
	$gLap(1, $hSched - 2000000, $hSched - 399000), $gLap(2, $hSched - 399000, $hSched - 143000), $gLap(3, $hSched - 143000, $hSched + 131400),
	$gLap(4, $hSched + 131400, $hSched + 335200), $gLap(5, $hSched + 335200, $hSched + 492900)]]);
check($gRows($h1) === [] && ($tA->statusForPlan($a->find('strategy_plans', $h1))['held'] ?? null) === 5, 'start gate: with our official lap 1 not here yet, the laps are held, not filled');
$hOfficial($h1, $h1Car, '8801', 210865, $hSched + 326800);
$h1Rows = $gRows($h1);
check($gFlags($h1) === 'P,P,P,R,R' && $h1Rows[3]['lap_source'] === 'official' && (int) $h1Rows[3]['lap_ms'] === 210865 && $h1Rows[3]['telemetry_lap_id'] !== null
	&& (int) $h1Rows[4]['lap_ms'] === 157700, 'start gate: the three laps before lap 1 are pace rows; official lap 1 and the telemetry lap that pairs with it (8 s apart) are race lap 1; the next is lap 2');
check(($tA->statusForPlan($a->find('strategy_plans', $h1))['held'] ?? null) === 0, 'start gate: nothing held once lap 1 is in');
$tA->ingest(['event_device_id' => 'ed-HH1KEY', 'items' => [$gLap(6, $hSched + 492900, $hSched + 600000)]]);
check($gFlags($h1) === 'P,P,P,R,R,R', 'start gate: laps after lap 1 fill as they arrive');

// The race as it ran today, with fuel: a 37-minute grid lap and the formation lap are pace rows ahead of lap 1. They count for
// fuel (Dash used) and for the car's mileage (the run sheet's track session counts every row), not as race laps.
$fSched = $hNow - 900000;
[$fCar, $fPlan] = $hSetup('HHFKEY', '8816', $fSched, ['podium_fuel_used_channel' => 'calc_fuel_used_l']);
$tA->ingest(['event_device_id' => 'ed-HHFKEY', 'items' => [$gLap(1, $fSched - 2620000, $fSched - 400000, $gFuel([0, 3.0], 0)), $gLap(2, $fSched - 400000, $fSched - 150000, $gFuel([3.0, 4.2], 0)),
	$gLap(3, $fSched - 150000, $fSched + 100000, $gFuel([4.2, 6.7], 0)), $gLap(4, $fSched + 100000, $fSched + 200000, $gFuel([6.7, 9.2], 0))]]);
check($gRows($fPlan) === [], 'pre-start: held until official lap 1');
$hOfficial($fPlan, $fCar, '8816', 250000, $fSched + 100000 - 2000);
$fRows = $a->all('SELECT flag, lap_ms, dash_fuel_used_l, lap_source FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $fPlan]);
check($gFlags($fPlan) === 'P,P,R,R' && (int) $fRows[0]['lap_ms'] === 2220000 && $fRows[2]['lap_source'] === 'official',
	'pre-start: the 37-minute grid lap and the formation lap are pace rows; official lap 1 is race lap 1');
check(array_map(fn ($r) => (float) $r['dash_fuel_used_l'], $fRows) === [3.0, 4.2, 6.7, 9.2], 'pre-start: the pace rows carry Dash used, so the fuel they burned counts');
$fPlanRow = $a->find('strategy_plans', $fPlan);
check((int) $a->value('SELECT laps FROM track_sessions WHERE team_id = :team_id AND id = :id', ['id' => $fPlanRow['session_id']]) === 4, 'pre-start: the car\'s mileage counts the pace rows (track session laps 4)');
check((int) $a->value("SELECT COUNT(*) FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL AND flag <> 'P'", ['p' => $fPlan]) === 2, 'pre-start: green-lap counts leave the pace rows out');

// The crew's lap form: P rows keep P, and a lap the crew adds never takes a pace row's place.
$fP1 = $a->one('SELECT * FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p ORDER BY seq LIMIT 1', ['p' => $fPlan]);
check((int) $fP1['telemetry_flag'] === 1, 'pre-start: a pace row is marked as telemetry\'s flag');
$fSaved = Telemetry::keepFilled(['flag' => 'G'] + $fP1, $fP1, $editor, null, 'G');
check($fSaved['flag'] === 'P', 'pre-start: a save from a browser that last saw the row as G keeps P');
$fChanged = Telemetry::keepFilled(['flag' => 'G'] + $fP1, $fP1, $editor, null, 'P');
check($fChanged['flag'] === 'G' && (int) $fChanged['telemetry_flag'] === 0, 'pre-start: the crew changing a pace row they saw as P to G is their choice and stays');
$fAdded = ['id' => Uuid::v7(), 'seq' => 99, 'flag' => 'G', 'lap_ms' => 99000, 'dash_fuel_used_l' => null, 'entered_ms' => null, 'notes' => null, 'deleted_at' => null];
[$fWCar, $fW] = $gSetup('GGWKEY', ['race_start_at' => Telemetry::dt($gStart)]);
$tA->ingest(['event_device_id' => 'ed-GGWKEY', 'items' => [$gLap(1, $t0, $gStart - 5000)]]);
$fNone = [];
check(Telemetry::absorbTwin($a, $fW, $fAdded, $fNone)['seq'] === 99 && $fNone === [], 'pre-start: a lap the crew adds with only pace rows waiting is not absorbed into a pace row');

// A refuel on the grid (a top-off, or "Refuelled now" pressed there) is kept on the pace row but is not a stop.
[$gRCar, $gR] = $gSetup('GGRKEY', ['race_start_at' => Telemetry::dt($gStart)], ['podium_fuel_used_channel' => 'calc_fuel_used_l']);
$tA->ingest(['event_device_id' => 'ed-GGRKEY', 'items' => [$gLap(1, $t0, $gStart - 300000, $gFuel([0, 2.0], 0)), $gLap(2, $gStart - 300000, $gStart - 5000, $gFuel([2.0, 2.4, 0.0, 0.3], 1)),
	$gLap(3, $gStart, $gStart + 100000, $gFuel([0.3, 2.8], 1))]]);
$gRRows = $a->all('SELECT flag, is_pit, telemetry_pit, dash_fuel_used_l, telemetry_fuel_before_l, telemetry_fuel_after_l FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $gR]);
check($gFlags($gR) === 'P,P,R' && (int) $gRRows[1]['is_pit'] === 0 && (int) $gRRows[1]['telemetry_pit'] === 0 && (float) $gRRows[1]['telemetry_fuel_before_l'] === 2.4
	&& (float) $gRRows[1]['telemetry_fuel_after_l'] === 0.3 && (float) $gRRows[1]['dash_fuel_used_l'] === 2.4 && (float) $gRRows[2]['dash_fuel_used_l'] === 2.8,
	'pre-start: a refuel on a pace row keeps its readings and is not ticked as a stop; lap 1\'s Dash used counts from the fill');

// A race lap the crew typed before a pre-start lap arrived: the pace row goes in ahead of it.
[$gTCar, $gT] = $gSetup('GGTKEY', ['race_start_at' => Telemetry::dt($gStart)]);
$a->insert('strategy_laps', ['plan_id' => $gT, 'seq' => 1, 'flag' => 'G', 'lap_ms' => 101000]);
$tA->ingest(['event_device_id' => 'ed-GGTKEY', 'items' => [$gLap(1, $t0, $gStart - 5000)]]);
$gTRows = $gRows($gT);
check($gFlags($gT) === 'P,R' && $gTRows[0]['telemetry_lap_id'] !== null && (int) $gTRows[1]['lap_ms'] === 101000, 'pre-start: a typed race lap moves down behind the pace row');

// Drivers on pace rows: the first pace row has no row before it, so no driver; once the crew names the pace rows' driver, lap 1 takes it.
[$gDCar, $gD] = $gSetup('GGDKEY', ['race_start_at' => Telemetry::dt($gStart)]);
$tA->ingest(['event_device_id' => 'ed-GGDKEY', 'items' => [$gLap(1, $t0, $gStart - 100000), $gLap(2, $gStart - 100000, $gStart - 5000)]]);
$gDDrivers = fn () => array_column($a->all('SELECT driver_person_id FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $gD]), 'driver_person_id');
check($gFlags($gD) === 'P,P' && $gDDrivers() === [null, null], 'pre-start: pace rows with no driver before them take none');
$gDDriver = $a->insert('people', ['first_name' => 'Pace', 'is_crew' => 1]);
$gDFirst = $a->value('SELECT id FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND seq = 1', ['p' => $gD]);
$a->update('strategy_laps', $gDFirst, ['driver_person_id' => $gDDriver], false);
LapDriver::cascade($a, $gD, $gDFirst);
$tA->ingest(['event_device_id' => 'ed-GGDKEY', 'items' => [$gLap(3, $gStart, $gStart + 100000)]]);
check($gFlags($gD) === 'P,P,R' && $gDDrivers() === [$gDDriver, $gDDriver, $gDDriver], 'pre-start: the driver named on the pace rows carries to lap 1');

// Laps 1 to 3 under yellow all fill.
[$h2Car, $h2] = $hSetup('HH2KEY', '8802', $hNow - 900000);
$a->insert('timing_flags', ['race' => '8802', 'session_key' => 'rm:8802:1', 'flag' => 'Yellow', 'started_at' => Telemetry::dt($hNow - 1000000)], false);
$tA->ingest(['event_device_id' => 'ed-HH2KEY', 'items' => [$flagItem('track', 'fcy', 'yellow', $hNow - 1000000, 'Yellow'),
	$gLap(1, $hNow - 1300000, $hNow - 700000), $gLap(2, $hNow - 700000, $hNow - 600000), $gLap(3, $hNow - 600000, $hNow - 500000), $gLap(4, $hNow - 500000, $hNow - 400000)]]);
$hOfficial($h2, $h2Car, '8802', 100000, $hNow - 600000 - 4000);
check($gFlags($h2) === 'P,R,R,R', 'start gate: a start under yellow fills laps 1 to 3 as race laps 1 to 3; the formation lap before lap 1 is a pace row');

// Lap 1 never comes: after 20 minutes the scheduled start is used, and the held laps fill in order.
[$h3Car, $h3] = $hSetup('HH3KEY', '8803', $hNow - 600000);
$tA->ingest(['event_device_id' => 'ed-HH3KEY', 'items' => [$gLap(1, $hNow - 590000, $hNow - 490000)]]);
check($gRows($h3) === [], 'start gate: a lap inside the 20 minutes is held');
$a->update('strategy_plans', $h3, ['race_start_at' => Telemetry::dt($hNow - 1500000)]);   // time passes
$tA->ingest(['event_device_id' => 'ed-HH3KEY', 'items' => [$gLap(2, $hNow - 490000, $hNow - 390000)]]);
$h3Rows = $gRows($h3);
check(count($h3Rows) === 2 && (int) $h3Rows[0]['seq'] === 1 && (int) $h3Rows[1]['seq'] === 2, 'start gate: past the timeout the held lap is released before the next one, in order');
[$h6Car, $h6] = $hSetup('HH6KEY', '8806', $hNow - 1500000);
$tA->ingest(['event_device_id' => 'ed-HH6KEY', 'items' => [$gLap(1, $hNow - 1700000, $hNow - 1600000), $gLap(2, $hNow - 1600000, $hNow - 1400000)]]);
check($gFlags($h6) === 'P,R', 'start gate: past the timeout, a lap that ended before the scheduled start is a pace row');

// A held lap with a refuel still ticks the stop when released (through the bridge's official lap).
[$h4Car, $h4] = $hSetup('HH4KEY', '8804', $hNow - 600000, ['podium_fuel_used_channel' => 'calc_fuel_used_l']);
$tA->ingest(['event_device_id' => 'ed-HH4KEY', 'items' => [$gLap(1, $hNow - 900000, $hNow - 590000, $gFuel([0, 8.5], 0)), $gLap(2, $hNow - 590000, $hNow - 490000, $gFuel([8.5, 9.0, 0.0, 1.1], 1))]]);
check($gRows($h4) === [], 'start gate: a refuel lap is held too');
(new Bridge($a))->timing(['items' => [['kind' => 'official_lap', 'race' => '8804', 'session_key' => 'rm:8804:1', 'car' => '04', 'lap' => 1, 'lap_ms' => 100000, 'total_ms' => 100000, 'crossed_utc' => $hNow - 490000 - 2000]]]);
$h4Rows = $gRows($h4);
check($gFlags($h4) === 'P,R' && (int) $h4Rows[1]['is_pit'] === 1 && (float) $h4Rows[1]['telemetry_fuel_before_l'] === 9.0 && (float) $h4Rows[1]['telemetry_fuel_after_l'] === 1.1, 'start gate: released with the refuel stop ticked');

// Records that cover missed laps: the missed laps before the start are blank pace rows.
[$m1Car, $m1] = $gSetup('RA1KEY', ['race_start_at' => Telemetry::dt($gStart)]);
$tA->ingest(['event_device_id' => 'ed-RA1KEY', 'items' => [$gLap(1, $t0, $gStart - 50000),
	$lapItem(3, $gStart + 100200, ['start_utc' => $gStart - 50000, 'lap_time_s' => 100.0, 'laps_skipped' => 1]), $gLap(4, $gStart + 100200, $gStart + 200200)]]);
check($gFlags($m1) === 'P,P,R,R', 'start gate: a record covering the last pace lap and lap 1 (a missed crossing) fills race lap 1, not lap 2');
check((int) $a->value("SELECT COUNT(*) FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND telemetry_placeholder = 1 AND flag = 'P'", ['p' => $m1]) === 1, 'start gate: the missed pace lap is a blank pace row');
$mSched = $hNow - 900000;
[$m2Car, $m2] = $hSetup('HH7KEY', '8807', $mSched);
$a->update('strategy_plans', $m2, ['timing_fill' => 0]);
$tA->ingest(['event_device_id' => 'ed-HH7KEY', 'items' => [$gLap(1, $mSched - 2000000, $mSched + 100000),
	$lapItem(2, $mSched + 400000, ['start_utc' => $mSched + 100000, 'lap_time_s' => 200.0, 'laps_skipped' => 1]), $gLap(3, $mSched + 400000, $mSched + 500000)]]);
$hOfficial($m2, $m2Car, '8807', 200000, $mSched + 400000 - 3000);
check($gFlags($m2) === 'P,P,R,R' && (int) $gRows($m2)[2]['lap_ms'] === 200000, 'start gate: with a Race Monitor race, a record spanning a pace lap and lap 1 is race lap 1');

// Our own session's lap 1 only.
[$s1Car, $s1] = $hSetup('HH8KEY', '8808', $hNow - 900000);
$a->update('strategy_plans', $s1, ['timing_session' => 'rm:8808:2']);
$tA->ingest(['event_device_id' => 'ed-HH8KEY', 'items' => [$gLap(1, $hNow - 700000, $hNow - 500000)]]);
(new Timing($a))->record(null, $s1Car, '08', 'rm:8808:1', 'Qualifying', [['lap' => 1, 'lap_ms' => 200000, 'total_ms' => 200000, 'crossed_ms' => $hNow - 500000 - 1000]]);
check($gRows($s1) === [] && ($tA->statusForPlan($a->find('strategy_plans', $s1))['held'] ?? null) === 1, 'start gate: another session\'s lap 1 in the same race is not our start');
(new Timing($a))->record(null, $s1Car, '08', 'rm:8808:2', 'Race', [['lap' => 1, 'lap_ms' => 200000, 'total_ms' => 200000, 'crossed_ms' => $hNow - 500000 - 1000]]);
check(count($gRows($s1)) === 1, 'start gate: the sheet\'s own session\'s lap 1 is');
[$s2Car, $s2] = $hSetup('HH9KEY', '8809', $hNow - 900000);
$tA->ingest(['event_device_id' => 'ed-HH9KEY', 'items' => [$gLap(1, $hNow - 700000, $hNow - 500000)]]);
(new Timing($a))->record(null, $s2Car, '09', 'rm:8809:0', 'Warmup', [['lap' => 1, 'lap_ms' => 200000, 'total_ms' => 200000, 'crossed_ms' => $hNow - 900000 - 7200000 + 100000]]);
check($gRows($s2) === [], 'start gate: with no session linked, a lap 1 from long before the scheduled start (a warmup) is not the start');

// The timeout waits while Race Monitor is alive for the race.
[$t1Car, $t1] = $hSetup('HHAKEY', '8810', $hNow - 1500000);
$a->insert('timing_flags', ['race' => '8810', 'session_key' => 'rm:8810:1', 'flag' => 'Yellow', 'started_at' => Telemetry::dt($hNow - 60000)], false);
$tA->ingest(['event_device_id' => 'ed-HHAKEY', 'items' => [$gLap(1, $hNow - 300000, $hNow - 200000)]]);
check($gRows($t1) === [], 'start gate: 25 minutes past the schedule with Race Monitor still sending, the lap is still held');
$a->execute("UPDATE timing_flags SET started_at = :at WHERE team_id = :team_id AND race = '8810'", ['at' => Telemetry::dt($hNow - 1200000)]);
$tA->ingest(['event_device_id' => 'ed-HHAKEY', 'items' => [$gLap(2, $hNow - 200000, $hNow - 100000)]]);
check(count($gRows($t1)) === 2, 'start gate: once Race Monitor has been quiet 10 minutes the schedule is used and the held laps fill');
[$t2Car, $t2] = $hSetup('HHBKEY', '8811', $hNow - 1500000);
$a->update('strategy_plans', $t2, ['race_length_ms' => 1000000]);
$a->insert('timing_flags', ['race' => '8811', 'session_key' => 'rm:8811:1', 'flag' => 'Yellow', 'started_at' => Telemetry::dt($hNow - 60000)], false);
$tA->ingest(['event_device_id' => 'ed-HHBKEY', 'items' => [$gLap(1, $hNow - 300000, $hNow - 200000)]]);
check(count($gRows($t2)) === 1, 'start gate: past the end of the session nothing is held, however alive Race Monitor is');

// Held laps are released by any ingest and by the status poll.
[$u1Car, $u1] = $hSetup('HHCKEY', '8812', $hNow - 600000);
$tA->ingest(['event_device_id' => 'ed-HHCKEY', 'items' => [$gLap(1, $hNow - 590000, $hNow - 490000)]]);
$a->update('strategy_plans', $u1, ['race_start_at' => Telemetry::dt($hNow - 1500000)]);
$tA->ingest(['event_device_id' => 'ed-HHCKEY', 'items' => [['kind' => 'sample', 'utc' => $hNow - 1000, 'data' => ['Utc' => $hNow - 1000, 'speed' => 1.0]]]]);
check(count($gRows($u1)) === 1, 'start gate: a batch with only samples releases the held laps');
[$u2Car, $u2] = $hSetup('HHDKEY', '8813', $hNow - 600000);
$tA->ingest(['event_device_id' => 'ed-HHDKEY', 'items' => [$gLap(1, $hNow - 590000, $hNow - 490000)]]);
$a->update('strategy_plans', $u2, ['race_start_at' => Telemetry::dt($hNow - 1500000)]);
$tA->statusForPlan($a->find('strategy_plans', $u2));
check($gRows($u2) === [], 'start gate: the status poll only reads, it releases nothing');
$tA->ingest(['event_device_id' => 'ed-HHDKEY', 'items' => [['kind' => 'sample', 'utc' => $hNow - 1000, 'data' => ['Speed' => 1.0]]]]);
check(count($gRows($u2)) === 1, 'start gate: the next sample batch releases them');

// Lap 1 is in but nobody released yet, and a later lap arrives: the earlier laps go first, in order.
[$o1Car, $o1] = $hSetup('HHEKEY', '8814', $hNow - 900000);
$oSched = $hNow - 900000;
$tA->ingest(['event_device_id' => 'ed-HHEKEY', 'items' => [$gLap(1, $oSched + 100000, $oSched + 300000), $gLap(2, $oSched + 300000, $oSched + 400000)]]);
$a->insert('timing_laps', ['asset_id' => $o1Car, 'session_key' => 'rm:8814:1', 'car_number' => '14', 'lap_no' => 1, 'lap_ms' => 200000, 'crossed_at' => Telemetry::dt($oSched + 300000 - 1000)], false);
$tA->ingest(['event_device_id' => 'ed-HHEKEY', 'items' => [$gLap(3, $oSched + 400000, $oSched + 500000)]]);
check(array_map('intval', array_column($gRows($o1), 'lap_ms')) === [200000, 100000, 100000], 'start gate: a lap arriving while earlier ones are still held is placed after them');

// Reviewer scenarios: warmup lap 1, record paired with lap 1 carrying laps_skipped, long delay, bridge lag.
$rRows = fn ($p) => array_map(fn ($r) => [(int) $r['seq'], (int) $r['lap_ms'], $r['lap_source']], $gRows($p));
$rOff = fn (string $planId, string $carId, string $race, string $sess, array $laps) => (new Timing($a))->record($a->find('strategy_plans', $planId), $carId, substr($race, -2), 'rm:' . $race . ':' . $sess, 'S', $laps);
// N1: our car's lap 1 in a warmup session of the same race 2 h before the scheduled start.
$rSched = $hNow - 600000;
[$n1Car, $n1] = $hSetup('NN1KEY', '8911', $rSched);
$rOff($n1, $n1Car, '8911', '0', [['lap' => 1, 'lap_ms' => 100000, 'total_ms' => 100000, 'crossed_ms' => $rSched - 7200000]]);
$tA->ingest(['event_device_id' => 'ed-NN1KEY', 'items' => [$gLap(1, $hNow - 590000, $hNow - 490000)]]);
check(array_filter($rRows($n1), fn ($r) => $r[2] === 'telemetry') === [], 'start gate: N1: pace lap held while race lap 1 has not arrived (warmup lap 1 within 3h)');
// N2: the bridge missed the last pace crossing; the record ending at lap 1's crossing has laps_skipped 1.
[$n2Car, $n2] = $hSetup('NN2KEY', '8912', $rSched);
$tA->ingest(['event_device_id' => 'ed-NN2KEY', 'items' => [
	$gLap(1, $rSched - 300000, $rSched - 200000),
	$lapItem(3, $rSched + 100000, ['start_utc' => $rSched - 200000, 'lap_time_s' => 100.0, 'laps_skipped' => 1]),
	$gLap(4, $rSched + 100000, $rSched + 200000)]]);
$rOff($n2, $n2Car, '8912', '1', [['lap' => 1, 'lap_ms' => 101000, 'total_ms' => 101000, 'crossed_ms' => $rSched + 100000],
	['lap' => 2, 'lap_ms' => 100000, 'total_ms' => 201000, 'crossed_ms' => $rSched + 200000]]);
check($gFlags($n2) === 'P,P,R,R' && $rRows($n2)[2][2] === 'official', 'start gate: N2: official lap 1 is race lap 1 when its telemetry lap has laps_skipped from before the start');
// N3: start delayed 25 min, lap 1 not in yet; a pace lap ending after the scheduled start.
[$n3Car, $n3] = $hSetup('NN3KEY', '8913', $hNow - 1500000);
$a->insert('timing_flags', ['race' => '8913', 'session_key' => 'rm:8913:1', 'flag' => 'Yellow', 'started_at' => Telemetry::dt($hNow - 60000)], false);
$tA->ingest(['event_device_id' => 'ed-NN3KEY', 'items' => [$gLap(1, $hNow - 300000, $hNow - 200000)]]);
$tA->ingest(['event_device_id' => 'ed-NN3KEY', 'items' => [$gLap(2, $hNow - 200000, $hNow - 100000)]]);
$rOff($n3, $n3Car, '8913', '1', [['lap' => 1, 'lap_ms' => 100000, 'total_ms' => 100000, 'crossed_ms' => $hNow - 100000]]);
check($gFlags($n3) === 'P,R', 'start gate: N3: delayed start past 20 min: the pace lap is a pace row');
// N4: bridge lag: telemetry laps 0..3 held, then official laps 1..3 in one batch.
[$n4Car, $n4] = $hSetup('NN4KEY', '8914', $rSched);
$tA->ingest(['event_device_id' => 'ed-NN4KEY', 'items' => [$gLap(1, $rSched - 100000, $rSched), $gLap(2, $rSched, $rSched + 100000), $gLap(3, $rSched + 100000, $rSched + 200000), $gLap(4, $rSched + 200000, $rSched + 300000)]]);
$rOff($n4, $n4Car, '8914', '1', [['lap' => 1, 'lap_ms' => 100000, 'total_ms' => 1, 'crossed_ms' => $rSched + 100000], ['lap' => 2, 'lap_ms' => 100000, 'total_ms' => 2, 'crossed_ms' => $rSched + 200000], ['lap' => 3, 'lap_ms' => 100000, 'total_ms' => 3, 'crossed_ms' => $rSched + 300000]]);
check($gFlags($n4) === 'P,R,R,R', 'start gate: bridge lag, held laps then official laps in one batch: a pace row and three laps, none doubled');

// A long yellow start under one flag: no new flag rows, but the bridge says Race Monitor's last line was seconds ago.
[$n5Car, $n5] = $hSetup('NN5KEY', '8915', $hNow - 1500000);
$a->insert('timing_flags', ['race' => '8915', 'session_key' => 'rm:8915:1', 'flag' => 'Yellow', 'started_at' => Telemetry::dt($hNow - 1400000)], false);
(new Bridge($a))->report(['bridge_id' => 'bg-n5', 'cars' => [], 'race_monitor' => [['race' => '8915', 'state' => 'live', 'last_line_utc' => $hNow - 20000]]]);
$tA->ingest(['event_device_id' => 'ed-NN5KEY', 'items' => [$gLap(1, $hNow - 300000, $hNow - 200000)]]);
check($gRows($n5) === [] && $tA->statusForPlan($a->find('strategy_plans', $n5))['held'] === 1, 'start gate: a delayed start under one flag, Race Monitor alive only by the bridge\'s last line, still holds');
(new Bridge($a))->report(['bridge_id' => 'bg-n5', 'cars' => [], 'race_monitor' => [['race' => '8915', 'state' => 'live', 'last_line_utc' => $hNow - 900000]]]);
$tA->ingest(['event_device_id' => 'ed-NN5KEY', 'items' => [$gLap(2, $hNow - 200000, $hNow - 100000)]]);
check(count($gRows($n5)) === 2, 'start gate: once that last line is 15 minutes old the held laps fill by the schedule');

// X1: a warmup that ended 25 minutes before the start, noted as the session the sheet saw.
[$x1Car, $x1] = $hSetup('XX1KEY', '8921', $rSched);
(new Timing($a))->record(null, $x1Car, '21', 'rm:8921:0', 'Warmup', [['lap' => 1, 'lap_ms' => 100000, 'total_ms' => 100000, 'crossed_ms' => $rSched - 3600000]]);
Timing::noteSession($a, $a->find('strategy_plans', $x1), 'rm:8921:0', 'GTO', intdiv($rSched - 1500000, 1000));
$tA->ingest(['event_device_id' => 'ed-XX1KEY', 'items' => [$gLap(1, $hNow - 590000, $hNow - 490000)]]);
check($rRows($x1) === [], 'start gate: a warmup\'s lap 1 is not the start even through the session the sheet saw');

// X2: Race Monitor is alive but never scores our car; the leader has 2 laps.
[$x2Car, $x2] = $hSetup('XX2KEY', '8922', $hNow - 7200000);
$a->update('strategy_plans', $x2, ['race_length_ms' => 8 * 3600000]);
$a->update('event_entries', $a->value('SELECT entry_id FROM strategy_plans WHERE id = :id AND team_id = :team_id', ['id' => $x2]), ['race_number' => '979']);
$a->insert('timing_flags', ['race' => '8922', 'session_key' => 'rm:8922:1', 'flag' => 'Green', 'started_at' => Telemetry::dt($hNow - 60000)], false);
(new Bridge($a))->report(['bridge_id' => 'bg-x2', 'cars' => [], 'race_monitor' => [['race' => '8922', 'session' => '1', 'state' => 'live', 'last_line_utc' => $hNow - 5000, 'leader_laps' => 1]]]);
$tA->ingest(['event_device_id' => 'ed-XX2KEY', 'items' => [$gLap(60, $hNow - 300000, $hNow - 200000)]]);
check($gRows($x2) === [], 'start gate: with the leader on lap 1 and no lap of ours, laps are held');
(new Bridge($a))->report(['bridge_id' => 'bg-x2', 'cars' => [], 'race_monitor' => [['race' => '8922', 'session' => '1', 'state' => 'live', 'last_line_utc' => $hNow - 5000, 'leader_laps' => 60]]]);
$tA->ingest(['event_device_id' => 'ed-XX2KEY', 'items' => [$gLap(61, $hNow - 200000, $hNow - 100000)]]);
check(count($gRows($x2)) === 2, 'start gate: once the leader has 2 laps and no lap of ours exists, the held laps fill by the schedule');
check($tA->statusForPlan($a->find('strategy_plans', $x2))['no_official_lap'] === '979', 'start gate: the status names the car with no official lap');
// Nothing held: a poll or a sample batch takes no plan lock.

// Cost: once the start is decided and the pace rows are in, a sample batch costs about what it does with no hold.
$qCount = fn () => (int) db()->pdo()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
$x3s = $hNow - 900000;
[$x3Car, $x3] = $hSetup('XX3KEY', '8923', $x3s);
$tA->ingest(['event_device_id' => 'ed-XX3KEY', 'items' => [$gLap(1, $x3s - 400000, $x3s - 300000), $gLap(2, $x3s - 300000, $x3s - 200000), $gLap(3, $x3s - 200000, $x3s - 100000), $gLap(4, $x3s - 100000, $x3s), $gLap(5, $x3s, $x3s + 100000)]]);
$rOff($x3, $x3Car, '8923', '1', [['lap' => 1, 'lap_ms' => 100000, 'total_ms' => 1, 'crossed_ms' => $x3s + 100000]]);
$sampleBatch = ['event_device_id' => 'ed-XX3KEY', 'items' => [['kind' => 'sample', 'utc' => $hNow, 'data' => ['Speed' => 100]]]];
$tA->ingest($sampleBatch);
$c0 = $qCount();
$tA->ingest($sampleBatch);
$held = $qCount() - $c0 - 1;
[$x4Car, $x4] = $gSetup('XX4KEY');
$tA->ingest(['event_device_id' => 'ed-XX4KEY', 'items' => [['kind' => 'sample', 'utc' => $hNow, 'data' => ['Speed' => 100]]]]);
$c1 = $qCount();
$tA->ingest(['event_device_id' => 'ed-XX4KEY', 'items' => [['kind' => 'sample', 'utc' => $hNow + 1000, 'data' => ['Speed' => 100]]]]);
$base = $qCount() - $c1 - 1;
check($held <= $base + 6, "start gate: a sample batch after the start is decided costs about the no-hold baseline ({$held} vs {$base} queries)");
$x3Locks = array_column($a->all('SELECT seq FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p ORDER BY seq', ['p' => $x3]), 'seq');
check($gFlags($x3) === 'P,P,P,P,R', 'start gate: four pace rows, then lap 1');
// ── Live: standings, the public JSON and its links ──────────────────────────

use RaceWorks\Controllers\LiveController;
use RaceWorks\Core\Request;
use RaceWorks\Live;
use RaceWorks\TrackOutline;

Live::$cacheDir = sys_get_temp_dir() . '/rw-live-' . getmypid();
$lvNow = (int) floor(microtime(true) * 1000);
$lvToday = gmdate('Y-m-d', intdiv($lvNow, 1000));
$lvTrack = $a->insert('tracks', ['name' => 'Circuit of the Test', 'short_name' => 'COTT', 'timezone' => 'UTC']);
$lvCar = $a->insert('assets', ['kind' => 'car', 'nickname' => 'Live car', 'base_km' => 0, 'podium_device' => 'LIVEKEY', 'default_number' => '979',
	'live_youtube_url' => 'https://www.youtube.com/live/8aOSqT4Tcws']);
$lvEvent = $a->insert('events', ['name' => 'Live race', 'start_date' => $lvToday, 'end_date' => $lvToday, 'race_monitor_race' => '7777', 'track_id' => $lvTrack]);
$lvEntry = $a->insert('event_entries', ['event_id' => $lvEvent, 'asset_id' => $lvCar, 'race_number' => '979']);
$lvKey = 'rm:7777:3';
$lvStanding = fn (array $over = [], int $at = 0) => $over + ['kind' => 'standing', 'race' => '7777', 'session_key' => $lvKey, 'session_name' => 'Saturday - 8 hour Race', 'car' => '979',
	'class' => 'GTO', 'position' => 12, 'position_of' => 78, 'class_position' => 3, 'class_of' => 14, 'laps' => 12,
	'ahead' => ['car' => '91', 'ms' => 2300], 'behind' => ['car' => '77', 'ms' => 1500], 'time_left_s' => 28430, 'laps_to_go' => null, 'at_utc' => $at ?: $lvNow - 2000];

// Standings: stored per car and session, the newest kept.
$r = (new Bridge($a))->timing(['items' => [$lvStanding(), $lvStanding(['car' => '000']), $lvStanding(['race' => '1'])]]);
check($r['ignored'] === 2 && (int) $a->value('SELECT COUNT(*) FROM timing_standings WHERE team_id = :team_id') === 1, 'standing: kept for our car; an unknown car or race is ignored');
(new Bridge($a))->timing(['items' => [$lvStanding(['position' => 11, 'laps' => 13], $lvNow - 1000)]]);
$lvRow = $a->one('SELECT * FROM timing_standings WHERE team_id = :team_id AND asset_id = :a', ['a' => $lvCar]);
check((int) $a->value('SELECT COUNT(*) FROM timing_standings WHERE team_id = :team_id') === 1 && (int) $lvRow['position_overall'] === 11 && (int) $lvRow['laps'] === 13 && $lvRow['ahead_car'] === '91' && (int) $lvRow['behind_ms'] === 1500, 'standing: the latest per car and session replaces the one before');
(new Bridge($a))->timing(['items' => [$lvStanding(['position' => 40, 'laps' => 2], $lvNow - 30000)]]);
check((int) $a->value('SELECT position_overall FROM timing_standings WHERE team_id = :team_id') === 11, 'standing: one that arrives late, older than the kept one, is dropped');
(new Bridge($a))->timing(['items' => [$lvStanding(['session_key' => 'rm:7777:4'], $lvNow - 1500), $lvStanding(['position' => 'x', 'ahead' => null, 'laps_to_go' => 9999999], $lvNow - 500)]]);
check((int) $a->value('SELECT COUNT(*) FROM timing_standings WHERE team_id = :team_id') === 2 && $a->value("SELECT ahead_car FROM timing_standings WHERE team_id = :team_id AND session_key = 'rm:7777:3'") === null, 'standing: one row per timing session; junk fields and a missing neighbour are stored as null');
check((int) $b->value('SELECT COUNT(*) FROM timing_standings WHERE team_id = :team_id') === 0, 'standing: another team has none');
(new Bridge($a))->timing(['items' => [$lvStanding(['position' => 11, 'laps' => 13, 'ahead' => ['car' => '91', 'ms' => 2300], 'laps_to_go' => null], $lvNow - 400)]]);

// Official laps, class best, flags and the driver, as RaceWorks already stores them.
$lvLap = fn (int $n, int $ms) => ['kind' => 'official_lap', 'race' => '7777', 'session_key' => $lvKey, 'session_name' => 'Saturday - 8 hour Race', 'car' => '979',
	'lap' => $n, 'lap_ms' => $ms, 'total_ms' => $n * 140000, 'crossed_utc' => $lvNow - 600000 + $n * 1000];
(new Bridge($a))->timing(['items' => [$lvLap(11, 146203), $lvLap(12, 141003), $lvLap(13, 150100),
	['kind' => 'class_best', 'race' => '7777', 'session_key' => $lvKey, 'class' => 'GTO', 'ms' => 139800, 'car' => '12', 'name' => 'Someone', 'for_car' => '979'],
	['kind' => 'official_flag', 'race' => '7777', 'session_key' => $lvKey, 'flag' => 'Yellow', 'start_utc' => $lvNow - 100000],
	['kind' => 'official_flag', 'race' => '7777', 'session_key' => $lvKey, 'flag' => 'Green', 'start_utc' => $lvNow - 50000]]]);
$lvPerson = $a->insert('people', ['first_name' => 'Preston', 'last_name' => 'Brown', 'is_crew' => 1]);
$lvPlan = $a->insert('strategy_plans', ['event_id' => $lvEvent, 'entry_id' => $lvEntry, 'name' => 'Live sheet', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000]);
$a->insert('strategy_laps', ['plan_id' => $lvPlan, 'seq' => 1, 'driver_person_id' => $lvPerson, 'lap_ms' => 140000, 'fuel_in_car_l' => 61.5, 'notes' => 'SECRETNOTE']);

// Telemetry: channels, a fuel channel that must never show, flags, and one clean lap's GPS for the outline.
$lvChannels = [['name' => 'Latitude', 'units' => 'deg'], ['name' => 'Longitude', 'units' => 'deg'], ['name' => 'Speed', 'units' => 'mph'], ['name' => 'RPM', 'units' => ''],
	['name' => 'dash_fuel_l', 'units' => 'L'], ['name' => 'OilTemp', 'units' => 'C'], ['name' => 'PredTime', 'units' => 'min'], ['name' => 'LapDelta', 'units' => 's']];
$lvPoint = fn (int $i, int $n) => [30.1319 + 0.004 * sin(2 * M_PI * $i / $n), -97.6398 + 0.006 * cos(2 * M_PI * $i / $n)];
$lvSample = function (int $atMs, int $i, int $n) use ($lvPoint) {
	[$la, $lo] = $lvPoint($i, $n);
	return ['kind' => 'sample', 'utc' => $atMs, 'data' => ['Utc' => $atMs, 'Latitude' => $la, 'Longitude' => $lo, 'Speed' => 112.44, 'RPM' => 7450.4, 'dash_fuel_l' => 61.5, 'OilTemp' => 99, 'PredTime' => 2.4625, 'LapDelta' => -0.07]];
};
$lvItems = [['kind' => 'session', 'event_device_id' => 'lv-ed', 'device' => ['id' => 'lv-dev', 'name' => 'Live GT4', 'streamingKey' => 'LIVEKEY'], 'channels' => $lvChannels]];
$lvLapMs = 120000;
$lvStart = $lvNow - 20 * 60000;
for ($lap = 1; $lap <= 3; $lap++) {   // three whole laps of 120 one-second fixes, an hour into the day
	$s0 = $lvStart + ($lap - 1) * $lvLapMs;
	for ($i = 0; $i < 120; $i++) {
		$lvItems[] = $lvSample($s0 + $i * 1000, $i, 120);
	}
	$lvItems[] = ['kind' => 'lap', 'lap' => $lap, 'lap_time_s' => $lap === 2 ? 118.2 : 120.0, 'start_utc' => $s0, 'end_utc' => $s0 + $lvLapMs - 1, 'partial' => $lap === 1, 'laps_skipped' => 0];
}
$lvItems[] = $lvSample($lvNow - 3000, 7, 120);
$lvItems[] = ['kind' => 'flag', 'scope' => 'track', 'state' => 'code35', 'label' => 'Code 35', 'level' => 'purple', 'code' => 35, 'start_utc' => $lvNow - 60000];
$lvItems[] = ['kind' => 'flag', 'scope' => 'local', 'state' => 'yellow', 'label' => 'Yellow', 'level' => 'yellow', 'code' => 1, 'start_utc' => $lvNow - 30000];
(new Telemetry($a))->ingest(['event_device_id' => 'lv-ed', 'items' => $lvItems]);

// Links: off until made; a token and the car's number as the friendly name.
check(Live::resolve(db(), 'anything') === null && $a->value('SELECT live_token FROM assets WHERE team_id = :team_id AND id = :id', ['id' => $lvCar]) === null, 'live: a car has no public link until one is made');
Live::enable($a, $lvCar);
$lvCarRow = $a->find('assets', $lvCar);
$lvToken = $lvCarRow['live_token'];
check(Live::isToken($lvToken) && $lvCarRow['live_slug'] === '979', 'live: turning it on makes a 32-character token and claims the car\'s number as its name');
check(Live::resolve(db(), $lvToken)['id'] === $lvCar && Live::resolve(db(), '979')['id'] === $lvCar && Live::resolve(db(), $lvToken, true)['id'] === $lvCar && Live::resolve(db(), '979', true) === null, 'live: the token or the name finds the car; the overlay takes the token only');
Live::enable($a, $lvCar);
check($a->value('SELECT live_token FROM assets WHERE team_id = :team_id AND id = :id', ['id' => $lvCar]) === $lvToken, 'live: turning it on again keeps the token');
$lvCarB = $b->insert('assets', ['kind' => 'car', 'nickname' => 'B 979', 'base_km' => 0, 'default_number' => '979']);
Live::enable($b, $lvCarB);
$lvB = $b->find('assets', $lvCarB);
check($lvB['live_slug'] === null && Live::isToken($lvB['live_token']) && Live::resolve(db(), '979')['id'] === $lvCar, 'live: a number another team already uses is not claimed, and it still names the first car');
check(Live::slugTaken('979', $lvCarB) && !Live::slugTaken('979', $lvCar) && Live::cleanSlug(str_repeat('a', 32)) === null && Live::cleanSlug('Bad Name') === null && Live::cleanSlug(' 979 ') === '979', 'live: names are unique across teams and can\'t look like a token');
check(Live::resolve(db(), str_repeat('0', 32)) === null && Live::resolve(db(), 'nope') === null && Live::resolve(db(), "979'; --") === null, 'live: unknown links find nothing');

// The JSON.
$lvCarRow = $a->find('assets', $lvCar) + ['team_name' => 'Team A'];
$lvJson = Live::json($lvCarRow, $lvNow);
$lv = json_decode($lvJson, true);
check($lv['v'] === 1 && $lv['updated_utc'] === $lvNow && $lv['car'] === ['number' => '979', 'name' => 'Team A', 'class' => 'GTO'], 'live JSON: version, time and the car');
check($lv['driver'] === 'Preston Brown', 'live JSON: the driver is whoever the run sheet\'s latest lap names');
check($lv['session'] === ['name' => 'Saturday - 8 hour Race', 'kind' => 'race', 'time_left_s' => 28430, 'laps_to_go' => null], 'live JSON: the session');
check($lv['position'] === ['overall' => 11, 'overall_of' => 78, 'class' => 3, 'class_of' => 14], 'live JSON: positions and counts, overall and in class');
check($lv['lap'] === ['number' => 13, 'last_ms' => 150100, 'best_ms' => 141003, 'class_best_ms' => 139800, 'class_best_car' => '12', 'predicted_ms' => null, 'delta_ms' => null, 'pred_utc' => null], 'live JSON: laps, official last and best and the class best; no predicted lap while Code 35 and a yellow are out');
check($lv['gap'] === ['ahead' => ['car' => '91', 'ms' => 2300], 'behind' => ['car' => '77', 'ms' => 1500]], 'live JSON: gaps in class');
check($lv['flag'] === ['official' => 'Green', 'local' => 'Yellow', 'code35' => true], 'live JSON: the latest official flag, and the FT200\'s local flag and Code 35');
check($lv['telemetry']['speed_mph'] === 112.4 && $lv['telemetry']['rpm'] === 7450 && $lv['telemetry']['utc'] === $lvNow - 3000, 'live JSON: speed, RPM and when');
check(abs($lv['map']['car']['lat'] - $lvPoint(7, 120)[0]) < 1e-5 && $lv['map']['car']['utc'] === $lvNow - 3000 && $lv['map']['track'] === 'cott', 'live JSON: the car\'s latest GPS fix and the track');
check(is_array($lv['map']['outline']) && count($lv['map']['outline']) >= 40 && count($lv['map']['outline']) <= 400, 'live JSON: the track outline from a clean lap, at most 400 points');
check($lv['video'] === ['youtube_url' => 'https://www.youtube.com/live/8aOSqT4Tcws', 'embed_url' => 'https://www.youtube.com/embed/8aOSqT4Tcws?autoplay=1&mute=1'], 'live JSON: the stream');

// Nothing else gets out: no fuel, pit or strategy, no other channel, no notes.
$lvAllKeys = function (array $a) use (&$lvAllKeys): array {
	$k = [];
	foreach ($a as $key => $v) {
		$k[] = (string) $key;
		if (is_array($v) && !array_is_list($v)) {
			$k = array_merge($k, $lvAllKeys($v));
		}
	}
	return $k;
};
check(array_keys($lv) === ['v', 'updated_utc', 'car', 'driver', 'session', 'flag', 'position', 'lap', 'gap', 'map', 'telemetry', 'video'], 'live JSON: exactly the contract\'s top-level fields');
check(array_keys($lv['telemetry']) === ['speed_mph', 'rpm', 'utc'], 'live JSON: telemetry is speed and RPM only');
$lvLeaky = array_filter($lvAllKeys($lv), fn ($k) => preg_match('/fuel|pit|strateg|stint|tire|tank|oil|temp|note|window/i', $k));
check($lvLeaky === [], 'live JSON: no field is named for fuel, pit, strategy, tires or another channel');
check(!preg_match('/dash_fuel|61\.5|OilTemp|SECRETNOTE|LIVEKEY|rwt_|podium/i', $lvJson), 'live JSON: no fuel level, other channel value, note or Podium device appears');
check(!str_contains($lvJson, $lvToken) && !str_contains($lvJson, $teamA), 'live JSON: neither the token nor the team\'s id is in it');

check(Live::underCaution('Green', null, false) === false && Live::underCaution('Yellow', null, false) && Live::underCaution('Full Course Yellow', null, false) && Live::underCaution('CAUTION', null, false)
	&& Live::underCaution('Red', null, false) && Live::underCaution('Purple', null, false) && Live::underCaution('Green', null, true) && Live::underCaution('Green', 'Yellow', false) && !Live::underCaution(null, null, false) && !Live::underCaution('Finish', null, false), 'predicted lap: cautions are found by name, case-insensitively, and by Code 35');
// The previous lap: official first, else the logger's latest whole lap; predicted lap and delta are null when 0 or absent.
$a->execute('DELETE FROM telemetry_flags WHERE team_id = :team_id');
$lvClear = Live::payload($a, $lvCarRow, $lvNow);
check($lvClear['flag'] === ['official' => 'Green', 'local' => null, 'code35' => false] && $lvClear['lap']['predicted_ms'] === 147750 && $lvClear['lap']['delta_ms'] === -70 && $lvClear['lap']['pred_utc'] === $lvNow - 3000, 'live JSON: under green the logger\'s predicted lap and delta are given');
$a->execute('UPDATE timing_laps SET lap_ms = lap_ms + 1 WHERE team_id = :team_id AND asset_id = :a', ['a' => $lvCar]);
check(Live::payload($a, $lvCarRow, $lvNow)['lap']['last_ms'] === 150101, 'live JSON: the previous lap is official timing\'s when it has one');
$a->execute('DELETE FROM timing_laps WHERE team_id = :team_id AND asset_id = :a', ['a' => $lvCar]);
check(Live::payload($a, $lvCarRow, $lvNow)['lap']['last_ms'] === 120000, 'live JSON: without an official lap the previous lap is the logger\'s latest whole one');
$a->execute("UPDATE telemetry_samples SET data_json = REPLACE(REPLACE(data_json, '\"PredTime\":2.4625', '\"PredTime\":0'), '\"LapDelta\":-0.07', '\"LapDelta\":0') WHERE team_id = :team_id");
$lvZero = Live::payload($a, $lvCarRow, $lvNow)['lap'];
check($lvZero['predicted_ms'] === null && $lvZero['delta_ms'] === null && $lvZero['pred_utc'] === null, 'live JSON: a predicted lap or delta of 0 is null');
check(!str_contains(json_encode(Live::payload($a, $lvCarRow, $lvNow)), 'PredTime') && !str_contains($lvJson, 'LapDelta'), 'live JSON: the logger\'s channel names are not in it');

// The overlay look and layout, per car.
check(Live::look($lvCarRow) === 'c' && Live::look(['live_look' => 'b']) === 'b' && Live::look(['live_look' => 'x']) === 'c', 'overlay: the look is C unless the car says B');
check(Live::cleanLayout('c', '') === [null, null] && Live::cleanLayout('c', '{}') === [null, null], 'overlay layout: blank is the look\'s defaults');
check(Live::cleanLayout('c', '{"hud": {"pos": "bl", "scale": 0.8, "x": -10}}') === ['{"hud":{"pos":"bl","scale":0.8,"x":-10}}', null], 'overlay layout: a valid placement is kept');
foreach (['not json', '[1]', '{"tower": {"pos": "tl"}}', '{"hud": {"pos": "middle"}}', '{"hud": {"scale": 5}}', '{"hud": {"x": "10"}}', '{"hud": {"colour": "red"}}', '{"hud": 1}', '{"hud": {"x": 99999}}'] as $bad) {
	check(Live::cleanLayout('c', $bad)[1] !== null, 'overlay layout: refused: ' . $bad);
}
check(Live::cleanLayout('b', '{"tower": {"pos": "br", "y": -20}, "map": {"scale": 1.5}}')[1] === null && Live::cleanLayout('b', '{"hud": {}}')[1] !== null, 'overlay layout: each look takes its own blocks');
$lvForm = function (array $in) use (&$lvErr) {
	return RaceWorks\Resources::get('assets')['prepare']($in + ['kind' => 'car', 'nickname' => 'x', 'live_slug' => null, 'live_youtube_url' => null, 'podium_device' => null], null, null, $lvErr);
};
$lvErr = [];
$lvSaved = $lvForm(['live_look' => 'b', 'live_layout' => '{"map": {"pos": "tl"}}']);
check($lvErr === [] && $lvSaved['live_layout'] === '{"map":{"pos":"tl"}}', 'overlay settings: a good layout saves in its cleaned form');
$lvErr = [];
$lvForm(['live_look' => 'c', 'live_layout' => '{"map": {"pos": "tl"}}']);
check(isset($lvErr['live_layout']), 'overlay settings: a layout for blocks the look lacks is an error on the form');

// Stale data is left out.
$lvOld = json_decode(Live::json($lvCarRow, $lvNow + 40000), true);
check($lvOld['telemetry'] === null && $lvOld['map']['car'] === null && $lvOld['position']['overall'] === 11, 'live JSON: a telemetry sample over 30 s old is left out, the standing stays');
$lvLater = json_decode(Live::json($lvCarRow, $lvNow + 4 * 3_600_000), true);
check($lvLater['position']['overall'] === null && $lvLater['lap']['last_ms'] === null && $lvLater['driver'] === null && $lvLater['flag']['official'] === null, 'live JSON: four hours on, the finished session\'s standing, laps, flag and driver are gone');
$lvNobody = json_decode(Live::json($lvB + ['team_name' => 'Team B'], $lvNow), true);
check($lvNobody['position']['overall'] === null && $lvNobody['driver'] === null && $lvNobody['telemetry'] === null && $lvNobody['map']['outline'] === null && $lvNobody['video']['youtube_url'] === null, 'live JSON: a car with no data gives nulls, and shows nothing of another team\'s car');

// Caching: one build a second however many ask.
$lvPrimed = Live::json($lvCarRow, $lvNow);
$a->execute("UPDATE timing_standings SET position_overall = 5 WHERE team_id = :team_id AND session_key = 'rm:7777:3'");
check(Live::json($lvCarRow, $lvNow + 100) === $lvPrimed && json_decode(Live::json($lvCarRow, $lvNow + 900), true)['position']['overall'] === 11, 'live JSON cache: within a second the same answer is served without rebuilding');
$lvFile = Live::$cacheDir . '/live-' . $lvCar . '.json';
check(json_decode(Live::json($lvCarRow, $lvNow + 1100), true)['position']['overall'] === 5, 'live JSON cache: a second later it is rebuilt');
$lvCache = (new LiveController())->json(new Request('GET', '/api/live/979.json'), '979');
check($lvCache->status === 200 && ($lvCache->headers['Cache-Control'] ?? '') === 'public, max-age=1' && str_contains($lvCache->headers['Content-Type'], 'application/json') && ($lvCache->headers['Access-Control-Allow-Origin'] ?? '') === '*', 'live JSON: served with a one-second cache header');
check(json_decode($lvCache->body, true)['v'] === 1 && json_decode((new LiveController())->json(new Request('GET', '/x'), $lvToken)->body, true)['car']['number'] === '979', 'live JSON: reachable by name and by token');

// The outline is kept per track: built once, then read.
check(count(json_decode((string) $a->value('SELECT outline_json FROM track_outlines WHERE team_id = :team_id AND track_id = :t', ['t' => $lvTrack]), true)) === count($lv['map']['outline']), 'outline: kept per track');
$a->execute('DELETE FROM telemetry_laps WHERE team_id = :team_id');
check(TrackOutline::forTrack($a, $lvTrack, $lvNow)[0] === $lv['map']['outline'][0], 'outline: once built it needs no lap');
$lvTrack2 = $a->insert('tracks', ['name' => 'No laps here', 'timezone' => 'UTC']);
check(TrackOutline::forTrack($a, $lvTrack2, $lvNow) === null && $a->value('SELECT outline_json FROM track_outlines WHERE team_id = :team_id AND track_id = :t', ['t' => $lvTrack2]) === null, 'outline: no clean lap gives null, and the try is recorded');
$lvBig = [];
for ($i = 0; $i < 2000; $i++) {
	$lvBig[] = [30 + 0.01 * sin($i / 40), -97 + 0.01 * cos($i / 40)];
}
$lvSimple = TrackOutline::simplify($lvBig, 400);
check(count($lvSimple) <= 400 && count($lvSimple) > 50 && $lvSimple[0] === [round($lvBig[0][0], 5), round($lvBig[0][1], 5)] && count(TrackOutline::simplify(array_slice($lvBig, 0, 100), 400)) === 100, 'outline: simplified to at most 400 points, keeping the lap\'s start; a short lap is kept whole');

// Revoking, replacing, and the pages.
$lvManage = fn (string $action) => (new LiveController())->manage(new Request('POST', '/assets/x/live', [], ['action' => $action]), $lvCar);
$lvOverlay = fn (string $key) => (new LiveController())->overlay(new Request('GET', '/x'), $key);
check(str_contains($lvOverlay($lvToken)->body, 'id="hud"') && str_contains($lvOverlay($lvToken)->body, '/api/live/' . $lvToken . '.json') && str_contains((new LiveController())->page(new Request('GET', '/x'), '979')->body, 'youtube.com/embed/8aOSqT4Tcws'), 'pages: the overlay and the live page render for a live link');
check(throws(fn () => $lvOverlay('979')), 'pages: the overlay does not open by the friendly name');
$a->update('assets', $lvCar, ['live_look' => 'b', 'live_layout' => '{"tower":{"pos":"bl"}}']);
$lvB1 = $lvOverlay($lvToken)->body;
check(str_contains($lvB1, 'id="tower"') && !str_contains($lvB1, 'id="hud"') && str_contains($lvB1, '"layout":{"tower":{"pos":"bl"}}'), 'pages: the overlay renders the car\'s look and hands its saved layout to the page');
$a->update('assets', $lvCar, ['live_look' => null, 'live_layout' => null]);
check(str_contains($lvOverlay($lvToken)->body, '"layout":{}'), 'pages: no saved layout is an empty object');
$lvPage = (new LiveController())->page(new Request('GET', '/x'), '979')->body;
check(!preg_match('/rwt_|LIVEKEY|61\.5|SECRETNOTE/', $lvPage) && !str_contains($lvPage, $lvToken), 'pages: the live page by name carries no token or private value');
Auth::useTeamForDisplay(db()->one('SELECT * FROM teams WHERE id = :id', ['id' => $teamA]));
Live::rotate($a, $lvCar);
$lvToken2 = $a->value('SELECT live_token FROM assets WHERE team_id = :team_id AND id = :id', ['id' => $lvCar]);
check($lvToken2 !== $lvToken && Live::resolve(db(), $lvToken) === null && Live::resolve(db(), $lvToken2)['id'] === $lvCar && Live::resolve(db(), '979')['id'] === $lvCar && !is_file($lvFile), 'revoke: a new overlay link stops the old token (and its cached copy) and keeps the name');
check(throws(fn () => $lvOverlay($lvToken)) && (new LiveController())->json(new Request('GET', '/x'), $lvToken)->status === 404, 'revoke: the old token\'s overlay and JSON are gone');
$lvTurnOff = $lvManage('revoke');
check($lvTurnOff->status === 303 && $a->value('SELECT live_token FROM assets WHERE team_id = :team_id AND id = :id', ['id' => $lvCar]) === null, 'revoke: turning it off clears the token');
check(Live::resolve(db(), '979') === null && Live::resolve(db(), $lvToken2) === null && (new LiveController())->json(new Request('GET', '/x'), '979')->status === 404 && throws(fn () => (new LiveController())->page(new Request('GET', '/x'), '979')), 'revoke: the live page, the name, the overlay and the JSON all stop at once');
check(Live::resolve(db(), (string) $lvB['live_token'])['id'] === $lvCarB, 'revoke: another team\'s link is untouched');
$lvManage('enable');
check(Live::resolve(db(), '979')['id'] === $lvCar && $a->value('SELECT live_token FROM assets WHERE team_id = :team_id AND id = :id', ['id' => $lvCar]) !== $lvToken2, 'revoke: turning it back on makes a different token');

// The stream's address.
check(Live::embedUrl('https://www.youtube.com/watch?v=8aOSqT4Tcws&t=5') === 'https://www.youtube.com/embed/8aOSqT4Tcws?autoplay=1&mute=1'
	&& Live::embedUrl('https://youtu.be/8aOSqT4Tcws') === 'https://www.youtube.com/embed/8aOSqT4Tcws?autoplay=1&mute=1'
	&& Live::embedUrl('https://www.youtube.com/channel/UCabcdefghijklmnopqrstuv') === 'https://www.youtube.com/embed/live_stream?channel=UCabcdefghijklmnopqrstuv&autoplay=1&mute=1'
	&& Live::embedUrl('https://evil.example/watch?v=8aOSqT4Tcws') === null && Live::embedUrl('javascript:alert(1)') === null && Live::embedUrl('') === null && Live::embedUrl(null) === null, 'stream: YouTube links become embed addresses; anything else gives none');
$lv979 = Live::channels(array_map(fn ($n) => ['name' => $n], ['Battery', 'ecu_RPM', 'psm_speed', 'psm_wheelsp', 'Latitude', 'Longitude', 'Speed', 'PredTime', 'LapDelta', 'ecu_toil']));
check($lv979['lat'] === 'Latitude' && $lv979['lon'] === 'Longitude' && $lv979['speed'] === 'Speed' && $lv979['rpm'] === 'ecu_RPM' && $lv979['pred'] === 'PredTime' && $lv979['delta'] === 'LapDelta', 'channels: the 979\'s names (GPS Speed over psm_speed, ecu_RPM) are matched');
$lvRun = (array) Live::channels([['name' => 'GPS_Latitude'], ['name' => 'Lng'], ['name' => 'Speed', 'units' => 'km/h'], ['name' => 'EngineRPM']]);
check($lvRun['lat'] === 'GPS_Latitude' && $lvRun['lon'] === 'Lng' && $lvRun['rpm'] === 'EngineRPM' && abs($lvRun['speed_to_mph'] - 0.621371) < 1e-6, 'channels: the logger\'s names and the speed unit are found from the stored channels');
@array_map('unlink', glob(Live::$cacheDir . '/*') ?: []);
@rmdir(Live::$cacheDir);
// ── Refuelled now / Undo last refuel ─────────────────────────────────────────

$fcNow = (int) floor(microtime(true) * 1000);
$fcCar = $a->insert('assets', ['kind' => 'car', 'nickname' => 'Cmd car', 'base_km' => 0, 'podium_device' => 'CMDKEY', 'default_number' => '66']);
$fcPlain = $a->insert('assets', ['kind' => 'car', 'nickname' => 'No device cmd', 'base_km' => 0]);
$fcId = FuelCommands::create($a, $fcCar, 'refuel', $editor);
$fcList = fn (Scope $s) => array_column((new Bridge($s))->follow()['cars'], 'commands', 'asset_id');
$fcCmds = $fcList($a)[$fcCar] ?? null;
check(is_array($fcCmds) && count($fcCmds) === 1 && $fcCmds[0]['id'] === $fcId && $fcCmds[0]['kind'] === 'refuel' && abs($fcCmds[0]['created_utc'] - $fcNow) < 60000,
	'commands: a pressed button is offered to the bridge with the car, id, kind and when it was pressed');
check($fcList($b) === array_column((new Bridge($b))->follow()['cars'], 'commands', 'asset_id') && !str_contains(json_encode((new Bridge($b))->follow()), $fcId), 'commands: another team never sees them');
check(FuelCommands::create($a, $fcCar, 'refuel', $editor) === $fcId && (int) $a->value('SELECT COUNT(*) FROM fuel_commands WHERE team_id = :team_id AND asset_id = :c', ['c' => $fcCar]) === 1,
	'commands: pressing the same button again while one is pending is the same command');
$fcUndo = FuelCommands::create($a, $fcCar, 'undo', $editor);
check($fcUndo !== $fcId && count($fcList($a)[$fcCar]) === 2, 'commands: a refuel and an undo are two commands');
$fcThrows = function (callable $f) { try { $f(); } catch (\InvalidArgumentException) { return true; } return false; };
check($fcThrows(fn () => FuelCommands::create($a, $fcPlain, 'refuel', $editor)) && $fcThrows(fn () => FuelCommands::create($a, $fcCar, 'explode', $editor)) && $fcThrows(fn () => FuelCommands::create($b, $fcCar, 'refuel', null)),
	'commands: a car with no Podium device, an unknown kind, or another team\'s car is refused');
(new Bridge($a))->report($bgReport(['commands' => [['id' => $fcId, 'status' => 'applied', 'message' => 'refuel counted, used restarted', 'applied_utc' => $fcNow]]]));
$fcRow = $a->find('fuel_commands', $fcId);
check($fcRow['status'] === 'applied' && $fcRow['message'] === 'refuel counted, used restarted' && $fcRow['applied_at'] !== null && $fcRow['created_by'] === $editor, 'commands: the bridge\'s ack marks it applied with its message');
check(array_column($fcList($a)[$fcCar], 'id') === [$fcUndo], 'commands: an acked command is no longer offered');
(new Bridge($b))->report($bgReport(['commands' => [['id' => $fcUndo, 'status' => 'applied', 'message' => 'not ours']]]));
check($a->find('fuel_commands', $fcUndo)['status'] === 'pending', 'commands: another team\'s report can\'t ack ours');
(new Bridge($a))->report($bgReport(['commands' => [['id' => $fcId, 'status' => 'failed', 'message' => 'a repeat'], ['id' => $fcUndo, 'status' => 'bogus', 'message' => 'x']]]));
check($a->find('fuel_commands', $fcId)['status'] === 'applied' && $a->find('fuel_commands', $fcUndo)['status'] === 'pending', 'commands: a repeated ack changes nothing, and an unknown status is ignored');
(new Bridge($a))->report($bgReport(['commands' => [['id' => $fcUndo, 'status' => 'failed', 'message' => 'no refuel to undo']]]));
check($a->find('fuel_commands', $fcUndo)['status'] === 'failed' && $a->find('fuel_commands', $fcUndo)['message'] === 'no refuel to undo', 'commands: a failed ack is kept with its reason');
$fcOld = FuelCommands::create($a, $fcCar, 'undo', $editor);
$a->execute('UPDATE fuel_commands SET created_at = DATE_SUB(UTC_TIMESTAMP(3), INTERVAL 2 HOUR) WHERE team_id = :team_id AND id = :id', ['id' => $fcOld]);
check(!isset($fcList($a)[$fcCar][0]) && $a->find('fuel_commands', $fcOld)['status'] === 'failed' && str_contains($a->find('fuel_commands', $fcOld)['message'], 'Expired, press again'),
	'commands: one the bridge never picked up fails after an hour instead of waiting forever');

// What the sheet shows about them.
$fcEntry = $a->insert('event_entries', ['event_id' => $event, 'asset_id' => $fcCar]);
$fcPlan = $a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $fcEntry, 'name' => 'Race cmd', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($t0)]);
$fcStatus = $tA->statusForPlan($a->find('strategy_plans', $fcPlan))['fuel_commands'];
check(count($fcStatus) === 3 && $fcStatus[0]['kind'] === 'undo' && in_array('applied', array_column($fcStatus, 'status'), true) && isset($fcStatus[0]['message']), 'commands: the sheet\'s telemetry status lists the latest ones with their state');

// Undo: the stop the undone refuel ticked is unticked and Dash used restored.
$undoStats = fn (array $used, array $trust, array $refuels, ?array $undone) => array_filter([
	'calc_fuel_used_l' => ['min' => min($used), 'max' => max($used), 'avg' => 1, 'first' => $used[0], 'last' => $used[count($used) - 1], 'n' => 1000],
	'calc_fuel_trusted' => ['min' => min($trust), 'max' => max($trust), 'avg' => 1, 'first' => $trust[0], 'last' => $trust[count($trust) - 1], 'n' => 1000],
	'calc_fuel_refuels' => ['min' => $refuels[0], 'max' => $refuels[1], 'avg' => $refuels[1], 'first' => $refuels[0], 'last' => $refuels[1], 'n' => 1000],
	'calc_fuel_undone' => $undone === null ? null : ['min' => $undone[0], 'max' => $undone[1], 'avg' => $undone[1], 'first' => $undone[0], 'last' => $undone[1], 'n' => 1000]]);
$undoCar = function (string $n, string $dev, int $offset, string $bridge = 'A') use ($a, $event, $t0, $tA, $lapItem, $undoStats) {
	$car = $a->insert('assets', ['kind' => 'car', 'nickname' => $n, 'base_km' => 0, 'podium_device' => $dev, 'podium_fuel_used_channel' => 'calc_fuel_used_l']);
	$entry = $a->insert('event_entries', ['event_id' => $event, 'asset_id' => $car]);
	$plan = $a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $entry, 'name' => 'Race ' . $n, 'race_length_ms' => 3600000,
		'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($t0)]);
	$tA->ingest(['bridge_id' => $bridge, 'event_device_id' => 'ed-' . $dev, 'items' => [['kind' => 'session', 'device' => ['id' => $dev]]]]);
	$send = fn (int $lap, array $used, array $trust, array $refuels, ?array $undone, int $skipped = 0, bool $partial = false, string $by = null, string $ed = null, int $shift = 0) => $tA->ingest(['bridge_id' => $by ?? $bridge, 'event_device_id' => $ed ?? 'ed-' . $dev, 'items' => [
		$lapItem($lap, $t0 + $offset + $shift + $lap * 101000, ['laps_skipped' => $skipped, 'partial' => $partial, 'stats' => $undoStats($used, $trust, $refuels, $undone)])]]);
	$rows = fn () => array_map(fn ($r) => [$r['dash_fuel_used_l'] === null ? null : round((float) $r['dash_fuel_used_l'], 2), (int) $r['is_pit'], (int) $r['telemetry_pit'], $r['notes']],
		$a->all('SELECT dash_fuel_used_l, is_pit, telemetry_pit, notes FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $plan]));
	return [$plan, $send, $rows];
};
[$u1, $send1, $rows1] = $undoCar('990', 'undo-dev-1', 3_000_000);
$send1(1, [0, 2.6], [1, 1], [0, 0], [0, 0]);
$send1(2, [2.6, 3.0, 0.0, 1.0], [1, 1], [0, 1], [0, 0]);
$send1(3, [1.0, 3.6], [1, 1], [1, 1], [0, 0]);
check($rows1() === [[2.6, 0, 0, null], [3.0, 1, 1, 'refuel detected'], [3.6, 0, 0, null]], 'undo: the refuel lap is first ticked as a stop, as before');
$send1(4, [3.6, 9.2], [1, 1], [1, 1], [0, 1]);
check($rows1() === [[2.6, 0, 0, null], [4.0, 0, 0, null], [6.6, 0, 0, null], [9.2, 0, 0, null]],
	'undo: the stop the undone refuel ticked is unticked, and Dash used of the laps since is refilled from the restored count');
check($a->one('SELECT telemetry_fuel_before_l, telemetry_fuel_after_l FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND seq = 2', ['p' => $u1]) === ['telemetry_fuel_before_l' => null, 'telemetry_fuel_after_l' => null], 'undo: the unticked stop forgets its before/after readings');
$send1(5, [9.2, 11.8], [1, 1], [1, 1], [1, 1]);
check($rows1()[4] === [11.8, 0, 0, null], 'undo: later laps carry on from the restored count with no further change');
$send1(6, [11.8, 12.3, 0.0, 0.6], [1, 1], [1, 2], [1, 1]);
check($rows1()[5] === [12.3, 1, 1, 'refuel detected'], 'undo: a real refuel afterwards is a stop again');

// A stop a person ticked is never undone for them.
[$u2, $send2, $rows2] = $undoCar('991', 'undo-dev-2', 4_000_000);
$send2(1, [0, 2.6], [1, 1], [0, 0], [0, 0]);
$send2(2, [2.6, 3.0, 0.0, 1.0], [1, 1], [0, 1], [0, 0]);
$a->execute('UPDATE strategy_laps SET telemetry_pit_crew = 1 WHERE team_id = :team_id AND plan_id = :p AND seq = 2', ['p' => $u2]);
$send2(3, [1.0, 3.6], [1, 1], [1, 1], [0, 0]);
$send2(4, [3.6, 9.2], [1, 1], [1, 1], [0, 1]);
check($rows2()[1][1] === 1, 'undo: a stop the crew ticked or unticked themselves stays as they left it');

// A refuel the sheet never ticked (during missed laps) is not matched to an earlier stop.
[$u3, $send3, $rows3] = $undoCar('992', 'undo-dev-3', 5_000_000);
$send3(1, [0, 2.6], [1, 1], [0, 0], [0, 0]);
$send3(2, [2.6, 3.0, 0.0, 1.0], [1, 1], [0, 1], [0, 0]);
$send3(5, [1.0, 7.0, 0.0, 0.5], [1, 1], [1, 2], [0, 0], 2);
$send3(6, [0.5, 3.1], [1, 1], [2, 2], [0, 1]);
check($rows3()[1][1] === 1 && $rows3()[1][2] === 1, 'undo: undoing a refuel that has no stop on the sheet leaves the earlier stop alone');

// A refuel and its undo in one lap: no stop at all.
[$u4, $send4, $rows4] = $undoCar('993', 'undo-dev-4', 6_000_000);
$send4(1, [0, 2.6], [1, 1], [0, 0], [0, 0]);
$send4(2, [2.6, 3.0, 0.0, 1.0, 4.5], [1, 1], [0, 1], [0, 1]);
check($rows4() === [[2.6, 0, 0, null], [4.5, 0, 0, null]], 'undo: a refuel undone within its lap leaves no stop and Dash used from the restored count');

// The count before the refuel was not trusted: after the undo Dash used waits for a trusted count.
[$u5, $send5, $rows5] = $undoCar('994', 'undo-dev-5', 7_000_000);
$send5(1, [0, 2.6], [0, 0], [0, 0], [0, 0]);
$send5(2, [2.6, 9.0, 0.0, 1.1], [0, 1], [0, 1], [0, 0]);
$send5(3, [1.1, 3.7], [1, 1], [1, 1], [0, 0]);
$send5(4, [3.7, 9.0], [0, 0], [1, 1], [0, 1]);
check($rows5() === [[null, 0, 0, null], [null, 0, 0, null], [null, 0, 0, null], [null, 0, 0, null]], 'undo: with no trusted reading from before the fill, the readings counted from it are cleared rather than left wrong');


// P1: a refuel or undo that lands in a partial lap reaches the next full lap.
[$u6, $send6, $rows6] = $undoCar('995', 'undo-dev-6', 8_000_000);
$send6(1, [0, 2.6], [1, 1], [0, 0], [0, 0]);
$send6(2, [2.6, 3.0, 0.0, 1.0], [1, 1], [0, 1], [0, 0], 0, true);
$send6(3, [1.0, 3.6], [1, 1], [1, 1], [0, 0]);
check($rows6() === [[2.6, 0, 0, null], [3.6, 1, 1, 'refuel detected']] || $rows6()[1][1] === 1, 'partial: a refuel in a partial lap ticks the stop on the next full lap (' . json_encode($rows6()) . ')');
check((float) $a->value('SELECT telemetry_fuel_before_l FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND telemetry_pit = 1', ['p' => $u6]) === 3.0, 'partial: the reading before the fill comes from the partial lap');
[$u7, $send7, $rows7] = $undoCar('996', 'undo-dev-7', 9_000_000);
$send7(1, [0, 2.6], [1, 1], [0, 0], [0, 0]);
$send7(2, [2.6, 3.0, 0.0, 1.0], [1, 1], [0, 1], [0, 0]);
$send7(3, [1.0, 7.0], [1, 1], [1, 1], [0, 1], 0, true);
$send7(4, [7.0, 9.6], [1, 1], [1, 1], [1, 1]);
check($rows7()[1][1] === 0 && $rows7()[1][2] === 0, 'partial: an undo in a partial lap unticks the stop on the next full lap');

// N4: the lap before the channel existed counts as zero undone.
[$u8, $send8, $rows8] = $undoCar('997', 'undo-dev-8', 10_000_000);
$send8(1, [0, 2.6], [1, 1], [0, 0], null);
$send8(2, [2.6, 3.0, 0.0, 1.0], [1, 1], [0, 1], null);
$send8(3, [1.0, 7.0], [1, 1], [1, 1], [0, 1]);
check($rows8()[1][1] === 0, 'undo: the first lap carrying calc_fuel_undone is compared with zero when the lap before had none');

// I5: another bridge's counter never unticks this bridge's stop.
[$u9, $send9, $rows9] = $undoCar('998', 'undo-dev-9', 11_000_000);
$send9(1, [0, 2.6], [1, 1], [0, 0], [0, 0]);
$send9(2, [2.6, 3.0, 0.0, 1.0], [1, 1], [0, 1], [0, 0]);
$send9(3, [1.0, 3.6], [1, 1], [1, 1], [0, 0]);
$tA->ingest(['bridge_id' => 'B', 'event_device_id' => 'ed-undo-dev-9-b', 'items' => [['kind' => 'session', 'device' => ['id' => 'undo-dev-9']]]]);
$send9(4, [0.0, 0.5], [1, 1], [1, 1], [0, 1], 0, false, 'B', 'ed-undo-dev-9-b');
check($rows9()[1][1] === 1 && $rows9()[1][2] === 1 && $rows9()[2][0] === 3.6, 'undo: an undo counted by another bridge does not untick this bridge\'s stop or rewrite its Dash used');

// I4: commands go to the car's fuel bridge only.
$cbCar = $a->insert('assets', ['kind' => 'car', 'nickname' => 'Two laptops', 'base_km' => 0, 'podium_device' => 'cb-dev', 'podium_fuel_used_channel' => 'calc_fuel_used_l']);
$cbOffered = fn (?string $as) => array_column(array_column((new Bridge($a))->follow(null, $as)['cars'], 'commands', 'asset_id')[$cbCar] ?? [], 'id');
$cbCmd = FuelCommands::create($a, $cbCar, 'refuel', $editor);
check($cbOffered('A') === [$cbCmd] && $cbOffered('B') === [$cbCmd], 'commands: a car no bridge has sent for yet offers them to any bridge');
$tA->ingest(['bridge_id' => 'A', 'event_device_id' => 'ed-cb', 'items' => [['kind' => 'session', 'device' => ['id' => 'cb-dev']], $lapItem(1, $t0 + 12_000_000)]]);
$tA->ingest(['bridge_id' => 'B', 'event_device_id' => 'ed-cb', 'items' => [$lapItem(1, $t0 + 12_000_000)]]);
check($cbOffered('B') === [] && $cbOffered('A') === [$cbCmd] && $cbOffered(null) === [], 'commands: only the bridge sending the car\'s fuel counters is offered them');
(new Bridge($a))->report($bgReport(['bridge_id' => 'B', 'commands' => [['id' => $cbCmd, 'status' => 'applied', 'message' => 'from the wrong laptop']]]));
check($a->find('fuel_commands', $cbCmd)['status'] === 'pending', 'commands: the other bridge cannot ack them');
(new Bridge($a))->report($bgReport(['bridge_id' => 'A', 'commands' => [['id' => $cbCmd, 'status' => 'applied', 'message' => 'ok']]]));
check($a->find('fuel_commands', $cbCmd)['status'] === 'applied', 'commands: the fuel bridge\'s ack counts');

// M1: refuel, undo, refuel is three commands in order.
$m1Car = $a->insert('assets', ['kind' => 'car', 'nickname' => 'Oops', 'base_km' => 0, 'podium_device' => 'm1-dev']);
$m1a = FuelCommands::create($a, $m1Car, 'refuel', $editor);
$m1b = FuelCommands::create($a, $m1Car, 'undo', $editor);
$m1c = FuelCommands::create($a, $m1Car, 'refuel', $editor);
$m1d = FuelCommands::create($a, $m1Car, 'refuel', $editor);
check(count(array_unique([$m1a, $m1b, $m1c])) === 3 && $m1d === $m1c
	&& array_column(array_column((new Bridge($a))->follow()['cars'], 'commands', 'asset_id')[$m1Car], 'kind') === ['refuel', 'undo', 'refuel'],
	'commands: refuel, undo, refuel are three commands in order; a repeat of the newest is the same command');



// Round 2: partial laps are skipped only within the session, and not across a long gap.
[$q1, $send10, $rows10] = $undoCar('999', 'undo-dev-10', 14_000_000);
$send10(1, [5.0, 7.8], [1, 1], [0, 0], [0, 0]);
$tA->ingest(['bridge_id' => 'A', 'event_device_id' => 'ed-undo-dev-10-race', 'items' => [['kind' => 'session', 'device' => ['id' => 'undo-dev-10']]]]);
$send10(1, [0.0, 0.5], [1, 1], [1, 1], [0, 0], 0, true, null, 'ed-undo-dev-10-race', 20_000_000);
$send10(2, [0.5, 3.1], [1, 1], [1, 1], [0, 0], 0, false, null, 'ed-undo-dev-10-race', 20_000_000);
check($rows10() === [[7.8, 0, 0, null], [3.1, 0, 0, null]], 'partial: a paddock fill between sessions is not a stop on the next session\'s sheet (' . json_encode($rows10()) . ')');
[$q2, $send11, $rows11] = $undoCar('1000', 'undo-dev-11', 30_000_000);
$send11(1, [0, 2.6], [1, 1], [0, 0], [0, 0]);
$send11(2, [0.0, 0.5], [1, 1], [1, 1], [0, 0], 0, true, null, null, 7_200_000);
$send11(3, [0.5, 3.1], [1, 1], [1, 1], [0, 0], 0, false, null, null, 7_200_000);
check(count($rows11()) === 2 && $rows11()[1][1] === 1, 'partial: a long repair stop (2 h) with a lap-counter reset still ticks its stop on the next full lap');
[$q3, $send12, $rows12] = $undoCar('1001', 'undo-dev-12', 40_000_000);
$send12(1, [0, 2.6], [1, 1], [0, 0], [0, 0]);
$send12(2, [0.0, 0.5], [1, 1], [1, 1], [0, 0], 0, true, null, null, 25_200_000);
$send12(3, [0.5, 3.1], [1, 1], [1, 1], [0, 0], 0, false, null, null, 25_200_000);
check(count($rows12()) === 2 && $rows12()[1][1] === 0, 'partial: skipping partial laps stops at the six hour bound');

// Round 2: the server's clock, and undo targets.
$srv = (new Bridge($a))->follow();
check(abs($srv['server_utc'] - (int) floor(microtime(true) * 1000)) < 5000, 'commands: GET /api/bridge carries the server\'s time');
$tgCar = $a->insert('assets', ['kind' => 'car', 'nickname' => 'Target car', 'base_km' => 0, 'podium_device' => 'tg-dev']);
$tgReport = fn (int $refuels) => $bgReport(['bridge_id' => 'tg-bridge', 'cars' => [['asset_id' => $tgCar, 'fuel' => ['refuels' => $refuels, 'undone' => 0]]]]);
$tgTarget = fn () => array_column(array_column((new Bridge($a))->follow()['cars'], 'commands', 'asset_id')[$tgCar] ?? [], 'target', 'id');
$tg0 = FuelCommands::create($a, $tgCar, 'undo', $editor);
check($tgTarget() === [$tg0 => null], 'commands: with no report from the bridge an undo carries no target');
$a->execute("UPDATE fuel_commands SET status = 'failed' WHERE team_id = :team_id AND asset_id = :c", ['c' => $tgCar]);
(new Bridge($a))->report($tgReport(4));
$tg1 = FuelCommands::create($a, $tgCar, 'undo', $editor);
check($tgTarget() === [$tg1 => 4], 'commands: an undo carries the refuel count the bridge last reported');
$tg2 = FuelCommands::create($a, $tgCar, 'refuel', $editor);
$tg3 = FuelCommands::create($a, $tgCar, 'undo', $editor);
check($tgTarget() === [$tg1 => 4, $tg3 => null] && $a->find('fuel_commands', $tg2)['kind'] === 'refuel', 'commands: with commands still pending the count it will target is unknown, so no target');

// refuels going up with a matching undo is no refuel; one without an undone channel behaves as before.
check(Telemetry::DEFAULT_UNDONE_CHANNEL === 'calc_fuel_undone', 'undo: the channel is calc_fuel_undone');
// ── Pit stops from the bridge's pit_stop items ──────────────────────────────
$xCar = $a->insert('assets', ['kind' => 'car', 'nickname' => '979', 'base_km' => 0, 'podium_device' => 'x-dev', 'podium_fuel_used_channel' => 'calc_fuel_used_l']);
$xEntry = $a->insert('event_entries', ['event_id' => $event, 'asset_id' => $xCar]);
$xPlan = $a->insert('strategy_plans', ['event_id' => $event, 'entry_id' => $xEntry, 'name' => 'Race 979', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($t0)]);
$x0 = $t0 + 2_000_000;
$xLap = fn (int $n, ?float $refuels = null, array $extra = []) => $lapItem($n, $x0 + $n * 100000, $extra + ($refuels === null ? [] : ['stats' => [
	'calc_fuel_used_l' => ['min' => 0, 'max' => 5, 'avg' => 2, 'first' => 5, 'last' => 0.4, 'n' => 1000],
	'calc_fuel_trusted' => ['min' => 1, 'max' => 1, 'avg' => 1, 'first' => 1, 'last' => 1, 'n' => 1000],
	'calc_fuel_refuels' => $counter($refuels)]]));
$xStop = fn (int $startOff, int $endOff, bool $refuel = true) => ['kind' => 'pit_stop', 'car' => '979', 'session' => 'IMS', 'start_utc' => $x0 + $startOff, 'end_utc' => $x0 + $endOff,
	'refuel' => $refuel, 'refuel_count' => 1, 'trusted' => true, 'used_before_l' => 8.2, 'lat' => 30.13, 'lon' => -97.64, 'dist_from_line_m' => 20.0];
$xRows = fn () => array_map(fn ($r) => [(int) $r['seq'], (int) $r['is_pit'], (int) $r['telemetry_pit']],
	$a->all('SELECT seq, is_pit, telemetry_pit FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $xPlan]));
$xStops = fn () => (int) $a->value('SELECT COUNT(*) FROM telemetry_pit_stops WHERE team_id = :team_id AND asset_id = :c', ['c' => $xCar]);
$xHeld = fn () => (int) $a->value('SELECT COUNT(*) FROM telemetry_pit_stops WHERE team_id = :team_id AND asset_id = :c AND applied_at IS NULL', ['c' => $xCar]);

// The stop arrives before the lap it ends in: held, then applied when that lap's row arrives.
$res = $tA->ingest(['event_device_id' => 'ed-x', 'items' => [['kind' => 'session', 'device' => ['id' => 'x-dev']], $xLap(1), $xStop(130000, 150000)]]);
check(($res['pit_stops'] ?? null) === 1 && $xStops() === 1 && $xHeld() === 1, 'pit stop: stored, and held while no row covers its drive-off');
check($xRows() === [[1, 0, 0]], 'pit stop: the row before it is untouched');
// The logger's lap counter reset at the power kill: this lap is numbered 0.
$tA->ingest(['event_device_id' => 'ed-x', 'items' => [$xLap(2, null, ['lap' => 0])]]);
check($xRows() === [[1, 0, 0], [2, 1, 1]] && $xHeld() === 0, 'pit stop: applied to the row whose lap contains the drive-off, whatever its lap number');
check((float) $a->value('SELECT dash_fuel_used_l FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND seq = 2', ['p' => $xPlan]) === 8.2, 'pit stop: a refuel gives the row Dash used from before the fill');
$tA->ingest(['event_device_id' => 'ed-x', 'items' => [$xStop(130000, 150000)]]);
check($xStops() === 1 && $xRows() === [[1, 0, 0], [2, 1, 1]], 'pit stop: sent again, stored once and nothing changes');

// A stop arriving after its lap's row exists is applied at once.
$tA->ingest(['event_device_id' => 'ed-x', 'items' => [$xLap(3), $xLap(4)]]);
$tA->ingest(['event_device_id' => 'ed-x', 'items' => [$xStop(310000, 330000)]]);
check($xRows()[3] === [4, 1, 1] && $xHeld() === 0, 'pit stop: applied straight away when the row is there');
// The crew unticked it: final, a later stop in the same lap does not tick it again.
$a->execute('UPDATE strategy_laps SET is_pit = 0, telemetry_pit_crew = 1 WHERE team_id = :team_id AND plan_id = :p AND seq = 4', ['p' => $xPlan]);
$tA->ingest(['event_device_id' => 'ed-x', 'items' => [$xStop(340000, 360000)]]);
check($xRows()[3][1] === 0, 'pit stop: a crew untick is never overridden');

// The crew ticked the in-lap (the box is past the line): the out-lap is not ticked as a second stop.
$tA->ingest(['event_device_id' => 'ed-x', 'items' => [$xLap(5), $xLap(6)]]);
$a->execute('UPDATE strategy_laps SET is_pit = 1 WHERE team_id = :team_id AND plan_id = :p AND seq = 5', ['p' => $xPlan]);
$tA->ingest(['event_device_id' => 'ed-x', 'items' => [$xStop(510000, 540000)]]);
check($xRows()[4] === [5, 1, 0] && $xRows()[5] === [6, 0, 0], 'pit stop: a stop the crew already ticked on the lap before is not ticked twice');

// The refuel-count logic ticked the lap the fill was in: the same stop is not ticked again.
$tA->ingest(['event_device_id' => 'ed-x', 'items' => [$xLap(7, 1), $xLap(8, 1)]]);
check($xRows()[6][1] === 1 && $xRows()[7][1] === 0, 'pit stop: (setup) the refuel count ticked lap 7');
$tA->ingest(['event_device_id' => 'ed-x', 'items' => [$xStop(650000, 680000), $xStop(710000, 730000)]]);
check($xRows()[6][1] === 1 && $xRows()[7][1] === 0 && $xHeld() === 0, 'pit stop: a stop the refuel logic already ticked, on the lap or the one before, is done once');

// A stop whose drive-off is inside a partial lap (no row of its own) goes on the next lap's row.
$tA->ingest(['event_device_id' => 'ed-x', 'items' => [$xLap(9, null, ['partial' => true]), $xLap(10)]]);
$tA->ingest(['event_device_id' => 'ed-x', 'items' => [$xStop(810000, 840000)]]);
check(count($xRows()) === 9 && $xRows()[8] === [9, 1, 1] && $xHeld() === 0, 'pit stop: a drive-off in a partial lap ticks the next lap\'s row');

// A stop during a pace row (the car sat on the grid off the racing line) is applied but not ticked.
[$pgCar, $pg] = $gSetup('PGSKEY', ['race_start_at' => Telemetry::dt($gStart)]);
$tA->ingest(['event_device_id' => 'ed-PGSKEY', 'items' => [$gLap(1, $t0, $gStart - 5000),
	['kind' => 'pit_stop', 'start_utc' => $t0 + 60000, 'end_utc' => $t0 + 900000, 'refuel' => false, 'trusted' => true, 'dist_from_line_m' => 40.0],
	$gLap(2, $gStart, $gStart + 100000)]]);
check($gFlags($pg) === 'P,R' && (int) $a->value('SELECT COUNT(*) FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND is_pit = 1', ['p' => $pg]) === 0
	&& (int) $a->value('SELECT COUNT(*) FROM telemetry_pit_stops WHERE team_id = :team_id AND asset_id = :c AND applied_at IS NOT NULL', ['c' => $pgCar]) === 1,
	'pit stop: a stop on a pace row is applied without ticking it');

// ── Pairing telemetry laps with official crossings (Race1, 2026-12-05) ──────
// The bridge ends a lap at the first sample showing the new lap count. When the
// car's link drops, that sample comes after the hole: the car crossed somewhere
// between the last sample before the hole and the lap's end. Times below are
// Race1's, moved to the last hour; official crossings arrive 2 s after the line,
// telemetry 3 s after its end, each lap after the last sample before its hole.
$prNow = (int) floor(microtime(true) * 1000);
$prReal = fn (string $hms) => (int) (strtotime('2026-12-05 ' . substr($hms, 0, 8) . ' UTC') * 1000) + (int) substr($hms . '.000', 9, 3);
$prSetup = function (string $key, string $race, string $lastReal) use ($hSetup, $prNow, $prReal, $a) {
	$shift = $prNow - 300000 - $prReal($lastReal);
	[$car, $planId] = $hSetup($key, $race, $prNow - 3000000, ['podium_fuel_used_channel' => 'calc_fuel_used_l']);
	// Official lap 1 at the start, so the gate is open and rows are by lap number.
	(new Timing($a))->record($a->find('strategy_plans', $planId), $car, substr($race, -2), 'rm:' . $race . ':1', 'Race', [['lap' => 1, 'lap_ms' => 150000, 'total_ms' => 150000, 'crossed_ms' => $prNow - 2940000]]);
	return [$car, $planId, fn (string $hms) => $prReal($hms) + $shift];
};
// $events: ['x', lap_no, lap_ms, crossed] official; ['t', lap_no, lap_s, end, sample gap s, extra] telemetry. Telemetry with the same 'batch' key go together.
$prReplay = function (string $key, string $race, string $car, string $planId, callable $at, array $events) use ($a, $tA, $lapItem) {
	// Each step runs at its arrival time on the server's clock. Official laps with the same 'post' go in one post
	// (a pit screen that was asleep sends its backlog at once); telemetry with the same 'batch' in one batch.
	$queue = [];
	foreach ($events as $e) {
		if ($e[0] === 'x') {
			$queue[] = [isset($e[4]['post']) ? $at($e[4]['post']) : $at($e[3]) + 2000, 'x', $e];
		} else {
			$queue[] = [isset($e[5]['batch']) ? $at($e[5]['batch']) : $at($e[3]) + 3000, 't', $e];
		}
	}
	usort($queue, fn ($p, $q) => $p[0] <=> $q[0]);
	$i = 0;
	while ($i < count($queue)) {
		[$when, $kind] = $queue[$i];
		Timing::$clockMs = $when;
		$group = [];
		while ($i < count($queue) && $queue[$i][1] === $kind && $queue[$i][0] === $when) {
			$group[] = $queue[$i][2];
			$i++;
		}
		if ($kind === 'x') {
			(new Timing($a))->record($a->find('strategy_plans', $planId), $car, substr($race, -2), 'rm:' . $race . ':1', 'Race',
				array_map(fn ($e) => ['lap' => $e[1], 'lap_ms' => $e[2], 'total_ms' => $e[2], 'crossed_ms' => $at($e[3])], $group));
			continue;
		}
		$items = [];
		foreach ($group as $t) {
			$end = $at($t[3]);
			$extra = $t[5] ?? [];
			foreach ($extra['samples'] ?? [] as [$hms, $data]) {
				$items[] = ['kind' => 'sample', 'utc' => $at($hms), 'data' => $data];
			}
			$sample = $extra['sample'] ?? [];
			unset($extra['batch'], $extra['sample'], $extra['samples']);
			$items[] = ['kind' => 'sample', 'utc' => $end - (int) round($t[4] * 1000), 'data' => ['LapCount' => $t[1] - 1] + $sample];
			$items[] = $lapItem($t[1], $end, ['lap_time_s' => $t[2], 'start_utc' => null] + $extra);
		}
		$tA->ingest(['event_device_id' => 'ed-' . $key, 'items' => $items]);
	}
	Timing::$clockMs = null;
};
$prRows = fn (string $planId) => array_column($a->all(
	'SELECT sl.seq, sl.is_pit, sl.telemetry_pit, sl.dash_fuel_used_l, tl.lap_no AS logger_lap FROM strategy_laps sl
	 LEFT JOIN telemetry_laps tl ON tl.id = sl.telemetry_lap_id AND tl.team_id = sl.team_id
	 WHERE sl.team_id = :team_id AND sl.plan_id = :p AND sl.deleted_at IS NULL ORDER BY sl.seq', ['p' => $planId]), null, 'seq');
$prLogger = fn (array $rows, array $seqs) => array_map(fn ($s) => isset($rows[$s]['logger_lap']) ? (int) $rows[$s]['logger_lap'] : null, $seqs);
$prOffset = fn (string $car, int $lapNo) => $a->value('SELECT clock_offset_ms FROM timing_laps WHERE team_id = :team_id AND asset_id = :c AND lap_no = :n', ['c' => $car, 'n' => $lapNo]);

// Laps 112 to 119. The car pits under yellow: it goes through the pit lane at lap 118's crossing, which the logger
// doesn't count, and stops at 20:41:02 (the box is past the line). Logger lap 90 is 118 and 119 together (460.9 s)
// and found the refuel; the link was down 97 s before it ended.
[$paCar, $pa, $paAt] = $prSetup('PRAKEY', '8811', '20:46:05.299');
$prReplay('PRAKEY', '8811', $paCar, $pa, $paAt, [
	['x', 112, 150499, '20:24:24.204'], ['x', 113, 149651, '20:26:53.862'], ['x', 114, 151282, '20:29:25.732'], ['x', 115, 149704, '20:31:54.816'],
	['x', 116, 149029, '20:34:23.875'], ['x', 117, 150619, '20:36:54.546'], ['x', 118, 167624, '20:39:42.656'], ['x', 119, 291925, '20:44:34.718'],
	['t', 84, 150.42, '20:24:30.990', 2.0], ['t', 85, 149.652, '20:27:12.589', 23.178], ['t', 86, 151.248, '20:31:40.824', 142.934],
	['t', 87, 149.742, '20:33:30.742', 99.355], ['t', 88, 149.052, '20:34:34.315', 50.039], ['t', 89, 150.54, '20:40:56.135', 245.036],
	['t', 90, 460.932, '20:46:05.299', 96.495, ['stats' => $refuelStats(16.1, 0.4, 1)]],
]);
$paRows = $prRows($pa);
check($prLogger($paRows, range(112, 119)) === [84, 85, 86, 87, 88, 89, null, 90],
	'Race1 lap 118: each logger lap is on the row of the crossing it ended at, though most ended after a link hole; lap 118 (a pit-lane crossing the logger didn\'t count) has none ('
	. json_encode($prLogger($paRows, range(112, 119))) . ')');
check((int) $paRows[119]['is_pit'] === 1 && (int) $paRows[119]['telemetry_pit'] === 1 && (int) $paRows[118]['is_pit'] === 0,
	'Race1 lap 118: the logger lap spanning two crossings (118 and 119) goes on the crossing it ended at, 119, with its refuel; 118 is not ticked');
check((int) $prOffset($paCar, 112) === 6786 && $prOffset($paCar, 113) === null && $paRows[113]['logger_lap'] !== null,
	'a pair keeps the clock offset only when the lap\'s end is tight to a sample; a late end after a hole is not the clock\'s offset');

// Laps 91 to 98: a stop at lap 96 (through the pit lane, so the logger misses one crossing: laps_skipped says 1 for two),
// then a 5-minute hole. Logger laps 69 and 70 arrive together when the link comes back.
[$pbCar, $pb, $pbAt] = $prSetup('PRBKEY', '8812', '19:45:43.695');
$prReplay('PRBKEY', '8812', $pbCar, $pb, $pbAt, [
	['x', 91, 149526, '19:24:18.688'], ['x', 92, 152308, '19:26:51.479'], ['x', 93, 150990, '19:29:23.100'], ['x', 94, 150137, '19:31:52.456'],
	['x', 95, 156059, '19:34:28.520'], ['x', 96, 352414, '19:40:21.959'], ['x', 97, 150600, '19:42:51.553'], ['x', 98, 150477, '19:45:21.548'],
	['t', 64, 149.448, '19:24:25.578', 1.848], ['t', 65, 152.418, '19:27:10.966', 60.494], ['t', 67, 150.09, '19:32:10.476', 172.868, ['laps_skipped' => 1]],
	['t', 69, 150.642, '19:45:07.296', 324.936, ['laps_skipped' => 1, 'batch' => '19:45:47.000']], ['t', 70, 150.528, '19:45:43.695', 25.643, ['batch' => '19:45:47.000']],
]);
$pbRows = $prRows($pb);
check($prLogger($pbRows, range(91, 98)) === [64, 65, null, 67, null, null, 69, 70],
	'a burst after a 5-minute hole: each lap goes on its own crossing, not the next rows in order (' . json_encode($prLogger($pbRows, range(91, 98))) . ')');

// Laps 36 to 42: logger lap 14 ended 250 s into a hole. Its lap time (a later lap's, read after the hole) points at 38,
// its count at 39 (the true one): it stays off the sheet rather than putting its readings on a guessed row.
[$pcCar, $pc, $pcAt] = $prSetup('PRCKEY', '8813', '17:11:26.800');
$prReplay('PRCKEY', '8813', $pcCar, $pc, $pcAt, [
	['x', 36, 149225, '16:56:12.334'], ['x', 37, 148467, '16:58:41.371'], ['x', 38, 149666, '17:01:10.343'], ['x', 39, 147791, '17:03:37.393'],
	['x', 40, 149336, '17:06:06.694'], ['x', 41, 151403, '17:08:38.080'], ['x', 42, 148851, '17:11:08.350'],
	['t', 11, 149.268, '16:56:17.992', 0.205], ['t', 12, 148.41, '17:00:19.371', 139.95, ['partial' => true]],
	['t', 14, 151.272, '17:05:14.475', 250.199, ['laps_skipped' => 1]], ['t', 16, 151.272, '17:10:19.220', 304.745, ['laps_skipped' => 1]],
	['t', 17, 148.848, '17:11:26.800', 61.426],
]);
$pcRows = $prRows($pc);
check($prLogger($pcRows, range(36, 42)) === [11, null, null, null, null, 16, 17] && $pcRows[38]['dash_fuel_used_l'] === null && $pcRows[39]['dash_fuel_used_l'] === null,
	'a lap whose lap time and count disagree on its crossing is left off the sheet: no Dash used on a guessed row (' . json_encode($prLogger($pcRows, range(36, 42))) . ')');

// Logger lap 18 ended 26 s into a hole and reaches the server before official timing's crossing 43: it waits off the
// sheet, then goes on 43's row when the crossing comes.
Timing::$clockMs = $pcAt('17:14:03.295');
$tA->ingest(['event_device_id' => 'ed-PRCKEY', 'items' => [['kind' => 'sample', 'utc' => $pcAt('17:13:34.460'), 'data' => ['LapCount' => 17]],
	$lapItem(18, $pcAt('17:14:00.295'), ['lap_time_s' => 148.77, 'start_utc' => null])]]);
$pcWaiting = $prRows($pc);
Timing::$clockMs = $pcAt('17:14:10.000');
(new Timing($a))->record($a->find('strategy_plans', $pc), $pcCar, '13', 'rm:8813:1', 'Race', [['lap' => 43, 'lap_ms' => 148777, 'total_ms' => 148777, 'crossed_ms' => $pcAt('17:13:35.696')]]);
Timing::$clockMs = null;
check(count($pcWaiting) === 42 && $prLogger($prRows($pc), [43]) === [18],
	'a lap that ended after a hole and comes before its crossing waits off the sheet, then goes on that crossing\'s row');

// How a lap picks among several crossings in its end span (fits: ms its lap time is off).
check(Timing::pickCrossing(['a' => 26, 'b' => 763, 'c' => 1392], null) === 'a' && Timing::pickCrossing(['a' => 131, 'b' => 1936], 'b') === 'a',
	'pick a crossing: a clear lap time fit, or a close one with the next far off even against the count');
check(Timing::pickCrossing(['a' => 1606, 'b' => 3481], 'b') === null && Timing::pickCrossing(['a' => 141, 'b' => 211], 'b') === 'b'
	&& Timing::pickCrossing(['a' => null, 'b' => null], null) === null,
	'pick a crossing: a weak fit that disagrees with the count picks none; with no clear fit the count decides; neither, none');
$upEnd = 1_000_000_000;
check(Timing::unpairedPlan(null, $upEnd, 20000, false, $upEnd, 300000) === 'fill' && Timing::unpairedPlan($upEnd + 30000, $upEnd, 20000, false, $upEnd, 300000) === 'leave'
	&& Timing::unpairedPlan($upEnd - 90000, $upEnd, 20000, false, $upEnd + 200000, 300000) === 'wait' && Timing::unpairedPlan($upEnd - 90000, $upEnd, 20000, false, $upEnd + 300000, 300000) === 'fill'
	&& Timing::unpairedPlan($upEnd - 90000, $upEnd, 20000, true, $upEnd, 300000) === 'fill',
	'an unpaired lap fills in order with official timing quiet, stays off once official timing is past it, and after a hole waits (on the server\'s clock) for its crossing');
// ── Which lap a stop goes on: the lap whose (previous crossing, its crossing] holds it ──
check(Telemetry::stopRowIndex([100, 200, 300], 250) === 2 && Telemetry::stopRowIndex([100, 200, 300], 150) === 1, 'stop lap: the lap whose interval holds the stop');
check(Telemetry::stopRowIndex([100, 200, 300], 200) === 1, 'stop lap: a stop exactly at a crossing belongs to the lap that crossing ends');
check(Telemetry::stopRowIndex([100, 200, 300], 301) === null, 'stop lap: after the last crossing it waits for the next lap');
check(Telemetry::stopRowIndex([100, null, 300], 250) === 2 && Telemetry::stopRowIndex([100, null, 300], 50) === 0, 'stop lap: rows with no crossing are skipped');

// Race1 at COTA, box past the line. Official timing posts the laps; the bridge sends laps, samples, refuels and stops.
$sCar = $a->insert('assets', ['kind' => 'car', 'nickname' => '979s', 'base_km' => 0, 'podium_device' => 'STOPKEY', 'podium_fuel_used_channel' => 'calc_fuel_used_l']);
$sEntry = $a->insert('event_entries', ['event_id' => $tmEvent, 'asset_id' => $sCar, 'race_number' => '979']);
$S0 = $T - 1_800_000;
$sPlan = $a->insert('strategy_plans', ['event_id' => $tmEvent, 'entry_id' => $sEntry, 'name' => 'Stops', 'race_length_ms' => 3600000,
	'tank_capacity_l' => 100, 'fuel_per_lap_l' => 2.5, 'target_lap_ms' => 100000, 'timing_fill' => 1,
	'telemetry_fill' => 1, 'telemetry_from_at' => Telemetry::dt($S0 + 60000)]);
$sRows = fn () => array_map(fn ($r) => [(int) $r['seq'], (int) $r['is_pit'], (int) $r['telemetry_pit']],
	$a->all('SELECT seq, is_pit, telemetry_pit FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND deleted_at IS NULL ORDER BY seq', ['p' => $sPlan]));
$sTicked = fn () => array_values(array_map(fn ($r) => $r[0], array_filter($sRows(), fn ($r) => $r[1] === 1)));
// Official lap n crosses at S0 + n × 100 s.
$sOfficial = fn (int ...$ns) => (new Timing($a))->record($a->find('strategy_plans', $sPlan), $sCar, '979', 'rm:stop:1', 'Race',
	array_map(fn ($n) => ['lap' => $n, 'lap_ms' => 100000, 'total_ms' => $n * 100000, 'crossed_ms' => $S0 + $n * 100000], $ns));
$sStats = fn (float $refuels) => ['calc_fuel_used_l' => ['min' => 0.4, 'max' => 9.0, 'avg' => 4, 'first' => 9.0, 'last' => 0.4, 'n' => 1000],
	'calc_fuel_trusted' => ['min' => 1, 'max' => 1, 'avg' => 1, 'first' => 1, 'last' => 1, 'n' => 1000], 'calc_fuel_refuels' => $counter($refuels)];
// A telemetry lap the logger timed off the official line (no pairing): it fills the next row in order.
$sLap = fn (int $n, int $endMs, float $refuels) => ['kind' => 'lap', 'lap' => $n, 'lap_time_s' => 100.0, 'start_utc' => $endMs - 100000, 'end_utc' => $endMs,
	'partial' => false, 'laps_skipped' => 0, 'stats' => $sStats($refuels)];
$sSample = fn (int $at, float $refuels) => ['kind' => 'sample', 'utc' => $at, 'data' => ['calc_fuel_refuels' => $refuels, 'calc_fuel_used_l' => 1.0, 'calc_fuel_trusted' => 1]];
$sStop = fn (int $start, int $end, bool $refuel = true) => ['kind' => 'pit_stop', 'start_utc' => $start, 'end_utc' => $end, 'refuel' => $refuel, 'refuel_count' => 1,
	'trusted' => true, 'used_before_l' => 9.0, 'dist_from_line_m' => 20.0];
$tA->ingest(['event_device_id' => 'ed-stop', 'items' => [['kind' => 'session', 'device' => ['id' => 'STOPKEY', 'streamingKey' => 'STOPKEY']],
	$sLap(0, $S0 + 50000, 0)]]);   // before fill: the count to compare the next lap with
$sOfficial(1, 2, 3);
check($sRows() === [[1, 0, 0], [2, 0, 0], [3, 0, 0]], 'stop lap: (setup) official laps 1 to 3');

// The refuel happened 20 s after lap 3 crossed (box past the line): it belongs to lap 4, which hasn't posted.
// Telemetry's lap with the refuel is off the official crossings and lands on row 1 in order: that row is not the stop.
$tA->ingest(['event_device_id' => 'ed-stop', 'items' => [$sSample($S0 + 310000, 0), $sSample($S0 + 320000, 1), $sLap(1, $S0 + 430000, 1)]]);
check($sTicked() === [], 'stop lap: a refuel after the last crossing ticks nothing yet, whichever row its telemetry lap filled');
$sOfficial(4);
check($sTicked() === [4] && $sRows()[3] === [4, 1, 1], 'stop lap: box past the line, the refuel goes on the next lap to post (the long lap)');
// The bridge's pit_stop item for the same stop: same lap, ticked once.
$tA->ingest(['event_device_id' => 'ed-stop', 'items' => [$sStop($S0 + 305000, $S0 + 340000)]]);
check($sTicked() === [4], 'stop lap: the refuel and the pit_stop of one stop tick one lap once');

// Box before the line: the car stops, then crosses. The stop is inside the lap that crossing ends.
$sOfficial(5, 6);
$tA->ingest(['event_device_id' => 'ed-stop', 'items' => [$sStop($S0 + 560000, $S0 + 590000)]]);
check($sTicked() === [4, 6], 'stop lap: box before the line, the stop goes on the lap whose crossing follows it');
// A stop that starts exactly at a crossing belongs to the lap that crossing ends.
$sOfficial(7, 8, 9);
$tA->ingest(['event_device_id' => 'ed-stop', 'items' => [$sStop($S0 + 800000, $S0 + 830000)]]);
check($sTicked() === [4, 6, 8], 'stop lap: a stop at the crossing goes on the lap ending there');
// A refuel arriving after the long lap has posted goes straight onto it.
$sOfficial(10, 11, 12);
$tA->ingest(['event_device_id' => 'ed-stop', 'items' => [$sSample($S0 + 1010000, 1), $sSample($S0 + 1020000, 2), $sLap(2, $S0 + 1150000, 2)]]);
check($sTicked() === [4, 6, 8, 11], 'stop lap: a refuel after its lap posted ticks that lap at once');
// The crew unticks it; the bridge's stop for that refuel then arrives (its times put it a lap earlier): no tick comes back.
$a->execute('UPDATE strategy_laps SET is_pit = 0, telemetry_pit_crew = 1 WHERE team_id = :team_id AND plan_id = :p AND seq = 11', ['p' => $sPlan]);
$tA->ingest(['event_device_id' => 'ed-stop', 'items' => [$sStop($S0 + 990000, $S0 + 998000)]]);
check($sTicked() === [4, 6, 8], 'stop lap: a refuel the crew unticked is not ticked again when its bridge stop comes late');
$a->execute('UPDATE strategy_laps SET is_pit = 1, telemetry_pit_crew = 0 WHERE team_id = :team_id AND plan_id = :p AND seq = 11', ['p' => $sPlan]);
// The crew already ticked the long lap: no second tick, and the tick stays theirs.
$sOfficial(13, 14);
$a->execute('UPDATE strategy_laps SET is_pit = 1 WHERE team_id = :team_id AND plan_id = :p AND seq = 13', ['p' => $sPlan]);
$tA->ingest(['event_device_id' => 'ed-stop', 'items' => [$sSample($S0 + 1220000, 2), $sSample($S0 + 1230000, 3), $sLap(3, $S0 + 1360000, 3), $sStop($S0 + 1215000, $S0 + 1250000)]]);
check($sTicked() === [4, 6, 8, 11, 13] && $sRows()[12] === [13, 1, 0], 'stop lap: a lap the crew ticked is not ticked again and stays the crew\'s');
check((int) $a->value('SELECT COUNT(*) FROM telemetry_pit_stops WHERE team_id = :team_id AND asset_id = :c AND applied_at IS NULL', ['c' => $sCar]) === 0, 'stop lap: nothing left waiting');

// Lap 14's hole again, with a refuel: the car stopped and the refuel count went up just before the link dropped
// (17:01:04, between crossings 37 and 38). The lap stays off the sheet, but its refuel is kept and ticks 38.
[$pdCar, $pd, $pdAt] = $prSetup('PRDKEY', '8814', '17:10:19.220');
$prReplay('PRDKEY', '8814', $pdCar, $pd, $pdAt, [
	['x', 36, 149225, '16:56:12.334'], ['x', 37, 148467, '16:58:41.371'], ['x', 38, 149666, '17:01:10.343'], ['x', 39, 147791, '17:03:37.393'],
	['x', 40, 149336, '17:06:06.694'], ['x', 41, 151403, '17:08:38.080'],
	['t', 11, 149.268, '16:56:17.992', 0.205], ['t', 12, 148.41, '17:00:19.371', 139.95, ['partial' => true]],
	['t', 14, 151.272, '17:05:14.475', 250.199, ['laps_skipped' => 1, 'stats' => $refuelStats(16.1, 0.4, 1), 'sample' => ['calc_fuel_refuels' => 1]]],
	['t', 16, 151.272, '17:10:19.220', 304.745, ['laps_skipped' => 1]],
]);
$pdRows = $prRows($pd);
check($prLogger($pdRows, [38, 39]) === [null, null] && (int) $pdRows[38]['is_pit'] === 1 && (int) $pdRows[39]['is_pit'] === 0
	&& (int) $a->value("SELECT COUNT(*) FROM telemetry_pit_stops WHERE team_id = :team_id AND asset_id = :c AND source = 'refuel' AND applied_at IS NOT NULL", ['c' => $pdCar]) === 1,
	'a lap left off the sheet still keeps the refuel it found: the stop goes on the lap holding its time');

// Log 16 again, with official timing's crossings 40 and 41 posted together after it (a pit screen that slept):
// its end span holds both, so it waits for the span to close and pairs with 41, not with 40 for being first in.
[$peCar, $pe, $peAt] = $prSetup('PREKEY', '8815', '17:11:26.800');
$prReplay('PREKEY', '8815', $peCar, $pe, $peAt, [
	['x', 36, 149225, '16:56:12.334'], ['x', 37, 148467, '16:58:41.371'], ['x', 38, 149666, '17:01:10.343'], ['x', 39, 147791, '17:03:37.393'],
	['x', 40, 149336, '17:06:06.694', ['post' => '17:10:30.000']], ['x', 41, 151403, '17:08:38.080', ['post' => '17:10:30.000']],
	['x', 42, 148851, '17:11:08.350'],
	['t', 11, 149.268, '16:56:17.992', 0.205], ['t', 12, 148.41, '17:00:19.371', 139.95, ['partial' => true]],
	['t', 14, 151.272, '17:05:14.475', 250.199, ['laps_skipped' => 1]], ['t', 16, 151.272, '17:10:19.220', 304.745, ['laps_skipped' => 1]],
	['t', 17, 148.848, '17:11:26.800', 61.426],
]);
check($prLogger($prRows($pe), range(36, 42)) === [11, null, null, null, null, 16, 17],
	'crossings posted together after the lap: it pairs with the one it ended at (' . json_encode($prLogger($prRows($pe), range(36, 42))) . ')');

// Log 45: 751 s into a hole, laps_skipped 2, left off the sheet (its lap time says 72, its count 71). The car stopped
// at lap 70 and the refuel count went 20 -> 21 at 18:24:55, before the hole: that stop is kept and ticks 70.
[$pfCar, $pf, $pfAt] = $prSetup('PRFKEY', '8816', '18:44:23.074');
$pfFuel = fn (float $used, float $refuels) => ['calc_fuel_used_l' => $counter($used), 'calc_fuel_trusted' => $counter(1), 'calc_fuel_refuels' => $counter($refuels)];
$prReplay('PRFKEY', '8816', $pfCar, $pf, $pfAt, [
	['x', 64, 152063, '18:10:34.375'], ['x', 65, 152153, '18:13:06.408'], ['x', 66, 151190, '18:15:37.371'], ['x', 67, 151779, '18:18:09.398'],
	['x', 68, 150777, '18:20:38.949'], ['x', 69, 159096, '18:23:18.109'], ['x', 70, 275654, '18:27:54.379'], ['x', 71, 266109, '18:32:21.528'],
	['x', 72, 237243, '18:36:18.384'], ['x', 73, 158181, '18:38:56.414'], ['x', 74, 155050, '18:41:31.631'], ['x', 75, 151113, '18:44:01.417'],
	['t', 38, 152.07, '18:10:41.206', 2.358, ['stats' => $pfFuel(20.0, 20)]],
	['t', 42, 150.66, '18:22:27.068', 115.25, ['partial' => true, 'stats' => $pfFuel(29.1, 20)]],
	['t', 45, 226.818, '18:38:02.484', 751.264, ['laps_skipped' => 2, 'stats' => $refuelStats(29.1, 0.1, 21),
		'samples' => [['18:24:55.432', ['LapCount' => 42, 'calc_fuel_refuels' => 21]]], 'sample' => ['calc_fuel_refuels' => 21]]],
	['t', 47, 154.908, '18:43:17.773', 306.678, ['laps_skipped' => 1, 'stats' => $pfFuel(4.0, 21)]],
	['t', 48, 151.23, '18:44:23.074', 63.562, ['stats' => $pfFuel(6.5, 21)]],
]);
$pfRows = $prRows($pf);
check($prLogger($pfRows, [70, 71, 72, 74, 75]) === [null, null, null, 47, 48] && (int) $pfRows[70]['is_pit'] === 1
	&& (int) $a->value("SELECT COUNT(*) FROM telemetry_pit_stops WHERE team_id = :team_id AND asset_id = :c AND source = 'refuel' AND applied_at IS NOT NULL", ['c' => $pfCar]) === 1,
	'a lap left off the sheet after skipped laps keeps the refuel whose count went up before the hole: lap 70 is the stop ('
	. json_encode($prLogger($pfRows, [70, 71, 72, 74, 75])) . ' pit70=' . $pfRows[70]['is_pit'] . ')');
check((int) $a->value(
	'SELECT COUNT(*) FROM telemetry_laps tl WHERE tl.team_id = :team_id AND tl.asset_id = :c AND tl.lap_no = 45', ['c' => $pfCar]) === 1
	&& (new \ReflectionMethod(Telemetry::class, 'pendingLaps'))->invoke($tA, $a->find('strategy_plans', $pf), $pfCar) === [],
	'a lap official timing has crossed well past is no longer re-tried with each batch');
// The stop's time within its lap goes on the row it lands on (for the burn split), and each stop record names that row.
$sStamp = fn (int $seq) => $a->one('SELECT id, stop_offset_ms, stop_ms FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND seq = :s', ['p' => $sPlan, 's' => $seq]);
$sRecs = fn (string $rowId) => $a->all('SELECT source, refuel_count, used_after_l FROM telemetry_pit_stops WHERE team_id = :team_id AND asset_id = :c AND strategy_lap_id = :r ORDER BY start_at', ['c' => $sCar, 'r' => $rowId]);
$r4 = $sStamp(4);
check([(int) $r4['stop_offset_ms'], (int) $r4['stop_ms']] === [5000, 35000], 'stop time: the long lap gets the bridge stop\'s time, 5 s after the line and 35 s stopped');
$recs4 = $sRecs($r4['id']);
check(count($recs4) === 1 && $recs4[0]['source'] === 'bridge' && (int) $recs4[0]['refuel_count'] === 1, 'stop time: the refuel kept first becomes the bridge stop\'s record, which names the row it went on');
$r6 = $sStamp(6);
check([(int) $r6['stop_offset_ms'], (int) $r6['stop_ms']] === [60000, 30000], 'stop time: box before the line, 60 s into the lap');
$r13 = $sStamp(13);
check([(int) $r13['stop_offset_ms'], (int) $r13['stop_ms']] === [15000, 35000], 'stop time: kept on a lap the crew ticked too');
$recs13 = $sRecs($r13['id']);
check(count($recs13) === 1 && $recs13[0]['source'] === 'bridge' && (int) $recs13[0]['refuel_count'] === 3 && (float) $recs13[0]['used_after_l'] === 0.4,
	'stop time: a refuel inside the bridge\'s stop keeps its count and fuel after on that one record');
check($sStamp(5)['stop_offset_ms'] === null, 'stop time: none on a lap with no stop');

// Undo last refuel: a refuel still waiting for its lap is cancelled.
$sStatsU = fn (float $refuels, float $undone) => $sStats($refuels) + ['calc_fuel_undone' => $counter($undone)];
$sLapU = fn (int $n, int $endMs, float $refuels, float $undone) => ['stats' => $sStatsU($refuels, $undone)] + $sLap($n, $endMs, $refuels);
$tA->ingest(['event_device_id' => 'ed-stop', 'items' => [$sSample($S0 + 1410000, 3), $sSample($S0 + 1420000, 4), $sLapU(4, $S0 + 1530000, 4, 0)]]);
check((int) $a->value('SELECT COUNT(*) FROM telemetry_pit_stops WHERE team_id = :team_id AND asset_id = :c AND applied_at IS NULL', ['c' => $sCar]) === 1, 'undo: (setup) a refuel waiting for lap 15');
$tA->ingest(['event_device_id' => 'ed-stop', 'items' => [$sLapU(5, $S0 + 1630000, 4, 1)]]);
$sOfficial(15, 16);
check($sTicked() === [4, 6, 8, 11, 13], 'undo: a waiting refuel that was undone never ticks its lap');
check((int) $a->value('SELECT COUNT(*) FROM telemetry_pit_stops WHERE team_id = :team_id AND asset_id = :c AND applied_at IS NULL', ['c' => $sCar]) === 0, 'undo: the undone refuel no longer waits');
// A refuel put on an official-only row (not the row its telemetry lap filled) is found through its record and unticked.
$sOfficial(17, 18);
$tA->ingest(['event_device_id' => 'ed-stop', 'items' => [$sSample($S0 + 1710000, 4), $sSample($S0 + 1720000, 5), $sLapU(6, $S0 + 1830000, 5, 1)]]);
check($sTicked() === [4, 6, 8, 11, 13, 18], 'undo: (setup) the refuel ticked lap 18');
$tA->ingest(['event_device_id' => 'ed-stop', 'items' => [$sLapU(7, $S0 + 1930000, 5, 2)]]);
check($sTicked() === [4, 6, 8, 11, 13], 'undo: the stop is found through its record and unticked');

// A stop behind a row with no crossing time waits, and after a while the sheet says so on that row.
$a->insert('strategy_laps', ['plan_id' => $sPlan, 'seq' => 19, 'flag' => 'G']);
$a->insert('strategy_laps', ['plan_id' => $sPlan, 'seq' => 20, 'flag' => 'G', 'entered_ms' => $S0 + 2_100_000]);
$wStop = fn (int $start, string $created) => $a->insert('telemetry_pit_stops', ['session_id' => $a->value('SELECT id FROM telemetry_sessions WHERE team_id = :team_id AND asset_id = :c LIMIT 1', ['c' => $sCar]), 'asset_id' => $sCar, 'source' => 'bridge',
	'start_at' => Telemetry::dt($start), 'end_at' => Telemetry::dt($start + 30000), 'created_at' => $created]);
$wNote = fn () => $a->value('SELECT notes FROM strategy_laps WHERE team_id = :team_id AND plan_id = :p AND seq = 19', ['p' => $sPlan]);
$wFresh = $wStop($S0 + 2_050_000, gmdate('Y-m-d H:i:s'));
(new Telemetry($a))->applyPitStops($sCar);
check($wNote() === null && $sTicked() === [4, 6, 8, 11, 13], 'stop waiting: a new stop behind a row with no crossing waits, no note yet');
$a->execute('UPDATE telemetry_pit_stops SET created_at = UTC_TIMESTAMP() - INTERVAL 10 MINUTE WHERE id = :id AND team_id = :team_id', ['id' => $wFresh]);
(new Telemetry($a))->applyPitStops($sCar);
check(is_string($wNote()) && str_contains($wNote(), 'waits: this lap has no crossing time') && $sTicked() === [4, 6, 8, 11, 13], 'stop waiting: after 5 minutes the row it waits behind says so');
$a->execute('UPDATE strategy_laps SET entered_ms = :at WHERE team_id = :team_id AND plan_id = :p AND seq = 19', ['p' => $sPlan, 'at' => $S0 + 2_000_000]);
(new Telemetry($a))->applyPitStops($sCar);
check($wNote() === null && $sTicked() === [4, 6, 8, 11, 13, 20], 'stop waiting: once the row gets a crossing the stop is placed and the note goes');

// The clock offset (the car's clock less official timing's) is from the latest matched laps, not from before the race.
$ocCar = $a->insert('assets', ['kind' => 'car', 'nickname' => 'oc', 'base_km' => 0]);
$ocLap = fn (int $n, int $at, int $offset) => $a->insert('timing_laps', ['asset_id' => $ocCar, 'session_key' => 'rm:oc', 'car_number' => '1', 'lap_no' => $n, 'lap_ms' => 100000,
	'crossed_at' => Telemetry::dt($at), 'clock_offset_ms' => $offset], false);
$ocLap(1, $T - 9_000_000, 0);
for ($i = 2; $i <= 6; $i++) { $ocLap($i, $T - 4_000_000 + $i * 100000, 12000); }
check((new Timing($a))->latestClockOffset($ocCar) === 12000, 'clock offset: the median of the latest matched laps');
check((new Timing($a))->latestClockOffset($sCar) === 0 && (new Timing($a))->latestClockOffset(Uuid::v7()) === 0, 'clock offset: none matched is 0');

// More laps waiting than one batch re-tries: the newest are tried, oldest first among them, so laps that can't be placed
// don't keep a new one from filling.
$pgSession = $a->value('SELECT id FROM telemetry_sessions WHERE team_id = :team_id AND asset_id = :c LIMIT 1', ['c' => $pfCar]);
$pgBase = $pfAt('18:50:00.000');
for ($n = 0; $n <= Telemetry::PENDING_MAX; $n++) {
	$a->insert('telemetry_laps', ['session_id' => $pgSession, 'asset_id' => $pfCar, 'bridge_id' => '', 'lap_no' => 1000 + $n, 'lap_ms' => 150000,
		'end_at' => Telemetry::dt($pgBase + $n * 1000), 'partial' => 0, 'laps_skipped' => 0], false);
}
$pgPending = array_map(fn ($l) => (int) $l['lap_no'], (new \ReflectionMethod(Telemetry::class, 'pendingLaps'))->invoke($tA, $a->find('strategy_plans', $pf), $pfCar));
check(count($pgPending) === Telemetry::PENDING_MAX && $pgPending[0] === 1001 && end($pgPending) === 1000 + Telemetry::PENDING_MAX,
	'past the retry cap the newest laps are re-tried, in order, and the oldest waits (' . ($pgPending[0] ?? '-') . '..' . (end($pgPending) ?: '-') . ')');

echo "{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
