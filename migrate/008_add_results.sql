--
-- Migration 008: Keep each player's result of each match.
--
-- A frag says who shot down whom, and nothing of what else a match is played
-- for. Aces: Wind in the Wires scores patrols held, balloons, bombing and
-- assists, and its leaderboard is by points.
--
-- Run once against the production database, after 007 and before the code that
-- reads the table is deployed:
--   mysql -u <user> -p quetoo_stats < migrate/008_add_results.sql
--

USE quetoo_stats;

-- One row per human player per match: their line of the scoreboard as the match
-- ended, or as they left it. A product whose matches are played for points
-- posts these, and is ranked by them; one that posts none is ranked by frags.
-- `points` and `frags` may be negative, as a team kill costs both. `duration`
-- is the seconds that the player was in play.
CREATE TABLE IF NOT EXISTS results (
  id              BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
  ts              TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  match_id        CHAR(36)             NULL,
  server_ip       VARCHAR(45)          NULL,
  server_port     SMALLINT UNSIGNED    NULL,
  server_hostname VARCHAR(255)         NULL,
  product         VARCHAR(32)      NOT NULL DEFAULT 'quetoo',
  level           VARCHAR(64)      NOT NULL,
  player          VARCHAR(64)      NOT NULL,
  player_guid     CHAR(64)         NOT NULL,
  team            VARCHAR(64)          NULL,
  points          INT              NOT NULL DEFAULT 0,
  objectives      INT              NOT NULL DEFAULT 0,
  frags           INT              NOT NULL DEFAULT 0,
  assists         INT              NOT NULL DEFAULT 0,
  deaths          INT              NOT NULL DEFAULT 0,
  duration        INT UNSIGNED     NOT NULL DEFAULT 0,
  `time`          INT UNSIGNED         NULL,

  PRIMARY KEY (id),
  INDEX idx_match_id     (match_id),
  INDEX idx_player_guid  (player_guid),
  INDEX idx_ts           (ts),
  INDEX idx_product_time (product, `time`)
) ENGINE=InnoDB;
