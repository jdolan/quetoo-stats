--
-- Migration 007: Say which product each event, and each client session, came from.
--
-- Aces: Wind in the Wires posts its frags through the same game code as Quetoo
-- does, and the two would share one leaderboard. A server now names its product
-- in the X-Quetoo-Product header, as its game module does. A server that names
-- none is older than the header, and is Quetoo's, as is every row before this.
--
-- `mod` and `weapon` mean what the product's own game says that they mean, so
-- neither may be read across products.
--
-- Run once against the production database, before the code that writes the
-- column is deployed:
--   mysql -u <user> -p quetoo_stats < migrate/007_add_product.sql
--

USE quetoo_stats;

ALTER TABLE frags
  ADD COLUMN product VARCHAR(32) NOT NULL DEFAULT 'quetoo' AFTER server_hostname,
  ADD INDEX idx_product_time (product, `time`);

ALTER TABLE captures
  ADD COLUMN product VARCHAR(32) NOT NULL DEFAULT 'quetoo' AFTER server_hostname,
  ADD INDEX idx_product_time (product, `time`);

ALTER TABLE matches
  ADD COLUMN product VARCHAR(32) NOT NULL DEFAULT 'quetoo' AFTER server_hostname,
  ADD INDEX idx_product (product);

-- A client names the product that its session began in, which may be either
-- one's build. It says nothing of the player.
ALTER TABLE sessions
  ADD COLUMN product VARCHAR(32) NOT NULL DEFAULT 'quetoo' AFTER date;
