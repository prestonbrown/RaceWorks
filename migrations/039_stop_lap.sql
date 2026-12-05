-- 039_stop_lap.sql — refuels the refuel count found are kept as stops too
-- (source 'refuel'; the bridge's own pit_stop items are 'bridge'), so both
-- are put on a lap by the same rule, the one holding the stop's time, and
-- one stop seen both ways ticks one lap. used_after_l is the fuel count
-- after the fill, for the row the stop lands on.

ALTER TABLE telemetry_pit_stops ADD COLUMN source VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'bridge' AFTER bridge_id;
ALTER TABLE telemetry_pit_stops ADD COLUMN used_after_l DECIMAL(6,2) NULL AFTER used_before_l;

-- The row a stop went on (also when a crew tick there won), and on that row
-- the stop's time within its lap: from the line before to the car stopping
-- (stop_offset_ms) and how long it stood (stop_ms). The sheet splits the lap's
-- fuel burn at it, so fuel left is the fuel as the car crosses the line.
ALTER TABLE telemetry_pit_stops ADD COLUMN strategy_lap_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER used_after_l;
ALTER TABLE strategy_laps ADD COLUMN stop_offset_ms INT NULL;
ALTER TABLE strategy_laps ADD COLUMN stop_ms INT NULL AFTER stop_offset_ms;
