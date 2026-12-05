-- 041_stop_time.sql — the row a stop went on (also when a crew tick there
-- won), and on that row the stop's time within its lap: from the line before
-- to the car stopping (stop_offset_ms) and how long it stood (stop_ms). The
-- sheet splits the pit lap's fuel burn at it, so fuel left is the fuel as the
-- car crosses the line.

ALTER TABLE telemetry_pit_stops ADD COLUMN strategy_lap_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER used_after_l;
ALTER TABLE strategy_laps ADD COLUMN stop_offset_ms INT NULL;
ALTER TABLE strategy_laps ADD COLUMN stop_ms INT NULL AFTER stop_offset_ms;
