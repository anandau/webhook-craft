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
 * - Version 1 (checkpoint 2A) adds the flow, revision and credential tables; version 2
 *   (checkpoint 2B) the delivery table; version 3 (checkpoint 2C) the attempt table.
 * - Version 4 (checkpoint 5A, ADR-0027) adds the delivery table's `parent` index, which
 *   retention uses to find a delivery's replays. It repeats the delivery table's statement, so
 *   dbDelta adds only the missing index to an existing table, and a new site gets the index
 *   from version 2 already. expected() is therefore checked for every table from the version
 *   that creates it.
 * - Version 5 (checkpoint 5B, ADR-0028) adds the delivery table's `data_subject_cipher`, the
 *   vault-encrypted data subject identity, the same way, and the reveal audit table.
 * - Version 6 (checkpoint 6A, ADR-0029) adds the agent audit table and the agent quota table,
 *   whose primary key is the user and the calendar minute, so one statement counts a call.
 * - Version 7 (checkpoint 7A, ADR-0032) adds the AI request table: one row per assistant
 *   request, with the outcome, provider and token counts, never the prompt or the reply. The
 *   hourly limit (D96) counts these rows.
 */
final class Schema {

	public const FLOWS       = 'webhook_craft_flows';
	public const REVISIONS   = 'webhook_craft_flow_revisions';
	public const DELIVERIES  = 'webhook_craft_deliveries';
	public const ATTEMPTS    = 'webhook_craft_attempts';
	public const CREDENTIALS = 'webhook_craft_credentials';
	public const REVEALS     = 'webhook_craft_reveals';
	public const AGENT_AUDIT = 'webhook_craft_agent_audit';
	public const AGENT_QUOTA = 'webhook_craft_agent_quota';
	public const AI_REQUESTS = 'webhook_craft_ai_requests';

	/**
	 * The schema version this code needs.
	 */
	public const VERSION = 7;

	/**
	 * Tables that must exist once each version is applied.
	 *
	 * @return array<int, list<string>>
	 */
	public static function tables_by_version(): array {
		return array(
			1 => array( self::FLOWS, self::REVISIONS, self::CREDENTIALS ),
			2 => array( self::DELIVERIES ),
			3 => array( self::ATTEMPTS ),
			4 => array(),
			5 => array( self::REVEALS ),
			6 => array( self::AGENT_AUDIT, self::AGENT_QUOTA ),
			7 => array( self::AI_REQUESTS ),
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
			self::DELIVERIES  => array(
				'columns' => array(
					'id'                  => $id,
					'uuid'                => $uuid,
					'flow_id'             => $bigint,
					'revision_id'         => $bigint,
					'event_uuid'          => $uuid,
					'trigger_id'          => self::column( 'varchar', 100 ),
					'source_type'         => self::column( 'varchar', 32, 'null' ),
					'source_id'           => self::column( 'bigint', null, 'unsigned', 'null' ),
					'data_subject_ref'    => self::column( 'char', 64, 'null' ),
					'data_subject_cipher' => self::column( 'longtext', null, 'null' ),
					'is_test'             => self::column( 'tinyint', null, 'unsigned' ),
					'dedupe_hash'         => self::column( 'char', 64 ),
					'parent_delivery_id'  => self::column( 'bigint', null, 'unsigned', 'null' ),
					'replay_mode'         => self::column( 'varchar', 16, 'null' ),
					'status'              => self::column( 'varchar', 32 ),
					'request_cipher'      => self::column( 'longtext', null, 'null' ),
					'credential_id'       => self::column( 'bigint', null, 'unsigned', 'null' ),
					'idempotency_key'     => self::column( 'char', 64 ),
					'retry_mode'          => self::column( 'varchar', 16 ),
					'attempt_count'       => self::column( 'smallint', null, 'unsigned' ),
					'max_attempts'        => self::column( 'tinyint', null, 'unsigned' ),
					'next_attempt_at'     => self::column( 'datetime', null, 'null' ),
					'lease_token'         => self::column( 'char', 64, 'null' ),
					'lease_until'         => self::column( 'datetime', null, 'null' ),
					'last_http_status'    => self::column( 'smallint', null, 'unsigned', 'null' ),
					'last_error_code'     => self::column( 'varchar', 100, 'null' ),
					'created_at'          => $datetime,
					'updated_at'          => $datetime,
					'terminal_at'         => self::column( 'datetime', null, 'null' ),
					'expires_at'          => self::column( 'datetime', null, 'null' ),
				),
				'binary'  => array( 'request_cipher', 'data_subject_cipher' ),
				'indexes' => array(
					'PRIMARY'      => self::index( true, 'id' ),
					'uuid'         => self::index( true, 'uuid' ),
					'dedupe_hash'  => self::index( true, 'dedupe_hash' ),
					'status_next'  => self::index( false, 'status', 'next_attempt_at' ),
					'status_lease' => self::index( false, 'status', 'lease_until' ),
					'flow_created' => self::index( false, 'flow_id', 'created_at', 'id' ),
					'terminal'     => self::index( false, 'terminal_at', 'id' ),
					'source'       => self::index( false, 'source_type', 'source_id' ),
					'data_subject' => self::index( false, 'data_subject_ref' ),
					'parent'       => self::index( false, 'parent_delivery_id' ),
				),
			),
			self::REVEALS     => array(
				'columns' => array(
					'id'          => $id,
					'delivery_id' => $bigint,
					'user_id'     => $bigint,
					'revealed_at' => $datetime,
				),
				'binary'  => array(),
				'indexes' => array(
					'PRIMARY'  => self::index( true, 'id' ),
					'delivery' => self::index( false, 'delivery_id' ),
				),
			),
			self::AGENT_AUDIT => array(
				'columns' => array(
					'id'         => $id,
					'user_id'    => $bigint,
					'ability'    => self::column( 'varchar', 100 ),
					'outcome'    => self::column( 'varchar', 100 ),
					'target_id'  => self::column( 'bigint', null, 'unsigned', 'null' ),
					'created_at' => $datetime,
				),
				'binary'  => array(),
				'indexes' => array(
					'PRIMARY' => self::index( true, 'id' ),
					'created' => self::index( false, 'created_at' ),
				),
			),
			self::AGENT_QUOTA => array(
				'columns' => array(
					'user_id'      => $bigint,
					'window_start' => $datetime,
					'calls'        => self::column( 'int', null, 'unsigned' ),
				),
				'binary'  => array(),
				'indexes' => array(
					'PRIMARY'      => self::index( true, 'user_id', 'window_start' ),
					'window_start' => self::index( false, 'window_start' ),
				),
			),
			self::AI_REQUESTS => array(
				'columns' => array(
					'id'                => $id,
					'user_id'           => $bigint,
					'target'            => self::column( 'varchar', 20 ),
					'flow_id'           => self::column( 'bigint', null, 'unsigned', 'null' ),
					'outcome'           => self::column( 'varchar', 100 ),
					'provider'          => self::column( 'varchar', 100 ),
					'model'             => self::column( 'varchar', 191 ),
					'prompt_tokens'     => self::column( 'int', null, 'unsigned' ),
					'completion_tokens' => self::column( 'int', null, 'unsigned' ),
					'created_at'        => $datetime,
				),
				'binary'  => array(),
				'indexes' => array(
					'PRIMARY'      => self::index( true, 'id' ),
					'user_created' => self::index( false, 'user_id', 'created_at' ),
					'created'      => self::index( false, 'created_at' ),
				),
			),
			self::ATTEMPTS    => array(
				'columns' => array(
					'id'                      => $id,
					'delivery_id'             => $bigint,
					'attempt_no'              => self::column( 'smallint', null, 'unsigned' ),
					'started_at'              => $datetime,
					'finished_at'             => self::column( 'datetime', null, 'null' ),
					'outcome'                 => self::column( 'varchar', 32 ),
					'http_status'             => self::column( 'smallint', null, 'unsigned', 'null' ),
					'duration_ms'             => self::column( 'int', null, 'unsigned', 'null' ),
					'error_code'              => self::column( 'varchar', 100, 'null' ),
					'safe_message'            => self::column( 'varchar', 191, 'null' ),
					'response_excerpt_cipher' => self::column( 'longtext', null, 'null' ),
				),
				'binary'  => array( 'response_excerpt_cipher' ),
				'indexes' => array(
					'PRIMARY'          => self::index( true, 'id' ),
					'delivery_attempt' => self::index( true, 'delivery_id', 'attempt_no' ),
					'started'          => self::index( false, 'started_at' ),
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
		if ( 7 === $version ) {
			$requests = $prefix . self::AI_REQUESTS;

			return array(
				"CREATE TABLE {$requests} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  target varchar(20) NOT NULL,
  flow_id bigint(20) unsigned DEFAULT NULL,
  outcome varchar(100) NOT NULL,
  provider varchar(100) NOT NULL,
  model varchar(191) NOT NULL,
  prompt_tokens int(10) unsigned NOT NULL,
  completion_tokens int(10) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY user_created (user_id,created_at),
  KEY created (created_at)
) ENGINE=InnoDB {$charset_collate};",
			);
		}

		if ( 6 === $version ) {
			$audit = $prefix . self::AGENT_AUDIT;
			$quota = $prefix . self::AGENT_QUOTA;

			return array(
				"CREATE TABLE {$audit} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  ability varchar(100) NOT NULL,
  outcome varchar(100) NOT NULL,
  target_id bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY created (created_at)
) ENGINE=InnoDB {$charset_collate};",
				"CREATE TABLE {$quota} (
  user_id bigint(20) unsigned NOT NULL,
  window_start datetime NOT NULL,
  calls int(10) unsigned NOT NULL,
  PRIMARY KEY  (user_id,window_start),
  KEY window_start (window_start)
) ENGINE=InnoDB {$charset_collate};",
			);
		}

		if ( 3 === $version ) {
			$attempts = $prefix . self::ATTEMPTS;

			return array(
				"CREATE TABLE {$attempts} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  delivery_id bigint(20) unsigned NOT NULL,
  attempt_no smallint(5) unsigned NOT NULL,
  started_at datetime NOT NULL,
  finished_at datetime DEFAULT NULL,
  outcome varchar(32) NOT NULL,
  http_status smallint(5) unsigned DEFAULT NULL,
  duration_ms int(10) unsigned DEFAULT NULL,
  error_code varchar(100) DEFAULT NULL,
  safe_message varchar(191) DEFAULT NULL,
  response_excerpt_cipher longtext CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY delivery_attempt (delivery_id,attempt_no),
  KEY started (started_at)
) ENGINE=InnoDB {$charset_collate};",
			);
		}

		if ( 2 === $version || 4 === $version || 5 === $version ) {
			$deliveries = $prefix . self::DELIVERIES;
			$reveals    = $prefix . self::REVEALS;
			$statements = 5 === $version ? array(
				"CREATE TABLE {$reveals} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  delivery_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  revealed_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY delivery (delivery_id)
) ENGINE=InnoDB {$charset_collate};",
			) : array();

			return array_merge(
				$statements,
				array(
					"CREATE TABLE {$deliveries} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  flow_id bigint(20) unsigned NOT NULL,
  revision_id bigint(20) unsigned NOT NULL,
  event_uuid char(36) NOT NULL,
  trigger_id varchar(100) NOT NULL,
  source_type varchar(32) DEFAULT NULL,
  source_id bigint(20) unsigned DEFAULT NULL,
  data_subject_ref char(64) DEFAULT NULL,
  data_subject_cipher longtext CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  is_test tinyint(1) unsigned NOT NULL DEFAULT 0,
  dedupe_hash char(64) NOT NULL,
  parent_delivery_id bigint(20) unsigned DEFAULT NULL,
  replay_mode varchar(16) DEFAULT NULL,
  status varchar(32) NOT NULL,
  request_cipher longtext CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  credential_id bigint(20) unsigned DEFAULT NULL,
  idempotency_key char(64) NOT NULL,
  retry_mode varchar(16) NOT NULL,
  attempt_count smallint(5) unsigned NOT NULL DEFAULT 0,
  max_attempts tinyint(3) unsigned NOT NULL,
  next_attempt_at datetime DEFAULT NULL,
  lease_token char(64) DEFAULT NULL,
  lease_until datetime DEFAULT NULL,
  last_http_status smallint(5) unsigned DEFAULT NULL,
  last_error_code varchar(100) DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  terminal_at datetime DEFAULT NULL,
  expires_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  UNIQUE KEY dedupe_hash (dedupe_hash),
  KEY status_next (status,next_attempt_at),
  KEY status_lease (status,lease_until),
  KEY flow_created (flow_id,created_at,id),
  KEY terminal (terminal_at,id),
  KEY source (source_type,source_id),
  KEY data_subject (data_subject_ref),
  KEY parent (parent_delivery_id)
) ENGINE=InnoDB {$charset_collate};",
				)
			);
		}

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
