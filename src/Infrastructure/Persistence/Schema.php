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
 *   collation. IDs are BIGINT UNSIGNED, times are UTC DATETIME, JSON is LONGTEXT.
 *   Ciphertexts are ASCII LONGTEXT with a binary collation, so comparisons are byte for byte.
 *   There are no foreign keys and no database JSON operators.
 * - After each migration, the migrator checks every table against expected(): engine,
 *   column types and attributes, full-column indexes and the binary cipher columns.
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
	 * The structure each table must have once the current version is applied: every column
	 * with its type, length, sign, nullability and auto-increment; the binary cipher columns;
	 * and every index with its uniqueness and full (not prefix) columns.
	 *
	 * @return array<string, array{columns: array<string, array{type: string, length: int|null, unsigned: bool, nullable: bool, auto_increment: bool}>, binary: list<string>, indexes: array<string, array{unique: bool, columns: list<string>}>}>
	 */
	public static function expected(): array {
		$id       = self::column( 'bigint', null, 'unsigned', 'auto_increment' );
		$bigint   = self::column( 'bigint', null, 'unsigned' );
		$datetime = self::column( 'datetime', null );
		$uuid     = self::column( 'char', 36 );
		$name     = self::column( 'varchar', 191 );
		$text     = self::column( 'longtext', null );

		return array(
			self::FLOWS       => array(
				'columns' => array(
					'id'                 => $id,
					'uuid'               => $uuid,
					'name'               => $name,
					'enabled'            => self::column( 'tinyint', null, 'unsigned' ),
					'active_revision_id' => self::column( 'bigint', null, 'unsigned', 'null' ),
					'draft_cipher'       => self::column( 'longtext', null, 'null' ),
					'lock_version'       => self::column( 'int', null, 'unsigned' ),
					'created_by'         => $bigint,
					'updated_by'         => $bigint,
					'created_at'         => $datetime,
					'updated_at'         => $datetime,
					'deleted_at'         => self::column( 'datetime', null, 'null' ),
				),
				'binary'  => array( 'draft_cipher' ),
				'indexes' => array(
					'PRIMARY'         => self::index( true, 'id' ),
					'uuid'            => self::index( true, 'uuid' ),
					'enabled_deleted' => self::index( false, 'enabled', 'deleted_at' ),
				),
			),
			self::REVISIONS   => array(
				'columns' => array(
					'id'                => $id,
					'flow_id'           => $bigint,
					'revision_no'       => self::column( 'int', null, 'unsigned' ),
					'trigger_id'        => self::column( 'varchar', 100 ),
					'schema_version'    => self::column( 'smallint', null, 'unsigned' ),
					'definition_cipher' => $text,
					'checksum'          => self::column( 'char', 64 ),
					'created_by'        => $bigint,
					'created_at'        => $datetime,
				),
				'binary'  => array( 'definition_cipher' ),
				'indexes' => array(
					'PRIMARY'       => self::index( true, 'id' ),
					'flow_revision' => self::index( true, 'flow_id', 'revision_no' ),
					'trigger_flow'  => self::index( false, 'trigger_id', 'flow_id' ),
				),
			),
			self::CREDENTIALS => array(
				'columns' => array(
					'id'                 => $id,
					'uuid'               => $uuid,
					'name'               => $name,
					'type'               => self::column( 'varchar', 32 ),
					'public_config_json' => $text,
					'secret_cipher'      => $text,
					'key_version'        => self::column( 'varchar', 32 ),
					'created_by'         => $bigint,
					'created_at'         => $datetime,
					'updated_at'         => $datetime,
					'revoked_at'         => self::column( 'datetime', null, 'null' ),
				),
				'binary'  => array( 'secret_cipher' ),
				'indexes' => array(
					'PRIMARY' => self::index( true, 'id' ),
					'uuid'    => self::index( true, 'uuid' ),
				),
			),
		);
	}

	/**
	 * A column description.
	 *
	 * @param string   $type     Data type, as information_schema names it.
	 * @param int|null $length   Character length for CHAR and VARCHAR; null otherwise.
	 * @param string   ...$flags Any of `unsigned`, `null` (nullable) and `auto_increment`.
	 * @return array{type: string, length: int|null, unsigned: bool, nullable: bool, auto_increment: bool}
	 */
	private static function column( string $type, ?int $length, string ...$flags ): array {
		return array(
			'type'           => $type,
			'length'         => $length,
			'unsigned'       => in_array( 'unsigned', $flags, true ),
			'nullable'       => in_array( 'null', $flags, true ),
			'auto_increment' => in_array( 'auto_increment', $flags, true ),
		);
	}

	/**
	 * An index description.
	 *
	 * @param bool   $unique     Whether it is unique.
	 * @param string ...$columns Columns, in order.
	 * @return array{unique: bool, columns: list<string>}
	 */
	private static function index( bool $unique, string ...$columns ): array {
		return array(
			'unique'  => $unique,
			'columns' => array_values( $columns ),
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
  draft_cipher longtext CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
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
  definition_cipher longtext CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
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
  secret_cipher longtext CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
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
