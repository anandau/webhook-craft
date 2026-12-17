<?php
/**
 * Database schema.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Infrastructure\Persistence;

/**
 * Per-site tables and their ordered migrations (ARCHITECTURE.md §11, §15; ADR-0015).
 *
 * - Tables are `{$wpdb->prefix}webhook_craft_*`, InnoDB, with the WordPress charset and
 *   collation. IDs are BIGINT UNSIGNED, times are UTC DATETIME, JSON and ciphertexts are
 *   LONGTEXT. There are no foreign keys and no database JSON operators.
 * - Each migration is applied once, in order, and recorded in `webhook_craft_db_version`
 *   only after it succeeds. A migration's statements are dbDelta-compatible, so re-running an
 *   interrupted step is safe.
 * - Checkpoint 2A adds the flow, revision and credential tables. The delivery and attempt
 *   tables are added by later migrations with the code that uses them.
 */
final class Schema {

	public const FLOWS       = 'webhook_craft_flows';
	public const REVISIONS   = 'webhook_craft_flow_revisions';
	public const CREDENTIALS = 'webhook_craft_credentials';

	/**
	 * The schema version this code needs.
	 */
	public const VERSION = 1;

	/**
	 * Tables that must exist once each version is applied.
	 *
	 * @return array<int, list<string>>
	 */
	public static function tables_by_version(): array {
		return array(
			1 => array( self::FLOWS, self::REVISIONS, self::CREDENTIALS ),
		);
	}

	/**
	 * The dbDelta statements of one migration.
	 *
	 * @param int    $version         Migration version.
	 * @param string $prefix          Table prefix.
	 * @param string $charset_collate WordPress charset and collation clause.
	 * @return list<string>
	 */
	public static function migration( int $version, string $prefix, string $charset_collate ): array {
		if ( 1 !== $version ) {
			return array();
		}

		$flows       = $prefix . self::FLOWS;
		$revisions   = $prefix . self::REVISIONS;
		$credentials = $prefix . self::CREDENTIALS;

		return array(
			"CREATE TABLE {$flows} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  name varchar(191) NOT NULL,
  enabled tinyint(1) unsigned NOT NULL DEFAULT 0,
  active_revision_id bigint(20) unsigned DEFAULT NULL,
  draft_cipher longtext DEFAULT NULL,
  lock_version int(10) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  deleted_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  KEY enabled_deleted (enabled,deleted_at)
) ENGINE=InnoDB {$charset_collate};",
			"CREATE TABLE {$revisions} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  flow_id bigint(20) unsigned NOT NULL,
  revision_no int(10) unsigned NOT NULL,
  trigger_id varchar(100) NOT NULL,
  schema_version smallint(5) unsigned NOT NULL,
  definition_cipher longtext NOT NULL,
  checksum char(64) NOT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY flow_revision (flow_id,revision_no),
  KEY trigger_flow (trigger_id,flow_id)
) ENGINE=InnoDB {$charset_collate};",
			"CREATE TABLE {$credentials} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  name varchar(191) NOT NULL,
  type varchar(32) NOT NULL,
  public_config_json longtext NOT NULL,
  secret_cipher longtext NOT NULL,
  key_version varchar(32) NOT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  revoked_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid)
) ENGINE=InnoDB {$charset_collate};",
		);
	}
}
